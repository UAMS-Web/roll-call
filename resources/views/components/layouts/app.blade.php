@php
    $scope = \App\Support\Scope::current();
    $totals = \App\Support\Estate::totals($scope);
    $pickerInstalls = \App\Models\Install::query()->with(['sites' => fn ($q) => $q->orderBy('blog_id')])->orderBy('name')->get();
    $nav = [
        'dashboard' => 'Currently logged in',
        'active' => 'Active now',
        'logins' => 'Most logins',
        'failed' => 'Failed logins',
        'activity' => 'Activity feed',
        'health' => 'Site health',
        'accounts' => 'Accounts',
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
    <div class="stat muted" title="Signals and alerts arrive in build step 5"><span class="num">{{ $totals['alerts'] }}</span><span class="lbl">alerts open</span></div>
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
    </form>
</section>

<main class="main">
    {{ $slot }}
</main>
<footer class="foot">Times shown in Central ({{ config('rollcall.display_timezone') }}). Every page view and action here is logged.</footer>
</body>
</html>
