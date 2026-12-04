<?php

use App\Support\EventDigest;
use Illuminate\Support\Facades\DB;

/*
| Pins of the integrity digest. The expected text is what the code produces today: a change to it means
| rows already stored no longer verify, so it is a change of EventDigest::VERSION, never a test update.
*/

/**
 * One row with every covered column set, in the loose forms a database read hands back.
 *
 * @return array<string, mixed>
 */
function digestRow(): array
{
    return [
        'install_id' => '3', 'batch_id' => '01j00000000000000000000000', 'batch_position' => '0',
        'event_uuid' => '0b8f6c2e-5f0a-4c53-9a53-3e2f8a1d9b10', 'site_id' => '4', 'account_id' => '5', 'event' => 'login.success',
        'event_class' => 'authentication', 'occurred_at' => '2026-01-02 03:04:05.5+00', 'received_at' => '2026-01-01 21:04:06-06',
        'wp_user_id' => '12', 'user_login' => 'rmarlowe', 'user_email_hash' => str_repeat('a', 64),
        'roles' => '["editor","author"]', 'ip_hash' => str_repeat('b', 64), 'ip_class' => 'public',
        'user_agent' => 'Mozilla/5.0', 'ua_family' => 'Safari', 'ua_os' => 'macOS', 'request_id' => 'a1b2', 'actor_id' => '13',
        'object_type' => 'post', 'object_id' => 14, 'object_label' => 'Café / menu',
        'meta' => '{"z":1,"a":{"y":[{"d":4,"c":3}],"b":2}}', 'geo_country' => 'US', 'geo_region' => 'AR',
        'geo_city' => 'Little Rock', 'geo_lat' => '34.7465', 'geo_lon' => -92.2896, 'asn' => '64500', 'asn_org' => 'Example Net',
    ];
}

const DIGEST_TEXT = '{"v":1,"install_id":3,"batch_id":"01j00000000000000000000000","batch_position":0,'
    .'"event_uuid":"0b8f6c2e-5f0a-4c53-9a53-3e2f8a1d9b10","site_id":4,"account_id":5,"event":"login.success",'
    .'"event_class":"authentication","occurred_at":"2026-01-02T03:04:05.500000Z","received_at":"2026-01-02T03:04:06.000000Z",'
    .'"wp_user_id":12,"user_login":"rmarlowe","user_email_hash":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",'
    .'"roles":["editor","author"],"ip_hash":"bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb","ip_class":"public",'
    .'"user_agent":"Mozilla/5.0","ua_family":"Safari","ua_os":"macOS","request_id":"a1b2","actor_id":13,"object_type":"post",'
    .'"object_id":"14","object_label":"Café / menu","meta":{"a":{"b":2,"y":[{"c":3,"d":4}]},"z":1},"geo_country":"US",'
    .'"geo_region":"AR","geo_city":"Little Rock","geo_lat":"34.7465","geo_lon":"-92.2896","asn":64500,"asn_org":"Example Net"}';

it('writes one canonical text for a row, whatever forms its values arrive in', function (): void {
    $row = digestRow() + ['ip' => '198.51.100.7', 'row_hash' => 'not covered', 'id' => 99];

    expect(EventDigest::canonical($row))->toBe(DIGEST_TEXT)
        ->and(EventDigest::rowHash($row))->toBe(hash('sha256', DIGEST_TEXT))
        ->and(EventDigest::rowHash((object) $row))->toBe(hash('sha256', DIGEST_TEXT));
});

it('writes every covered column as null when the row has none', function (): void {
    $expected = '{"v":1,'.implode(',', array_map(fn (string $field): string => "\"$field\":null", [
        'install_id', 'batch_id', 'batch_position', 'event_uuid', 'site_id', 'account_id', 'event', 'event_class',
        'occurred_at', 'received_at', 'wp_user_id', 'user_login', 'user_email_hash', 'roles', 'ip_hash', 'ip_class',
        'user_agent', 'ua_family', 'ua_os', 'request_id', 'actor_id', 'object_type', 'object_id', 'object_label',
        'meta', 'geo_country', 'geo_region', 'geo_city', 'geo_lat', 'geo_lon', 'asn', 'asn_org',
    ])).'}';

    expect(EventDigest::canonical([]))->toBe($expected);
});

