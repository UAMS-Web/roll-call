@php
    $scope = \App\Support\Scope::current();
    $totals = \App\Support\Estate::totals($scope);
    $pickerInstalls = \App\Models\Install::query()->with(['sites' => fn ($q) => $q->orderBy('blog_id')])->orderBy('name')->get();
    // The picker's site, or the only site of a single-site install, for the "Site page" link.
    $pickedInstall = $scope->installId === null ? null : $pickerInstalls->firstWhere('id', $scope->installId);
    $pickedSiteId = $scope->siteId ?? ($pickedInstall !== null && $pickedInstall->sites->count() === 1 ? $pickedInstall->sites->first()->id : null);
    $nav = [
        'dashboard' => 'Logged in',
        'active' => 'Active now',
        'alerts' => 'Alerts',
        'multiple-ips' => 'Multiple IPs',
        'logins' => 'Most logins',
        'failed' => 'Failed logins',
        'activity' => 'Activity',
        'accounts' => 'Accounts',
        'health' => 'Site health',
        'reports' => 'Reports',
        'networks' => 'Networks',
        'blocklist' => 'Block list',
    ];
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $title ?? 'Roll Call' }} · Roll Call</title>
    <link rel="stylesheet" href="{{ asset('css/rollcall.css') }}">
</head>
<body>
<header class="topbar">
    <div class="brand">Roll Call</div>
    <nav class="nav" aria-label="Sections">
        @foreach ($nav as $route => $label)
            <a href="{{ route($route) }}" @class(['active' => request()->routeIs($route)])>{{ $label }}</a>
        @endforeach
    </nav>
    <div class="who">
        <span>{{ auth()->user()->name }}</span>
        <span class="badge role-{{ auth()->user()->role }}">{{ auth()->user()->role }}</span>
        <form method="POST" action="{{ route('logout') }}">@csrf<button type="submit" class="link">Sign out</button></form>
    </div>
</header>

<section class="estate" aria-label="Estate totals">
    <div class="stat"><span class="num">{{ $totals['reporting'] }}<small>/{{ $totals['installs'] }}</small></span><span class="lbl">installs reporting</span></div>
    <div class="stat"><span class="num">{{ number_format($totals['open']) }}</span><span class="lbl">sessions open</span></div>
    <div class="stat"><span class="num">{{ number_format($totals['active']) }}</span><span class="lbl">active in last {{ config('rollcall.active_minutes') }} min</span></div>
    <a class="stat {{ $totals['alerts'] > 0 ? 'hot' : '' }}" href="{{ route('alerts') }}"><span class="num">{{ $totals['alerts'] }}</span><span class="lbl">alerts open</span></a>
    <form method="GET" action="{{ url()->current() }}" class="picker">
        <label for="scope">Showing</label>
        <select id="scope" name="scope" onchange="this.form.submit()">
            <option value="" @selected($scope->isAll())>All installs</option>
            @foreach ($pickerInstalls as $install)
                <optgroup label="{{ $install->name }}">
                    <option value="install:{{ $install->id }}" @selected($scope->installId === $install->id && $scope->siteId === null)>{{ $install->name }} (all sites)</option>
                    @if ($install->sites->count() > 1)
                        @foreach ($install->sites as $site)
                            <option value="site:{{ $site->id }}" @selected($scope->siteId === $site->id)>&nbsp;&nbsp;{{ $site->label() }}</option>
                        @endforeach
                    @endif
                </optgroup>
            @endforeach
        </select>
        <noscript><button type="submit">Apply</button></noscript>
        @if ($pickedSiteId)<a href="{{ route('site', $pickedSiteId) }}">Site page</a>@endif
    </form>
</section>

<main class="main">
    @foreach (\App\Support\HubProblems::all() as $problem)
        <p class="flash flash-bad" role="alert">{{ $problem }}</p>
    @endforeach
    {{ $slot }}
</main>
<footer class="foot">Times shown in Central ({{ config('rollcall.display_timezone') }}). Every page view and action here is logged. This product includes GeoLite Data created by MaxMind, available from <a href="https://www.maxmind.com">https://www.maxmind.com</a>.</footer>
</body>
</html>
