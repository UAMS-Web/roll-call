<?php

namespace App\Http\Middleware;

use App\Models\Install;
use App\Support\Value;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates an agent request: size cap, known install, HMAC-SHA256 over the raw body bytes.
 *
 * Runs before anything decompresses or parses the body. A failure never says which check failed.
 */
class VerifyInstallSignature
{
    public const INSTALL_ATTRIBUTE = 'rollcall.install';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $raw = $request->getContent();

        if (strlen($raw) > Value::int(config('rollcall.ingest.max_body_bytes'))) {
            return new JsonResponse(['status' => 'too_large'], 413);
        }

        // The header is its string or the default, and any default that is not an id is refused.
        // @pest-mutate-ignore: RemoveStringCast, EmptyStringToNotEmpty
        $installId = (string) $request->header('X-RollCall-Install', '');
        // As above.
        // @pest-mutate-ignore: RemoveStringCast, EmptyStringToNotEmpty
        $header = (string) $request->header('X-RollCall-Signature', '');

        if (preg_match('/^[0-9a-z]{26}$/', $installId) !== 1 || preg_match('/^sha256=([0-9a-f]{64})$/', $header, $m) !== 1) {
            return self::unauthorized();
        }

        $install = Install::query()->where('public_id', $installId)->whereNull('disabled_at')->first();

        if ($install === null) {
            // Spend the same work as a real check so timing does not reveal which installs exist.
            // The result is thrown away: the call only evens out timing.
            // @pest-mutate-ignore: RemoveFunctionCall
            hash_hmac('sha256', $raw, $installId);

            return self::unauthorized();
        }

        $expected = hash_hmac('sha256', $raw, $install->key);

        if (! hash_equals($expected, $m[1])) {
            return self::unauthorized();
        }

        $request->attributes->set(self::INSTALL_ATTRIBUTE, $install);

        return $next($request);
    }

    public static function unauthorized(): JsonResponse
    {
        return new JsonResponse(['status' => 'unauthorized'], 401);
    }
}
