@extends('layouts.admin')
@section('title','Mi cuenta')
@section('content')
<div class="admin-section-head">
    <div>
        <div class="eyebrow">Panel root</div>
        <h1 class="page-title">Mi cuenta</h1>
    </div>
    <a class="btn btn-secondary" href="{{ route('admin.dashboard') }}">Volver</a>
</div>
@include('account._form', ['user' => $user])
@endsection
