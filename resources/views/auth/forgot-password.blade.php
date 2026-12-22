@extends('layouts.app')
@section('title','Recuperar contraseña')
@section('content')
<div class="login-wrap"><div class="login-panel">
    <div class="brand" style="margin-bottom:24px">
        <div class="brand-mark">P</div>
        <div>
            <div class="eyebrow">Recuperar acceso</div>
            <div class="brand-title">{{ config('app.name') }}</div>
        </div>
    </div>
    <h1 class="page-title">¿Olvidaste tu contraseña?</h1>
    <p class="muted">Escribe el correo de tu cuenta y te enviaremos un enlace para crear una nueva contraseña.</p>

    @if(config('mail.default') === 'log')
        <div class="errors" role="note" style="background:#47371a;border-color:#6b5525;color:#ffd996">
            Modo local: el correo no se envía a tu bandeja. El enlace se guarda en <code>storage/logs/mail.log</code>. Para envío real configura <code>MAIL_MAILER=smtp</code> en <code>.env</code>.
        </div>
    @endif

    @if(session('status'))
        <div class="flash" role="status">{{ session('status') }}</div>
    @endif

    <form class="form-grid" method="post" action="{{ route('password.email') }}" novalidate>
        @csrf
        <label>
            <span class="label">Correo de la cuenta</span>
            <input class="input @error('email') is-invalid @enderror" type="email" name="email" value="{{ old('email') }}" autocomplete="email" required autofocus @error('email') aria-describedby="email-error" @enderror>
            @include('partials.field-error',['field'=>'email'])
        </label>
        <button class="btn btn-primary btn-block">Enviar enlace de recuperación</button>
    </form>

    <div class="divider"></div>
    <p class="small muted"><a href="{{ route('login') }}" style="color:inherit;text-decoration:underline">Volver a iniciar sesión</a></p>
</div></div>
@endsection
