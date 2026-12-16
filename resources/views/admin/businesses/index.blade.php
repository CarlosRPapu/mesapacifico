@extends('layouts.admin')
@section('title','Negocios')
@section('content')
@php
    $cycleLabels = ['pilot' => 'Piloto', 'monthly' => 'Mensual', 'quarterly' => 'Trimestral', 'semiannual' => 'Semestral'];
    $eventLabels = [
        'created' => 'Creación',
        'plan_renewed' => 'Renovación',
        'plan_changed' => 'Cambio de plan',
        'suspended' => 'Suspensión',
        'activated' => 'Activación',
        'impersonation' => 'Impersonación',
        'owner_access_reset' => 'Acceso del dueño',
        'whatsapp_test' => 'Prueba de WhatsApp',
        'webhook_resync' => 'Resincronización de webhook',
        'error' => 'Error',
    ];
@endphp
<div class="admin-section-head">
    <div>
        <div class="eyebrow">Panel root</div>
        <h1 class="page-title">Negocios</h1>
    </div>
    <a class="btn btn-primary" href="{{ route('admin.businesses.create') }}">Crear negocio</a>
</div>

@if(session('business_url') || session('owner_pin') || session('whatsapp_qr'))
    <div class="card success-panel">
        <h2 class="section-title">Negocio listo {{ session('business_name') ? '· '.session('business_name') : '' }}</h2>
        @if(session('business_url'))
            <div class="url-box">
                <code>{{ session('business_url') }}</code>
                <button class="copy-btn" type="button" data-copy="{{ session('business_url') }}">Copiar</button>
                <a class="btn btn-secondary" href="{{ session('business_url') }}" target="_blank" rel="noopener">Abrir</a>
            </div>
        @endif
        @if(session('owner_pin'))
            <p class="small muted" style="margin:6px 0 0">PIN inicial del dueño: <strong>{{ session('owner_pin') }}</strong></p>
        @endif
        @if(session('whatsapp_qr'))
            <div class="divider"></div>
            <p class="small muted">Escanea el QR para vincular el WhatsApp del restaurante.</p>
            <img
                src="{{ str_starts_with(session('whatsapp_qr'), 'data:') ? session('whatsapp_qr') : 'data:image/png;base64,'.session('whatsapp_qr') }}"
                alt="QR de vinculación de WhatsApp"
                style="width:200px;height:200px;background:#fff;padding:10px;border-radius:12px"
            >
        @endif
    </div>
    <div class="spacer"></div>
@endif

@if($businesses->isEmpty())
    <div class="card empty">Aún no hay negocios. Crea el primero.</div>
