<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\GeoIp;

/**
 * Invented locations for documentation-range addresses, so location rules can be tested.
 */
class FakeGeoIp extends GeoIp
{
    /**
     * @param  array<string, array{city?: string, region?: string, lat?: float, lon?: float, asn_org?: string}>  $map
     */
    public function __construct(private array $map = []) {}

    public function lookup(?string $ip): array
    {
        $hit = $this->map[$ip ?? ''] ?? [];

        return [
            'country' => $hit === [] ? null : 'US',
            'region' => $hit['region'] ?? null,
            'city' => $hit['city'] ?? null,
            'lat' => $hit['lat'] ?? null,
            'lon' => $hit['lon'] ?? null,
            'asn' => isset($hit['asn_org']) ? 64500 : null,
            'asn_org' => $hit['asn_org'] ?? null,
        ];
    }

    public function available(): bool
    {
        return true;
    }
}
