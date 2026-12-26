@extends('layouts.app')
@section('title','Pedido '.$order->order_number)
@section('content')
@php($display=$order->status==='accepted'?'preparing':$order->status)
@php($labels=['pending'=>'Nuevo','accepted'=>'Aceptado','preparing'=>'En preparación','ready'=>'Listo','delivered'=>'Entregado','paid'=>'Pagado','cancelled'=>'Cancelado'])
@php($paymentLabels=['pending'=>'Pendiente','paid'=>'Confirmado','failed'=>'Rechazado'])
@php($next=\App\Services\OrderStatusTransitionService::allowedStatuses($order->status,auth()->user()->role))
@php($canValidatePayment=auth()->user()->canValidatePayments() && $order->payment_status==='pending' && $order->status==='pending')
@php($awaitingProofValidation=$canValidatePayment && $order->hasPendingPaymentProof())
@php($paymentAlreadyPaid=$order->payment_status==='paid')
@php($actionStatuses=array_values(array_filter($next,fn($status)=>$status!=='cancelled' && !($order->status==='accepted' && $status==='preparing') && !($awaitingProofValidation && $status==='preparing') && !($paymentAlreadyPaid && $status==='paid'))))
@php($primaryStatus=$actionStatuses[0] ?? null)
@php($otherStatuses=array_slice($actionStatuses,1))
@php($canCancel=in_array('cancelled',$next,true))
@php($actionLabels=['preparing'=>$order->status==='pending'?'Aceptar pedido':'En preparación','ready'=>'Marcar listo','delivered'=>$order->order_type==='dine_in'?'Marcar servido':'Marcar entregado','paid'=>$order->status==='ready'?($order->order_type==='dine_in'?'Servido y pagado':'Entregado y pagado'):'Marcar pagado'])
@php($pay=old('form_id')==='payment')
@php($cs=old('form_id')==='cancelStatus')
@php($canViewMoney=auth()->user()->canViewFinance())
@php($canEditOrder=in_array(auth()->user()->role,['owner','cashier','waiter'],true) && $order->status!=='cancelled')
@php($isCashPayment=$order->payment_method === \App\Services\PaymentMethodsService::EFECTIVO)

<header class="topbar order-detail-topbar">
    <div class="order-heading">
        <div class="eyebrow">Pedido</div>
        <div class="order-head-row">
            <h1 class="page-title">{{ $order->order_number }}</h1>
            <span class="badge {{ $display }}">{{ $labels[$display] ?? ucfirst($display) }}</span>
        </div>
        <div class="small muted order-meta">{{ $order->order_type==='delivery' ? 'Domicilio' : 'Mesa' }} · {{ $order->created_at->format('d/m/Y g:i a') }}@if($canViewMoney) · Pago: {{ $paymentLabels[strtolower((string)$order->payment_status)] ?? $order->payment_status }}@endif</div>
    </div>
    <div class="order-head-actions">
        <a class="btn btn-secondary order-back-btn" href="{{ route('restaurant.operations.orders') }}">← Volver a pedidos</a>
    </div>
</header>

@if(session('ok'))
    <div class="card"><strong style="color:#7fd1a0">{{ session('ok') }}</strong></div>
    <div class="spacer"></div>
@endif

