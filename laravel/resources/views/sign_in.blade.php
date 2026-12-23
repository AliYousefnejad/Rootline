@extends('layout')
@section('title', 'Sign in · Rootline')
@section('main')
<form class="sign-in" method="post" action="/sign-in">
  @csrf
  <h1>Rootline</h1>
  @if ($error)<p class="error" role="alert">{{ $error }}</p>@endif
  <label>Email <input type="email" name="email" autocomplete="username" required autofocus></label>
  <label>Password <input type="password" name="password" autocomplete="current-password" required></label>
  <button>Sign in</button>
</form>
@endsection