it('stores coordinates as four-decimal text before hashing the row', function (): void {
    $sealed = EventDigest::seal(['geo_lat' => 34.74651234, 'geo_lon' => -92.2, 'event' => 'login.success']);

    expect($sealed['geo_lat'])->toBe('34.7465')
        ->and($sealed['geo_lon'])->toBe('-92.2000')
        ->and($sealed['row_hash'])->toBe(EventDigest::rowHash(['geo_lat' => '34.7465', 'geo_lon' => '-92.2000', 'event' => 'login.success']))
        ->and(EventDigest::seal(['event' => 'login.success']))->not->toHaveKeys(['geo_lat', 'geo_lon']);
});

it('writes a coordinate of minus zero as zero and leaves the whole numbers beside it alone', function (float $given, string $stored): void {
    expect(EventDigest::seal(['geo_lat' => $given])['geo_lat'])->toBe($stored);
})->with([
    'minus zero' => [-0.0, '0.0000'],
    'zero' => [0.0, '0.0000'],
    'minus one' => [-1.0, '-1.0000'],
    'one' => [1.0, '1.0000'],
]);

it('reads meta nested 63 deep and refuses 64', function (): void {
    $nested = fn (int $depth): array => ['meta' => str_repeat('[', $depth).str_repeat(']', $depth)];

    expect(EventDigest::canonical($nested(63)))->toContain('"meta":[[[')
        ->and(fn (): string => EventDigest::canonical($nested(64)))->toThrow(JsonException::class, 'Maximum stack depth exceeded');
});

it('writes a time given as an object the same as one given as text', function (): void {
    $at = new DateTimeImmutable('2026-01-01 21:04:05.5', new DateTimeZone('America/Chicago'));

    expect(EventDigest::time($at))->toBe('2026-01-02T03:04:05.500000Z')
        ->and(EventDigest::time('2026-01-02 03:04:05.5'))->toBe('2026-01-02T03:04:05.500000Z');
});

it('digests a batch index as one line for each entry', function (): void {
    $index = [
        [0, 'authentication', '2026-01-02T03:04:05.500000Z', str_repeat('c', 64)],
        [1, 'content', '2026-01-02T03:04:06.000000Z', str_repeat('d', 64)],
    ];
    $lines = '0 authentication 2026-01-02T03:04:05.500000Z '.str_repeat('c', 64)."\n"
        .'1 content 2026-01-02T03:04:06.000000Z '.str_repeat('d', 64)."\n";

    expect(EventDigest::batchDigest($index))->toBe(hash('sha256', $lines))
        ->and(EventDigest::batchDigest([]))->toBe(hash('sha256', ''));
});

it('reads an index entry by position, as an object, and with its tail missing', function (): void {
    $line = hash('sha256', "2 content at row\n");

    expect(EventDigest::batchDigest([['p' => 2, 'c' => 'content', 'a' => 'at', 'h' => 'row']]))->toBe($line)
        ->and(EventDigest::batchDigest([(object) ['p' => 2, 'c' => 'content', 'a' => 'at', 'h' => 'row']]))->toBe($line);

    foreach ([[], [2], [2, 'content'], [2, 'content', 'at']] as $short) {
        $filled = $short + [0, '', '', ''];

        expect(EventDigest::batchDigest([$short]))->toBe(hash('sha256', implode(' ', $filled)."\n"));
    }
});

it('reads the batch index back from the stored rows in position order', function (): void {
    [$install] = makeInstall();
    $site = $install->site(1);
    $batch = $install->batches()->create([
        'stream' => 'events', 'sequence' => 1, 'body_hash' => str_repeat('b', 64), 'signature' => str_repeat('c', 64),
        'item_count' => 2, 'received_at' => now(), 'status' => 'processed',
    ]);
    foreach ([1 => 'content', 0 => 'authentication'] as $position => $class) {
        DB::table('events')->insert([
            'event_uuid' => "5d1c2b3a-4f5e-4a6b-8c7d-9e0f1a2b3c4$position", 'install_id' => $install->id, 'site_id' => $site->id,
            'batch_id' => $batch->id, 'batch_position' => $position, 'event' => 'login.success', 'event_class' => $class,
            'occurred_at' => '2026-01-02 03:04:05+00', 'received_at' => '2026-01-02 03:04:06+00', 'row_hash' => str_repeat((string) $position, 64),
        ]);
    }

    expect(EventDigest::index($batch->id))->toBe([
        [0, 'authentication', '2026-01-02T03:04:05.000000Z', str_repeat('0', 64)],
        [1, 'content', '2026-01-02T03:04:05.000000Z', str_repeat('1', 64)],
    ]);
});