{{-- BLOQUE 1: Cabecera y acción rápida --}}
<div class="card order-action-card">
    <div class="order-action-head">
        <div class="order-action-summary">
            <h2 class="section-title" style="margin:0">Siguiente paso</h2>
            <div class="small muted">@if($canViewMoney)Total ${{ number_format((float)$order->total,0,',','.') }} · Pago {{ $paymentLabels[strtolower((string)$order->payment_status)] ?? $order->payment_status }}@else Pedido {{ $order->order_type==='delivery' ? 'a domicilio' : 'de mesa' }}@endif</div>
        </div>
        <div class="order-action-buttons">
            @foreach($otherStatuses as $status)
                <form method="post" action="{{ route('restaurant.operations.orders.status',$order->id) }}">
                    @csrf @method('PATCH')
                    <input type="hidden" name="status" value="{{ $status }}">
                    <button class="btn btn-secondary">{{ $actionLabels[$status] ?? ucfirst($status) }}</button>
                </form>
            @endforeach
            @if($primaryStatus)
                <form method="post" action="{{ route('restaurant.operations.orders.status',$order->id) }}" class="order-primary-form">
                    @csrf @method('PATCH')
                    <input type="hidden" name="status" value="{{ $primaryStatus }}">
                    <button class="btn btn-primary">{{ $actionLabels[$primaryStatus] ?? ucfirst($primaryStatus) }}</button>
                </form>
            @endif
            @if(!$primaryStatus && !$canValidatePayment && !$canCancel)
                <span class="small muted">No hay acciones disponibles para tu rol.</span>
            @endif
        </div>
    </div>

    @if($canValidatePayment)
        <div class="divider"></div>
        @php($proofPath = trim((string) $order->payment_proof_path))
        @php($proofUrl = $proofPath !== '' ? route('restaurant.operations.orders.proof', $order->id) : null)
        <div class="order-payment-head">
            <div class="order-payment-copy">
                <strong>Validación de pago</strong>
                <div class="small muted">El pago está pendiente. Al aprobarlo, el pedido pasa a preparación.</div>
            </div>
            <div class="order-payment-actions">
                <form method="post" action="{{ route('restaurant.operations.orders.payment',$order->id) }}">
                    @csrf @method('PATCH')
                    <input type="hidden" name="form_id" value="payment">
                    <input type="hidden" name="decision" value="approve">
                    <button class="btn btn-primary">Aprobar pago</button>
                </form>
                @if(!$isCashPayment)
                    <details class="action-details">
                        <summary class="btn btn-danger">Rechazar comprobante</summary>
                        <form method="post" action="{{ route('restaurant.operations.orders.payment',$order->id) }}" class="form-grid" novalidate>
                            @csrf @method('PATCH')
                            <input type="hidden" name="form_id" value="payment">
                            <input type="hidden" name="decision" value="reject">
                            <label>
                                <span class="label">Motivo (opcional)</span>
                                <input class="input @if($pay && $errors->has('note')) is-invalid @endif" name="note" maxlength="120" value="{{ $pay ? old('note') : '' }}" placeholder="Ej. No se ve claro o monto incompleto" @if($pay && $errors->has('note')) aria-describedby="payment-note-error" @endif>
                                @includeWhen($pay, 'partials.field-error', ['field' => 'note', 'id' => 'payment-note-error'])
                            </label>
                            @if($pay && $errors->has('decision'))<div class="field-error" role="alert">{{ $errors->first('decision') }}</div>@endif
                            <button class="btn btn-danger">Rechazar comprobante</button>
                        </form>
                    </details>
                @endif
            </div>
        </div>

        @if($proofPath !== '')
            <div class="order-proof">
                <div class="list-item" style="align-items:flex-start">
                    <div>
                        <strong>Comprobante recibido</strong>
                        <div class="small muted">{{ $order->payment_proof_name ?: 'Comprobante de transferencia' }}</div>
                        @if(preg_match('/\.(jpg|jpeg|png|webp|gif)$/i', $proofPath) === 1)
                            <a href="{{ $proofUrl }}" target="_blank" rel="noopener" style="display:inline-block;margin-top:8px">
                                <img src="{{ $proofUrl }}" alt="Comprobante de pago" style="max-width:240px;max-height:280px;border-radius:12px;border:1px solid #29443d;object-fit:contain">
                            </a>
                        @endif
                        <div style="margin-top:8px">
                            <a class="btn btn-secondary" href="{{ $proofUrl }}" target="_blank" rel="noopener">Ver comprobante</a>
                        </div>
                    </div>
                </div>
            </div>
        @elseif(!$isCashPayment)
            <div class="order-proof">
                <div class="small muted">Este pedido aún no tiene comprobante adjunto. Puedes aprobar el pago si ya lo verificaste.</div>
            </div>
        @endif
    @endif

    @if($canCancel)
        <div class="divider"></div>
        <details class="action-details order-cancel-details">
            <summary class="btn order-cancel-toggle">Cancelar pedido</summary>
            <form method="post" action="{{ route('restaurant.operations.orders.status',$order->id) }}" class="form-grid" novalidate>
                @csrf @method('PATCH')
                <input type="hidden" name="form_id" value="cancelStatus">
                <input type="hidden" name="status" value="cancelled">
                <p class="small muted">El pedido no se elimina. Se guarda el motivo, la fecha y el usuario que lo canceló.</p>
                <label>
                    <span class="label">Motivo de cancelación</span>
                    <textarea class="textarea @if($cs && $errors->has('cancellation_reason')) is-invalid @endif" name="cancellation_reason" maxlength="500" required @if($cs && $errors->has('cancellation_reason')) aria-describedby="cancellation_reason-error" @endif>{{ $cs ? old('cancellation_reason') : '' }}</textarea>
                    @includeWhen($cs, 'partials.field-error', ['field' => 'cancellation_reason', 'id' => 'cancellation_reason-error'])
                </label>
                <button class="btn btn-danger">Confirmar cancelación</button>
            </form>
        </details>
    @endif

    @if($order->status==='cancelled')
        <div class="divider"></div>
        <div class="list">
            <div class="list-item"><div><div class="small muted">Motivo de cancelación</div><strong>{{ $order->cancellation_reason ?: '—' }}</strong></div></div>
            <div class="list-item"><div><div class="small muted">Cancelado</div><strong>{{ $order->cancelled_at?->format('d/m/Y g:i a') ?? '—' }}@if($order->cancelledBy) · {{ $order->cancelledBy->name }}@endif</strong></div></div>
        </div>
    @endif
