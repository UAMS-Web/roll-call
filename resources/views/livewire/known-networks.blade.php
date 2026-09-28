<div>
    <h1>Known networks</h1>
    <p class="intro">Address ranges with a label. An address inside one of these gets its class (uams, va, ach, tor, and so on) before the free GeoLite2 database is asked. Ranges marked uams, va, or ach are also treated as shared office addresses by the "one IP, many people" signal. Changes apply to events that arrive afterward; stored events keep the class they were given.</p>

    @can('manage-networks')
        <form wire:submit="add" class="filters">
            <label>Range <input type="text" wire:model="cidr" placeholder="192.0.2.0/24" required></label>
            <label class="grow">Label <input type="text" wire:model="label" placeholder="Main campus NAT" required></label>
            <label>Class
                <select wire:model="ipClass">@foreach (config('rollcall.ip_classes') as $c)<option value="{{ $c }}">{{ $c }}</option>@endforeach</select>
            </label>
            <label class="grow">Notes <input type="text" wire:model="notes"></label>
            <button type="submit" class="button">Add</button>
        </form>
        @error('cidr')<p class="err">{{ $message }}</p>@enderror
        @error('label')<p class="err">{{ $message }}</p>@enderror
    @endcan

    <table class="grid">
        <thead><tr><th>Range</th><th>Label</th><th>Class</th><th>Notes</th>@can('manage-networks')<th></th>@endcan</tr></thead>
        <tbody>
        @forelse ($networks as $n)
            <tr wire:key="n{{ $n->id }}">
                <td class="nowrap"><code>{{ $n->cidr }}</code></td>
                <td>{{ $n->label }}</td>
                <td><span class="ipc ipc-{{ $n->ip_class }}">{{ $n->ip_class }}</span></td>
                <td class="small">{{ $n->notes }}</td>
                @can('manage-networks')<td><button class="link" wire:click="remove({{ $n->id }})" wire:confirm="Remove {{ $n->cidr }} ({{ $n->label }})?">Remove</button></td>@endcan
            </tr>
        @empty
            <tr><td colspan="5" class="empty">No known networks yet.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
