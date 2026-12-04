<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\VerifyInstallSignature;
use App\Ingest\IngestGate;
use App\Ingest\Rules;
use App\Jobs\IngestBatch;
use App\Models\Install;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EventsController extends Controller
{
    public function __invoke(Request $request, IngestGate $gate): JsonResponse
    {
        /** @var Install $install */
        $install = $request->attributes->get(VerifyInstallSignature::INSTALL_ATTRIBUTE);

        // A batch is only returned after the closure has set the count.
        // @pest-mutate-ignore: DecrementInteger, IncrementInteger
        $count = 0;
        [$batch, $error] = $gate->admit($request, $install, 'events', Rules::events(), function (array $data) use (&$count): array {
            /** @var array{events: list<mixed>} $data The rules require the list. */
            $count = count($data['events']);

            return Rules::eventExtras($data);
        });

        if ($batch === null) {
            return $error ?? new JsonResponse(['status' => 'error'], 500);
        }

        $batch->forceFill(['item_count' => $count])->save();

        IngestBatch::dispatch($batch->id);

        return IngestGate::accepted($batch, ['accepted' => $count]);
    }
}
