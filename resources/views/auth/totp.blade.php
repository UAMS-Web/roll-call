@extends('auth.shell')
@section('body')
    <h1>Authenticator code</h1>
    <form method="POST" action="{{ route('login.totp.verify') }}">
        @csrf
        <label>Six-digit code <input type="text" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required autofocus autocomplete="one-time-code"></label>
        @error('code')<p class="err">{{ $message }}</p>@enderror
        <button type="submit">Sign in</button>
    </form>
@endsection
