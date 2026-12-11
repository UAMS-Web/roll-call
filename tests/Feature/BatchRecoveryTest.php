<?php

use App\Jobs\ApplyRetention;
use App\Jobs\DiffSessionCensus;
use App\Jobs\IngestBatch;
use App\Jobs\RequeueBatches;
use App\Jobs\SyncAccountRoster;
use App\Livewire\SiteHealth;
use App\Mail\AlertMail;
use App\Models\AlertNotification;
use App\Models\Batch;
use App\Models\Event;
use App\Models\Install;
use App\Models\Signal;
use App\Models\User;
use App\Services\BatchRecovery;
use App\Services\SignalEngine;
use App\Support\Scope;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-11 18:00:00', 'UTC'));
});

/** A batch the hub accepted and never processed. */
function stranded(Install $install, array $extra = []): Batch
{
    static $sequence = 0;
    $sequence++;

    return Batch::forceCreate($extra + [
        'install_id' => $install->id, 'stream' => 'events', 'sequence' => $sequence, 'body_hash' => hash('sha256', "stranded$sequence"),
        'signature' => str_repeat('c', 64), 'item_count' => 2, 'received_at' => now()->subHours(2), 'status' => 'pending', 'payload' => envelope(1, ['events' => [sampleEvent()]]),
    ])->refresh();
}

function strandedInstall(string $name = 'Example Clinic', string $url = 'https://clinic.example.org'): Install
{
    return makeInstall(['name' => $name, 'url' => $url])[0];
}

// ---- Which batches are tried again ----

it('tries again what failed, and what has waited longer than a job takes, once an hour', function (string $status, ?string $received, ?string $requeued, bool $due): void {
    Queue::fake();
    $batch = stranded(strandedInstall(), ['status' => $status, 'received_at' => Carbon::parse($received), 'requeued_at' => $requeued === null ? null : Carbon::parse($requeued)]);

    expect(app(BatchRecovery::class)->requeue())->toBe($due ? 1 : 0);
    Queue::assertPushed(IngestBatch::class, $due ? 1 : 0);
    if ($due) {
        Queue::assertPushed(IngestBatch::class, fn (IngestBatch $j): bool => $j->batchId === $batch->id);
        expect($batch->fresh()->requeued_at->timestamp)->toBe(now()->timestamp)->and($batch->fresh()->payload)->not->toBeNull();
    }
})->with([
    'failed just now' => ['failed', '2026-12-11 17:59:59', null, true],
    'waiting half an hour' => ['pending', '2026-12-11 17:30:00', null, false],
    'waiting longer' => ['pending', '2026-12-11 17:29:59', null, true],
    'failed, tried an hour ago' => ['failed', '2026-12-11 12:00:00', '2026-12-11 17:00:00', true],
    'failed, tried since' => ['failed', '2026-12-11 12:00:00', '2026-12-11 17:00:01', false],
    'waiting, tried an hour ago' => ['pending', '2026-12-11 12:00:00', '2026-12-11 17:00:00', true],
    'waiting, tried since' => ['pending', '2026-12-11 12:00:00', '2026-12-11 17:00:01', false],
]);

it('leaves alone what has been processed, or holds nothing to process', function (): void {
    Queue::fake();
    stranded(strandedInstall(), ['status' => 'processed', 'payload' => null]);
    stranded(Install::query()->sole(), ['status' => 'pending', 'payload' => null, 'stream' => 'health']);

    expect([app(BatchRecovery::class)->requeue(), app(BatchRecovery::class)->requeueAll()])->toBe([0, 0]);
    Queue::assertNothingPushed();
});

it('tries even what was tried just now when told to try all', function (): void {
    Queue::fake();
    stranded(strandedInstall(), ['received_at' => now(), 'requeued_at' => now()]);

    expect(app(BatchRecovery::class)->requeueAll())->toBe(1);
});

it('queues the job of each stream', function (string $stream, string $job): void {
    Queue::fake();
    $batch = stranded(strandedInstall(), ['stream' => $stream]);

    $batch->queue();

    Queue::assertPushed($job, fn (object $j): bool => $j->batchId === $batch->id);
    expect(Queue::pushedJobs())->toHaveCount(1);
})->with([['events', IngestBatch::class], ['sessions', DiffSessionCensus::class], ['accounts', SyncAccountRoster::class]]);

