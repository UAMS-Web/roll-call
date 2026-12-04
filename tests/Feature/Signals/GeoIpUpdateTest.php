<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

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

/** @return array{0: int, 1: string} */
function geoRun(): array
{
    $status = Artisan::call('rollcall:geoip-update');

    return [$status, trim(str_replace("\r\n", "\n", Artisan::output()))];
}

it('asks for both MaxMind settings before it downloads anything', function (string $setting): void {
    config(["rollcall.geoip.{$setting}" => '']);
    Http::fake();

    expect(geoRun())->toBe([1, 'Set MAXMIND_ACCOUNT_ID and MAXMIND_LICENSE_KEY in .env first.']);
    Http::assertNothingSent();
})->with(['account_id', 'license_key']);

it('stops when it cannot make the folder', function (): void {
    $file = (string) tempnam(sys_get_temp_dir(), 'rc-geo-file-');
    config(['rollcall.geoip.path' => $file.'/inside']);
    Http::fake();

    try {
        expect(geoRun())->toBe([1, "Cannot create {$file}/inside."]);
        Http::assertNothingSent();
    } finally {
        unlink($file);
    }
});

it('reports a connection that fails, and leaves no partial file', function (bool $checksum): void {
    Sleep::fake();
    Http::fake(function ($request) use ($checksum) {
        if (str_contains($request->url(), 'sha256') !== $checksum) {
            return Http::response(str_repeat('0', 64));
        }

        if (! $checksum) {
            file_put_contents($this->geoDir.'/GeoLite2-City.download.tar.gz', 'part of it');
        }

        return Http::failedConnection('Connection timed out')($request);
    });

    expect(geoRun())->toBe([1, 'GeoLite2-City: Connection timed out'])
        ->and(glob($this->geoDir.'/*'))->toBe([]);
})->with(['on the checksum' => true, 'during the archive' => false]);

it('says which download failed, with its status', function (bool $checksum, int $status, string $message): void {
    Sleep::fake();
    Http::fake(fn ($request) => str_contains($request->url(), 'sha256') === $checksum
        ? Http::response('no', $status)
        : Http::response(str_repeat('0', 64)));

    expect(geoRun())->toBe([1, "GeoLite2-City: {$message}"])
        ->and(glob($this->geoDir.'/*'))->toBe([]);
})->with([
    'the checksum' => [true, 401, 'checksum download failed (HTTP 401)'],
    'the archive' => [false, 503, 'download failed (HTTP 503)'],
]);

it('refuses an archive without the database, and clears up after it', function (): void {
    $archive = fakeArchive('GeoLite2-Other', 'bytes');
    Http::fake(fn ($request) => str_contains($request->url(), 'sha256') ? Http::response(hash('sha256', $archive)) : Http::response($archive));

    expect(geoRun())->toBe([1, 'GeoLite2-City: archive did not contain GeoLite2-City.mmdb'])
        ->and(glob($this->geoDir.'/*'))->toBe([]);
});
