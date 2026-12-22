@extends('layouts.admin')
@section('title','Solicitudes')
@section('content')
@php
    $statusStyles = [
        'pending' => 'background:#47371a;color:#ffd996;border-color:#6b5525',
        'contacted' => 'background:#123d2a;color:#a5efc7;border-color:#245b41',
        'approved' => 'background:#0f3d3a;color:#9af5e4;border-color:#1d6c63',
        'rejected' => 'background:#4a2021;color:#ffb4b7;border-color:#7a3336',
    ];
    $filterLabels = [
        '' => 'Todas',
        'pending' => 'Pendientes',
        'contacted' => 'Contactadas',
        'approved' => 'Aprobadas',
        'rejected' => 'Rechazadas',
    ];
@endphp

<div class="admin-section-head">
    <div>
        <div class="eyebrow">Panel root</div>
        <h1 class="page-title">Solicitudes de planes</h1>
    </div>
    <a class="btn btn-secondary" href="{{ route('admin.tenants.index') }}">Negocios</a>
</div>

<div class="card">
    <p class="small muted">Solicitudes enviadas desde la landing y cuentas piloto creadas. Contacta al negocio por WhatsApp con un clic o actualiza el estado de seguimiento.</p>
    <div class="inline" style="margin-top:10px">
        @foreach($filterLabels as $key => $label)
            @php
                $count = $key === '' ? ($counts['all'] ?? 0) : ($counts[$key] ?? 0);
                $active = $status === $key;
            @endphp
            <a class="btn {{ $active ? 'btn-primary' : 'btn-secondary' }}" href="{{ route('admin.plan_requests.index', $key === '' ? [] : ['estado' => $key]) }}">
                {{ $label }} ({{ $count }})
            </a>
        @endforeach
    </div>
</div>

<div class="spacer"></div>

@forelse($requests as $planRequest)
    <div class="card">
        <div class="inline" style="justify-content:space-between;align-items:flex-start">
            <div style="min-width:0">
                <div class="eyebrow">{{ $planRequest->created_at?->format('d/m/Y H:i') }}</div>
                <h2 class="section-title" style="margin:4px 0 4px">{{ $planRequest->restaurant_name }}</h2>
                <div class="small muted">Folio <strong>{{ $planRequest->folio() }}</strong> · {{ $planRequest->owner_name }} · {{ $planRequest->phone }}</div>
            </div>
            <div class="inline" style="justify-content:flex-end">
                <span class="badge" style="border:1px solid transparent;{{ $statusStyles[$planRequest->status] ?? $statusStyles['pending'] }}">{{ $planRequest->statusLabel() }}</span>
                @if($planRequest->accountCreated())
                    <span class="badge" style="border:1px solid #1d6c63;background:#0f3d3a;color:#9af5e4">Cuenta piloto creada</span>
                @endif
            </div>
        </div>

        <div class="spacer"></div>

        <div class="list">
            <div class="list-item">
                <span class="small muted">Plan solicitado</span>
                <strong>
                    {{ $planRequest->planName() }}
                    @if($planRequest->isTrial())
                        · Prueba gratis ({{ (int) ($planRequest->planConfig()['trial_days'] ?? 15) }} días)
                    @else
                        · {{ $planRequest->billingCycleLabel() }} · $ {{ $planRequest->cyclePriceFormatted() }} COP / {{ $planRequest->cyclePeriodLabel() }}
                    @endif
                </strong>
            </div>
            <div class="list-item">
                <span class="small muted">Contacto</span>
                <strong>{{ $planRequest->owner_name }} · {{ $planRequest->phone }}@if($planRequest->email) · {{ $planRequest->email }}@endif</strong>
            </div>
            @if($planRequest->city)
                <div class="list-item">
                    <span class="small muted">Ciudad</span>
                    <strong>{{ $planRequest->city }}</strong>
                </div>
            @endif
            @if($planRequest->notes)
                <div class="list-item" style="align-items:flex-start">
                    <span class="small muted">Notas</span>
                    <strong style="text-align:right;max-width:70%;white-space:pre-line">{{ $planRequest->notes }}</strong>
                </div>
            @endif
            @if($planRequest->trial_ends_at)
                <div class="list-item">
                    <span class="small muted">Prueba hasta</span>
                    <strong>{{ $planRequest->trial_ends_at->format('d/m/Y') }}</strong>
                </div>
            @endif
            @if($planRequest->provisioned_at)
                <div class="list-item">
                    <span class="small muted">Cuenta creada</span>
                    <strong>{{ $planRequest->provisioned_at->format('d/m/Y H:i') }}</strong>
                </div>
            @endif
        </div>

        <div class="spacer"></div>

        <div class="inline" style="justify-content:space-between;align-items:center">
            <div class="inline">
                @if($planRequest->businessWhatsappUrl() !== '')
                    <a class="btn btn-primary" href="{{ $planRequest->businessWhatsappUrl() }}" target="_blank" rel="noopener">Contactar por WhatsApp</a>
                @endif
                @if($planRequest->business_id)
                    <a class="btn btn-secondary" href="{{ route('admin.tenants.index') }}">Ver negocio</a>
                @endif
            </div>
            <form class="inline" method="post" action="{{ route('admin.plan_requests.update', $planRequest) }}">
                @csrf
                @method('PATCH')
                <select class="select" name="status" aria-label="Estado de la solicitud" style="width:auto;min-width:140px">
                    @foreach($statuses as $key => $label)
                        <option value="{{ $key }}" @selected($planRequest->status === $key)>{{ $label }}</option>
                    @endforeach
                </select>
                <button class="btn btn-secondary" type="submit">Guardar estado</button>
            </form>
        </div>
    </div>
    <div class="spacer"></div>
@empty
    <div class="card">
        <p class="muted" style="margin:0">Todavía no hay solicitudes{{ $status !== '' ? ' con ese estado' : '' }}.</p>
    </div>
@endforelse
@endsection
