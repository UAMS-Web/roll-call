<?php

use App\Ingest\IngestGate;
use App\Ingest\Rules;
use App\Models\Batch;
use App\Models\Install;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Hand one raw body to the gate, as a controller does after the signature check.
 *
 * @param  array<string, string>  $server
 * @return array<int, mixed>
 */
function admitRaw(Install $install, string $raw, array $server = [], string $stream = 'events'): array
{
    $request = Request::create('/api/v1/'.$stream, 'POST', [], [], [], $server, $raw);

    return (new IngestGate)->admit($request, $install, $stream, Rules::$stream());
}

/**
 * The status and body of a refusal, having checked the tuple a controller destructures.
 *
 * @param  array<int, mixed>  $result
 * @return array{0: int, 1: array<string, mixed>}
 */
function refusal(array $result): array
{
    expect($result)->toHaveCount(3)
        ->and($result[0])->toBeNull()
        ->and($result[2])->toBe([]);

    return [$result[1]->getStatusCode(), $result[1]->getData(true)];
}

function eventsBody(int|string|array $sequence = 1, array $extra = []): string
{
    return json_encode(array_replace(envelope(1, ['events' => []]), ['sequence' => $sequence], $extra));
}

it('stores what the batch said about itself', function (): void {
    [$install] = makeInstall();
    $this->freezeTime();
    $raw = eventsBody(4, ['sent_at' => '2026-01-02T03:04:05Z']);
    $request = Request::create('/api/v1/events', 'POST', [], [], [], ['HTTP_X_ROLLCALL_SIGNATURE' => 'sha256='.str_repeat('f', 64)], $raw);

    [$batch, $response, $data] = (new IngestGate)->admit($request, $install, 'events', Rules::events(), null, 3);

    expect($response)->toBeNull()
        ->and($data['sequence'])->toBe(4)
        ->and($batch->only(['install_id', 'stream', 'sequence', 'body_hash', 'signature', 'item_count', 'agent_version', 'status']))->toBe([
            'install_id' => $install->id, 'stream' => 'events', 'sequence' => 4, 'body_hash' => hash('sha256', $raw),
            'signature' => str_repeat('f', 64), 'item_count' => 3, 'agent_version' => '0.1.0', 'status' => 'pending',
        ])
        ->and($batch->sent_at->toIso8601String())->toBe('2026-01-02T03:04:05+00:00')
        ->and($batch->received_at->timestamp)->toBe(now()->timestamp)
        ->and($batch->payload)->toBe($data);
});

it('counts no items unless it is told, and keeps no payload for a health ping', function (): void {
    [$install] = makeInstall();
    $raw = json_encode(envelope(1, ['multisite' => false, 'queue_depth' => 0, 'sites' => []]));

    [$batch] = admitRaw($install, $raw, stream: 'health');

    expect($batch->item_count)->toBe(0)->and($batch->payload)->toBeNull();
});

it('refuses to ingest with a salt shorter than 32 characters, and says so in the log', function (string $salt): void {
    [$install] = makeInstall();
    Log::spy();
    config([$salt => str_repeat('s', 31)]);

    expect(refusal(admitRaw($install, eventsBody())))->toBe([503, ['status' => 'error']]);

    Log::shouldHaveReceived('critical')->once();

    config([$salt => str_repeat('s', 32)]);

    expect(admitRaw($install, eventsBody())[0])->toBeInstanceOf(Batch::class);
})->with(['rollcall.email_salt', 'rollcall.ip_hash_salt']);

it('refuses a body it cannot decode, a control character in a key, and a replay, each with the same shape', function (): void {
    [$install] = makeInstall();

    expect(refusal(admitRaw($install, 'not json')))->toBe([422, ['status' => 'invalid', 'fields' => ['body']]])
        ->and(refusal(admitRaw($install, eventsBody(1, ["a\x01" => 'x']))))->toBe([422, ['status' => 'invalid', 'fields' => ['body']]]);

    [$batch] = admitRaw($install, $raw = eventsBody());

    expect(refusal(admitRaw($install, $raw)))->toBe([409, ['status' => 'replay', 'reason' => 'duplicate', 'batch_id' => $batch->id]]);
});

it('names where a key holds a control character', function (array $data, ?string $path): void {
    expect(IngestGate::controlCharacterKeyPath($data))->toBe($path);
})->with([
    'none, with the allowed three' => [["a\tb\r\n" => 'x', 'b' => ['c' => 1]], null],
    'a value is not a key' => [['a' => 'ok', 'b' => ['c' => "x\x00"], 7 => "x\x01"], null],
    'in a top-level key' => [["a\x01" => 'x'], 'body'],
    'in a nested key' => [['b' => ['c' => ["d\x7F" => 'x']]], 'b.c'],
    'under a numeric key' => [[7 => ["d\x1F" => 'x']], '7'],
    'after a clean branch' => [['a' => ['b' => 'ok'], 'c' => ["\x00" => 1]], 'c'],
]);

