@extends('layouts.app')

@section('title', 'Más')

@section('content')
    @php
        $submitted = old('form_id');
        $supportWhatsapp = preg_replace('/\D+/', '', (string) config('services.whatsapp.sales_whatsapp', '573000000000')) ?? '';
        $supportWhatsappAvailable = $supportWhatsapp !== '' && $supportWhatsapp !== '573000000000';
        $supportWhatsappUrl = $supportWhatsappAvailable
            ? 'https://wa.me/'.$supportWhatsapp.'?text='.rawurlencode('Hola Mesa Pacífico, necesito ayuda con el panel del restaurante.')
            : null;
    @endphp
    <div class="topbar">
        <div>
            <div class="eyebrow">Configuración</div>
            <h1 class="page-title">Más</h1>
        </div>
    </div>

    <div class="install-banner">
        <div class="install-copy">
            <strong>Instala la aplicación</strong>
            <p class="small muted">Ábrela desde un icono.</p>
        </div>
        <button class="btn btn-primary install-action" type="button" data-install-app onclick="installRestaurantApp()" aria-label="Instalar aplicación del restaurante">
            Instalar
        </button>
    </div>

    @if(auth()->user()->hasRole('owner'))
        <div class="card" style="margin-bottom:12px">
            <div class="inline" style="justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
                <div>
                    <strong>Combos y promociones</strong>
                    <div class="small muted">Revisa combos generados por IA, ajusta precios/descuentos y administra promociones.</div>
                </div>
                <div class="inline" style="flex-wrap:wrap">
                    <a class="btn btn-primary" href="{{ route('restaurant.combos') }}">Combos</a>
                    <a class="btn btn-secondary" href="{{ route('restaurant.promotions') }}">Promociones</a>
                </div>
            </div>
        </div>
    @endif

    @if(auth()->user()->hasRole('owner') && $r)
        @php($cf = $submitted === 'commands')
        @php($flowMode = $cf ? old('order_flow_mode', $r->orderFlowMode()) : $r->orderFlowMode())
        @php($outputMode = $cf ? old('command_output_mode', $r->commandOutputMode()) : $r->commandOutputMode())
        @php($paperWidth = $cf ? old('ticket_paper_width', $r->ticketPaperWidth()) : $r->ticketPaperWidth())
        @php($showPrices = $cf ? (bool) old('show_prices_on_ticket', $r->showPricesOnTicket()) : $r->showPricesOnTicket())
        <details class="card" id="comandas" @if($cf) open @endif style="margin-bottom:12px">
            <summary style="cursor:pointer;font-weight:800">Comandas de mesa (QR/NFC), cocina e impresión</summary>
            <div class="spacer"></div>
            <div class="small muted">
                Define cómo se procesan las rondas de mesa y cómo se entregan a cocina. Puedes trabajar solo con la pantalla KDS, imprimir tickets desde el navegador o combinar ambos.
            </div>
            <div class="spacer"></div>
            <div class="inline" style="margin-bottom:12px">
                <a class="btn btn-primary" href="{{ route('restaurant.kds.index') }}">Abrir pantalla de cocina</a>
                <span class="small muted">También puedes abrirla desde Pedidos.</span>
            </div>
            <form class="form-grid" method="post" action="{{ route('restaurant.commands.update') }}" novalidate>
                @csrf
                @method('PUT')
                <input type="hidden" name="form_id" value="commands">
                <div class="m-grid two">
                    <label class="m-field">
                        <span class="label">Flujo de comandas</span>
                        <select class="select @if($cf && $errors->has('order_flow_mode')) is-invalid @endif" name="order_flow_mode">
                            <option value="direct_to_kitchen" @selected($flowMode === 'direct_to_kitchen')>Entrada directa a cocina</option>
                            <option value="require_confirmation" @selected($flowMode === 'require_confirmation')>Requiere aceptar en caja/mesero</option>
                        </select>
                        @includeWhen($cf, 'partials.field-error', ['field' => 'order_flow_mode', 'id' => 'commands-order_flow_mode-error'])
                    </label>
                    <label class="m-field">
                        <span class="label">Salida de la comanda</span>
                        <select class="select @if($cf && $errors->has('command_output_mode')) is-invalid @endif" name="command_output_mode">
                            <option value="kds_only" @selected($outputMode === 'kds_only')>Solo pantalla (KDS)</option>
                            <option value="browser_print" @selected($outputMode === 'browser_print')>Impresión desde el navegador</option>
                            <option value="hybrid" @selected($outputMode === 'hybrid')>Pantalla + impresión</option>
                        </select>
                        @includeWhen($cf, 'partials.field-error', ['field' => 'command_output_mode', 'id' => 'commands-command_output_mode-error'])
                    </label>
                </div>
                <div class="m-grid two">
                    <label class="m-field">
                        <span class="label">Ancho de papel del ticket</span>
                        <select class="select @if($cf && $errors->has('ticket_paper_width')) is-invalid @endif" name="ticket_paper_width">
                            <option value="58mm" @selected($paperWidth === '58mm')>58 mm (impresora térmica)</option>
                            <option value="80mm" @selected($paperWidth === '80mm')>80 mm (impresora térmica)</option>
                            <option value="a4" @selected($paperWidth === 'a4')>A4 (hoja normal / pruebas)</option>
                        </select>
                        @includeWhen($cf, 'partials.field-error', ['field' => 'ticket_paper_width', 'id' => 'commands-ticket_paper_width-error'])
                    </label>
                    <label class="m-field" style="align-self:end">
                        <span class="label">Precios en el ticket</span>
                        <span class="inline" style="min-height:44px">
                            <input type="checkbox" name="show_prices_on_ticket" value="1" @checked($showPrices)>
                            <span class="small muted">Mostrar precios en la comanda de cocina (por defecto ocultos)</span>
                        </span>
                        @includeWhen($cf, 'partials.field-error', ['field' => 'show_prices_on_ticket', 'id' => 'commands-show_prices_on_ticket-error'])
                    </label>
                </div>
                <button class="btn btn-primary">Guardar configuración de comandas</button>
            </form>
        </details>
    @endif

    <div class="spacer"></div>

    <div class="list more-panel">
        @include('partials.push-card')

        @if(auth()->user()->hasRole('owner'))
            @php($palettes = \App\Support\RestaurantTheme::palettes())
            @php($activePalette = \App\Support\RestaurantTheme::normalize($submitted === 'appearance' ? old('theme_palette') : ($r?->theme_palette ?? null)))
            <details class="card" id="apariencia" @if($submitted === 'appearance') open @endif>
                <summary style="cursor:pointer;font-weight:800">Apariencia del menú</summary>
                <div class="spacer"></div>

                <div class="small muted">
                    Elige una paleta para tu menú y tu menú de domicilio. Solo el dueño puede cambiar la apariencia; tus clientes la verán automáticamente.
                </div>
                <div class="spacer"></div>

                @if($r)
                    <form class="form-grid" method="post" action="{{ route('restaurant.appearance.update') }}" novalidate>
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="form_id" value="appearance">

                        <div class="palette-grid" role="radiogroup" aria-label="Paleta de color del menú público">
                            @foreach($palettes as $palette)
                                <label class="palette-option {{ $activePalette === $palette['key'] ? 'is-active' : '' }}" data-palette-option>
                                    <input type="radio" name="theme_palette" value="{{ $palette['key'] }}" @checked($activePalette === $palette['key'])>
                                    <span class="palette-preview" aria-hidden="true" style="--p-bg:{{ $palette['preview'][0] }};--p-card:{{ $palette['preview'][1] }};--p-accent:{{ $palette['preview'][2] }};--p-accent-2:{{ $palette['preview'][3] }}">
                                        <span class="palette-preview-bar"></span>
                                        <span class="palette-preview-card"></span>
                                        <span class="palette-preview-dot"></span>
                                    </span>
                                    <span class="palette-copy">
                                        <strong>{{ $palette['label'] }}</strong>
                                        <small>{{ $palette['description'] }}</small>
                                    </span>
                                    <span class="palette-check" aria-hidden="true">✓</span>
                                </label>
                            @endforeach
                        </div>

                        @includeWhen($submitted === 'appearance', 'partials.field-error', ['field' => 'theme_palette', 'id' => 'appearance-theme_palette-error'])

                        <button class="btn btn-primary">Guardar apariencia</button>
                    </form>
                @else
                    <div class="small muted">No hay un restaurante configurado todavía.</div>
                @endif
            </details>

            @push('scripts')
            <script>
            (() => {
                const options = [...document.querySelectorAll('[data-palette-option]')];
                if (!options.length) return;
                const sync = () => {
                    options.forEach(option => {
                        const radio = option.querySelector('input[type="radio"]');
                        option.classList.toggle('is-active', Boolean(radio && radio.checked));
                    });
                };
                options.forEach(option => {
                    const radio = option.querySelector('input[type="radio"]');
                    if (radio) radio.addEventListener('change', sync);
                });
                sync();
            })();
            </script>
            @endpush
        @endif

        <details class="card">
            <summary style="cursor:pointer;font-weight:800">Mi restaurante</summary>
            <div class="spacer"></div>

            <form
                class="form-grid"
                method="post"
                enctype="multipart/form-data"
                action="{{ route('restaurant.profile.update') }}"
                novalidate
            >
                @csrf
                @method('PUT')
                <input type="hidden" name="form_id" value="profile">
                @php($p = $submitted === 'profile')

                <label class="m-field">
                    <span class="label">Nombre del negocio</span>
                    <input
                        class="input @if($p && $errors->has('name')) is-invalid @endif"
                        name="name"
                        value="{{ $p ? old('name', $business->name) : $business->name }}"
                        placeholder="Nombre"
                        required
                        @if($p && $errors->has('name')) aria-describedby="profile-name-error" @endif
                    >
                    @includeWhen($p, 'partials.field-error', ['field' => 'name', 'id' => 'profile-name-error'])
                </label>

                <label class="m-field">
                    <span class="label">Descripción</span>
                    <textarea
                        class="textarea @if($p && $errors->has('description')) is-invalid @endif"
                        name="description"
                        placeholder="Describe tu restaurante"
                        @if($p && $errors->has('description')) aria-describedby="profile-description-error" @endif
                    >{{ $p ? old('description', $r?->description) : $r?->description }}</textarea>
                    @includeWhen($p, 'partials.field-error', ['field' => 'description', 'id' => 'profile-description-error'])
                </label>

                <div class="m-grid two">
                    <label class="m-field">
                        <span class="label">Teléfono</span>
                        <input
                            class="input @if($p && $errors->has('phone')) is-invalid @endif"
                            name="phone"
                            value="{{ $p ? old('phone', $r?->phone) : $r?->phone }}"
                            placeholder="Teléfono"
                            @if($p && $errors->has('phone')) aria-describedby="profile-phone-error" @endif
                        >
                        @includeWhen($p, 'partials.field-error', ['field' => 'phone', 'id' => 'profile-phone-error'])
                    </label>
                    <label class="m-field">
                        <span class="label">WhatsApp</span>
                        <input
                            class="input @if($p && $errors->has('whatsapp')) is-invalid @endif"
                            name="whatsapp"
                            value="{{ $p ? old('whatsapp', $r?->whatsapp) : $r?->whatsapp }}"
                            placeholder="WhatsApp"
                            @if($p && $errors->has('whatsapp')) aria-describedby="profile-whatsapp-error" @endif
                        >
                        @includeWhen($p, 'partials.field-error', ['field' => 'whatsapp', 'id' => 'profile-whatsapp-error'])
                    </label>
                </div>

                <label class="m-field">
                    <span class="label">Dirección</span>
                    <input
                        class="input @if($p && $errors->has('address')) is-invalid @endif"
                        name="address"
                        value="{{ $p ? old('address', $r?->address) : $r?->address }}"
                        placeholder="Dirección"
                        @if($p && $errors->has('address')) aria-describedby="profile-address-error" @endif
                    >
                    @includeWhen($p, 'partials.field-error', ['field' => 'address', 'id' => 'profile-address-error'])
                </label>

                <label class="m-field">
                    <span class="label">Enlace de Google Maps (opcional)</span>
                    <input
                        class="input @if($p && $errors->has('maps_url')) is-invalid @endif"
                        type="url"
                        name="maps_url"
                        value="{{ $p ? old('maps_url', $r?->maps_url) : $r?->maps_url }}"
                        placeholder="https://maps.google.com/..."
                        @if($p && $errors->has('maps_url')) aria-describedby="profile-maps_url-error" @endif
                    >
                    @includeWhen($p, 'partials.field-error', ['field' => 'maps_url', 'id' => 'profile-maps_url-error'])
                </label>

                <div class="m-grid two">
                    <div class="m-field">
                        <span class="label">Latitud del restaurante (opcional)</span>
                        <input
                            class="input @if($p && $errors->has('latitude')) is-invalid @endif"
                            name="latitude"
                            inputmode="decimal"
                            value="{{ $p ? old('latitude', $r?->latitude) : $r?->latitude }}"
                            placeholder="Ej. 4.7110"
                            @if($p && $errors->has('latitude')) aria-describedby="profile-latitude-error" @endif
                        >
                        @includeWhen($p, 'partials.field-error', ['field' => 'latitude', 'id' => 'profile-latitude-error'])
                    </div>
                    <div class="m-field">
                        <span class="label">Longitud del restaurante (opcional)</span>
                        <input
                            class="input @if($p && $errors->has('longitude')) is-invalid @endif"
                            name="longitude"
                            inputmode="decimal"
                            value="{{ $p ? old('longitude', $r?->longitude) : $r?->longitude }}"
                            placeholder="Ej. -74.0721"
                            @if($p && $errors->has('longitude')) aria-describedby="profile-longitude-error" @endif
                        >
                        @includeWhen($p, 'partials.field-error', ['field' => 'longitude', 'id' => 'profile-longitude-error'])
                    </div>
                </div>
                <p class="m-help">
                    Estas coordenadas centran el mapa de domicilio del cliente. Si no las configuras, se usa una ubicación por defecto.
                </p>

                <label class="m-field">
                    <span class="label">Instagram (opcional)</span>
                    <input
                        class="input @if($p && $errors->has('instagram')) is-invalid @endif"
                        name="instagram"
                        value="{{ $p ? old('instagram', $r?->instagram) : $r?->instagram }}"
                        placeholder="@turestaurante"
                        @if($p && $errors->has('instagram')) aria-describedby="profile-instagram-error" @endif
                    >
                    @includeWhen($p, 'partials.field-error', ['field' => 'instagram', 'id' => 'profile-instagram-error'])
                </label>

                <label class="m-field">
                    <span class="label">Estado</span>
                    <select class="select @if($p && $errors->has('status')) is-invalid @endif" name="status" @if($p && $errors->has('status')) aria-describedby="profile-status-error" @endif>
                        <option value="open" @selected(($p ? old('status', $r?->status) : $r?->status) === 'open')>Abierto</option>
                        <option value="closed" @selected(($p ? old('status', $r?->status) : $r?->status) === 'closed')>Cerrado</option>
                    </select>
                    @includeWhen($p, 'partials.field-error', ['field' => 'status', 'id' => 'profile-status-error'])
                </label>

                <div class="m-grid two">
                    <label class="m-field">
                        <span class="label">Logo</span>
                        <input
                            class="input @if($p && $errors->has('logo')) is-invalid @endif"
                            type="file"
                            name="logo"
                            accept="image/*,.heic,.heif,.avif,.tiff,.bmp"
                            @if($p && $errors->has('logo')) aria-describedby="profile-logo-error" @endif
                        >
                        @includeWhen($p, 'partials.field-error', ['field' => 'logo', 'id' => 'profile-logo-error'])
                    </label>

                    <label class="m-field">
                        <span class="label">Portada</span>
                        <input
                            class="input @if($p && $errors->has('cover')) is-invalid @endif"
                            type="file"
                            name="cover"
                            accept="image/*,.heic,.heif,.avif,.tiff,.bmp"
                            @if($p && $errors->has('cover')) aria-describedby="profile-cover-error" @endif
                        >
                        @includeWhen($p, 'partials.field-error', ['field' => 'cover', 'id' => 'profile-cover-error'])
                    </label>
                </div>

                <button class="btn btn-primary">Guardar información</button>
            </form>
        </details>

        <details class="card" @if(in_array($submitted, ['ordersPause', 'schedule'], true)) open @endif>
            <summary style="cursor:pointer;font-weight:800">Pausa y horario de pedidos</summary>
            <div class="spacer"></div>

            @if($r)
                @php($reception=$r->orderReceptionState())
                <div class="inline" style="justify-content:space-between;flex-wrap:wrap;gap:10px">
                    <span class="badge {{ $reception['paused'] ? 'pending' : 'paid' }}">Pedidos: {{ $reception['paused'] ? 'Pausados' : 'Activos' }}</span>
                    <span class="small muted">{{ $reception['label'] }}</span>
                    @if($reception['source'] === 'manual' && $r->ordersPauseReason())
                        <span class="small muted">Motivo: {{ $r->ordersPauseReason() }}</span>
                    @endif
                </div>

                <div class="spacer"></div>

                <form class="form-grid" method="post" action="{{ route('restaurant.orders_pause') }}" novalidate>
                    @csrf
                    @method('PATCH')
                    <input type="hidden" name="form_id" value="ordersPause">
                    <input type="hidden" name="paused" value="{{ $reception['paused'] ? 0 : 1 }}">

                    @unless($reception['paused'])
                        <label class="m-field">
                            <span class="label">Motivo (opcional)</span>
                            <input class="input" name="reason" maxlength="120" value="{{ old('reason') }}" placeholder="Ej. cocina llena">
                        </label>
                    @endunless

                    <button class="btn {{ $reception['paused'] ? 'btn-primary' : 'btn-danger' }}">
                        {{ $reception['paused'] ? 'Reanudar pedidos' : 'Pausar pedidos ahora' }}
                    </button>
                </form>

                <div class="divider"></div>

                <h3 class="section-title">Horario de apertura</h3>
                <div class="small muted">
                    Activa los días que abres y define apertura/cierre. Si un día está desactivado o fuera de la ventana, no se toman pedidos y se avisa a qué hora vuelven a abrir.
                </div>

                <div class="spacer"></div>

                @php($hours = $r->openingHours())
                @php($firstActive = null)
                @foreach($hours as $iso=>$entry)
                    @if($firstActive === null && $entry['enabled'] && $entry['open'] && $entry['close'])
                        @php($firstActive = $entry)
                    @endif
                @endforeach
                <form class="sched-form" method="post" action="{{ route('restaurant.schedule.update') }}" novalidate>
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="form_id" value="schedule">

                    <div class="sched-toolbar">
                        <span class="small muted">Activa los días que abres y ajusta sus horas.</span>
                        <div class="sched-quick-actions">
                            <button
                                type="button"
                                class="btn btn-secondary sched-quick"
                                data-sched-all
                            >{{ $firstActive ? 'Aplicar '.$firstActive['open'].'–'.$firstActive['close'].' a todos' : 'Aplicar a todos' }}</button>
                            <button
                                type="button"
                                class="btn btn-secondary sched-quick"
                                data-sched-weekdays
                                title="Copia el horario del primer día activo a lunes, martes, miércoles, jueves y viernes"
                            >Aplicar Lun–Vie</button>
                        </div>
                    </div>

                    <div class="sched-list">
                        @foreach([1=>'Lunes',2=>'Martes',3=>'Miércoles',4=>'Jueves',5=>'Viernes',6=>'Sábado',7=>'Domingo'] as $iso=>$dayName)
                            @php($entry = $hours[$iso] ?? ['enabled'=>true,'open'=>null,'close'=>null])
                            <div class="sched-row {{ $entry['enabled'] ? 'is-on' : 'is-off' }}" data-sched-row data-sched-day="{{ $iso }}">
                                <label class="sched-day">
                                    <span class="sched-switch">
                                        <input type="hidden" name="opening_hours[{{ $iso }}][enabled]" value="0">
                                        <input type="checkbox" name="opening_hours[{{ $iso }}][enabled]" value="1" @checked($entry['enabled']) data-sched-toggle>
                                        <span class="sched-switch-track" aria-hidden="true"><span class="sched-switch-thumb"></span></span>
                                    </span>
                                    <span class="sched-day-name">{{ $dayName }}</span>
                                </label>

                                <div class="sched-times">
                                    <label class="sched-time">
                                        <span class="sched-time-label">Apertura</span>
                                        <input class="input" type="time" name="opening_hours[{{ $iso }}][open]" value="{{ $entry['open'] }}" aria-label="Apertura {{ $dayName }}">
                                    </label>
                                    <span class="sched-arrow" aria-hidden="true">→</span>
                                    <label class="sched-time">
                                        <span class="sched-time-label">Cierre</span>
                                        <input class="input" type="time" name="opening_hours[{{ $iso }}][close]" value="{{ $entry['close'] }}" aria-label="Cierre {{ $dayName }}">
                                    </label>
                                </div>
                            </div>
                        @endforeach
                    </div>

                    <button class="btn btn-primary">Guardar horario</button>
                </form>

                @push('scripts')
                <script>
                (function () {
                    var form = document.querySelector('.sched-form');
                    if (!form) return;

                    var rows = Array.prototype.slice.call(form.querySelectorAll('[data-sched-row]'));
                    var applyAll = form.querySelector('[data-sched-all]');
                    var applyWeekdays = form.querySelector('[data-sched-weekdays]');

                    function timeFields(row) {
                        return row.querySelectorAll('input[type="time"]');
                    }

                    function isEnabled(row) {
                        var toggle = row.querySelector('[data-sched-toggle]');
                        return !!toggle && toggle.checked;
                    }

                    function rowRange(row) {
                        var inputs = timeFields(row);
                        return {
                            open: inputs[0] ? inputs[0].value : '',
                            close: inputs[1] ? inputs[1].value : ''
                        };
                    }

                    function sync(row) {
                        var on = isEnabled(row);
                        row.classList.toggle('is-on', on);
                        row.classList.toggle('is-off', !on);
                        timeFields(row).forEach(function (input) {
                            input.disabled = !on;
                        });
                    }

                    // El horario de referencia es el del primer día activo con
                    // apertura y cierre definidos (lunes → domingo).
                    function referenceRange() {
                        for (var i = 0; i < rows.length; i++) {
                            var range = rowRange(rows[i]);
                            if (isEnabled(rows[i]) && range.open && range.close) {
                                return range;
                            }
                        }
                        return null;
                    }

                    function updateQuickActions() {
                        var ref = referenceRange();

                        if (applyAll) {
                            applyAll.textContent = ref
                                ? 'Aplicar ' + ref.open + '–' + ref.close + ' a todos'
                                : 'Aplicar a todos';
                            applyAll.disabled = !ref;
                        }

                        if (applyWeekdays) {
                            applyWeekdays.disabled = !ref;
                        }
                    }

                    function applyToRows(ref, predicate) {
                        rows.forEach(function (row) {
                            if (!isEnabled(row) || !predicate(row)) return;

                            var inputs = timeFields(row);
                            if (inputs[0]) inputs[0].value = ref.open;
                            if (inputs[1]) inputs[1].value = ref.close;

                            sync(row);
                        });
                        updateQuickActions();
                    }

                    rows.forEach(function (row) {
                        var toggle = row.querySelector('[data-sched-toggle]');
                        if (toggle) {
                            toggle.addEventListener('change', function () {
                                sync(row);
                                updateQuickActions();
                            });
                        }

                        timeFields(row).forEach(function (input) {
                            input.addEventListener('input', updateQuickActions);
                            input.addEventListener('change', updateQuickActions);
                        });

                        sync(row);
                    });

                    if (applyAll) {
                        applyAll.addEventListener('click', function () {
                            var ref = referenceRange();
                            if (!ref) return;
                            applyToRows(ref, function () { return true; });
                        });
                    }

                    if (applyWeekdays) {
                        applyWeekdays.addEventListener('click', function () {
                            var ref = referenceRange();
                            if (!ref) return;
                            applyToRows(ref, function (row) {
                                var iso = parseInt(row.getAttribute('data-sched-day'), 10);
                                return iso >= 1 && iso <= 5;
                            });
                        });
                    }

                    updateQuickActions();
                })();
                </script>
                @endpush
            @endif
        </details>

        <details class="card" @if(in_array($submitted, ['whatsapp', 'whatsappTest'], true)) open @endif>
            <summary style="cursor:pointer;font-weight:800">WhatsApp automático</summary>
            <div class="spacer"></div>

            <div class="small muted">
                Los mensajes se envían automáticamente del restaurante al cliente:
                confirmación al recibir el pedido y avisos en cada cambio de estado.
            </div>

            @if($r && ! $r->whatsappBotEnabled())
                <div class="spacer"></div>
                <div class="flash" role="status">Bot de WhatsApp con IA: <strong>No incluido en plan</strong>. Puedes seguir usando las notificaciones automáticas de pedidos.</div>
            @endif

            <div class="spacer"></div>

            <?php
                $waConfig = is_array($r?->whatsapp_config ?? null) ? $r->whatsapp_config : [];
                $waProvider = $r?->whatsapp_provider ?: 'evolution';
            ?>

            <form class="form-grid" method="post" action="{{ route('restaurant.whatsapp.update') }}" novalidate>
                @csrf
                @method('PUT')
                <input type="hidden" name="form_id" value="whatsapp">
                @php($w = $submitted === 'whatsapp')

                <label class="m-field">
                    <span class="label">Proveedor</span>
                    <select class="select @if($w && $errors->has('whatsapp_provider')) is-invalid @endif" name="whatsapp_provider" @if($w && $errors->has('whatsapp_provider')) aria-describedby="wa-whatsapp_provider-error" @endif>
                        <option value="evolution" @selected(($w ? old('whatsapp_provider', $waProvider) : $waProvider) === 'evolution')>Evolution API (recomendado)</option>
                        <option value="cloud_api" @selected(($w ? old('whatsapp_provider', $waProvider) : $waProvider) === 'cloud_api')>WhatsApp Cloud API</option>
                        <option value="wa_me" @selected(($w ? old('whatsapp_provider', $waProvider) : $waProvider) === 'wa_me')>wa.me (manual)</option>
                    </select>
                    @includeWhen($w, 'partials.field-error', ['field' => 'whatsapp_provider', 'id' => 'wa-whatsapp_provider-error'])
                </label>

                <label class="m-field">
                    <span class="label">URL de Evolution API</span>
                    <input
                        class="input @if($w && $errors->has('base_url')) is-invalid @endif"
                        name="base_url"
                        value="{{ $w ? old('base_url', $waConfig['base_url'] ?? '') : ($waConfig['base_url'] ?? '') }}"
                        placeholder="https://evolution.midominio.com"
                        @if($w && $errors->has('base_url')) aria-describedby="wa-base_url-error" @endif
                    >
                    @includeWhen($w, 'partials.field-error', ['field' => 'base_url', 'id' => 'wa-base_url-error'])
                </label>

                <label class="m-field">
                    <span class="label">Instancia</span>
                    <input
                        class="input @if($w && $errors->has('instance')) is-invalid @endif"
                        name="instance"
                        value="{{ $w ? old('instance', $waConfig['instance'] ?? '') : ($waConfig['instance'] ?? '') }}"
                        placeholder="Ej. restaurante_1"
                        @if($w && $errors->has('instance')) aria-describedby="wa-instance-error" @endif
                    >
                    @includeWhen($w, 'partials.field-error', ['field' => 'instance', 'id' => 'wa-instance-error'])
                </label>

                <label class="m-field">
                    <span class="label">API key</span>
                    <input
                        class="input @if($w && $errors->has('api_key')) is-invalid @endif"
                        type="password"
                        name="api_key"
                        autocomplete="new-password"
                        placeholder="Dejar en blanco para mantener la actual"
                        @if($w && $errors->has('api_key')) aria-describedby="wa-api_key-error" @endif
                    >
                    @includeWhen($w, 'partials.field-error', ['field' => 'api_key', 'id' => 'wa-api_key-error'])
                </label>

                <div class="time-range">
                    <label class="m-field">
                        <span class="label">Efectivo desde (opcional)</span>
                        <input
                            class="input @if($w && $errors->has('cash_start_time')) is-invalid @endif"
                            type="time"
                            name="cash_start_time"
                            value="{{ $w ? old('cash_start_time', $waConfig['cash_start_time'] ?? '') : ($waConfig['cash_start_time'] ?? '') }}"
                            @if($w && $errors->has('cash_start_time')) aria-describedby="wa-cash_start_time-error" @endif
                        >
                        @includeWhen($w, 'partials.field-error', ['field' => 'cash_start_time', 'id' => 'wa-cash_start_time-error'])
                    </label>
                    <span class="tr-arrow" aria-hidden="true">→</span>
                    <label class="m-field">
                        <span class="label">Efectivo hasta (opcional)</span>
                        <input
                            class="input @if($w && $errors->has('cash_end_time')) is-invalid @endif"
                            type="time"
                            name="cash_end_time"
                            value="{{ $w ? old('cash_end_time', $waConfig['cash_end_time'] ?? '') : ($waConfig['cash_end_time'] ?? '') }}"
                            @if($w && $errors->has('cash_end_time')) aria-describedby="wa-cash_end_time-error" @endif
                        >
                        @includeWhen($w, 'partials.field-error', ['field' => 'cash_end_time', 'id' => 'wa-cash_end_time-error'])
                    </label>
                </div>

                <label class="m-field">
                    <span class="label">Zona horaria (opcional)</span>
                    <input
                        class="input @if($w && $errors->has('timezone')) is-invalid @endif"
                        name="timezone"
                        value="{{ $w ? old('timezone', $waConfig['timezone'] ?? '') : ($waConfig['timezone'] ?? '') }}"
                        placeholder="Ej. America/Bogota"
                        @if($w && $errors->has('timezone')) aria-describedby="wa-timezone-error" @endif
                    >
                    @includeWhen($w, 'partials.field-error', ['field' => 'timezone', 'id' => 'wa-timezone-error'])
                </label>

                <p class="m-help">
                    Dejá ambos horarios vacíos para aceptar efectivo todo el día. Fuera de la franja solo se ofrece transferencia.
                </p>

                <button class="btn btn-primary">Guardar WhatsApp</button>
            </form>

            <div class="divider"></div>

            <form class="form-grid" method="post" action="{{ route('restaurant.whatsapp.test') }}" novalidate>
                @csrf
                <input type="hidden" name="form_id" value="whatsappTest">
                @php($wt = $submitted === 'whatsappTest')

                <label class="m-field">
                    <span class="label">Número de prueba</span>
                    <input
                        class="input @if($wt && $errors->has('to')) is-invalid @endif"
                        name="to"
                        value="{{ $wt ? old('to', $r?->whatsapp ?: $r?->phone) : ($r?->whatsapp ?: $r?->phone) }}"
                        placeholder="Ej. +5491112345678"
                        @if($wt && $errors->has('to')) aria-describedby="wa-test-to-error" @endif
                    >
                    @includeWhen($wt, 'partials.field-error', ['field' => 'to', 'id' => 'wa-test-to-error'])
                </label>

                <button class="btn btn-secondary">Enviar mensaje de prueba</button>
            </form>
        </details>

        <details class="card" @if($submitted === 'paymentMethods') open @endif>
            <summary style="cursor:pointer;font-weight:800">Medios de pago</summary>
            <div class="spacer"></div>

            <div class="small muted">
                Activa los medios que aceptas. Los medios digitales requieren titular y llave o número para mostrarle los datos al cliente en el checkout y por WhatsApp.
            </div>

            <div class="spacer"></div>

            <?php
                $pmService = app(\App\Services\PaymentMethodsService::class);
                $pmCatalog = \App\Services\PaymentMethodsService::CATALOG;
                $pmConfig = $submitted === 'paymentMethods' ? [] : ($r ? $pmService->rawConfig($r) : []);
                $pmOld = old('payment_details', []);
                $pmCheckedOld = old('payment_methods');
                $pmChecked = function (string $key) use ($submitted, $pmConfig, $pmCheckedOld): bool {
                    if ($submitted === 'paymentMethods') {
                        return is_array($pmCheckedOld) && in_array($key, $pmCheckedOld, true);
                    }

                    return (bool) ($pmConfig[$key]['enabled'] ?? false);
                };
                $pmValue = function (string $key, string $field) use ($submitted, $pmConfig, $pmOld): string {
                    if ($submitted === 'paymentMethods') {
                        return (string) old('payment_details.'.$key.'.'.$field, '');
                    }

                    return (string) ($pmConfig[$key][$field] ?? '');
                };
                $pmProofRequired = $submitted === 'paymentMethods'
                    ? (bool) old('payment_proof_required')
                    : (bool) ($r?->paymentProofRequired() ?? false);
            ?>

            <form class="form-grid" method="post" action="{{ route('restaurant.payment_methods.update') }}" novalidate>
                @csrf
                @method('PUT')
                <input type="hidden" name="form_id" value="paymentMethods">

                @foreach($pmCatalog as $pmKey => $pmMeta)
                    <div class="pm-card {{ $pmChecked($pmKey) ? 'is-on' : '' }}" data-pm-card>
                        <label class="pm-head">
                            <span class="pm-title">
                                {{ $pmMeta['label'] }}
                                @unless($pmMeta['digital'])
                                    <span class="small muted">· contra entrega o en mesa</span>
                                @endunless
                            </span>
                            <span class="sw">
                                <input type="checkbox" name="payment_methods[]" value="{{ $pmKey }}" @checked($pmChecked($pmKey)) data-pm-toggle>
                                <span class="sw-track" aria-hidden="true"></span>
                                <span class="sw-thumb" aria-hidden="true"></span>
                            </span>
                        </label>

                        @if($pmMeta['digital'])
                            <div class="pm-details">
                                <label class="m-field">
                                    <span class="label">Titular *</span>
                                    <input class="input @if($submitted === 'paymentMethods' && $errors->has('payment_details.'.$pmKey.'.titular')) is-invalid @endif" name="payment_details[{{ $pmKey }}][titular]" value="{{ $pmValue($pmKey, 'titular') }}" maxlength="120" placeholder="Nombre del titular">
                                    @if($submitted === 'paymentMethods')
                                        <div class="field-error">{{ $errors->first('payment_details.'.$pmKey.'.titular') }}</div>
                                    @endif
                                </label>
                                <label class="m-field">
                                    <span class="label">Entidad / Billetera</span>
                                    <input class="input" name="payment_details[{{ $pmKey }}][entidad]" value="{{ $pmValue($pmKey, 'entidad') }}" maxlength="120" placeholder="{{ $pmMeta['entidad'] ?: 'Banco o billetera' }}">
                                </label>
                                <label class="m-field">
                                    <span class="label">Llave / Alias (opcional)</span>
                                    <input class="input" name="payment_details[{{ $pmKey }}][llave]" value="{{ $pmValue($pmKey, 'llave') }}" maxlength="80" placeholder="Ej. @micuenta o 3001234567">
                                </label>
                                <label class="m-field">
                                    <span class="label">{{ $pmMeta['numero_label'] }} *</span>
                                    <input class="input @if($submitted === 'paymentMethods' && $errors->has('payment_details.'.$pmKey.'.numero')) is-invalid @endif" name="payment_details[{{ $pmKey }}][numero]" value="{{ $pmValue($pmKey, 'numero') }}" maxlength="80" placeholder="Ej. 3001234567 o 123-456789-01">
                                    @if($submitted === 'paymentMethods')
                                        <div class="field-error">{{ $errors->first('payment_details.'.$pmKey.'.numero') }}</div>
                                    @endif
                                </label>
                                <label class="m-field span2">
                                    <span class="label">Instrucción breve (opcional)</span>
                                    <input class="input" name="payment_details[{{ $pmKey }}][instruccion]" value="{{ $pmValue($pmKey, 'instruccion') }}" maxlength="300" placeholder="Ej. Envía el comprobante con tu nombre en la descripción.">
                                </label>
                            </div>
                        @endif
                    </div>
                @endforeach

                <label class="sw-row">
                    <span class="sw">
                        <input type="checkbox" name="payment_proof_required" value="1" @checked($pmProofRequired)>
                        <span class="sw-track" aria-hidden="true"></span>
                        <span class="sw-thumb" aria-hidden="true"></span>
                    </span>
                    <span>Exigir comprobante al pagar con medios digitales
                        <small class="m-help" style="display:block;font-weight:400">Si lo dejas desactivado, adjuntar el comprobante es opcional. Actívalo si validas los pagos manualmente.</small>
                    </span>
                </label>

                @includeWhen($submitted === 'paymentMethods', 'partials.field-error', ['field' => 'payment_methods', 'id' => 'pm-payment_methods-error'])

                <button class="btn btn-primary">Guardar medios de pago</button>
            </form>

            @push('scripts')
            <script>
            (function () {
                document.querySelectorAll('[data-pm-card]').forEach(function (card) {
                    var toggle = card.querySelector('[data-pm-toggle]');
                    if (!toggle) return;
                    var sync = function () { card.classList.toggle('is-on', toggle.checked); };
                    toggle.addEventListener('change', sync);
                    sync();
                });
            })();
            </script>
            @endpush
        </details>

        <details class="card">
            <summary style="cursor:pointer;font-weight:800">Validadores de pago</summary>
            <div class="spacer"></div>

            <div class="small muted">
                Estos números de WhatsApp reciben una alerta cuando se crea un pedido con pago pendiente de validación.
            </div>

            <div class="spacer"></div>

            @forelse($validators as $validator)
                <div class="list-item">
                    <div>
                        <strong>{{ $validator->name ?: $validator->phone }}</strong>
                        <div class="small muted">
                            {{ $validator->phone }} · {{ $validator->active ? 'Activo' : 'Inactivo' }}
                        </div>
                    </div>
                    <div class="inline">
                        <form method="post" action="{{ route('restaurant.payment_validators.update', $validator) }}">
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="active" value="{{ $validator->active ? 0 : 1 }}">
                            <button class="btn btn-secondary">{{ $validator->active ? 'Desactivar' : 'Activar' }}</button>
                        </form>
                        <form method="post" action="{{ route('restaurant.payment_validators.destroy', $validator) }}" onsubmit="return confirm('¿Eliminar este número?')">
                            @csrf
                            @method('DELETE')
                            <button class="btn btn-danger">Eliminar</button>
                        </form>
                    </div>
                </div>
            @empty
                <div class="small muted">Aún no hay números encargados configurados.</div>
            @endforelse

            <div class="divider"></div>

            <form class="form-grid" method="post" action="{{ route('restaurant.payment_validators.store') }}" novalidate>
                @csrf
                <input type="hidden" name="form_id" value="payValidator">
                @php($pv = $submitted === 'payValidator')
                <div class="m-grid two">
                    <label class="m-field">
                        <span class="label">Nombre del encargado (opcional)</span>
                        <input class="input @if($pv && $errors->has('name')) is-invalid @endif" name="name" value="{{ $pv ? old('name') : '' }}" placeholder="Ej. Ana" @if($pv && $errors->has('name')) aria-describedby="pv-name-error" @endif>
                        @includeWhen($pv, 'partials.field-error', ['field' => 'name', 'id' => 'pv-name-error'])
                    </label>
                    <label class="m-field">
                        <span class="label">WhatsApp</span>
                        <input class="input @if($pv && $errors->has('phone')) is-invalid @endif" name="phone" value="{{ $pv ? old('phone') : '' }}" placeholder="Ej. +5491112345678" required @if($pv && $errors->has('phone')) aria-describedby="pv-phone-error" @endif>
                        @includeWhen($pv, 'partials.field-error', ['field' => 'phone', 'id' => 'pv-phone-error'])
                    </label>
                </div>
                <button class="btn btn-primary">Agregar número</button>
            </form>
        </details>

        <details class="card">
            <summary style="cursor:pointer;font-weight:800">Mesas</summary>
            <div class="spacer"></div>

            @if($r)
                @foreach($r->tables as $table)
                    <div class="list-item">
                        <div>
                            <strong>{{ $table->name }}</strong>
                            <div class="small muted">
                                {{ $table->active ? 'Activa' : 'Inactiva' }}
                                @if($table->smartLink)
                                    · NFC listo
                                @endif
                            </div>
                        </div>

                        <div class="inline">
                            @if($table->smartLink)
                                <a
                                    class="btn btn-secondary"
                                    href="{{ route('smart.open', $table->smartLink->code) }}?via=nfc"
                                    target="_blank"
                                    rel="noopener"
                                >
                                    Probar NFC
                                </a>

                                <a
                                    class="btn btn-secondary"
                                    href="{{ route('smart.qr', $table->smartLink->code) }}"
                                    target="_blank"
                                    rel="noopener"
                                >
                                    Ver QR
                                </a>
                            @endif

                            <button
                                type="button"
                                class="btn btn-secondary"
                                data-copy-link
                                data-link="{{ $table->smartLink ? route('smart.open', $table->smartLink->code) : route('order.flow.dine_in.show', $table->token) }}"
                                onclick="navigator.clipboard&&navigator.clipboard.writeText(this.dataset.link)"
                            >
                                Copiar link
                            </button>
                        </div>
                    </div>
                @endforeach
            @else
                <div class="small muted">No hay un restaurante configurado todavía.</div>
            @endif

            <form
                class="inline"
                method="post"
                action="{{ route('restaurant.tables.store') }}"
                style="margin-top:10px;align-items:flex-start"
                novalidate
            >
                @csrf
                <input type="hidden" name="form_id" value="table">
                @php($tb = $submitted === 'table')
                <label class="m-field" style="flex:1 1 200px;min-width:0">
                    <span class="label">Nombre de la mesa</span>
                    <input
                        class="input @if($tb && $errors->has('name')) is-invalid @endif"
                        name="name"
                        value="{{ $tb ? old('name') : '' }}"
                        placeholder="Ej. Mesa 8"
                        required
                        @if($tb && $errors->has('name')) aria-describedby="table-name-error" @endif
                    >
                    @includeWhen($tb, 'partials.field-error', ['field' => 'name', 'id' => 'table-name-error'])
                </label>
                <button class="btn btn-primary">Agregar mesa</button>
            </form>
        </details>

        <details class="card">
            <summary style="cursor:pointer;font-weight:800">Domicilio</summary>
            <div class="spacer"></div>

            @if($r)
                <div class="list-item">
                    <div>
                        <strong>Pedido a domicilio</strong>
                        <div class="small muted">Comparte este enlace con tus clientes.</div>
                    </div>
                    <div class="inline">
                        <a
                            class="btn btn-secondary"
                            href="{{ route('order.flow.delivery.show', $r->id) }}"
                            target="_blank"
                            rel="noopener"
                        >
                            Abrir
                        </a>
                        <button
                            type="button"
                            class="btn btn-secondary"
                            onclick="navigator.clipboard&&navigator.clipboard.writeText('{{ route('order.flow.delivery.show', $r->id) }}')"
                        >
                            Copiar link
                        </button>
                    </div>
                </div>

                <div class="divider"></div>

                <div class="small muted">
                    Configura las zonas de entrega y su tarifa en COP. El cliente elegirá una zona
                    activa en el carrito y el envío se sumará automáticamente al total.
                </div>
                <div class="spacer"></div>

                @forelse($zones as $zone)
                    @php($zoneFormId = 'zoneUpdate-'.$zone->id)
                    @php($zu = $submitted === $zoneFormId)
                    <div class="list-item" style="display:block">
                        <form class="form-grid" method="post" action="{{ route('restaurant.zones.update', $zone) }}" novalidate>
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="form_id" value="{{ $zoneFormId }}">
                            <div class="grid" style="grid-template-columns:repeat(2,minmax(0,1fr))">
                                <div>
                                    <span class="label">Zona</span>
                                    <input class="input @if($zu && $errors->has('name')) is-invalid @endif" name="name" value="{{ $zu ? old('name', $zone->name) : $zone->name }}" placeholder="Ej. Centro" required @if($zu && $errors->has('name')) aria-describedby="zone-name-error-{{ $zone->id }}" @endif>
                                    @includeWhen($zu, 'partials.field-error', ['field' => 'name', 'id' => 'zone-name-error-'.$zone->id])
                                </div>
                                <div>
                                    <span class="label">Tarifa de envío (COP)</span>
                                    <input class="input @if($zu && $errors->has('delivery_fee')) is-invalid @endif" type="number" min="0" step="1" name="delivery_fee" value="{{ $zu ? old('delivery_fee', (float) $zone->delivery_fee) : (float) $zone->delivery_fee }}" required @if($zu && $errors->has('delivery_fee')) aria-describedby="zone-fee-error-{{ $zone->id }}" @endif>
                                    @includeWhen($zu, 'partials.field-error', ['field' => 'delivery_fee', 'id' => 'zone-fee-error-'.$zone->id])
                                </div>
                            </div>
                            <div class="grid" style="grid-template-columns:repeat(2,minmax(0,1fr))">
                                <div>
                                    <span class="label">Tiempo estimado (min)</span>
                                    <input class="input @if($zu && $errors->has('estimated_minutes')) is-invalid @endif" type="number" min="0" max="300" name="estimated_minutes" value="{{ $zu ? old('estimated_minutes', $zone->estimated_minutes) : $zone->estimated_minutes }}" @if($zu && $errors->has('estimated_minutes')) aria-describedby="zone-minutes-error-{{ $zone->id }}" @endif>
                                    @includeWhen($zu, 'partials.field-error', ['field' => 'estimated_minutes', 'id' => 'zone-minutes-error-'.$zone->id])
                                </div>
                                <label class="sw-row" style="margin-top:22px">
                                    <span class="sw">
                                        <input type="hidden" name="active" value="0">
                                        <input type="checkbox" name="active" value="1" @checked($zu ? (bool) old('active', $zone->active) : $zone->active)>
                                        <span class="sw-track" aria-hidden="true"></span>
                                        <span class="sw-thumb" aria-hidden="true"></span>
                                    </span>
                                    <span>Zona activa</span>
                                </label>
                            </div>
                            <div class="inline">
                                <button class="btn btn-secondary">Guardar zona</button>
                                <button class="btn btn-danger" type="submit" form="delete-zone-{{ $zone->id }}">Eliminar</button>
                            </div>
                        </form>
                        <form id="delete-zone-{{ $zone->id }}" method="post" action="{{ route('restaurant.zones.destroy', $zone) }}" onsubmit="return confirm('¿Eliminar esta zona de entrega?')">
                            @csrf
                            @method('DELETE')
                        </form>
                    </div>
                @empty
                    <div class="small muted">Aún no hay zonas de entrega configuradas.</div>
                @endforelse

                <div class="divider"></div>
                <h3 class="section-title">Agregar zona</h3>

                @php($zc = $submitted === 'zoneCreate')
                <form class="form-grid" method="post" action="{{ route('restaurant.zones.store') }}" novalidate>
                    @csrf
                    <input type="hidden" name="form_id" value="zoneCreate">
                    <div class="m-grid two">
                        <label class="m-field">
                            <span class="label">Nombre de la zona</span>
                            <input class="input @if($zc && $errors->has('name')) is-invalid @endif" name="name" value="{{ $zc ? old('name') : '' }}" placeholder="Ej. Centro" required @if($zc && $errors->has('name')) aria-describedby="zone-create-name-error" @endif>
                            @includeWhen($zc, 'partials.field-error', ['field' => 'name', 'id' => 'zone-create-name-error'])
                        </label>
                        <label class="m-field">
                            <span class="label">Tarifa de envío (COP)</span>
                            <input class="input @if($zc && $errors->has('delivery_fee')) is-invalid @endif" type="number" min="0" step="1" name="delivery_fee" value="{{ $zc ? old('delivery_fee') : '' }}" placeholder="Ej. 5000" required @if($zc && $errors->has('delivery_fee')) aria-describedby="zone-create-fee-error" @endif>
                            @includeWhen($zc, 'partials.field-error', ['field' => 'delivery_fee', 'id' => 'zone-create-fee-error'])
                        </label>
                        <label class="m-field">
                            <span class="label">Tiempo estimado (min)</span>
                            <input class="input @if($zc && $errors->has('estimated_minutes')) is-invalid @endif" type="number" min="0" max="300" name="estimated_minutes" value="{{ $zc ? old('estimated_minutes', 30) : 30 }}" placeholder="30" @if($zc && $errors->has('estimated_minutes')) aria-describedby="zone-create-minutes-error" @endif>
                            @includeWhen($zc, 'partials.field-error', ['field' => 'estimated_minutes', 'id' => 'zone-create-minutes-error'])
                        </label>
                        <label class="sw-row" style="margin-top:22px">
                            <span class="sw">
                                <input type="hidden" name="active" value="0">
                                <input type="checkbox" name="active" value="1" checked>
                                <span class="sw-track" aria-hidden="true"></span>
                                <span class="sw-thumb" aria-hidden="true"></span>
                            </span>
                            <span>Zona activa</span>
                        </label>
                    </div>
                    <button class="btn btn-primary">Agregar zona</button>
                </form>
            @else
                <div class="small muted">No hay un restaurante configurado todavía.</div>
            @endif
        </details>

        <details class="card">
            <summary style="cursor:pointer;font-weight:800">Personal</summary>
            <div class="spacer"></div>

            @php($staffRoles = ['cashier' => 'Cajero (caja / pagos)', 'waiter' => 'Mesero', 'kitchen' => 'Cocina', 'delivery' => 'Domiciliario'])

            @if($staff->isNotEmpty())
                <div class="list">
                    @foreach($staff as $person)
                        <div
                            class="list-item staff-row"
                            data-user-menu
                            data-user-id="{{ $person->id }}"
                            data-name="{{ $person->name }}"
                            data-email="{{ $person->email }}"
                            data-role="{{ $person->role }}"
                            data-update-url="{{ route('restaurant.staff.update', $person) }}"
                            data-delete-url="{{ route('restaurant.staff.destroy', $person) }}"
                        >
                            <div class="staff-copy">
                                <strong>{{ $person->name }}</strong>
                                <div class="small muted" style="overflow-wrap:anywhere">{{ $person->email }}</div>
                                <div class="small muted">
                                    {{ $staffRoles[$person->role] ?? ucfirst($person->role) }} · {{ $person->pin_hash ? 'PIN configurado' : 'Sin PIN' }}
                                </div>
                            </div>
                            <div class="staff-tools">
                                <span class="badge {{ $person->active ? 'paid' : 'pending' }}">{{ $person->active ? 'Activo' : 'Inactivo' }}</span>
                                <details class="staff-menu">
                                    <summary class="btn btn-secondary staff-menu-toggle">Acciones</summary>
                                    <div class="staff-menu-panel">
                                        <button type="button" data-staff-action="edit">Editar usuario</button>
                                        <button type="button" class="danger" data-staff-action="delete">Eliminar usuario</button>
                                    </div>
                                </details>
                            </div>
                        </div>
                    @endforeach
                </div>
            @else
                <div class="small muted">Aún no has creado usuarios adicionales.</div>
            @endif

            <div class="divider"></div>

            <details class="staff-create">
                <summary style="cursor:pointer;font-weight:800">Agregar usuario</summary>
                <div class="spacer"></div>

                <form
                    class="form-grid"
                    method="post"
                    action="{{ route('restaurant.staff.store') }}"
                    novalidate
                >
                    @csrf
                    <input type="hidden" name="form_id" value="staffCreate">
                    @php($sc = $submitted === 'staffCreate')

                    <div class="m-grid two">
                        <label class="m-field">
                            <span class="label">Nombre</span>
                            <input class="input @if($sc && $errors->has('name')) is-invalid @endif" name="name" value="{{ $sc ? old('name') : '' }}" placeholder="Nombre" required @if($sc && $errors->has('name')) aria-describedby="sc-name-error" @endif>
                            @includeWhen($sc, 'partials.field-error', ['field' => 'name', 'id' => 'sc-name-error'])
                        </label>
                        <label class="m-field">
                            <span class="label">Correo</span>
                            <input class="input @if($sc && $errors->has('email')) is-invalid @endif" type="email" name="email" value="{{ $sc ? old('email') : '' }}" placeholder="Correo" required @if($sc && $errors->has('email')) aria-describedby="sc-email-error" @endif>
                            @includeWhen($sc, 'partials.field-error', ['field' => 'email', 'id' => 'sc-email-error'])
                        </label>
                    </div>

                    <div class="m-grid two">
                        <label class="m-field">
                            <span class="label">Rol</span>
                            <select class="select @if($sc && $errors->has('role')) is-invalid @endif" name="role" @if($sc && $errors->has('role')) aria-describedby="sc-role-error" @endif>
                                <option value="cashier" @selected(($sc ? old('role') : '') === 'cashier')>Cajero (caja / pagos)</option>
                                <option value="waiter" @selected(($sc ? old('role') : '') === 'waiter')>Mesero</option>
                                <option value="kitchen" @selected(($sc ? old('role') : '') === 'kitchen')>Cocina</option>
                                <option value="delivery" @selected(($sc ? old('role') : '') === 'delivery')>Domiciliario</option>
                            </select>
                            @includeWhen($sc, 'partials.field-error', ['field' => 'role', 'id' => 'sc-role-error'])
                        </label>
                        <label class="m-field">
                            <span class="label">Contraseña inicial</span>
                            <input
                                class="input @if($sc && $errors->has('password')) is-invalid @endif"
                                type="password"
                                name="password"
                                placeholder="Contraseña inicial"
                                required
                                @if($sc && $errors->has('password')) aria-describedby="sc-password-error" @endif
                            >
                            @includeWhen($sc, 'partials.field-error', ['field' => 'password', 'id' => 'sc-password-error'])
                        </label>
                    </div>

                    <label class="m-field">
                        <span class="label">PIN de 4 dígitos</span>
                        <input
                            class="input @if($sc && $errors->has('pin')) is-invalid @endif"
                            name="pin"
                            inputmode="numeric"
                            maxlength="4"
                            placeholder="PIN de 4 dígitos"
                            value="{{ $sc ? old('pin') : '' }}"
                            required
                            @if($sc && $errors->has('pin')) aria-describedby="sc-pin-error" @endif
                        >
                        @includeWhen($sc, 'partials.field-error', ['field' => 'pin', 'id' => 'sc-pin-error'])
                    </label>

                    <button class="btn btn-primary">Crear usuario</button>
                </form>
            </details>
        </details>

        <dialog class="modal" id="staffEditDialog" aria-labelledby="staffEditTitle">
            <div class="modal-head">
                <h2 class="section-title" id="staffEditTitle">Editar usuario</h2>
                <button class="modal-x" type="button" data-staff-close aria-label="Cerrar">×</button>
            </div>
            <form method="post" id="staffEditForm" class="form-grid" novalidate
                  action="{{ $submitted === 'staffUpdate' && old('staff_id') ? route('restaurant.staff.update', old('staff_id')) : '' }}">
                @csrf
                @method('PUT')
                <input type="hidden" name="form_id" value="staffUpdate">
                <input type="hidden" name="staff_id" value="{{ $submitted === 'staffUpdate' ? old('staff_id') : '' }}">
                @php($su = $submitted === 'staffUpdate')

                <div class="m-grid two">
                    <label class="m-field">
                        <span class="label">Nombre</span>
                        <input class="input @if($su && $errors->has('name')) is-invalid @endif" name="name" id="staffEditName" value="{{ $su ? old('name') : '' }}" placeholder="Nombre" required @if($su && $errors->has('name')) aria-describedby="su-name-error" @endif>
                        @includeWhen($su, 'partials.field-error', ['field' => 'name', 'id' => 'su-name-error'])
                    </label>
                    <label class="m-field">
                        <span class="label">Correo</span>
                        <input class="input @if($su && $errors->has('email')) is-invalid @endif" type="email" name="email" id="staffEditEmail" value="{{ $su ? old('email') : '' }}" placeholder="Correo" required @if($su && $errors->has('email')) aria-describedby="su-email-error" @endif>
                        @includeWhen($su, 'partials.field-error', ['field' => 'email', 'id' => 'su-email-error'])
                    </label>
                </div>
                <div class="m-grid two">
                    <label class="m-field">
                        <span class="label">Rol</span>
                        <select class="select @if($su && $errors->has('role')) is-invalid @endif" name="role" id="staffEditRole" @if($su && $errors->has('role')) aria-describedby="su-role-error" @endif>
                            <option value="cashier" @selected(($su ? old('role') : '') === 'cashier')>Cajero (caja / pagos)</option>
                            <option value="waiter" @selected(($su ? old('role') : '') === 'waiter')>Mesero</option>
                            <option value="kitchen" @selected(($su ? old('role') : '') === 'kitchen')>Cocina</option>
                            <option value="delivery" @selected(($su ? old('role') : '') === 'delivery')>Domiciliario</option>
                        </select>
                        @includeWhen($su, 'partials.field-error', ['field' => 'role', 'id' => 'su-role-error'])
                    </label>
                    <label class="m-field">
                        <span class="label">Nuevo PIN (opcional)</span>
                        <input class="input @if($su && $errors->has('pin')) is-invalid @endif" name="pin" id="staffEditPin" inputmode="numeric" maxlength="4" value="{{ $su ? old('pin') : '' }}" placeholder="4 dígitos" @if($su && $errors->has('pin')) aria-describedby="su-pin-error" @endif>
                        @includeWhen($su, 'partials.field-error', ['field' => 'pin', 'id' => 'su-pin-error'])
                    </label>
                </div>
                <label class="m-field">
                    <span class="label">Nueva contraseña (opcional)</span>
                    <input class="input @if($su && $errors->has('password')) is-invalid @endif" type="password" name="password" placeholder="Dejar en blanco para mantener" @if($su && $errors->has('password')) aria-describedby="su-password-error" @endif>
                    @includeWhen($su, 'partials.field-error', ['field' => 'password', 'id' => 'su-password-error'])
                </label>
                <button class="btn btn-primary">Guardar cambios</button>
            </form>
        </dialog>

        <dialog class="modal" id="staffDeleteDialog" aria-labelledby="staffDeleteTitle">
            <div class="modal-head">
                <h2 class="section-title" id="staffDeleteTitle" style="color:#ffb9bc">Eliminar usuario</h2>
                <button class="modal-x" type="button" data-staff-close aria-label="Cerrar">×</button>
            </div>
            <div class="errors" style="margin-bottom:12px">
                Esta acción eliminará el acceso del usuario al panel. No se puede deshacer.
            </div>
            <p class="small muted">Usuario: <strong id="staffDeleteName"></strong></p>
            <form method="post" id="staffDeleteForm" class="form-grid" novalidate
                  action="{{ $submitted === 'staffDelete' && old('staff_id') ? route('restaurant.staff.destroy', old('staff_id')) : '' }}">
                @csrf
                @method('DELETE')
                <input type="hidden" name="form_id" value="staffDelete">
                <input type="hidden" name="staff_id" value="{{ $submitted === 'staffDelete' ? old('staff_id') : '' }}">
                @php($sd = $submitted === 'staffDelete')
                <label>
                    <span class="label">Escribe <strong>ELIMINAR</strong> para confirmar</span>
                    <input class="input @if($sd && $errors->has('confirm')) is-invalid @endif" name="confirm" id="staffDeleteConfirm" autocomplete="off" placeholder="ELIMINAR" value="{{ $sd ? old('confirm') : '' }}" @if($sd && $errors->has('confirm')) aria-describedby="staff-confirm-error" @endif>
                    @includeWhen($sd, 'partials.field-error', ['field' => 'confirm', 'id' => 'staff-confirm-error'])
                </label>
                <button class="btn btn-danger" type="submit" id="staffDeleteSubmit" disabled>Eliminar usuario</button>
            </form>
        </dialog>

        <dialog class="modal support-dialog" id="supportDialog" aria-labelledby="supportDialogTitle">
            <div class="modal-head">
                <div>
                    <div class="eyebrow">Ayuda</div>
                    <h2 class="section-title" id="supportDialogTitle">Soporte</h2>
                </div>
                <button class="modal-x" type="button" data-support-close aria-label="Cerrar">×</button>
            </div>

            <p class="small muted support-intro">Resuelve las dudas más comunes o escríbenos si necesitas acompañamiento.</p>

            <section class="support-guide" aria-labelledby="supportGuideTitle">
                <h3 class="support-subtitle" id="supportGuideTitle">Guía rápida</h3>
                <details class="support-topic">
                    <summary>Pedidos y mesas</summary>
                    <p>En Pedidos crea u abre una mesa, agrega los productos y envía la comanda. Los pedidos a domicilio se gestionan desde la misma sección.</p>
                </details>
                <details class="support-topic">
                    <summary>Cocina y comandas</summary>
                    <p>Las comandas enviadas aparecen en Cocina. Allí se marcan en preparación y listas para avisar al mesero o al domiciliario.</p>
                </details>
                <details class="support-topic">
                    <summary>Cobro y cierre</summary>
                    <p>Desde Pedidos abre el pedido, revisa los productos y registra el pago con los medios configurados. Después deja la mesa libre.</p>
                </details>
                <details class="support-topic">
                    <summary>Notificaciones push</summary>
                    <p>Activa las notificaciones en cada dispositivo desde esta pantalla. Si no aparecen, pulsa «Actualizar estado» y revisa el permiso del navegador.</p>
                </details>
            </section>

            <section class="support-contact" aria-labelledby="supportContactTitle">
                <h3 class="support-subtitle" id="supportContactTitle">¿Necesitas más ayuda?</h3>
                @if($supportWhatsappUrl)
                    <p>Escríbenos por WhatsApp y cuéntanos qué estás intentando hacer.</p>
                    <a class="btn btn-primary btn-block support-whatsapp" href="{{ $supportWhatsappUrl }}" target="_blank" rel="noopener">
                        Escribir por WhatsApp
                    </a>
                @else
                    <p class="support-unavailable" role="status">El contacto por WhatsApp no está disponible en este momento. Intenta nuevamente más tarde o pide ayuda al administrador del negocio.</p>
                @endif
            </section>
        </dialog>

        <div class="list-item">
            <div>
                <a href="{{ route('restaurant.plan') }}"><strong>Mi plan</strong></a>
                <div class="small muted">
                    @if($r && $r->plan)
                        {{ $r->plan->name }}
                        · {{ ucfirst($r->billing_cycle ?? 'mensual') }}
                        @if($r->expires_at) · vence {{ $r->expires_at->format('d/m/Y') }} @endif
                    @elseif($subscription)
                        {{ $subscription->billing_cycle === 'trial' ? 'Prueba' : ucfirst($subscription->billing_cycle) }}
                        · vence {{ $subscription->ends_at->format('d/m/Y') }}
                    @else
                        Sin suscripción registrada
                    @endif
                </div>
            </div>
            <span>›</span>
        </div>

        <button class="list-item list-item-button" type="button" data-support-open aria-haspopup="dialog" aria-controls="supportDialog">
            <div>
                <strong>Soporte</strong>
                <div class="small muted">Guía rápida y contacto de ayuda.</div>
            </div>
            <span>›</span>
        </button>

        <div class="list-item">
            <div>
                <strong>Seguridad</strong>
                <div class="small muted">PIN y acceso del dispositivo.</div>
            </div>
            <span>›</span>
        </div>
    </div>

    <a class="list-item" href="{{ route('account.edit') }}" style="text-decoration:none;color:inherit">
        <div>
            <strong>Mi cuenta</strong>
            <div class="small muted">Cambiar correo y contraseña.</div>
        </div>
        <span>></span>
    </a>

    <div class="spacer"></div>

    <form method="post" action="{{ route('lock') }}">
        @csrf
        <button class="btn btn-secondary btn-block">Bloquear aplicación</button>
    </form>

    <div class="spacer"></div>

    <form method="post" action="{{ route('logout') }}">
        @csrf
        <button class="btn btn-ghost btn-block">Cambiar de cuenta</button>
    </form>