@else
    <div class="biz-grid">
        @foreach($businesses as $business)
            @php
                $restaurant = $business->restaurant;
                $reviewUrl = $business->reviewUrl();
                $publicUrl = $business->publicUrl();
                $suspended = $restaurant?->service_status === 'suspended';
            @endphp
            <article class="biz-card">
                <div class="biz-card-head">
                    <div class="biz-card-title">
                        <div class="eyebrow">{{ $restaurant ? 'Restaurante' : 'Negocio general' }}</div>
                        <h2>{{ $business->name }}</h2>
                        <div class="biz-slug">{{ $business->slug }}</div>
                    </div>
                    <div class="biz-card-tools">
                        <span class="review-badge {{ $reviewUrl ? 'on' : '' }}">{{ $reviewUrl ? 'Reseñas activas' : 'Sin reseñas' }}</span>
                        @if($restaurant)
                            <form method="post" action="{{ route('admin.tenants.impersonate', $restaurant) }}">
                                @csrf
                                <button class="btn btn-primary" type="submit">Entrar como dueño</button>
                            </form>
                        @endif
                    </div>
                </div>

                @if($publicUrl)
                    <div class="url-box">
                        <code>{{ $publicUrl }}</code>
                        <button class="copy-btn" type="button" data-copy="{{ $publicUrl }}">Copiar</button>
                        <a class="btn btn-secondary" href="{{ $publicUrl }}" target="_blank" rel="noopener">Abrir</a>
                    </div>
                @else
                    <p class="small muted" style="margin:6px 0">Sin URL pública todavía.</p>
                @endif

                <dl class="biz-meta">
                    @if($restaurant)
                        <div>Plan: <strong>{{ $restaurant->plan?->name ?? 'Sin plan' }}</strong></div>
                        <div>Ciclo: <strong>{{ $cycleLabels[$restaurant->billing_cycle] ?? ($restaurant->billing_cycle ?? '—') }}</strong></div>
                        <div>Vence: <strong>{{ $restaurant->expires_at?->format('d/m/Y') ?? '—' }}</strong></div>
                        <div>Pedidos hoy: <strong>{{ $business->today_orders_count }}</strong></div>
                        <div>Estado: <strong>{{ $restaurant->serviceStatusLabel() }}</strong> · {{ $restaurant->status === 'open' ? 'Abierto' : 'Cerrado' }}</div>
                        <div>WhatsApp: <strong>{{ $restaurant->whatsappConnectionLabel() }}</strong></div>
                    @else
                        <div>Tipo: <strong>Negocio general</strong></div>
                        <div>Reseñas: <strong>{{ $reviewUrl ? 'Configuradas' : 'No configuradas' }}</strong></div>
                    @endif
                </dl>

                <div class="biz-card-foot">
                    <details
                        class="biz-menu"
                        data-business-menu
                        data-name="{{ $business->name }}"
                        data-review-url="{{ $reviewUrl }}"
                        data-phone="{{ $restaurant?->phone }}"
                        data-whatsapp="{{ $restaurant?->whatsapp }}"
                        data-edit-url="{{ route('admin.businesses.update', $business) }}"
                        data-delete-url="{{ route('admin.businesses.destroy', $business) }}"
                        data-owner-email="{{ $business->owner?->email }}"
                        data-owner-url="{{ route('admin.businesses.owner', $business) }}"
                        data-activity-target="#activity-{{ $business->id }}"
                        data-business-id="{{ $business->id }}"
                        @if($restaurant)
                            data-restaurant-id="{{ $restaurant->id }}"
                            data-is-restaurant="1"
                            data-suspended="{{ $suspended ? '1' : '0' }}"
                            data-renew-url="{{ route('admin.tenants.renew', $restaurant) }}"
                            data-plan-url="{{ route('admin.tenants.plan', $restaurant) }}"
                            data-suspend-url="{{ route('admin.tenants.suspend', $restaurant) }}"
                            data-activate-url="{{ route('admin.tenants.activate', $restaurant) }}"
                            data-qr-url="{{ route('admin.tenants.whatsapp.qr', $restaurant) }}"
                            data-reconnect-url="{{ route('admin.tenants.whatsapp.reconnect', $restaurant) }}"
                            data-test-url="{{ route('admin.tenants.whatsapp.test', $restaurant) }}"
                            data-webhook-url="{{ route('admin.tenants.whatsapp.webhook', $restaurant) }}"
                            data-plan-slug="{{ $restaurant->plan?->slug }}"
                            data-cycle="{{ $restaurant->billing_cycle }}"
                            data-expires="{{ $restaurant->expires_at?->format('Y-m-d') }}"
                        @else
                            data-is-restaurant="0"
                        @endif
                    >
                        <summary class="btn btn-secondary biz-menu-toggle">Acciones</summary>
                        <div class="biz-menu-panel">
                            @if($restaurant)
                                <button type="button" data-action="renew">Renovar suscripción</button>
                                <button type="button" data-action="plan">Cambiar plan y vencimiento</button>
                                <button type="button" data-action="whatsapp">Gestionar WhatsApp</button>
                            @endif
                            @if($business->owner)
                                <button type="button" data-action="owner">Restablecer acceso del dueño</button>
                            @endif
                            <button type="button" data-action="activity">Historial de actividad</button>
                            <button type="button" data-action="edit">Editar datos y reseñas</button>
                            @if($restaurant)
                                <button type="button" data-action="status">{{ $suspended ? 'Reactivar negocio' : 'Suspender negocio' }}</button>
                            @endif
                            <button type="button" class="danger" data-action="delete">Eliminar negocio</button>
                        </div>
                    </details>
                </div>
            </article>

            <template id="activity-{{ $business->id }}">
                <div class="small muted">Creado el {{ $business->created_at?->format('d/m/Y H:i') }}</div>
                <div class="list" style="margin-top:10px">
                    @forelse($business->recent_events as $event)
                        <div class="list-item" style="align-items:flex-start">
                            <div style="min-width:0">
                                <strong>{{ $eventLabels[$event->type] ?? ucfirst($event->type) }}</strong>
                                <div class="small muted" style="overflow-wrap:anywhere">{{ $event->description }}</div>
                            </div>
                            <span class="small muted" style="white-space:nowrap">{{ $event->created_at?->format('d/m H:i') }}</span>
                        </div>
                    @empty
                        <div class="small muted">Sin actividad registrada todavía.</div>
                    @endforelse
                </div>
            </template>
        @endforeach
    </div>
