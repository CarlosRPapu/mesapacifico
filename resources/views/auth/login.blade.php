@extends('layouts.app')
@section('title','Ingresar')
@section('content')
<div class="login-wrap"><div class="login-panel">
 <div class="brand" style="margin-bottom:24px"><div class="brand-mark">P</div><div><div class="eyebrow">Aplicación del restaurante</div><div class="brand-title">{{ config('app.name') }}</div></div></div>
 <h1 class="page-title">Ingresa en este dispositivo</h1>
 <p class="muted">Usa correo y contraseña solo para identificar el equipo. Después entrarás normalmente con tu PIN.</p>
 @if(session('status'))
  <div class="flash" role="status">{{ session('status') }}</div>
 @endif
 <form class="form-grid" method="post" action="{{ route('login.store') }}" novalidate>@csrf
  <label><span class="label">Correo</span><input class="input @error('email') is-invalid @enderror" type="email" name="email" value="{{ old('email') }}" autocomplete="email" required autofocus @error('email') aria-describedby="email-error" @enderror>@include('partials.field-error',['field'=>'email'])</label>
  <label><span class="label">Contraseña</span><input class="input @error('password') is-invalid @enderror" type="password" name="password" autocomplete="current-password" required @error('password') aria-describedby="password-error" @enderror>@include('partials.field-error',['field'=>'password'])</label>
  <button class="btn btn-primary btn-block">Continuar</button>
 </form>
 <p class="small" style="margin:12px 0 0"><a href="{{ route('password.request') }}" style="color:inherit;text-decoration:underline">¿Olvidaste tu contraseña?</a></p>
 <div class="divider"></div>
 <p class="small muted">Este acceso queda recordado en el dispositivo. El PIN protege la operación diaria sin obligarte a escribir la contraseña constantemente.</p>
</div></div>
@endsection