it('replaces each control character in a value, and nothing else', function (): void {
    $refused = implode('', array_map(chr(...), [...range(0x00, 0x08), 0x0B, 0x0C, ...range(0x0E, 0x1F), 0x7F]));

    expect(IngestGate::replaceControlCharacters([
        'all' => $refused, 'kept' => "a\tb\r\nc \u{00E9}\u{1F600}", 'n' => 1, 'f' => 1.5, 't' => true, 'z' => null,
        'deep' => ['list' => ['ok', ['x' => "a\x01b"]], 7 => "\x00"],
    ]))->toBe([
        'all' => str_repeat("\u{FFFD}", 30), 'kept' => "a\tb\r\nc \u{00E9}\u{1F600}", 'n' => 1, 'f' => 1.5, 't' => true, 'z' => null,
        'deep' => ['list' => ['ok', ['x' => "a\u{FFFD}b"]], 7 => "\u{FFFD}"],
    ]);
});

it('admits a value holding a control character, with the character replaced, in every stream', function (string $stream, array $body, string $path): void {
    [$install] = makeInstall();

    [$batch, $response, $data] = admitRaw($install, json_encode(envelope(1, $body)), stream: $stream);

    expect($response)->toBeNull()
        ->and($batch)->toBeInstanceOf(Batch::class)
        ->and(data_get($data, $path))->toBe("a\u{FFFD}b");

    if ($stream !== 'health') {
        expect(data_get($batch->fresh()->payload, $path))->toBe("a\u{FFFD}b");
    }
})->with([
    'events' => fn (): array => ['events', ['events' => [sampleEvent(), sampleEvent(['user_agent' => "a\x01b"])]], 'events.1.user_agent'],
    'event meta' => fn (): array => ['events', ['events' => [sampleEvent(['meta' => ['username' => "a\x00b"]])]], 'events.0.meta.username'],
    'sessions' => fn (): array => ['sessions', ['census' => ['taken_at' => '2026-01-02T03:04:05Z', 'complete' => true], 'sessions' => [['user_id' => 1, 'token_hash' => str_repeat('a', 64), 'user_agent' => "a\x1Bb"]]], 'sessions.0.user_agent'],
    'accounts' => fn (): array => ['accounts', ['roster' => ['id' => '5f0c7a52-8a55-4c6e-9d0e-2b1b3d9d7e10', 'taken_at' => '2026-01-02T03:04:05Z', 'page' => 1, 'pages' => 1], 'accounts' => [['user_id' => 1, 'display_name' => "a\x7Fb"]]], 'accounts.0.display_name'],
    'health' => fn (): array => ['health', ['multisite' => false, 'queue_depth' => 0, 'sites' => [['blog_id' => 1, 'name' => "a\x0Bb"]]], 'sites.0.name'],
]);

it('still refuses a control character where a rule gives the form of the value', function (): void {
    [$install] = makeInstall();

    expect(refusal(admitRaw($install, eventsBody(1, ['events' => [sampleEvent(['ip' => "192.0.2.1\x01"])]]))))
        ->toBe([422, ['status' => 'invalid', 'fields' => ['events.0.ip']]]);
});

it('reads blanks as null where a rule names the field, and drops them from a list of values', function (): void {
    $rules = ['name' => ['nullable', 'string'], 'tags.*' => 'string', 'rows.*.note' => ['string'], 'ids.*' => ['integer'], 'free.*' => ['array'], 'nums.*' => 'integer'];
    $data = [
        'name' => '  ', 'tags' => ['a', '', 'b'], 'rows' => [['note' => ''], ['other' => ''], ['note' => 'x']],
        'ids' => ['', 3], 'free' => ['', 'kept'], 'unnamed' => '', 'nums' => [1, ''],
    ];

    expect(IngestGate::readBlanksAsNull($data, $rules))->toBe([
        'name' => null, 'tags' => ['a', 'b'], 'rows' => [['note' => null], ['other' => ''], ['note' => 'x']],
        'ids' => [3], 'free' => [null, 'kept'], 'unnamed' => '', 'nums' => [1],
    ]);
});

it('drops a blank from each list of values the streams name', function (): void {
    expect(IngestGate::readBlanksAsNull(['disabled_classes' => ['content', '']], Rules::health())['disabled_classes'])->toBe(['content'])
        ->and(IngestGate::readBlanksAsNull(['events' => [['roles' => ['', 'editor']]]], Rules::events())['events'][0]['roles'])->toBe(['editor'])
        ->and(IngestGate::readBlanksAsNull(['accounts' => [['unfiltered_html_blogs' => [1, '']]]], Rules::accounts())['accounts'][0]['unfiltered_html_blogs'])->toBe([1]);
});

