<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\VerifyInstallSignature;
use App\Ingest\IngestGate;
use App\Ingest\Rules;
use App\Jobs\SyncAccountRoster;
use App\Models\Install;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AccountsController extends Controller
{
    public function __invoke(Request $request, IngestGate $gate): JsonResponse
    {
        /** @var Install $install */
        $install = $request->attributes->get(VerifyInstallSignature::INSTALL_ATTRIBUTE);

        [$batch, $error, $data] = $gate->admit($request, $install, 'accounts', Rules::accounts(), fn (array $data): array => Rules::accountExtras($data));

        if ($batch === null) {
            return $error ?? new JsonResponse(['status' => 'error'], 500);
        }

        $batch->forceFill([
            'item_count' => count($data['accounts']),
            'roster_id' => strtolower((string) $data['roster']['id']),
            'roster_page' => (int) $data['roster']['page'],
            'roster_pages' => (int) $data['roster']['pages'],
        ])->save();

        SyncAccountRoster::dispatch($batch->id);

        return IngestGate::accepted($batch, ['accepted' => count($data['accounts'])]);
    }
}