</div>

@if($canEditOrder)
<div class="spacer"></div>
<details class="card order-edit-details" @if($errors->any()) open @endif>
    <summary>Editar pedido / corregir datos</summary>
    <form method="post" action="{{ route('restaurant.operations.orders.update_details',$order->id) }}" class="form-grid" style="margin-top:12px" novalidate>
        @csrf @method('PATCH')
        @if($errors->any())
            <div class="field-error" role="alert">{{ $errors->first() }}</div>
        @endif
        <div class="grid" style="grid-template-columns:1fr 1fr">
            <label><span class="label">Nombre del cliente</span><input class="input" name="customer_name" maxlength="120" value="{{ old('customer_name',$order->customer_name) }}"></label>
            <label><span class="label">Teléfono</span><input class="input" name="customer_phone" maxlength="30" value="{{ old('customer_phone',$order->customer_phone) }}"></label>
        </div>
        @if($order->order_type==='delivery')
            <label><span class="label">Dirección / referencia</span><textarea class="textarea" name="customer_address" maxlength="480">{{ old('customer_address',$order->customer_address) }}</textarea></label>
            <label><span class="label">Zona de envío</span><select class="select" name="zone_id"><option value="">Mantener zona actual</option>@foreach($zones as $zone)<option value="{{ $zone->id }}" @selected((int) old('zone_id',$order->zone_id) === (int) $zone->id)>{{ $zone->name }} — envío ${{ number_format((float)$zone->delivery_fee,0,',','.') }}</option>@endforeach</select></label>
        @endif
        <label><span class="label">Notas</span><textarea class="textarea" name="notes" maxlength="1000">{{ old('notes',$order->notes) }}</textarea></label>
        <div>
            <span class="label">Productos y cantidades</span>
            <div class="list">
                @foreach($order->items as $item)
                    <div class="list-item">
                        <div><strong>{{ $item->product_name }}</strong>@if($canViewMoney)<div class="small muted">${{ number_format((float)$item->unit_price,0,',','.') }} c/u</div>@endif</div>
                        <label style="max-width:120px"><span class="label">Cantidad</span><input class="input" type="number" min="0" max="20" name="items[{{ $item->id }}][quantity]" value="{{ old('items.'.$item->id.'.quantity',$item->quantity) }}"></label>
                    </div>
                @endforeach
            </div>
            <div class="small muted" style="margin-top:6px">Pon 0 para quitar un plato.</div>
        </div>
        <div class="grid" style="grid-template-columns:2fr 1fr">
            <label><span class="label">Agregar producto</span><select class="select" name="new_product_id"><option value="">Sin agregar</option>@foreach($products as $product)<option value="{{ $product->id }}" @selected((int) old('new_product_id') === (int) $product->id)>{{ $product->name }}@if($canViewMoney) — ${{ number_format((float)$product->price,0,',','.') }}@endif</option>@endforeach</select></label>
            <label><span class="label">Cantidad</span><input class="input" type="number" min="0" max="20" name="new_quantity" value="{{ old('new_quantity',1) }}"></label>
        </div>
        <button class="btn btn-primary">Guardar cambios del pedido</button>
    </form>