it('queues nothing for a stream no job processes', function (): void {
    stranded(strandedInstall(), ['stream' => 'health'])->queue();
})->throws(LogicException::class, 'No job processes the "health" stream.');

it('tries what was never retried first, then what was retried longest ago, at most 500 at a time', function (): void {
    Queue::fake();
    $install = strandedInstall();
    $recent = stranded($install, ['requeued_at' => now()->subHours(2)]);
    $long = stranded($install, ['requeued_at' => now()->subHours(3)]);
    $new = stranded($install, ['received_at' => now()->subHours(1)]);
    $old = stranded($install, ['received_at' => now()->subHours(5)]);

    app(BatchRecovery::class)->requeue();

    expect(Queue::pushed(IngestBatch::class)->map(fn (IngestBatch $j): string => $j->batchId)->all())->toBe([$old->id, $new->id, $long->id, $recent->id])
        ->and(BatchRecovery::LIMIT)->toBe(500);

    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });
    app(BatchRecovery::class)->requeue();

    expect($sql[0])->toContain('limit 500')->toContain('select "id", "install_id", "stream", "sequence" from "batches"');
});

// ---- Censuses ----

it('drops an old census once a later one from the same install has been applied', function (): void {
    Queue::fake();
    $install = strandedInstall();
    $old = stranded($install, ['stream' => 'sessions']);
    stranded($install, ['stream' => 'sessions', 'status' => 'processed', 'payload' => null]);

    expect(app(BatchRecovery::class)->requeue())->toBe(0);
    Queue::assertNothingPushed();
    expect($old->fresh()->only(['status', 'payload', 'requeued_at']))->toBe(['status' => 'superseded', 'payload' => null, 'requeued_at' => null])
        ->and($old->fresh()->processed_at->timestamp)->toBe(now()->timestamp);
});

it('goes on to the next batch after one it drops', function (): void {
    Queue::fake();
    $install = strandedInstall();
    stranded($install, ['stream' => 'sessions', 'received_at' => now()->subHours(5)]);
    stranded($install);
    stranded($install, ['stream' => 'sessions', 'status' => 'processed', 'payload' => null]);

    expect(app(BatchRecovery::class)->requeue())->toBe(1);
});

it('keeps a census nothing later has replaced', function (array $other, bool $elsewhere): void {
    Queue::fake();
    $install = strandedInstall();
    $batch = stranded($install, ['stream' => 'sessions', 'sequence' => 900]);
    stranded($elsewhere ? strandedInstall('Example Library', 'https://library.example.org') : $install, $other + ['stream' => 'sessions', 'sequence' => 901, 'status' => 'processed', 'payload' => null]);

    app(BatchRecovery::class)->requeue();

    Queue::assertPushed(DiffSessionCensus::class, fn (DiffSessionCensus $j): bool => $j->batchId === $batch->id);
})->with([
    'an earlier one' => [['sequence' => 899], false],
    'one not applied' => [['status' => 'superseded'], false],
    'another stream' => [['stream' => 'events'], false],
    'another install' => [[], true],
]);

it('never drops events for later ones', function (): void {
    Queue::fake();
    $install = strandedInstall();
    stranded($install);
    stranded($install, ['status' => 'processed', 'payload' => null]);
    stranded($install, ['stream' => 'sessions', 'status' => 'processed', 'payload' => null]);

    expect(app(BatchRecovery::class)->requeue())->toBe(1);
});

// ---- End to end ----