it('lists refused fields sorted, once each, and no more than fifty', function (): void {
    $fields = array_map(fn (int $n): string => sprintf('f%02d', $n), range(60, 1));
    $response = IngestGate::invalid([...$fields, 'f01', 'f02']);

    expect($response->getStatusCode())->toBe(422)
        ->and($response->getData(true)['fields'])->toBe(array_map(fn (int $n): string => sprintf('f%02d', $n), range(1, 50)));
});

it('reads gzip however the header is written', function (): void {
    [$install] = makeInstall();

    expect(admitRaw($install, gzencode(eventsBody()), ['HTTP_CONTENT_ENCODING' => ' GZip '])[0])->toBeInstanceOf(Batch::class);
});

it('inflates a body up to the cap to the byte', function (): void {
    [$install] = makeInstall();
    $raw = eventsBody();
    $gzip = ['HTTP_CONTENT_ENCODING' => 'gzip'];
    config(['rollcall.ingest.max_inflated_bytes' => strlen($raw)]);

    expect(admitRaw($install, gzencode($raw), $gzip)[0])->toBeInstanceOf(Batch::class);

    config(['rollcall.ingest.max_inflated_bytes' => strlen($raw) - 1]);

    expect(refusal(admitRaw($install, gzencode($raw), $gzip)))->toBe([422, ['status' => 'invalid', 'fields' => ['body']]])
        ->and(refusal(admitRaw($install, 'not gzip', $gzip)))->toBe([422, ['status' => 'invalid', 'fields' => ['body']]]);
});

it('reads JSON nested 31 deep and refuses 32', function (): void {
    [$install] = makeInstall();
    // The object itself is one level.
    $body = fn (int $depth): string => '{"x":'.str_repeat('[', $depth - 1).str_repeat(']', $depth - 1).'}';

    expect(refusal(admitRaw($install, $body(31)))[1]['fields'])->toContain('schema')
        ->and(refusal(admitRaw($install, $body(32)))[1]['fields'])->toBe(['body']);
});

it('compares a sequence with the last one accepted', function (): void {
    [$install] = makeInstall();
    // A first batch may start anywhere.
    expect(admitRaw($install, eventsBody(1000002))[0])->toBeInstanceOf(Batch::class);

    $stale = [409, ['status' => 'replay', 'reason' => 'stale_sequence', 'last_sequence' => 1000002]];

    expect(refusal(admitRaw($install, eventsBody(1000002, ['agent_version' => '2']))))->toBe($stale)
        ->and(refusal(admitRaw($install, eventsBody(1))))->toBe($stale)
        ->and(refusal(admitRaw($install, eventsBody('3'))))->toBe($stale)
        // Not sequences at all, so validation answers rather than the replay check.
        ->and(refusal(admitRaw($install, eventsBody('3abc')))[1]['fields'])->toBe(['sequence'])
        ->and(refusal(admitRaw($install, eventsBody('3abc')))[0])->toBe(422)
        ->and(refusal(admitRaw($install, eventsBody(0)))[0])->toBe(422)
        ->and(refusal(admitRaw($install, eventsBody([1], ['agent_version' => null]))))->toBe([422, ['status' => 'invalid', 'fields' => ['agent_version', 'sequence']]]);
});

it('allows a jump of a million and no more', function (): void {
    [$install] = makeInstall();
    admitRaw($install, eventsBody(5));

    expect(refusal(admitRaw($install, eventsBody(1000006))))->toBe([422, ['status' => 'invalid', 'fields' => ['sequence']]])
        ->and(admitRaw($install, eventsBody(1000005))[0])->toBeInstanceOf(Batch::class);
});

it('answers a request that lost a race for the same batch', function (bool $sameBody): void {
    [$install] = makeInstall();
    $raw = eventsBody(2);
    $winner = '01j00000000000000000000000';

    // The other request's row lands between the replay check and the insert.
    Batch::creating(function () use ($install, $raw, $sameBody, $winner): void {
        if ($sameBody) {
            DB::table('batches')->insert([
                'id' => $winner, 'install_id' => $install->id, 'stream' => 'events', 'sequence' => 2,
                'body_hash' => hash('sha256', $raw), 'signature' => str_repeat('c', 64), 'item_count' => 0, 'received_at' => now(), 'status' => 'pending',
            ]);
        }

        throw new UniqueConstraintViolationException('pgsql', 'insert into batches', [], new Exception('duplicate key'));
    });

    expect(refusal(admitRaw($install, $raw)))->toBe($sameBody
        ? [409, ['status' => 'replay', 'reason' => 'duplicate', 'batch_id' => $winner]]
        : [422, ['status' => 'invalid', 'fields' => ['sequence']]]);
})->with(['the same body' => true, 'the same sequence' => false]);