</details>
@endif

<div class="spacer"></div>

{{-- BLOQUE 2: Productos y totales --}}
<div class="card">
    <h2 class="section-title">Productos y totales</h2>
    <div class="order-lines">
        @forelse($order->items as $item)
            <div class="order-line">
                @if($item->product?->image_path)
                    <span class="media-frame" style="width:38px;height:38px;flex:none"><img src="{{ asset('storage/'.$item->product->image_path) }}" alt="{{ $item->product_name }}"></span>
                @endif
                <span>{{ $item->quantity }} × {{ $item->product_name }}@if($item->notes) <small>({{ $item->notes }})</small>@endif</span>
                @if($canViewMoney)<strong>${{ number_format((float)$item->subtotal,0,',','.') }}</strong>@endif
            </div>
        @empty
            <div class="empty">Sin productos.</div>
        @endforelse
    </div>
    @if($canViewMoney)
    <div class="divider"></div>
    <div class="order-line"><span>Subtotal</span><strong>${{ number_format((float)$order->subtotal,0,',','.') }}</strong></div>
    @if((float)$order->discount_total>0)
        <div class="order-line"><span>Descuento{{ $order->promotion_label ? ' ('.$order->promotion_label.')' : '' }}</span><strong style="color:#2f9e63">-${{ number_format((float)$order->discount_total,0,',','.') }}</strong></div>
    @endif
    @if((float)$order->delivery_fee>0)
        <div class="order-line"><span>Envío</span><strong>${{ number_format((float)$order->delivery_fee,0,',','.') }}</strong></div>
    @endif
    <div class="order-line"><strong>Total</strong><strong class="price">${{ number_format((float)$order->total,0,',','.') }}</strong></div>
    @endif
</div>

<div class="spacer"></div>

{{-- BLOQUE 3: Datos de entrega / cliente --}}
<div class="card">
    <h2 class="section-title">Datos de {{ $order->order_type==='delivery' ? 'entrega' : 'cliente' }}</h2>
    <div class="list">
        @if($order->order_type==='delivery')
            <div class="list-item"><div><div class="small muted">Nombre</div><strong>{{ $order->customer_name ?? '—' }}</strong></div></div>
            <div class="list-item"><div><div class="small muted">Teléfono</div><strong>{{ $order->customer_phone ?? '—' }}</strong></div></div>
            <div class="list-item"><div><div class="small muted">Dirección</div><strong>{{ $order->customer_address ?? '—' }}</strong></div></div>
            @if($order->zone)<div class="list-item"><div><div class="small muted">Zona</div><strong>{{ $order->zone->name }}</strong></div></div>@endif
            @if($order->delivery_reference)
                <div class="list-item"><div><div class="small muted">Referencia del mapa</div><strong>{{ $order->delivery_reference }}</strong></div></div>
            @endif
            <div class="list-item">
                <div>
                    <div class="small muted">Ubicación en el mapa</div>
                    @if($order->delivery_latitude !== null && $order->delivery_longitude !== null)
                        <strong style="display:block;margin:2px 0 8px">{{ $order->delivery_latitude }}, {{ $order->delivery_longitude }}</strong>
                        <a class="btn btn-secondary" target="_blank" rel="noopener" href="https://www.google.com/maps/search/?api=1&query={{ $order->delivery_latitude }},{{ $order->delivery_longitude }}">Abrir coordenadas en Google Maps</a>
                    @elseif($order->customer_address)
                        <strong style="display:block;margin:2px 0 8px">Sin punto exacto en el mapa</strong>
                        <a class="btn btn-secondary" target="_blank" rel="noopener" href="https://www.google.com/maps/search/?api=1&query={{ urlencode($order->customer_address) }}">Abrir dirección en Google Maps</a>
                    @else
                        <strong>—</strong>
                    @endif
                </div>
            </div>
        @else
            <div class="list-item"><div><div class="small muted">Mesa</div><strong>{{ $order->table?->name ?? '—' }}</strong></div></div>
            @if($order->customer_name)<div class="list-item"><div><div class="small muted">Nombre</div><strong>{{ $order->customer_name }}</strong></div></div>@endif
        @endif
    </div>
