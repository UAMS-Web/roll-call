<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\DashboardAudit;
use App\Models\User;
use App\Support\Value;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;
use PragmaRX\Google2FA\Google2FA;

/**
 * Local sign-in: email and password, then a TOTP code. Used when ROLLCALL_AUTH=local, and as an
 * operators-only break-glass when ROLLCALL_AUTH=sso and ROLLCALL_LOCAL_FALLBACK=true.
 */
class LocalLoginController extends Controller
{
    private const string PENDING = 'rollcall.pending_user_id';

    private const string PENDING_AT = 'rollcall.pending_at';

    // The code step must follow the password step within this many seconds.
    private const int PENDING_SECONDS = 300;

    // A fixed bcrypt hash, checked when the email is unknown so timing does not reveal which accounts exist.
    private const string DUMMY_HASH = '$2y$12$21th/czmUB2u/CYGaItl7.yuXUduZyA/PRp7W/cymXfN02Cd8iENS';

    public function show(): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect()->route('dashboard');
        }

        return view('auth.login', ['mode' => config('rollcall.auth'), 'localForm' => self::allowed()]);
    }

    /**
     * Local sign-in is open in local mode, and in sso mode only with the break-glass flag.
     */
    public static function allowed(): bool
    {
        return config('rollcall.auth') === 'local'
            || (config('rollcall.auth') === 'sso' && config('rollcall.local_fallback') === true);
    }

    /**
     * In break-glass mode only operators may use the local form.
     */
    private static function refusedByFallback(User $user): bool
    {
        return config('rollcall.auth') !== 'local' && ! $user->isOperator();
    }

    public function password(Request $request): RedirectResponse
    {
        abort_unless(self::allowed(), 404);

        $data = Value::array($request->validate([
            'email' => [
                'required',
                'email',
                // The email rule already refuses more than 254 characters.
                // @pest-mutate-ignore: RemoveArrayItem
                'max:255',
            ],
            'password' => ['required', 'string', 'max:255'],
        ]));
        $email = Value::string($data['email']);

        $user = User::query()->where('email', strtolower($email))->first();

        $valid = Hash::check(Value::string($data['password']), $user->password ?? self::DUMMY_HASH);

        if ($user === null || $user->disabled_at !== null || ! $valid) {
            $domain = substr(
                // The email rule has already required an `@`, so one is always found.
                // @pest-mutate-ignore: EmptyStringToNotEmpty
                strrchr($email, '@') ?: '',
                1,
            );
            DashboardAudit::record('login_failed', 'password', ['email_domain' => $domain], $user?->id);

            return back()->withErrors(['email' => 'Those credentials do not match an active account.'])->onlyInput('email');
        }

        // Same message as a wrong password, so the form does not reveal who is an operator.
        if (self::refusedByFallback($user)) {
            DashboardAudit::record('login_failed', 'password', ['reason' => 'fallback_operators_only'], $user->id);

            return back()->withErrors(['email' => 'Those credentials do not match an active account.'])->onlyInput('email');
        }

        if ($user->totp_secret === null || $user->totp_confirmed_at === null) {
            DashboardAudit::record('login_failed', 'totp_not_enrolled', [], $user->id);

            return back()->withErrors(['email' => 'This account has no authenticator enrolled. Ask an operator to run rollcall:user-totp.'])->onlyInput('email');
        }

        // New session ID at each step, so a planted session cannot ride along.
        $request->session()->regenerate();
        $request->session()->put(self::PENDING, $user->id);
        $request->session()->put(self::PENDING_AT, now()->getTimestamp());

        return redirect()->route('login.totp');
    }

    public function showTotp(Request $request): View|RedirectResponse
    {
        abort_unless(self::allowed(), 404);

        if (! $request->session()->has(self::PENDING)) {
            return redirect()->route('login');
        }

        return view('auth.totp');
    }

    public function totp(Request $request, Google2FA $google2fa): RedirectResponse
    {
        abort_unless(self::allowed(), 404);

        $userId = $request->session()->get(self::PENDING);
        // A missing time is long past the limit whether it reads as -1, 0, or 1.
        // @pest-mutate-ignore: DecrementInteger, IncrementInteger
        $passwordAt = Value::int($request->session()->get(self::PENDING_AT, 0));
        if (now()->getTimestamp() - $passwordAt > self::PENDING_SECONDS) {
            $request->session()->forget([self::PENDING, self::PENDING_AT]);

            return redirect()->route('login')->withErrors(['email' => 'That took too long. Sign in again.']);
        }

        $user = (is_int($userId) || is_string($userId)) && $userId !== '' ? User::query()->find($userId) : null;

        if ($user === null || $user->disabled_at !== null || $user->totp_secret === null || self::refusedByFallback($user)) {
            $request->session()->forget([self::PENDING, self::PENDING_AT]);

            return redirect()->route('login');
        }

        $data = Value::array($request->validate(['code' => ['required', 'digits:6']]));

        $secret = $user->totp_secret;
        $code = Value::string($data['code']);
        $key = 'rollcall.totp_step.'.$user->id;
        // verifyKeyNewer rejects a code whose time step was already used, so a shoulder-surfed code cannot be replayed.
        // The lock keeps two requests from both reading the old step; the one that does not get it is refused.
        $step = Cache::lock('rollcall.totp_lock.'.$user->id, 10)->get(function () use ($google2fa, $secret, $code, $key): mixed {
            // The Redis store hands a number back as a string.
            $lastStep = Cache::get($key);
            $step = $google2fa->verifyKeyNewer($secret, $code, is_numeric($lastStep) ? (int) $lastStep : 0, 1);

            if (is_int($step)) {
                Cache::put($key, $step, now()->addMinutes(5));
            }

            return $step;
        });

        if (! is_int($step)) {
            DashboardAudit::record('login_failed', 'totp', [], $user->id);

            return back()->withErrors(['code' => 'That code is not valid. Wait for the next one and try again.']);
        }

        $request->session()->forget([self::PENDING, self::PENDING_AT]);
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('rollcall.authenticated_at', now()->getTimestamp());
        $request->session()->put('rollcall.active_at', now()->getTimestamp());
        $user->forceFill(['last_login_at' => now()])->save();
        DashboardAudit::record('login', null, ['role' => $user->role] + (config('rollcall.auth') === 'local' ? [] : ['fallback' => true]), $user->id);

        return redirect()->intended(route('dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        DashboardAudit::record('logout');
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
