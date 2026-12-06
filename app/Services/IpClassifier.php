<?php

namespace App\Services;

use App\Models\KnownNetwork;
use App\Support\MappedIpv4;
use App\Support\Value;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Classifies an IP into one of the ip_class values.
 *
 * Order: the known_networks table first (UAMS, VA, ACH, Tor, and any labeled range), then a guess from
 * the GeoLite2 network owner (hosting or residential), then unknown.
 */
class IpClassifier
{
    public function __construct(private GeoIp $geo) {}

    public const CACHE_KEY = 'rollcall.known_networks';

    /** @var list<array{cidr: string, ip_class: string}>|null */
    private ?array $networks = null;

    public function classify(?string $ip): string
    {
        if (! is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return 'unknown';
        }

        foreach ($this->networks() as $network) {
            // A range in IPv4-mapped form is read as the IPv4 range it names; IpUtils reads a mapped address as its IPv4 host.
            if (IpUtils::checkIp($ip, MappedIpv4::range($network['cidr']))) {
                return $network['ip_class'];
            }
        }

        return $this->guessFromOwner($this->geo->lookup($ip)['asn_org']);
    }

    /**
     * Class, hash, and location for storing beside an event or session.
     *
     * @return array{ip_class: string, ip_hash: string|null, geo_country: string|null, geo_region: string|null, geo_city: string|null, geo_lat: float|null, geo_lon: float|null, asn: int|null, asn_org: string|null}
     */
    public function describe(?string $ip): array
    {
        $geo = $this->geo->lookup($ip);

        return [
            'ip_class' => $this->classify($ip),
            'ip_hash' => $this->hash($ip),
            'geo_country' => $geo['country'],
            'geo_region' => $geo['region'] !== null ? mb_substr($geo['region'], 0, 8) : null,
            'geo_city' => $geo['city'] !== null ? mb_substr($geo['city'], 0, 120) : null,
            'geo_lat' => $geo['lat'],
            'geo_lon' => $geo['lon'],
            'asn' => $geo['asn'],
            'asn_org' => $geo['asn_org'] !== null ? mb_substr($geo['asn_org'], 0, 160) : null,
        ];
    }

    /**
     * hosting or residential from the network owner's name, else unknown. A heuristic, not a fact.
     */
    public function guessFromOwner(?string $owner): string
    {
        if ($owner === null || $owner === '') {
            return 'unknown';
        }

        $name = strtolower($owner);

        foreach ((array) config('rollcall.asn_residential_patterns') as $pattern) {
            if (str_contains($name, Value::string($pattern))) {
                return 'residential';
            }
        }

        foreach ((array) config('rollcall.asn_hosting_patterns') as $pattern) {
            if (str_contains($name, Value::string($pattern))) {
                return 'hosting';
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

        return hash_hmac('sha256', strtolower($ip), self::salt());
    }

    /**
     * The IP hash salt. A short or missing salt would make every IPv4 hash reversible in minutes,
     * so the hub refuses to hash without a real one.
     */
    public static function salt(): string
    {
        $salt = Value::string(config('rollcall.ip_hash_salt'));
        if (strlen($salt) < 32) {
            throw new \RuntimeException('ROLLCALL_IP_HASH_SALT must be set to at least 32 characters.');
        }

        return $salt;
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
        // get() already gives a list; array_values says so for the type.
        // @pest-mutate-ignore: UnwrapArrayValues
        return $this->networks ??= Cache::remember(self::CACHE_KEY, 300, fn (): array => array_values(KnownNetwork::query()
            ->get(['cidr', 'ip_class'])
            // The narrower range tends to be the longer text; a mapped one is measured as IPv4.
            ->sortByDesc(fn (KnownNetwork $n): int => strlen(MappedIpv4::range($n->cidr)))
            ->map(fn (KnownNetwork $n): array => ['cidr' => $n->cidr, 'ip_class' => $n->ip_class])
            ->all()));
    }
}
