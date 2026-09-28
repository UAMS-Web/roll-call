<?php

namespace App\Ingest;

use App\Models\Batch;
use App\Models\Install;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use JsonException;

/**
 * Shared steps for every ingest stream after the signature check: decode, replay checks,
 * validation, and the batch insert. Responses never echo request content.
 */
class IngestGate
{
    /**
     * @param  array<string, mixed>  $rules
     * @param  (callable(array<string, mixed>): array<string, string>)|null  $extraChecks  returns field => reason for extra failures
     * @return array{0: Batch|null, 1: JsonResponse|null, 2: array<string, mixed>}
     */
    public function admit(Request $request, Install $install, string $stream, array $rules, ?callable $extraChecks = null, int $itemCount = 0): array
    {
        $raw = $request->getContent();

        $decoded = $this->decode($request, $raw);
        if ($decoded instanceof JsonResponse) {
            return [null, $decoded, []];
        }

        $bodyHash = hash('sha256', $raw);

        if ($response = $this->replayResponse($install, $stream, $bodyHash, $decoded['sequence'] ?? null)) {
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

        $signature = substr((string) $request->header('X-RollCall-Signature'), 7);

        try {
            $batch = Batch::create([
                'install_id' => $install->id,
                'stream' => $stream,
                'sequence' => (int) $decoded['sequence'],
                'body_hash' => $bodyHash,
                'signature' => $signature,
                'item_count' => $itemCount,
                'sent_at' => Carbon::parse((string) $decoded['sent_at'])->utc(),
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

        return new JsonResponse(['status' => 'invalid', 'fields' => array_slice(array_values(array_unique($fields)), 0, 50)], 422);
    }

    /**
     * @return array<string, mixed>|JsonResponse
     */
    private function decode(Request $request, string $raw): array|JsonResponse
    {
        $encoding = strtolower(trim((string) $request->header('Content-Encoding', '')));

        if ($encoding === 'gzip') {
            $max = (int) config('rollcall.ingest.max_inflated_bytes');
            $inflated = @gzdecode($raw, $max + 1);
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

        if (! is_int($sequence) || $sequence < 1) {
            return null;
        }

        $last = (int) Batch::query()
            ->where('install_id', $install->id)
            ->where('stream', $stream)
            ->max('sequence');

        if ($sequence <= $last) {
            return new JsonResponse(['status' => 'replay', 'reason' => 'stale_sequence', 'last_sequence' => $last], 409);
        }

        return null;
    }
}
