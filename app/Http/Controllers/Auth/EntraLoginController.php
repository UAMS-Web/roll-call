<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\DashboardAudit;
use App\Models\User;
use App\Support\Value;
use Exception;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse as BaseRedirectResponse;

/**
 * Microsoft Entra ID sign-in, used when ROLLCALL_AUTH=sso. Signs in an existing, active hub user whose
 * email matches the Entra sign-in name. It never creates users and never takes a role from Entra:
 * operators create users with rollcall:user-create and roles stay in the hub.
 */
class EntraLoginController extends Controller
{
    // Tenant values that would let accounts from any organization (or personal accounts) sign in.
    private const array SHARED_TENANTS = ['', 'common', 'organizations', 'consumers'];

    // One message for every refusal after Microsoft answers, so the page never says whether an email is a hub user.
    private const string REFUSED = 'That Microsoft account cannot sign in to Roll Call. Ask a Roll Call operator if you need access.';

    public function redirect(): BaseRedirectResponse
    {
        abort_unless(config('rollcall.auth') === 'sso', 404);

        if (! self::configured()) {
            DashboardAudit::record('login_failed', 'sso', ['reason' => 'not_configured']);

            return redirect()->route('login')->withErrors(['sso' => 'Microsoft sign-in is not set up on this hub yet.']);
        }

        return Socialite::driver('azure')->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        abort_unless(config('rollcall.auth') === 'sso', 404);

        if (! self::configured()) {
            DashboardAudit::record('login_failed', 'sso', ['reason' => 'not_configured']);

            return redirect()->route('login')->withErrors(['sso' => 'Microsoft sign-in is not set up on this hub yet.']);
        }

        try {
            $entra = Socialite::driver('azure')->user();
        } catch (Exception $exception) {
            // A state mismatch, a cancelled consent, or Microsoft unreachable. Nothing about a hub user is known yet.
            DashboardAudit::record('login_failed', 'sso', ['reason' => 'provider_error', 'error' => class_basename($exception)]);

            return redirect()->route('login')->withErrors(['sso' => 'Microsoft sign-in did not finish. Try again.']);
        }

        // trim reads a missing claim as an empty string; the cast is for the type.
        // @pest-mutate-ignore: RemoveStringCast
        $email = strtolower(trim((string) $entra->getEmail()));
        // As above.
        // @pest-mutate-ignore: RemoveStringCast
        $objectId = trim((string) $entra->getId());
        $domain = ['email_domain' => substr(strrchr($email, '@') ?: '', 1)];

        if ($email === '' || $objectId === '') {
            return $this->refuse('missing_claims', $domain);
        }

        $user = User::query()->whereRaw('lower(email) = ?', [$email])->first();

        if ($user === null) {
            return $this->refuse('no_match', $domain);
        }

        if ($user->disabled_at !== null) {
            return $this->refuse('disabled', $domain, $user->id);
        }

        $bound = false;
        if ($user->entra_object_id === null) {
            if (User::query()->where('entra_object_id', $objectId)->exists()) {
                return $this->refuse('object_id_in_use', $domain, $user->id);
            }

            // First sign-in: bind this Entra account. The conditional update means two racing first sign-ins
            // cannot both bind; the loser is compared below like any later sign-in.
            try {
                $bound = User::query()->whereKey($user->id)->whereNull('entra_object_id')->update(['entra_object_id' => $objectId]) === 1;
            } catch (UniqueConstraintViolationException) {
                return $this->refuse('object_id_in_use', $domain, $user->id);
            }

            $user->refresh();
        }

        // The account is bound by here, so the column holds a string.
        // @pest-mutate-ignore: RemoveStringCast
        if (! hash_equals((string) $user->entra_object_id, $objectId)) {
            return $this->refuse('object_id_mismatch', $domain, $user->id);
        }

        Auth::login($user);
        // New session ID on sign-in, so a planted session cannot ride along.
        // Auth::login has already renewed the session ID and token; this keeps that from resting on the framework.
        // @pest-mutate-ignore: RemoveMethodCall
        $request->session()->regenerate();
        $request->session()->put('rollcall.authenticated_at', now()->getTimestamp());
        $user->forceFill(['last_login_at' => now()])->save();
        DashboardAudit::record('login', 'sso', ['role' => $user->role, 'object_id_bound' => $bound], $user->id);

        return redirect()->intended(route('dashboard'));
    }

    /**
     * True when the app registration is filled in and pinned to one tenant.
     */
    public static function configured(): bool
    {
        return Value::string(config('services.azure.client_id')) !== ''
            && Value::string(config('services.azure.client_secret')) !== ''
            && ! in_array(strtolower(trim(Value::string(config('services.azure.tenant')))), self::SHARED_TENANTS, true);
    }

    /**
     * @param  array<string, mixed>  $detail
     */
    private function refuse(string $reason, array $detail, ?int $userId = null): RedirectResponse
    {
        DashboardAudit::record('login_failed', 'sso', ['reason' => $reason] + $detail, $userId);

        return redirect()->route('login')->withErrors(['sso' => self::REFUSED]);
    }
}