it('gets back the events of a batch whose job failed, and raises their alerts', function (): void {
    [$install, $key] = makeInstall();
    Queue::fake();
    $id = signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [sampleEvent([
        'event' => 'user.role_changed', 'object_type' => 'user', 'object_id' => '12', 'object_label' => 'rmarlowe',
        'meta' => ['from' => ['editor'], 'to' => ['administrator']],
    ])]]))->assertStatus(202)->json('batch_id');
    new IngestBatch($id)->failed(new RuntimeException('x'));
    expect(Event::query()->count())->toBe(0)->and(Batch::query()->findOrFail($id)->status)->toBe('failed');

    $this->travel(6)->hours();
    app()->call([new RequeueBatches, 'handle']);
    $jobs = Queue::pushed(IngestBatch::class);
    expect($jobs)->toHaveCount(2)->and($jobs->last()->batchId)->toBe($id);
    app()->call([$jobs->last(), 'handle']);

    expect(Batch::query()->findOrFail($id)->only(['status', 'error', 'payload']))->toBe(['status' => 'processed', 'error' => null, 'payload' => null])
        ->and(Event::query()->sole()->received_at->timestamp)->toBe(now()->timestamp)
        ->and(app(BatchRecovery::class)->requeue())->toBe(0)
        ->and(array_map(fn (Signal $s): string => $s->kind, app(SignalEngine::class)->run()['created']))->toContain('privilege_escalation');
});

it('runs on the queue every quarter hour, once at a time', function (): void {
    $event = collect(app(Schedule::class)->events())->sole(fn ($e): bool => $e->description === 'rollcall-requeue');

    expect($event->expression)->toBe('*/15 * * * *')
        ->and(new RequeueBatches)->toBeInstanceOf(ShouldBeUnique::class)
        ->and((new RequeueBatches)->uniqueFor)->toBe(21600);
});

it('removes failed jobs after a week', function (): void {
    $event = collect(app(Schedule::class)->events())->sole(fn ($e): bool => str_contains((string) $e->command, 'queue:prune-failed'));

    expect($event->command)->toContain('--hours=168')->and($event->expression)->toBe('0 0 * * *');
});

// ---- Saying so ----

it('sends one alert a day naming each install whose data waits', function (): void {
    Mail::fake();
    $clinic = strandedInstall();
    $library = strandedInstall('Example Library', 'https://library.example.org');
    stranded($clinic, ['received_at' => now()->subMinutes(61)]);
    stranded($clinic, ['received_at' => now()->subHours(3)]);
    stranded($library, ['received_at' => now()->subHours(2)]);
    stranded($library, ['received_at' => now()->subHours(9), 'status' => 'processed', 'payload' => null]);
    stranded($library, ['received_at' => now()->subHour()]);

    Artisan::call('rollcall:alerts');
    Artisan::call('rollcall:alerts');

    $alert = AlertNotification::query()->sole();
    expect($alert->only(['dedupe_key', 'kind', 'subject']))->toBe(['dedupe_key' => 'batches:2026-12-11', 'kind' => 'hub', 'subject' => 'Data from 2 installs is not being processed']);
    Mail::assertSent(AlertMail::class, fn (AlertMail $m): bool => $m->body === "Roll Call accepted this data but has not processed it, so it is missing from the dashboard and from alerts:\n\n- Example Clinic: 2 batches, the oldest from Dec 11, 9:00 am Central\n- Example Library: 1 batch, the oldest from Dec 11, 10:00 am Central\n\nRoll Call tries again every hour. After 30 days it erases what is still unprocessed, because it holds raw IP addresses. Run \"php artisan rollcall:batches\" to see the errors.");
    Mail::assertSentCount(1);

    $this->travel(1)->days();
    Artisan::call('rollcall:alerts');
    expect(AlertNotification::query()->count())->toBe(2);
});

it('sends none when nothing has waited more than an hour', function (): void {
    stranded(strandedInstall(), ['received_at' => now()->subHour()]);

    app(BatchRecovery::class)->warn();

    expect(AlertNotification::query()->count())->toBe(0);
});

it('names one install as one', function (): void {
    stranded(strandedInstall());

    app(BatchRecovery::class)->warn();

    expect(AlertNotification::query()->sole()->subject)->toBe('Data from 1 install is not being processed');
});

it('shows on an install card how much of its data waits', function (): void {
    $this->actingAs(User::factory()->create());
    $clinic = strandedInstall();
    $library = strandedInstall('Example Library', 'https://library.example.org');
    stranded($clinic, ['received_at' => now()->subHours(2)]);
    stranded($clinic, ['received_at' => now()->subHours(3)]);
    stranded($library, ['received_at' => now()->subMinutes(60)]);

    $component = Livewire::test(SiteHealth::class)->assertSee('Not processed')->assertSeeInOrder(['2 batches', 'oldest 3h ago']);
    expect($component->viewData('stuck')->keys()->all())->toBe([$clinic->id]);

    session([Scope::SESSION_KEY => 'install:'.$library->id]);
    Livewire::test(SiteHealth::class)->assertDontSee('Not processed')->assertViewHas('stuck', fn ($stuck): bool => $stuck->isEmpty());
});

