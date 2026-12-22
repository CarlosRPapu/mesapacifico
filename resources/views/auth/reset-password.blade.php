@extends('layouts.app')
@section('title','Restablecer contraseña')
@section('content')
<div class="login-wrap"><div class="login-panel">
    <div class="brand" style="margin-bottom:24px">
        <div class="brand-mark">P</div>
        <div>
            <div class="eyebrow">Nueva contraseña</div>
            <div class="brand-title">{{ config('app.name') }}</div>
        </div>
    </div>
    <h1 class="page-title">Restablece tu contraseña</h1>
    <p class="muted">Elige una contraseña nueva de al menos 8 caracteres.</p>

    <form class="form-grid" method="post" action="{{ route('password.store') }}" novalidate>
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <label>
            <span class="label">Correo de la cuenta</span>
            <input class="input @error('email') is-invalid @enderror" type="email" name="email" value="{{ old('email', $email) }}" autocomplete="email" required @error('email') aria-describedby="email-error" @enderror>
            @include('partials.field-error',['field'=>'email'])
        </label>
        <label>
            <span class="label">Nueva contraseña</span>
            <input class="input @error('password') is-invalid @enderror" type="password" name="password" autocomplete="new-password" minlength="8" required @error('password') aria-describedby="password-error" @enderror>
            @include('partials.field-error',['field'=>'password'])
        </label>
        <label>
            <span class="label">Confirmar nueva contraseña</span>
            <input class="input" type="password" name="password_confirmation" autocomplete="new-password" minlength="8" required>
        </label>
        <button class="btn btn-primary btn-block">Guardar nueva contraseña</button>
    </form>

    <div class="divider"></div>
    <p class="small muted"><a href="{{ route('login') }}" style="color:inherit;text-decoration:underline">Volver a iniciar sesión</a></p>
</div></div>
@endsection
