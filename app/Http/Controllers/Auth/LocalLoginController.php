<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\DashboardAudit;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;
use PragmaRX\Google2FA\Google2FA;

/**
 * Local sign-in: email and password, then a TOTP code. Used when ROLLCALL_AUTH=local.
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

        return view('auth.login', ['mode' => config('rollcall.auth')]);
    }

    public function password(Request $request): RedirectResponse
    {
        abort_unless(config('rollcall.auth') === 'local', 404);

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $user = User::query()->where('email', strtolower($data['email']))->first();

        $valid = Hash::check($data['password'], $user->password ?? self::DUMMY_HASH);

        if ($user === null || $user->disabled_at !== null || ! $valid) {
            DashboardAudit::record('login_failed', 'password', ['email_domain' => substr(strrchr($data['email'], '@') ?: '', 1)], $user?->id);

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
        if (! $request->session()->has(self::PENDING)) {
            return redirect()->route('login');
        }

        return view('auth.totp');
    }

    public function totp(Request $request, Google2FA $google2fa): RedirectResponse
    {
        $userId = $request->session()->get(self::PENDING);
        if (now()->getTimestamp() - (int) $request->session()->get(self::PENDING_AT, 0) > self::PENDING_SECONDS) {
            $request->session()->forget([self::PENDING, self::PENDING_AT]);

            return redirect()->route('login')->withErrors(['email' => 'That took too long. Sign in again.']);
        }

        $user = $userId ? User::query()->find($userId) : null;

        if ($user === null || $user->disabled_at !== null || $user->totp_secret === null) {
            $request->session()->forget([self::PENDING, self::PENDING_AT]);

            return redirect()->route('login');
        }

        $data = $request->validate(['code' => ['required', 'digits:6']]);

        // verifyKeyNewer rejects a code whose time step was already used, so a shoulder-surfed code cannot be replayed.
        $lastStep = Cache::get('rollcall.totp_step.'.$user->id);
        $step = $google2fa->verifyKeyNewer($user->totp_secret, $data['code'], is_int($lastStep) ? $lastStep : 0, 1);

        if (! is_int($step)) {
            DashboardAudit::record('login_failed', 'totp', [], $user->id);

            return back()->withErrors(['code' => 'That code is not valid. Wait for the next one and try again.']);
        }

        Cache::put('rollcall.totp_step.'.$user->id, $step, now()->addMinutes(5));

        $request->session()->forget([self::PENDING, self::PENDING_AT]);
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('rollcall.authenticated_at', now()->getTimestamp());
        $user->forceFill(['last_login_at' => now()])->save();
        DashboardAudit::record('login', null, ['role' => $user->role], $user->id);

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