// ---- rollcall:batches ----

it('lists what has not been processed, without what was sent', function (): void {
    $install = strandedInstall();
    $new = stranded($install, ['status' => 'failed', 'error' => 'RuntimeException']);
    $old = stranded($install, ['stream' => 'accounts', 'received_at' => now()->subDay()]);
    stranded($install, ['status' => 'processed', 'payload' => null]);
    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    expect(Artisan::call('rollcall:batches'))->toBe(0);
    $lines = array_values(array_filter(explode("\n", Artisan::output()), fn (string $l): bool => ! str_starts_with($l, '+') && $l !== ''));

    expect(array_map(fn (string $l): string => trim((string) preg_replace('/\s+/', ' ', $l)), $lines))->toBe([
        '| Batch | Install | Stream | Items | Received (UTC) | Status | Error |',
        "| {$old->id} | Example Clinic | accounts | 2 | 2026-12-10 18:00:00 | pending | - |",
        "| {$new->id} | Example Clinic | events | 2 | 2026-12-11 16:00:00 | failed | RuntimeException |",
        'Roll Call tries these again by itself every hour. To try them now, add --retry.',
    ])->and($sql[0])->toStartWith('select "id", "install_id", "stream", "item_count", "received_at", "status", "error" from "batches"');
});

it('puts them back on the queue when told to', function (): void {
    Queue::fake();
    stranded(strandedInstall(), ['requeued_at' => now()]);

    expect(Artisan::call('rollcall:batches', ['--retry' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('1 queued again.')->not->toContain('add --retry');
    Queue::assertPushed(IngestBatch::class, 1);
});

it('says when everything has been processed', function (): void {
    expect(Artisan::call('rollcall:batches'))->toBe(0)->and(trim(Artisan::output()))->toBe('Everything the hub accepted has been processed.');
});

// ---- Retention ----

it('erases what a batch holds after 30 days whether it failed or was never tried, and says so', function (): void {
    $install = strandedInstall();
    $failed = stranded($install, ['status' => 'failed', 'error' => 'RuntimeException', 'received_at' => now()->subDays(31)]);
    $pending = stranded($install, ['received_at' => now()->subDays(31)]);
    $kept = stranded($install, ['received_at' => now()->subDays(29)]);

    expect(new ApplyRetention(dryRun: true)->handle()['failed_batch_payloads'])->toBe(2)
        ->and(AlertNotification::query()->count())->toBe(0);
    expect((new ApplyRetention)->handle()['failed_batch_payloads'])->toBe(2)
        ->and($failed->fresh()->only(['status', 'error', 'payload']))->toBe(['status' => 'failed', 'error' => 'RuntimeException', 'payload' => null])
        ->and($pending->fresh()->only(['status', 'error', 'payload']))->toBe(['status' => 'failed', 'error' => 'Never processed', 'payload' => null])
        ->and($kept->fresh()->only(['status', 'error']))->toBe(['status' => 'pending', 'error' => null])
        ->and($kept->fresh()->payload)->not->toBeNull();

    expect(AlertNotification::query()->sole()->only(['dedupe_key', 'kind', 'subject', 'body']))->toBe([
        'dedupe_key' => 'batches-erased:2026-12-11', 'kind' => 'hub', 'subject' => 'Unprocessed data was erased',
        'body' => 'Roll Call accepted 2 batches of site data more than 30 days ago and never managed to process them. The retention rules have now erased the contents, because they hold raw IP addresses. That activity is missing from the hub for good.',
    ]);
});

it('says it of one batch, and nothing when there was none', function (): void {
    (new ApplyRetention)->handle();
    expect(AlertNotification::query()->count())->toBe(0);

    stranded(strandedInstall(), ['received_at' => now()->subDays(31)]);
    (new ApplyRetention)->handle();

    expect(AlertNotification::query()->sole()->body)->toStartWith('Roll Call accepted 1 batch of site data more than 30 days ago and never managed to process it. The');
});
