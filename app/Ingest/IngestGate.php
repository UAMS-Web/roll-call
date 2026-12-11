<?php

namespace App\Ingest;

use App\Models\Batch;
use App\Models\Install;
use App\Support\Value;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use JsonException;

/**
 * Shared steps for every ingest stream after the signature check: decode, replay checks,
 * validation, and the batch insert. Responses never echo request content.
 */
class IngestGate
{
    public const MAX_SEQUENCE_JUMP = 1000000;

    /** NUL and the other control characters, except tab, newline, and carriage return. PostgreSQL jsonb cannot store NUL. */
    private const string CONTROL_CHARACTERS = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/';

    /**
     * The path of the first object whose key holds a control character, or null. The agent writes
     * the keys, so one that holds such a character is not something a visitor can cause.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function controlCharacterKeyPath(array $data, string $prefix = ''): ?string
    {
        foreach ($data as $key => $value) {
            // A numeric key becomes text at the return type either way; the cast says so.
            // @pest-mutate-ignore: RemoveStringCast
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_string($key) && preg_match(self::CONTROL_CHARACTERS, $key) === 1) {
                return $prefix === '' ? 'body' : $prefix;
            }

            if (is_array($value) && ($found = self::controlCharacterKeyPath($value, $path)) !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Replaces each control character in a value with U+FFFD, so that the text is stored and shows
     * that something was there. Text a visitor controls (a browser name, a username) reaches these
     * values. Refusing it would let that visitor have the event refused, and the agent remove it.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function replaceControlCharacters(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $data[$key] = preg_replace(self::CONTROL_CHARACTERS, "\u{FFFD}", $value);
            } elseif (is_array($value)) {
                $data[$key] = self::replaceControlCharacters($value);
            }
        }

        return $data;
    }

    /**
     * Reads a blank string as null wherever a rule names the field. The validator skips a rule that is
     * not implicit for a blank string, so "" would otherwise pass every type check. As null, an optional
     * field (an optional list included) is simply absent, and a required one is refused, the `events`,
     * `sessions`, `accounts`, and `sites` lists among them. A blank entry in a list of
     * values is dropped: the agent can send one (a user added to a site with no role), and refusing
     * the row would lose the event. A blank in place of a whole row stays and is refused. What a
     * free-form field holds (inside `meta` or `roles_by_blog`) is not named by a rule and is left alone.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    public static function readBlanksAsNull(array $data, array $rules): array
    {
        foreach ($rules as $field => $rule) {
            $valueItem = str_ends_with($field, '.*') && (in_array('string', (array) $rule, true) || in_array('integer', (array) $rule, true));

            /** @var array<string, mixed> $data The top-level keys are field names and never change. */
            $data = self::readBlankAt($data, explode('.', $field), $valueItem);
        }

        return $data;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $path  field segments; `*` stands for every key
     * @param  bool  $drop  whether a blank at the end of the path leaves its list instead of becoming null
     * @return array<array-key, mixed>
     */
    private static function readBlankAt(array $data, array $path, bool $drop): array
    {
        // Only a real list is shortened. An object in its place stays one, for the `list` rule to refuse.
        if ($drop && $path === ['*'] && array_is_list($data)) {
            return array_values(array_filter($data, fn (mixed $value): bool => ! self::isBlank($value)));
        }

        $segment = array_shift($path);

        foreach ($segment === '*' ? array_keys($data) : [$segment] as $key) {
            if ($key === null || ! array_key_exists($key, $data)) {
                // A `*` segment walks the keys the data has, so only a lone name can be missing: either word ends the loop.
                // @pest-mutate-ignore: ContinueToBreak
                continue;
            }

            $value = $data[$key];

            if ($path !== []) {
                if (is_array($value)) {
                    $data[$key] = self::readBlankAt($value, $path, $drop);
                }
            } elseif (self::isBlank($value)) {
                $data[$key] = null;
            }
        }

        return $data;
    }

    /** A string the validator treats as not there. */
    private static function isBlank(mixed $value): bool
    {
        return is_string($value) && trim($value) === '';
    }

    /**
     * @param  array<string, mixed>  $rules
     * @param  (callable(array<string, mixed>): array<string, string>)|null  $extraChecks  returns field => reason for extra failures
     * @return array{0: Batch, 1: null, 2: array<string, mixed>}|array{0: null, 1: JsonResponse, 2: array<string, mixed>}
     */
    public function admit(Request $request, Install $install, string $stream, array $rules, ?callable $extraChecks = null, int $itemCount = 0): array
    {
        $raw = $request->getContent();

        // Refuse to store anything without real salts: hashes made with an empty salt are reversible.
        if (strlen(Value::string(config('rollcall.email_salt'))) < 32 || strlen(Value::string(config('rollcall.ip_hash_salt'))) < 32) {
            Log::critical('Roll Call ingest refused: ROLLCALL_EMAIL_SALT and ROLLCALL_IP_HASH_SALT must each be at least 32 characters.');

            return [null, new JsonResponse(['status' => 'error'], 503), []];
        }

        $decoded = $this->decode($request, $raw);
        if ($decoded instanceof JsonResponse) {
            return [null, $decoded, []];
        }

        if (($path = self::controlCharacterKeyPath($decoded)) !== null) {
            return [null, self::invalid([$path]), []];
        }

        /** @var array<string, mixed> $decoded Keys do not change, and the top-level ones are field names. */
        $decoded = self::replaceControlCharacters($decoded);
        $decoded = self::readBlanksAsNull($decoded, $rules);

        $bodyHash = hash('sha256', $raw);

        if (($response = $this->replayResponse($install, $stream, $bodyHash, $decoded['sequence'] ?? null)) instanceof JsonResponse) {
            return [null, $response, []];
        }

        $validator = Validator::make($decoded, $rules);
        $failed = $validator->fails() ? array_keys($validator->errors()->toArray()) : [];

        if ($failed === [] && $extraChecks !== null) {
            $failed = array_keys($extraChecks($decoded));
        }

        if ($failed !== []) {
            return [null, self::invalid($failed), []];
        }

        // The signature check has already required the header; the cast is for the type.
        // @pest-mutate-ignore: RemoveStringCast
        $signature = substr((string) $request->header('X-RollCall-Signature'), 7);

        try {
            $batch = Batch::create([
                'install_id' => $install->id,
                'stream' => $stream,
                'sequence' => Value::int($decoded['sequence']),
                'body_hash' => $bodyHash,
                'signature' => $signature,
                'item_count' => $itemCount,
                'sent_at' => Carbon::parse(Value::string($decoded['sent_at']))->utc(),
                'received_at' => now(),
                'agent_version' => $decoded['agent_version'] ?? null,
                'payload' => $stream === 'health' ? null : $decoded,
                'status' => 'pending',
            ]);
        } catch (UniqueConstraintViolationException) {
            // Lost a race with an identical or same-sequence request.
            return [null, $this->replayResponse($install, $stream, $bodyHash, $decoded['sequence']) ?? self::invalid(['sequence']), []];
        }

        return [$batch, null, $decoded];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public static function accepted(Batch $batch, array $extra = []): JsonResponse
    {
        return new JsonResponse(['status' => 'accepted', 'batch_id' => $batch->id] + $extra, 202);
    }

    /**
     * @param  list<string>  $fields
     */
    public static function invalid(array $fields): JsonResponse
    {
        sort($fields);

        return new JsonResponse(['status' => 'invalid', 'fields' => array_slice(array_unique($fields), 0, 50)], 422);
    }

    /**
     * @return array<string, mixed>|JsonResponse
     */
    private function decode(Request $request, string $raw): array|JsonResponse
    {
        // The default makes the header a string; the cast is for the type.
        // @pest-mutate-ignore: RemoveStringCast
        $encoding = strtolower(trim((string) $request->header('Content-Encoding', '')));

        if ($encoding === 'gzip') {
            $max = Value::int(config('rollcall.ingest.max_inflated_bytes'));
            // Past the length given, gzdecode returns false, which is refused as an overlong string is.
            // @pest-mutate-ignore: DecrementInteger, IncrementInteger
            $inflated = @gzdecode($raw, $max + 1);
            // `$inflated` is never true, and a false let past here decodes as an empty body, refused the same way.
            // @pest-mutate-ignore: FalseToTrue
            if ($inflated === false || strlen($inflated) > $max) {
                return self::invalid(['body']);
            }

            $raw = $inflated;
        } elseif ($encoding !== '' && $encoding !== 'identity') {
            return new JsonResponse(['status' => 'unsupported_encoding'], 415);
        }

        try {
            $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return self::invalid(['body']);
        }

        if (! is_array($data) || ($data !== [] && array_is_list($data)) || $data === []) {
            return self::invalid(['body']);
        }

        /** @var array<string, mixed> $data A JSON object: field names. A numeric one arrives as an int key that no rule names. */
        return $data;
    }

    private function replayResponse(Install $install, string $stream, string $bodyHash, mixed $sequence): ?JsonResponse
    {
        $existing = Batch::query()
            ->where('install_id', $install->id)
            ->where('body_hash', $bodyHash)
            ->value('id');

        if ($existing !== null) {
            return new JsonResponse(['status' => 'replay', 'reason' => 'duplicate', 'batch_id' => $existing], 409);
        }

        if (is_string($sequence) && ctype_digit($sequence)) {
            $sequence = (int) $sequence;
        }

        if (! is_int($sequence) || $sequence < 1) {
            return null;
        }

        $last = Value::int(Batch::query()
            ->where('install_id', $install->id)
            ->where('stream', $stream)
            ->max('sequence'));

        if ($sequence <= $last) {
            return new JsonResponse(['status' => 'replay', 'reason' => 'stale_sequence', 'last_sequence' => $last], 409);
        }

        // A huge jump would strand the real agent (its next number could never be higher).
        if ($last > 0 && $sequence > $last + self::MAX_SEQUENCE_JUMP) {
            return self::invalid(['sequence']);
        }

        return null;
    }
}
