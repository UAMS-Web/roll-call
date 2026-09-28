<?php

namespace App\Services;

use App\Models\KnownNetwork;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Classifies an IP into one of the ip_class values.
 *
 * Phase 1 uses the known_networks table only. GeoLite2 (residential versus hosting) arrives in build step 5.
 */
class IpClassifier
{
    public const CACHE_KEY = 'rollcall.known_networks';

    /** @var list<array{cidr: string, ip_class: string}>|null */
    private ?array $networks = null;

    public function classify(?string $ip): string
    {
        if ($ip === null || $ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return 'unknown';
        }

        foreach ($this->networks() as $network) {
            if (IpUtils::checkIp($ip, $network['cidr'])) {
                return $network['ip_class'];
            }
        }

        return 'unknown';
    }

    /**
     * Salted hash that still supports "same IP" correlation after the raw address is gone.
     */
    public function hash(?string $ip): ?string
    {
        if ($ip === null || $ip === '') {
            return null;
        }

        return hash_hmac('sha256', strtolower($ip), (string) config('rollcall.ip_hash_salt'));
    }

    public function forget(): void
    {
        $this->networks = null;
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * @return list<array{cidr: string, ip_class: string}>
     */
    private function networks(): array
    {
        return $this->networks ??= Cache::remember(self::CACHE_KEY, 300, function (): array {
            return KnownNetwork::query()
                ->orderByRaw('length(cidr) desc')
                ->get(['cidr', 'ip_class'])
                ->map(fn (KnownNetwork $n): array => ['cidr' => $n->cidr, 'ip_class' => $n->ip_class])
                ->values()
                ->all();
        });
    }
}
