<?php

namespace App\Services;

use App\Support\Value;
use GeoIp2\Database\Reader;
use GeoIp2\Exception\AddressNotFoundException;
use MaxMind\Db\Reader\InvalidDatabaseException;

/**
 * Local GeoLite2 lookups. No network calls: the databases are files that rollcall:geoip-update
 * refreshes. Missing databases simply return nulls.
 */
class GeoIp
{
    private ?Reader $city = null;

    private ?Reader $asn = null;

    // A property default has no covered line; ServicesTest opens a database.
    // @pest-mutate-ignore: FalseToTrue
    private bool $opened = false;

    /**
     * @return array{country: string|null, region: string|null, city: string|null, lat: float|null, lon: float|null, asn: int|null, asn_org: string|null}
     */
    public function lookup(?string $ip): array
    {
        $out = ['country' => null, 'region' => null, 'city' => null, 'lat' => null, 'lon' => null, 'asn' => null, 'asn_org' => null];

        if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return $out;
        }

        $this->open();

        if ($this->city instanceof Reader) {
            try {
                $r = $this->city->city($ip);
                $out['country'] = $r->country->isoCode;
                $out['region'] = $r->mostSpecificSubdivision->isoCode;
                $out['city'] = $r->city->name;
                $out['lat'] = $r->location->latitude;
                $out['lon'] = $r->location->longitude;
            } catch (AddressNotFoundException|InvalidDatabaseException) {
                // Unknown address: leave location empty.
            }
        }

        if ($this->asn instanceof Reader) {
            try {
                $r = $this->asn->asn($ip);
                $out['asn'] = $r->autonomousSystemNumber;
                $out['asn_org'] = $r->autonomousSystemOrganization;
            } catch (AddressNotFoundException|InvalidDatabaseException) {
                // Unknown address: leave network owner empty.
            }
        }

        return $out;
    }

    public function available(): bool
    {
        $this->open();

        return $this->city instanceof Reader || $this->asn instanceof Reader;
    }

    /**
     * Drop open readers so the next lookup uses freshly downloaded files.
     */
    public function reset(): void
    {
        $this->city = null;
        $this->asn = null;
        $this->opened = false;
    }

    public static function file(string $edition): string
    {
        return rtrim(Value::string(config('rollcall.geoip.path')), '/').'/'.$edition.'.mmdb';
    }

    private function open(): void
    {
        if ($this->opened) {
            return;
        }

        $this->opened = true;

        foreach (['city' => 'GeoLite2-City', 'asn' => 'GeoLite2-ASN'] as $prop => $edition) {
            $file = self::file($edition);
            if (is_readable($file)) {
                $this->{$prop} = new Reader($file);
            }
        }
    }
}
