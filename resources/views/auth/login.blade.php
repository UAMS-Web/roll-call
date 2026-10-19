@extends('auth.shell')
@section('body')
    <h1>Roll Call</h1>
    @if ($mode === 'sso')
        <p><a class="button" href="{{ route('login.entra') }}">Sign in with Microsoft</a></p>
        @error('sso')<p class="err">{{ $message }}</p>@enderror
        @if ($localForm)
            <details @if ($errors->has('email')) open @endif>
                <summary>Operator break-glass sign-in</summary>
                @include('auth.local-form')
            </details>
        @endif
    @elseif ($mode !== 'local')
        <p>Sign-in mode <code>ROLLCALL_AUTH={{ $mode }}</code> is not recognized. Set <code>ROLLCALL_AUTH=local</code> or <code>ROLLCALL_AUTH=sso</code>.</p>
    @else
        @include('auth.local-form')
    @endif
@endsection
