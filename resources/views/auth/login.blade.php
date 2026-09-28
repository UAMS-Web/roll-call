@extends('auth.shell')
@section('body')
    <h1>Roll Call</h1>
    @if ($mode !== 'local')
        <p>Single sign-on is selected (<code>ROLLCALL_AUTH={{ $mode }}</code>) but not built yet. Set <code>ROLLCALL_AUTH=local</code> to use local accounts with an authenticator app.</p>
    @else
        <form method="POST" action="{{ route('login.password') }}">
            @csrf
            <label>Email <input type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username"></label>
            <label>Password <input type="password" name="password" required autocomplete="current-password"></label>
            @error('email')<p class="err">{{ $message }}</p>@enderror
            <button type="submit">Continue</button>
        </form>
    @endif
@endsection
