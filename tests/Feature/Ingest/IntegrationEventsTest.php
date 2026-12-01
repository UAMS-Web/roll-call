<?php

use App\Livewire\ActivityFeed;
use App\Models\Event;
use App\Models\User;
use Livewire\Livewire;

it('classifies and shows integration events', function (): void {
    [$install, $key] = makeInstall();
    signedPost('/api/v1/events', $install, $key, envelope(1, ['events' => [
        sampleEvent(['event' => 'mcp.call', 'ip' => null, 'user_agent' => null, 'object_type' => 'mcp_ability', 'object_id' => 'uamswp/describe-site', 'meta' => ['ability' => 'uamswp/describe-site', 'outcome' => 'ok', 'duration_ms' => 14, 'field_count' => 0, 'audit_id' => 23]]),
        sampleEvent(['event' => 'gf.entries_exported', 'object_type' => 'gf_form', 'object_id' => '12', 'object_label' => 'Volunteer Signup', 'meta' => ['field_count' => 6, 'start_date' => '2026-09-01', 'end_date' => null]]),
        sampleEvent(['event' => 'gf.notification_changed', 'object_type' => 'gf_form', 'object_id' => '12', 'object_label' => 'Volunteer Signup', 'meta' => ['count' => 2, 'active' => 1, 'names' => ['Admin Notification', 'User Confirmation']]]),
        sampleEvent(['event' => 'form_marshal.blocked', 'object_type' => 'gf_form', 'object_id' => '12', 'object_label' => 'Volunteer Signup', 'meta' => ['reason' => 'phi_fields']]),
        sampleEvent(['event' => 'form_marshal.exception_granted', 'object_type' => 'gf_form', 'object_id' => '12', 'meta' => ['exception_id' => 4]]),
    ]]))->assertStatus(202);

    expect(Event::pluck('event_class')->unique()->values()->all())->toBe(['integration']);

    $this->actingAs(User::factory()->create());
    Livewire::test(ActivityFeed::class)
        ->set('class', 'integration')
        ->assertViewHas('events', fn ($p): bool => $p->total() === 5)
        ->assertSee('uamswp/describe-site: ok, 14 ms')
        ->assertSee('6 fields, 2026-09-01 to ...')
        ->assertSee('2 notifications, 1 active')
        ->assertSee('reason: phi_fields');
});
