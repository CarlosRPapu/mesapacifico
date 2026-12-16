@extends('layouts.app')
@section('title','Plan vencido')
@section('content')
<div class="topbar">
    <div>
        <div class="eyebrow">Suscripción</div>
        <h1 class="page-title">Tu plan está vencido o suspendido</h1>
        <div class="small muted">El acceso al panel está bloqueado hasta reactivar el servicio.</div>
    </div>
</div>

<div class="card">
    <p class="muted">
        Para volver a usar el panel, renueva tu plan con el administrador.
        Mientras el servicio esté vencido o suspendido no es posible ver ni modificar
        pedidos, menú o configuración de tu negocio.
    </p>

    @if($restaurant && $restaurant->plan)
        <p class="small muted">Plan actual: {{ $restaurant->plan->name }}</p>
    @endif

    @if($restaurant && $restaurant->expires_at)
        <p class="small muted">Vencimiento: {{ $restaurant->expires_at->format('d/m/Y') }}</p>
    @endif

    <div class="spacer"></div>

    <form method="post" action="{{ route('logout') }}">
        @csrf
        <button class="btn btn-secondary btn-block" type="submit">Cerrar sesión</button>
    </form>
</div>
@endsection
