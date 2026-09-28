<div>
    <h1>Activity feed</h1>
    <p class="intro">Every event from every agent, newest first. Dates are Central. The site picker above narrows this too.</p>

    <form class="filters" wire:submit.prevent>
        <label>Person <input type="search" wire:model.live.debounce.400ms="person" placeholder="login or name"></label>
        <label>Class
            <select wire:model.live="class">
                <option value="">All</option>
                @foreach (config('rollcall.event_classes') as $c)<option value="{{ $c }}">{{ $c }}</option>@endforeach
            </select>
        </label>
        <label>Event
            <select wire:model.live="event">
                <option value="">All</option>
                @foreach ($eventNames as $n)<option value="{{ $n }}">{{ $n }}</option>@endforeach
            </select>
        </label>
        <label>IP class
            <select wire:model.live="ipClass">
                <option value="">All</option>
                @foreach (config('rollcall.ip_classes') as $c)<option value="{{ $c }}">{{ $c }}</option>@endforeach
            </select>
        </label>
        <label>From <input type="date" wire:model.live="from"></label>
        <label>To <input type="date" wire:model.live="to"></label>
        <label class="grow">Object label <input type="search" wire:model.live.debounce.400ms="search" placeholder="search titles"></label>
        <button type="button" class="link" wire:click="clearFilters">Clear</button>
    </form>

    <table class="grid">
        <thead><tr><th>When</th><th>Site</th><th>Person</th><th>Event</th><th>Object</th><th>IP</th><th>Browser</th></tr></thead>
        <tbody>
        @forelse ($events as $e)
            @include('partials.event-row', ['e' => $e])
        @empty
            <tr><td colspan="7" class="empty">No events match these filters.</td></tr>
        @endforelse
        </tbody>
    </table>
    {{ $events->links('partials.pager') }}
</div>