@endif

<dialog class="modal" id="renewDialog" aria-labelledby="renewTitle">
    <div class="modal-head">
        <h2 class="section-title" id="renewTitle">Renovar suscripción</h2>
        <button class="modal-x" type="button" data-close aria-label="Cerrar">×</button>
    </div>
    <p class="small muted">El cambio se aplica de inmediato: extiende el vencimiento del negocio según el ciclo.</p>
    <div class="quick-renew">
        @foreach(['monthly' => '1 mes', 'quarterly' => 'Trimestre', 'semiannual' => 'Semestre'] as $cycle => $label)
            <form method="post" class="quick-renew-form" action="{{ old('form_id') === 'renew' && old('restaurant_id') ? route('admin.tenants.renew', old('restaurant_id')) : '' }}">
                @csrf
                <input type="hidden" name="form_id" value="renew">
                <input type="hidden" name="restaurant_id" value="{{ old('form_id') === 'renew' ? old('restaurant_id') : '' }}">
                <input type="hidden" name="cycle" value="{{ $cycle }}">
                <button class="btn btn-secondary" type="submit">{{ $label }}</button>
            </form>
        @endforeach
    </div>
    @include('partials.field-error', ['field' => 'cycle'])
</dialog>

<dialog class="modal" id="planDialog" aria-labelledby="planTitle">
    <div class="modal-head">
        <h2 class="section-title" id="planTitle">Cambiar plan y vencimiento</h2>
        <button class="modal-x" type="button" data-close aria-label="Cerrar">×</button>
    </div>
    <p class="small muted">El plan, el ciclo y la fecha de vencimiento se aplican de inmediato al negocio.</p>
    <form method="post" id="planForm" class="form-grid" novalidate action="{{ old('form_id') === 'plan' && old('restaurant_id') ? route('admin.tenants.plan', old('restaurant_id')) : '' }}">
        @csrf
        <input type="hidden" name="form_id" value="plan">
        <input type="hidden" name="restaurant_id" value="{{ old('form_id') === 'plan' ? old('restaurant_id') : '' }}">
        <div class="grid" style="grid-template-columns:1fr 1fr">
            <label>
                <span class="label">Plan</span>
                <select class="select @error('plan_slug') is-invalid @enderror" name="plan_slug" id="planSelect" @error('plan_slug') aria-describedby="plan_slug-error" @enderror>
                    @foreach($plans as $plan)
                        <option value="{{ $plan->slug }}" @selected(old('plan_slug') === $plan->slug)>{{ $plan->name }}</option>
                    @endforeach
                </select>
                @include('partials.field-error', ['field' => 'plan_slug'])
            </label>
            <label>
                <span class="label">Ciclo</span>
                <select class="select @error('billing_cycle') is-invalid @enderror" name="billing_cycle" id="planCycle" @error('billing_cycle') aria-describedby="billing_cycle-error" @enderror>
                    @foreach($cycleLabels as $value => $label)
                        <option value="{{ $value }}" @selected(old('billing_cycle') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                @include('partials.field-error', ['field' => 'billing_cycle'])
            </label>
        </div>
        <label>
            <span class="label">Vence</span>
            <input class="input @error('expires_at') is-invalid @enderror" type="date" name="expires_at" id="planExpires" value="{{ old('expires_at') }}" @error('expires_at') aria-describedby="expires_at-error" @enderror>
            @include('partials.field-error', ['field' => 'expires_at'])
        </label>
        <button class="btn btn-primary" type="submit">Guardar plan y vencimiento</button>
    </form>
</dialog>

<dialog class="modal" id="whatsappDialog" aria-labelledby="whatsappTitle">
    <div class="modal-head">
        <h2 class="section-title" id="whatsappTitle">Gestionar WhatsApp</h2>
        <button class="modal-x" type="button" data-close aria-label="Cerrar">×</button>
    </div>
    <p class="small muted">Prueba la conexión, resincroniza el webhook, genera un QR o reconecta la instancia.</p>
    <form method="post" id="whatsappTestForm" class="form-grid" novalidate action="{{ old('form_id') === 'whatsapp' && old('restaurant_id') ? route('admin.tenants.whatsapp.test', old('restaurant_id')) : '' }}">
        @csrf
        <input type="hidden" name="form_id" value="whatsapp">
        <input type="hidden" name="restaurant_id" value="{{ old('form_id') === 'whatsapp' ? old('restaurant_id') : '' }}">
        <label>
            <span class="label">Número para la prueba (opcional)</span>
            <input class="input @error('to') is-invalid @enderror" name="to" id="whatsappTo" placeholder="Ej. 573001234567" value="{{ old('to') }}" @error('to') aria-describedby="to-error" @enderror>
            @include('partials.field-error', ['field' => 'to'])
        </label>
        <button class="btn btn-secondary" type="submit">Probar conexión / enviar mensaje</button>
    </form>
    <div class="divider"></div>
    <div class="quick-renew">
        <form method="post" id="webhookForm">
            @csrf
            <button class="btn btn-secondary" type="submit">Resincronizar webhook</button>
        </form>
        <form method="post" id="qrForm">
            @csrf
            <button class="btn btn-secondary" type="submit">Ver / generar QR</button>
        </form>
        <form method="post" id="reconnectForm">
            @csrf
            <button class="btn btn-primary" type="submit">Reconectar</button>
        </form>
    </div>
</dialog>

<dialog class="modal" id="ownerDialog" aria-labelledby="ownerTitle">
    <div class="modal-head">
        <h2 class="section-title" id="ownerTitle">Restablecer acceso del dueño</h2>
        <button class="modal-x" type="button" data-close aria-label="Cerrar">×</button>
    </div>
    <p class="small muted">Actualiza el correo del propietario o asigna una contraseña/PIN temporal. El cambio aplica de inmediato.</p>
    <form method="post" id="ownerForm" class="form-grid" novalidate action="{{ old('form_id') === 'owner' && old('business_id') ? route('admin.businesses.owner', old('business_id')) : '' }}">
        @csrf
        <input type="hidden" name="form_id" value="owner">
        <input type="hidden" name="business_id" value="{{ old('form_id') === 'owner' ? old('business_id') : '' }}">
        <label>
            <span class="label">Correo del propietario</span>
            <input class="input @error('email') is-invalid @enderror" type="email" name="email" id="ownerEmail" value="{{ old('email') }}" required @error('email') aria-describedby="email-error" @enderror>
            @include('partials.field-error', ['field' => 'email'])
        </label>
        <label>
            <span class="label">Nueva contraseña (opcional)</span>
            <input class="input @error('password') is-invalid @enderror" type="password" name="password" placeholder="Mínimo 8 caracteres" @error('password') aria-describedby="password-error" @enderror>
            @include('partials.field-error', ['field' => 'password'])
        </label>
        <label>
            <span class="label">PIN temporal (opcional)</span>
            <input class="input @error('pin') is-invalid @enderror" name="pin" inputmode="numeric" maxlength="4" placeholder="4 dígitos" value="{{ old('pin') }}" @error('pin') aria-describedby="pin-error" @enderror>
            @include('partials.field-error', ['field' => 'pin'])
        </label>
        <button class="btn btn-primary" type="submit">Actualizar acceso</button>
    </form>
</dialog>

<dialog class="modal" id="activityDialog" aria-labelledby="activityTitle">
    <div class="modal-head">
        <h2 class="section-title" id="activityTitle">Historial de actividad</h2>
        <button class="modal-x" type="button" data-close aria-label="Cerrar">×</button>
    </div>
    <div id="activityBody"></div>
</dialog>

<dialog class="modal" id="editDialog" aria-labelledby="editTitle">
    <div class="modal-head">
        <h2 class="section-title" id="editTitle">Editar negocio</h2>
        <button class="modal-x" type="button" data-close aria-label="Cerrar">×</button>
    </div>
    <form method="post" id="editForm" class="form-grid" novalidate action="{{ old('form_id') === 'edit' && old('business_id') ? route('admin.businesses.update', old('business_id')) : '' }}">
        @csrf
        @method('PUT')
        <input type="hidden" name="form_id" value="edit">
        <input type="hidden" name="business_id" value="{{ old('form_id') === 'edit' ? old('business_id') : '' }}">
        <label>
            <span class="label">Nombre</span>
            <input class="input @error('name') is-invalid @enderror" name="name" id="editName" value="{{ old('name') }}" required @error('name') aria-describedby="name-error" @enderror>
            @include('partials.field-error', ['field' => 'name'])
        </label>
        <label>
            <span class="label">Enlace de reseñas de Google (opcional)</span>
            <input class="input @error('google_review_url') is-invalid @enderror" type="url" name="google_review_url" id="editReview" placeholder="https://g.page/r/..." value="{{ old('google_review_url') }}" @error('google_review_url') aria-describedby="google_review_url-error" @enderror>
            @include('partials.field-error', ['field' => 'google_review_url'])
        </label>
        <div class="grid" id="editContactFields" style="grid-template-columns:1fr 1fr">
            <label>
                <span class="label">Teléfono</span>
                <input class="input @error('phone') is-invalid @enderror" name="phone" id="editPhone" value="{{ old('phone') }}" @error('phone') aria-describedby="phone-error" @enderror>
                @include('partials.field-error', ['field' => 'phone'])
            </label>
            <label>
                <span class="label">WhatsApp</span>
                <input class="input @error('whatsapp') is-invalid @enderror" name="whatsapp" id="editWhatsapp" value="{{ old('whatsapp') }}" @error('whatsapp') aria-describedby="whatsapp-error" @enderror>
                @include('partials.field-error', ['field' => 'whatsapp'])
            </label>
        </div>
        <button class="btn btn-primary" type="submit">Guardar cambios</button>
    </form>
</dialog>

<dialog class="modal" id="statusDialog" aria-labelledby="statusTitle">
    <div class="modal-head">
        <h2 class="section-title" id="statusTitle">Cambiar estado</h2>
        <button class="modal-x" type="button" data-close aria-label="Cerrar">×</button>
    </div>
    <p class="small muted" id="statusWarning"></p>
    <form method="post" id="statusForm" class="inline">
        @csrf
        <button class="btn btn-primary" type="submit" id="statusConfirm">Confirmar</button>
    </form>
</dialog>

<dialog class="modal" id="deleteDialog" aria-labelledby="deleteTitle">
    <div class="modal-head">
        <h2 class="section-title" id="deleteTitle" style="color:#ffb9bc">Eliminar negocio</h2>
        <button class="modal-x" type="button" data-close aria-label="Cerrar">×</button>
    </div>
    <div class="errors" style="margin-bottom:12px">
        Esta acción es destructiva e irreversible. Se eliminarán el negocio, sus usuarios, menú, pedidos y configuración.
    </div>
    <p class="small muted">Negocio: <strong id="deleteName"></strong></p>
    <form method="post" id="deleteForm" class="form-grid" novalidate action="{{ old('form_id') === 'delete' && old('business_id') ? route('admin.businesses.destroy', old('business_id')) : '' }}">
        @csrf
        @method('DELETE')
        <input type="hidden" name="form_id" value="delete">
        <input type="hidden" name="business_id" value="{{ old('form_id') === 'delete' ? old('business_id') : '' }}">
        <label>
            <span class="label">Escribe <strong>ELIMINAR</strong> para confirmar</span>
            <input class="input @error('confirm') is-invalid @enderror" name="confirm" id="deleteConfirm" autocomplete="off" placeholder="ELIMINAR" value="{{ old('confirm') }}" @error('confirm') aria-describedby="confirm-error" @enderror>
            @include('partials.field-error', ['field' => 'confirm'])
        </label>
        <button class="btn btn-danger" type="submit" id="deleteSubmit" disabled>Eliminar definitivamente</button>
    </form>
</dialog>
@endsection

@push('scripts')
<script>
(() => {
    const dialogs = {
        renew: document.getElementById('renewDialog'),
        plan: document.getElementById('planDialog'),
        whatsapp: document.getElementById('whatsappDialog'),
        owner: document.getElementById('ownerDialog'),
        activity: document.getElementById('activityDialog'),
        edit: document.getElementById('editDialog'),
        status: document.getElementById('statusDialog'),
        delete: document.getElementById('deleteDialog'),
    };

    const openDialog = (dialog) => {
        if (dialog && !dialog.open) dialog.showModal();
    };

    const setAction = (form, url) => {
        if (form && url) form.action = url;
    };

    const setHidden = (form, name, value) => {
        if (!form) return;
        const input = form.querySelector('input[name="' + name + '"]');
        if (input) input.value = value == null ? '' : String(value);
    };

    const setHiddenAll = (selector, name, value) => {
        document.querySelectorAll(selector).forEach((form) => setHidden(form, name, value));
    };

    document.addEventListener('click', (event) => {
        const close = event.target.closest('[data-close]');
        if (close) {
            const dialog = close.closest('dialog');
            if (dialog) dialog.close();
            return;
        }

        const trigger = event.target.closest('[data-action]');
        if (!trigger) return;

        const menu = trigger.closest('[data-business-menu]');
        if (!menu) return;

        const data = menu.dataset;
        menu.open = false;
        const action = trigger.dataset.action;

        if (action === 'renew') {
            document.querySelectorAll('.quick-renew-form').forEach((form) => {
                setAction(form, data.renewUrl);
                setHidden(form, 'restaurant_id', data.restaurantId);
            });
            openDialog(dialogs.renew);
            return;
        }

        if (action === 'plan') {
            setAction(document.getElementById('planForm'), data.planUrl);
            setHidden(document.getElementById('planForm'), 'restaurant_id', data.restaurantId);
            document.getElementById('planSelect').value = data.planSlug || '';
            document.getElementById('planCycle').value = data.cycle || 'monthly';
            document.getElementById('planExpires').value = data.expires || '';
            openDialog(dialogs.plan);
            return;
        }

        if (action === 'whatsapp') {
            setAction(document.getElementById('whatsappTestForm'), data.testUrl);
            setHidden(document.getElementById('whatsappTestForm'), 'restaurant_id', data.restaurantId);
            setAction(document.getElementById('webhookForm'), data.webhookUrl);
            setAction(document.getElementById('qrForm'), data.qrUrl);
            setAction(document.getElementById('reconnectForm'), data.reconnectUrl);
            document.getElementById('whatsappTo').value = data.whatsapp || data.phone || '';
            openDialog(dialogs.whatsapp);
            return;
        }

        if (action === 'owner') {
            setAction(document.getElementById('ownerForm'), data.ownerUrl);
            setHidden(document.getElementById('ownerForm'), 'business_id', data.businessId);
            document.getElementById('ownerEmail').value = data.ownerEmail || '';
            const ownerForm = document.getElementById('ownerForm');
            const ownerPassword = ownerForm?.querySelector('input[name="password"]');
            const ownerPin = ownerForm?.querySelector('input[name="pin"]');
            if (ownerPassword) ownerPassword.value = '';
            if (ownerPin) ownerPin.value = '';
            openDialog(dialogs.owner);
            return;
        }

        if (action === 'activity') {
            const template = document.querySelector(data.activityTarget);
            const body = document.getElementById('activityBody');
            const title = document.getElementById('activityTitle');
            if (template && body) {
                body.innerHTML = template.innerHTML;
                if (title) title.textContent = 'Historial · ' + (data.name || 'Negocio');
                openDialog(dialogs.activity);
            }
            return;
        }

        if (action === 'edit') {
            setAction(document.getElementById('editForm'), data.editUrl);
            setHidden(document.getElementById('editForm'), 'business_id', data.businessId);
            document.getElementById('editName').value = data.name || '';
            document.getElementById('editReview').value = data.reviewUrl || '';
            document.getElementById('editPhone').value = data.phone || '';
            document.getElementById('editWhatsapp').value = data.whatsapp || '';
            document.getElementById('editContactFields').classList.toggle('hidden', data.isRestaurant !== '1');
            openDialog(dialogs.edit);
            return;
        }

        if (action === 'status') {
            const suspending = data.suspended !== '1';
            setAction(document.getElementById('statusForm'), suspending ? data.suspendUrl : data.activateUrl);
            document.getElementById('statusTitle').textContent = suspending ? 'Suspender negocio' : 'Reactivar negocio';
            document.getElementById('statusWarning').textContent = suspending
                ? 'El negocio dejará de recibir pedidos de inmediato. Los datos históricos se conservan.'
                : 'El negocio volverá a recibir pedidos de inmediato.';
            document.getElementById('statusConfirm').textContent = suspending ? 'Sí, suspender' : 'Sí, reactivar';
            document.getElementById('statusConfirm').className = suspending ? 'btn btn-danger' : 'btn btn-primary';
            openDialog(dialogs.status);
            return;
        }

        if (action === 'delete') {
            setAction(document.getElementById('deleteForm'), data.deleteUrl);
            setHidden(document.getElementById('deleteForm'), 'business_id', data.businessId);
            document.getElementById('deleteName').textContent = data.name || '';
            const input = document.getElementById('deleteConfirm');
            const submit = document.getElementById('deleteSubmit');
            input.value = '';
            submit.disabled = true;
            openDialog(dialogs.delete);
        }
    });

    const confirmInput = document.getElementById('deleteConfirm');
    if (confirmInput) {
        confirmInput.addEventListener('input', () => {
            const enabled = confirmInput.value.trim().toUpperCase() === 'ELIMINAR';
            document.getElementById('deleteSubmit').disabled = !enabled;
        });
    }
})();
</script>
@endpush
