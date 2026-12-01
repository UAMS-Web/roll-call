<?php

use Illuminate\Support\Facades\Http;

function fakeArchive(string $edition, string $content): string
{
    $dir = sys_get_temp_dir().'/rc-geo-'.bin2hex(random_bytes(4));
    mkdir($dir.'/'.$edition.'_20260929', 0777, true);
    file_put_contents($dir.'/'.$edition.'_20260929/'.$edition.'.mmdb', $content);
    $tar = new PharData($dir.'/a.tar');
    $tar->buildFromDirectory($dir, '/'.preg_quote($edition, '/').'_/');
    $tar->compress(Phar::GZ);

    return (string) file_get_contents($dir.'/a.tar.gz');
}

beforeEach(function (): void {
    $this->geoDir = sys_get_temp_dir().'/rc-geoip-test-'.bin2hex(random_bytes(4));
    config(['rollcall.geoip.path' => $this->geoDir, 'rollcall.geoip.account_id' => '123', 'rollcall.geoip.license_key' => 'example-key']);
});

it('downloads, checks, and installs both databases', function (): void {
    $city = fakeArchive('GeoLite2-City', 'city-bytes');
    $asn = fakeArchive('GeoLite2-ASN', 'asn-bytes');
    Http::fake(function ($request) use ($city, $asn) {
        $body = str_contains($request->url(), 'GeoLite2-City') ? $city : $asn;

        return str_contains($request->url(), 'sha256')
            ? Http::response(hash('sha256', $body).'  file.tar.gz')
            : Http::response($body);
    });

    $this->artisan('rollcall:geoip-update')->expectsOutputToContain('GeoLite2-ASN: updated.')->assertSuccessful();

    expect(file_get_contents($this->geoDir.'/GeoLite2-City.mmdb'))->toBe('city-bytes')
        ->and(file_get_contents($this->geoDir.'/GeoLite2-ASN.mmdb'))->toBe('asn-bytes');
    Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Basic '.base64_encode('123:example-key')));
});

it('keeps the old copy when the checksum does not match', function (): void {
    mkdir($this->geoDir, 0777, true);
    file_put_contents($this->geoDir.'/GeoLite2-City.mmdb', 'old');
    Http::fake(fn ($request) => str_contains($request->url(), 'sha256') ? Http::response(str_repeat('0', 64)) : Http::response(fakeArchive('GeoLite2-City', 'new')));

    $this->artisan('rollcall:geoip-update')->expectsOutputToContain('checksum mismatch')->assertFailed();

    expect(file_get_contents($this->geoDir.'/GeoLite2-City.mmdb'))->toBe('old');
});

it('refuses to run without a license key', function (): void {
    config(['rollcall.geoip.license_key' => '']);

    $this->artisan('rollcall:geoip-update')->assertFailed();
});
