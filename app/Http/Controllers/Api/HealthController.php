<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\VerifyInstallSignature;
use App\Ingest\IngestGate;
use App\Ingest\Rules;
use App\Models\HealthPing;
use App\Models\Install;
use App\Models\Site;
use App\Services\Blocklist;
use App\Support\Value;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @phpstan-import-type HealthBody from Rules
 */
class HealthController extends Controller
{
    public function __invoke(Request $request, IngestGate $gate, Blocklist $blocklist): JsonResponse
    {
        /** @var Install $install */
        $install = $request->attributes->get(VerifyInstallSignature::INSTALL_ATTRIBUTE);

        [$batch, $error, $data] = $gate->admit($request, $install, 'health', Rules::health());

        if ($batch === null) {
            return $error ?? new JsonResponse(['status' => 'error'], 500);
        }

        /** @var HealthBody $data Validated by Rules::health() in admit(). */
        $now = now();
        $skew = round(
            ($now->getPreciseTimestamp(3) - Carbon::parse(Value::string($data['sent_at']))->getPreciseTimestamp(3)) / 1000,
            // Whole milliseconds divided by 1000 have no fourth decimal to keep.
            // @pest-mutate-ignore: IncrementInteger
            3,
        );

        DB::transaction(function () use ($install, $batch, $data, $now, $skew): void {
            $install->forceFill([
                'agent_version' => $data['agent_version'],
                'wp_version' => $data['wp_version'] ?? null,
                'php_version' => $data['php_version'] ?? null,
                // The model casts the column to a boolean.
                // @pest-mutate-ignore: RemoveBooleanCast
                'is_multisite' => (bool) $data['multisite'],
                'last_ping_at' => $now,
                'queue_depth' => Value::int($data['queue_depth']),
                'oldest_queued_at' => isset($data['oldest_queued_at']) ? Carbon::parse($data['oldest_queued_at'])->utc() : null,
                'last_ship_at' => isset($data['last_ship_at']) ? Carbon::parse($data['last_ship_at'])->utc() : null,
                'clock_skew_seconds' => $skew,
                'last_error' => $data['last_error'] ?? null,
                'blocklist_version' => $data['blocklist_version'] ?? null,
                // Every ping replaces it. Agents before 0.6.0 omit it, which stores null (not reported).
                'disabled_classes' => isset($data['disabled_classes'])
                    ? array_values(array_intersect(Rules::SWITCHABLE_CLASSES, Value::strings($data['disabled_classes'])))
                    : null,
            ])->save();

            foreach ($data['sites'] as $site) {
                Site::updateOrCreate(
                    ['install_id' => $install->id, 'blog_id' => Value::int($site['blog_id'])],
                    ['name' => $site['name'] ?? null, 'url' => $site['url'] ?? null],
                );
            }

            HealthPing::create([
                'install_id' => $install->id,
                'batch_id' => $batch->id,
                'received_at' => $now,
                'agent_version' => $data['agent_version'],
                'queue_depth' => Value::int($data['queue_depth']),
                'clock_skew_seconds' => $skew,
                'last_error' => $data['last_error'] ?? null,
            ]);

            $batch->forceFill(['item_count' => count($data['sites']), 'status' => 'processed', 'processed_at' => $now])->save();
        });

        return IngestGate::accepted($batch, ['config' => [
            'email_salt' => Value::string(config('rollcall.email_salt')),
            'blocklist' => $blocklist->forInstall($install),
        ]]);
    }
}
