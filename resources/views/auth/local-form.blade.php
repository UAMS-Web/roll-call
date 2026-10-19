<form method="POST" action="{{ route('login.password') }}">
    @csrf
    <label>Email <input type="email" name="email" value="{{ old('email') }}" required @if ($mode === 'local') autofocus @endif autocomplete="username"></label>
    <label>Password <input type="password" name="password" required autocomplete="current-password"></label>
    @error('email')<p class="err">{{ $message }}</p>@enderror
    <button type="submit">Continue</button>
</form>
