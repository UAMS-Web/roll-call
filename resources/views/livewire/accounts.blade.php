@php use App\Support\Display; @endphp
<div>
    <h1>Accounts</h1>
    <p class="intro">Every WordPress account the agents have reported, from the daily roster and from events. Accounts WordPress has deleted are left out. The site picker above narrows these lists.</p>

    <div class="toolbar">
        <div class="seg wrap">
            @foreach ($lists as $key => $label)
                <button wire:click="show('{{ $key }}')" @class(['on' => $list === $key])>{{ $label }}</button>
            @endforeach
        </div>
        @can('export')
            @php $scopeNow = \App\Support\Scope::current(); @endphp
            <span class="scope-note small">CSV covers {{ $scopeNow->isAll() ? 'all installs' : 'the site picker selection' }}.</span>
            <a class="button" href="{{ route('accounts.export', ['list' => $list]) }}">Download CSV</a>
        @endcan
    </div>

    <p class="muted small">{{ number_format($accounts->count()) }} {{ \Illuminate\Support\Str::plural('account', $accounts->count()) }} in "{{ $lists[$list] }}".</p>

    <table class="grid">
        <thead><tr><th>Person</th><th>Install</th><th>Login</th><th>Roles</th><th>Registered</th><th>Last login</th><th class="num">App passwords</th></tr></thead>
        <tbody>
        @forelse ($accounts as $a)
            @php $sites = $a->install->sites->keyBy('blog_id'); @endphp
            <tr wire:key="a{{ $a->id }}">
                <td>@include('partials.person-link', ['identity' => $a->identity, 'fallback' => $a->user_login])</td>
                <td>{{ $a->install->name }}</td>
                <td>{{ $a->user_login }}@if ($a->display_name && $a->display_name !== $a->user_login)<br><small>{{ $a->display_name }}</small>@endif</td>
                <td>
                    @if ($a->is_super_admin)<span class="badge warn">super admin</span><br>@endif
                    @foreach (collect($a->roles_by_blog ?? [])->filter()->take(4) as $blog => $roles)
                        <small>@if ($a->install->is_multisite){{ $sites[$blog]?->label() ?? 'blog '.$blog }}: @endif{{ implode(', ', $roles) }}@if (in_array($blog, $a->unfiltered_html_blogs ?? [], true)) <span class="badge" title="Can post unfiltered HTML">unfiltered HTML</span>@endif</small><br>
                    @endforeach
                    @if (count(array_filter($a->roles_by_blog ?? [])) > 4)<small>and {{ count(array_filter($a->roles_by_blog ?? [])) - 4 }} more sites</small>@endif
                </td>
                <td class="nowrap">{{ Display::time($a->registered_at, 'M j, Y') }}</td>
                <td class="nowrap">{{ $a->last_login_at ? Display::time($a->last_login_at, 'M j, Y') : 'never' }}@if ($a->last_login_at)<br><small>{{ Display::ago($a->last_login_at) }}</small>@endif</td>
                <td class="num">{{ $a->app_password_count ?: '-' }}@if ($a->app_password_last_used_at)<br><small>used {{ Display::ago($a->app_password_last_used_at) }}</small>@endif</td>
            </tr>
        @empty
            <tr><td colspan="7" class="empty">No accounts in this list.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