@endsection

@push('head')
<style>
.staff-row{display:flex;flex-wrap:wrap;gap:10px;align-items:flex-start;justify-content:space-between}
.staff-copy{flex:1 1 160px;min-width:0}
.staff-tools{display:flex;flex-wrap:wrap;gap:8px;align-items:center;flex:0 1 auto;min-width:0;max-width:100%}
.staff-menu{position:relative}
.staff-menu-toggle{list-style:none;cursor:pointer;user-select:none}
.staff-menu-toggle::-webkit-details-marker{display:none}
.staff-menu-toggle::marker{content:""}
.staff-menu[open] .staff-menu-toggle{background:#16302b}
.staff-menu-panel{position:absolute;right:0;top:calc(100% + 6px);z-index:30;display:grid;gap:2px;min-width:180px;max-width:min(260px,calc(100vw - 40px));background:#0c1715;border:1px solid var(--line);border-radius:12px;padding:6px;box-shadow:0 18px 44px rgba(0,0,0,.5)}
.staff-menu-panel button{text-align:left;padding:10px 12px;border-radius:10px;border:0;background:transparent;color:var(--text);font-weight:700;font-size:.84rem;cursor:pointer}
.staff-menu-panel button:hover,.staff-menu-panel button:focus-visible{background:#16302b;outline:none}
.staff-menu-panel button.danger{color:#ffb9bc}
.staff-menu-panel button.danger:hover,.staff-menu-panel button.danger:focus-visible{background:#3b1c1e}
.staff-row .badge{white-space:nowrap}
.modal-head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:10px}
.modal-x{border:0;background:transparent;color:var(--muted);font-size:1.4rem;line-height:1;cursor:pointer;padding:4px 8px;border-radius:8px}
.modal-x:hover,.modal-x:focus-visible{background:#16302b;color:var(--text);outline:none}
dialog.modal{max-height:calc(100vh - 40px);overflow:auto}

/* Panel "Más": campos consistentes y prácticos */
.more-panel .form-grid{gap:14px}
.m-field{display:grid;gap:6px;min-width:0}
.m-field>.label,.m-field>.m-label{margin:0;font-size:.7rem;letter-spacing:.07em;text-transform:uppercase;color:var(--muted);font-weight:800}
.m-grid{display:grid;gap:12px;grid-template-columns:minmax(0,1fr)}
@media(min-width:560px){.m-grid.two{grid-template-columns:repeat(2,minmax(0,1fr))}}
.m-help{margin:-4px 0 0;font-size:.78rem;line-height:1.35;color:var(--muted)}
.more-panel input[type="time"],.more-panel input[type="date"]{color-scheme:dark}

/* Selector visual de paleta pública (solo dueño) */
.palette-grid{display:grid;gap:10px;grid-template-columns:minmax(0,1fr)}
@media(min-width:620px){.palette-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
.palette-option{position:relative;display:grid;grid-template-columns:72px minmax(0,1fr) auto;gap:11px;align-items:center;padding:11px;border:1px solid var(--line);border-radius:16px;background:linear-gradient(180deg,rgba(18,33,30,.92),rgba(13,24,22,.92));cursor:pointer;transition:border-color .18s ease,box-shadow .18s ease,transform .14s ease}
.palette-option input{position:absolute;opacity:0;pointer-events:none}
.palette-option:hover{border-color:rgba(15,143,131,.45)}
.palette-option.is-active,.palette-option:has(input:checked){border-color:var(--teal);box-shadow:0 0 0 2px rgba(15,143,131,.2),0 12px 24px rgba(0,0,0,.22)}
.palette-option:has(input:focus-visible){outline:3px solid rgba(223,192,122,.28);outline-offset:2px}
.palette-preview{position:relative;width:72px;height:54px;border-radius:10px;background:var(--p-bg);border:1px solid rgba(255,255,255,.14);overflow:hidden;box-shadow:inset 0 1px 0 rgba(255,255,255,.22),0 4px 10px rgba(0,0,0,.25)}
.palette-preview-bar{position:absolute;left:7px;top:7px;width:26px;height:5px;border-radius:99px;background:var(--p-accent)}
.palette-preview-card{position:absolute;left:7px;top:18px;right:7px;bottom:7px;border-radius:6px;background:var(--p-card);box-shadow:inset 0 1px 0 rgba(255,255,255,.25)}
.palette-preview-dot{position:absolute;right:12px;bottom:12px;width:14px;height:14px;border-radius:50%;background:var(--p-accent-2);box-shadow:0 0 0 2px rgba(0,0,0,.18),inset 0 1px 0 rgba(255,255,255,.35)}
.palette-copy{min-width:0}
.palette-copy strong{display:block;font-size:.9rem}
.palette-copy small{display:block;margin-top:3px;color:var(--muted);font-size:.74rem;line-height:1.32}
.palette-check{width:22px;height:22px;border-radius:50%;display:grid;place-items:center;border:1px solid var(--line);background:rgba(0,0,0,.18);color:transparent;font-size:.74rem;font-weight:900}
.palette-option.is-active .palette-check,.palette-option:has(input:checked) .palette-check{background:var(--teal);border-color:var(--teal);color:#fff}

/* Interruptor reutilizable */
.sw{position:relative;display:inline-flex;width:44px;height:24px;flex:0 0 auto}
.sw input{position:absolute;inset:0;margin:0;opacity:0;cursor:pointer;z-index:2}
.sw .sw-track{position:absolute;inset:0;border-radius:999px;background:#1b2b28;border:1px solid var(--line);transition:background-color .18s ease,border-color .18s ease}
.sw .sw-thumb{position:absolute;top:2px;left:2px;width:18px;height:18px;border-radius:50%;background:#8b9793;transition:transform .18s ease,background-color .18s ease}
.sw input:checked+.sw-track{background:rgba(15,143,131,.9);border-color:var(--teal)}
.sw input:checked+.sw-track .sw-thumb{transform:translateX(20px);background:#eafff9}
.sw input:focus-visible+.sw-track{outline:3px solid rgba(223,192,122,.28);outline-offset:2px}
.sw-row{display:flex;align-items:center;gap:10px;cursor:pointer;user-select:none;font-weight:700}

/* Tarjetas de medios de pago */
.pm-card{border:1px solid var(--line);border-radius:16px;background:linear-gradient(180deg,rgba(18,33,30,.92),rgba(13,24,22,.92));padding:12px 14px;transition:border-color .18s ease,box-shadow .18s ease}
.pm-card.is-on{border-color:rgba(15,143,131,.5);box-shadow:inset 0 0 0 1px rgba(15,143,131,.14)}
.pm-head{display:flex;align-items:center;justify-content:space-between;gap:10px;cursor:pointer}
.pm-title{display:flex;align-items:center;gap:8px;font-weight:700;min-width:0}
.pm-details{margin-top:12px;display:grid;gap:10px;grid-template-columns:minmax(0,1fr)}
@media(min-width:560px){.pm-details{grid-template-columns:repeat(2,minmax(0,1fr))}.pm-details .span2{grid-column:1 / -1}}
.pm-details .label{margin:0 0 4px;font-size:.66rem;letter-spacing:.06em;text-transform:uppercase;color:var(--muted);font-weight:800}

/* Rango de horas compacto */
.time-range{display:grid;gap:10px;grid-template-columns:1fr auto 1fr;align-items:end}
.time-range .tr-arrow{color:var(--muted);font-weight:800;padding-bottom:11px}
@media(max-width:400px){.time-range{grid-template-columns:1fr}}
@media(max-width:520px){
 .staff-row{flex-direction:column;align-items:stretch}
 .staff-tools{justify-content:flex-start;width:100%}
 .staff-menu,.staff-menu-toggle{width:100%}
 .staff-menu-panel{position:static;margin-top:6px;max-width:none;min-width:0;width:100%}
}
</style>
@endpush

@push('scripts')
<script>
(() => {
    const editDialog = document.getElementById('staffEditDialog');
    const deleteDialog = document.getElementById('staffDeleteDialog');
    const editForm = document.getElementById('staffEditForm');
    const deleteForm = document.getElementById('staffDeleteForm');

    document.addEventListener('click', (event) => {
        const close = event.target.closest('[data-staff-close]');
        if (close) {
            close.closest('dialog')?.close();
            return;
        }

        const trigger = event.target.closest('[data-staff-action]');
        if (!trigger) return;

        const row = trigger.closest('[data-user-menu]');
        if (!row) return;

        const data = row.dataset;
        row.querySelector('details.staff-menu')?.removeAttribute('open');

        if (trigger.dataset.staffAction === 'edit') {
            if (!editForm) return;
            editForm.action = data.updateUrl;
            const staffIdField = editForm.querySelector('input[name="staff_id"]');
            if (staffIdField) staffIdField.value = data.userId || '';
            document.getElementById('staffEditName').value = data.name || '';
            document.getElementById('staffEditEmail').value = data.email || '';
            document.getElementById('staffEditRole').value = data.role || 'cashier';
            document.getElementById('staffEditPin').value = '';
            const password = editForm.querySelector('input[name="password"]');
            if (password) password.value = '';
            editDialog?.showModal();
            return;
        }

        if (trigger.dataset.staffAction === 'delete') {
            if (!deleteForm) return;
            deleteForm.action = data.deleteUrl;
            const staffIdField = deleteForm.querySelector('input[name="staff_id"]');
            if (staffIdField) staffIdField.value = data.userId || '';
            document.getElementById('staffDeleteName').textContent = data.name || '';
            const input = document.getElementById('staffDeleteConfirm');
            input.value = '';
            document.getElementById('staffDeleteSubmit').disabled = true;
            deleteDialog?.showModal();
        }
    });

    const confirmInput = document.getElementById('staffDeleteConfirm');
    if (confirmInput) {
        confirmInput.addEventListener('input', () => {
            const enabled = confirmInput.value.trim().toUpperCase() === 'ELIMINAR';
            document.getElementById('staffDeleteSubmit').disabled = !enabled;
        });
    }
})();
</script>
@endpush

@push('scripts')
<script>
(() => {
    const dialog = document.getElementById('supportDialog');
    if (!dialog) return;

    document.addEventListener('click', event => {
        const trigger = event.target.closest('[data-support-open]');
        if (trigger) {
            if (typeof dialog.showModal === 'function') dialog.showModal();
            else dialog.setAttribute('open', '');
            return;
        }

        if (event.target.closest('[data-support-close]') || event.target === dialog) {
            if (typeof dialog.close === 'function') dialog.close();
            else dialog.removeAttribute('open');
        }
    });
})();
</script>
@endpush