</div>

<div class="spacer"></div>

{{-- Pago: medio elegido, monto en efectivo y comprobante adjunto (solo caja/dueño) --}}
@if($canViewMoney)
@php($payService = app(\App\Services\PaymentMethodsService::class))
<div class="card">
    <h2 class="section-title">Pago</h2>
    <div class="list">
        <div class="list-item">
            <div>
                <div class="small muted">Medio de pago</div>
                <strong>{{ $order->payment_method ? $payService->label((string) $order->payment_method) : '—' }}</strong>
            </div>
        </div>
        @if($order->cash_amount !== null)
            @php($changeAmount = (float) $order->cash_amount - (float) $order->total)
            <div class="list-item">
                <div>
                    <div class="small muted">Paga con</div>
                    <strong>${{ number_format((float) $order->cash_amount, 0, ',', '.') }}</strong>
                </div>
            </div>
            @if($changeAmount > 0)
                <div class="list-item">
                    <div>
                        <div class="small muted">Cambio aproximado</div>
                        <strong>${{ number_format($changeAmount, 0, ',', '.') }}</strong>
                    </div>
                </div>
            @endif
        @endif
        @if($order->payment_proof_path)
            @php($proofUrl = route('restaurant.operations.orders.proof', $order->id))
            <div class="list-item">
                <div>
                    <div class="small muted">Comprobante adjunto{{ $order->payment_proof_name ? ' · '.$order->payment_proof_name : '' }}</div>
                    @if(preg_match('/\.(jpg|jpeg|png|webp|gif)$/i', (string) $order->payment_proof_path) === 1)
                        <a href="{{ $proofUrl }}" target="_blank" rel="noopener" style="display:inline-block;margin-top:8px">
                            <img src="{{ $proofUrl }}" alt="Comprobante de pago" style="max-width:220px;max-height:260px;border-radius:12px;border:1px solid #29443d;object-fit:contain">
                        </a>
                    @endif
                    <div style="margin-top:8px">
                        <a class="btn btn-secondary" href="{{ $proofUrl }}" target="_blank" rel="noopener">Ver comprobante</a>
                    </div>
                </div>
            </div>
        @endif
        <div class="list-item">
            <div>
                <div class="small muted">Estado del pago</div>
                <strong>{{ $paymentLabels[strtolower((string) $order->payment_status)] ?? $order->payment_status }}</strong>
            </div>
        </div>
    </div>
</div>
@endif

<div class="spacer"></div>

{{-- Historial colapsado para no saturar la pantalla --}}
<details class="card">
    <summary style="cursor:pointer;font-weight:800">Historial del pedido</summary>
    <div class="list" style="margin-top:10px">
        @forelse($order->histories as $history)
            <div class="list-item"><div><div class="small muted">{{ $history->created_at->format('d/m g:i a') }}</div><strong>{{ $labels[$history->status] ?? ucfirst($history->status) }}</strong>@if($history->note)<div class="small">{{ $history->note }}</div>@endif</div></div>
        @empty
            <div class="empty">Sin historial.</div>
        @endforelse
    </div>
</details>
@endsection

@push('head')
<style>
.action-details>summary{list-style:none;cursor:pointer}
.action-details>summary::-webkit-details-marker{display:none}
.action-details[open]>summary{margin-bottom:10px}
</style>
@endpush
