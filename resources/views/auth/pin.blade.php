@extends('layouts.app')
@section('title','PIN')
@section('content')
<div class="login-wrap"><div class="login-panel" style="text-align:center">
 <div class="brand" style="justify-content:center;margin-bottom:20px"><div class="brand-mark">{{ strtoupper(substr(auth()->user()->business?->name ?? 'R',0,1)) }}</div><div style="text-align:left"><div class="eyebrow">Acceso rápido</div><div class="brand-title">{{ auth()->user()->business?->name }}</div></div></div>
 <h1 class="page-title">Ingresa tu PIN</h1><p class="muted">4 dígitos y continúas justo donde estabas.</p>
 <form id="pinForm" method="post" action="{{ route('pin.verify') }}" class="form-grid" novalidate>@csrf
  <input id="pinInput" class="input @error('pin') is-invalid @enderror" style="font-size:2rem;letter-spacing:.6em;text-align:center;padding-left:1em" type="password" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" name="pin" autocomplete="one-time-code" autofocus aria-label="PIN de 4 dígitos" @error('pin') aria-describedby="pin-error" @enderror>
  @include('partials.field-error',['field'=>'pin'])
  <button class="btn btn-primary btn-block">Entrar</button>
 </form>
 <form method="post" action="{{ route('logout') }}" style="margin-top:12px">@csrf<button class="btn btn-ghost" type="submit">Cambiar de cuenta</button></form>
</div></div>
@endsection
@push('scripts')
<script>
(()=>{const input=document.getElementById('pinInput'),form=document.getElementById('pinForm');if(!input||!form)return;input.addEventListener('input',()=>{input.value=input.value.replace(/\D/g,'').slice(0,4);if(input.value.length===4)form.requestSubmit();});})();
</script>
@endpush
