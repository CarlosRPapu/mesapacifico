@extends('layouts.app')
@section('title','Mi cuenta')
@section('content')
<div class="topbar">
    <div class="brand">
        <div class="brand-mark">{{ strtoupper(substr($user->name ?: 'U', 0, 1)) }}</div>
        <div>
            <div class="eyebrow">Seguridad</div>
            <div class="brand-title">Mi cuenta</div>
        </div>
    </div>
    <a class="btn btn-secondary" href="{{ $user->role === 'owner' ? route('restaurant.more') : route('restaurant.orders') }}">Volver</a>
</div>
@include('partials.push-card')
@include('account._form', ['user' => $user])
@endsection
