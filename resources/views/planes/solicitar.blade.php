<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#050b0a">
<title>Solicitar {{ $plan['name'] }} · Mesa Pacífico</title>
<meta name="description" content="Solicita el {{ $plan['name'] }} de Mesa Pacífico y continúa la activación por WhatsApp.">
<link rel="stylesheet" href="@assetv('css/landing.css')">
<style>
.onboarding-shell{max-width:1080px;margin:0 auto;padding:28px clamp(16px,4vw,28px) 64px}
.onboarding-top{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:28px}
.onboarding-back{color:var(--lp-muted);font-size:.86rem;font-weight:700}
.onboarding-back:hover{color:var(--lp-teal-bright)}
.onboarding-grid{display:grid;grid-template-columns:minmax(0,.92fr) minmax(0,1.08fr);gap:24px;align-items:start}
.onb-card{padding:clamp(20px,3vw,28px);border:1px solid var(--lp-line);border-radius:24px;background:linear-gradient(180deg,rgba(255,255,255,.04),rgba(9,18,16,.86));box-shadow:0 24px 60px rgba(0,0,0,.4)}
.onb-card h1{margin:8px 0 8px;font-size:clamp(1.65rem,3.2vw,2.2rem);line-height:1.1;letter-spacing:-.035em}
.onb-tagline{margin:0 0 18px;color:var(--lp-muted);font-size:.92rem;line-height:1.62}
.onb-price{display:flex;align-items:baseline;gap:6px;padding:14px 0;border-top:1px solid var(--lp-line);border-bottom:1px solid var(--lp-line);margin-bottom:18px}
.onb-price strong{font-size:clamp(2rem,4vw,2.5rem);font-weight:800;letter-spacing:-.04em;line-height:1}
.onb-price span{color:var(--lp-muted);font-size:.82rem}
.onb-badge{display:inline-flex;align-items:center;gap:7px;padding:5px 10px;border-radius:999px;border:1px solid rgba(25,201,176,.3);background:rgba(25,201,176,.1);color:#a9f7eb;font-size:.7rem;font-weight:800;letter-spacing:.06em;text-transform:uppercase}
.onb-list{display:grid;gap:9px;margin:0 0 18px;padding:0;list-style:none}
.onb-list li{display:flex;align-items:flex-start;gap:9px;color:#d7e4e0;font-size:.88rem;line-height:1.45}
.onb-list .dot{width:18px;height:18px;flex:none;margin-top:1px;border-radius:50%;background:rgba(25,201,176,.14);border:1px solid rgba(25,201,176,.25);display:grid;place-items:center;color:var(--lp-teal-bright);font-size:.66rem;font-weight:900}
.onb-cycles{margin:0 0 18px;padding:0;border:0}
.onb-cycles legend{font-size:.7rem;font-weight:800;letter-spacing:.1em;text-transform:uppercase;color:var(--lp-muted-2);margin-bottom:8px}
.onb-cycle-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px}
.onb-cycle{position:relative;display:grid;gap:2px;padding:10px 8px;border:1px solid var(--lp-line);border-radius:14px;background:rgba(255,255,255,.025);cursor:pointer;text-align:center;transition:border-color .2s ease,background-color .2s ease,transform .2s var(--lp-ease)}
.onb-cycle input{position:absolute;inset:0;width:100%;height:100%;opacity:0;cursor:pointer;margin:0}
.onb-cycle.is-active,.onb-cycle:has(input:checked){border-color:rgba(25,201,176,.55);background:rgba(25,201,176,.1);box-shadow:0 0 0 1px rgba(25,201,176,.18)}
.onb-cycle:has(input:focus-visible){outline:2px solid rgba(25,201,176,.8);outline-offset:2px}
.onb-cycle-label{font-size:.74rem;font-weight:800;color:#d9e8e4;display:flex;align-items:center;justify-content:center;gap:4px;flex-wrap:wrap}
.onb-cycle-label em{font-style:normal;font-size:.6rem;font-weight:800;color:#8ff5e4;background:rgba(25,201,176,.14);border-radius:999px;padding:1px 5px}
.onb-cycle-price{font-size:.7rem;color:var(--lp-muted)}
.onb-price strong,.onb-price span{display:inline-block;transition:opacity .16s ease,transform .16s ease}
.onb-price.is-updating strong,.onb-price.is-updating span{opacity:0;transform:translateY(5px)}
.onb-note{margin:-8px 0 18px;color:var(--lp-muted-2);font-size:.76rem;line-height:1.45;transition:opacity .16s ease}
.onb-note.is-updating{opacity:0}
.onb-limits{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px;margin-top:16px}
.onb-limit{padding:10px 12px;border:1px solid var(--lp-line);border-radius:14px;background:rgba(255,255,255,.025)}
.onb-limit span{display:block;color:var(--lp-muted-2);font-size:.66rem;font-weight:700;letter-spacing:.08em;text-transform:uppercase}
.onb-limit strong{display:block;margin-top:2px;font-size:.86rem}
.onb-form{display:grid;gap:14px}
.onb-field{display:grid;gap:6px}
.onb-field label{font-size:.8rem;font-weight:700;color:#dbe8e4}
.onb-field input,.onb-field textarea{width:100%;border:1px solid var(--lp-line-strong);background:rgba(5,12,11,.7);color:var(--lp-text);border-radius:12px;padding:12px 13px;font:inherit;font-size:.92rem;outline:none;transition:border-color .2s ease,box-shadow .2s ease}
.onb-field textarea{min-height:92px;resize:vertical}
.onb-field input:focus,.onb-field textarea:focus{border-color:rgba(25,201,176,.6);box-shadow:0 0 0 3px rgba(25,201,176,.12)}
.onb-row{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
.onb-error{margin:0;padding:11px 13px;border-radius:12px;background:rgba(239,93,98,.12);border:1px solid rgba(239,93,98,.35);color:#ffc4c6;font-size:.84rem}
.onb-help{margin:0;color:var(--lp-muted-2);font-size:.76rem;line-height:1.5}
.onb-account-box{margin:2px 0 4px;padding:14px;border:1px solid rgba(25,201,176,.28);border-radius:16px;background:rgba(25,201,176,.06)}
.onb-check{display:flex;align-items:flex-start;gap:10px;cursor:pointer}
.onb-check input{margin-top:3px;width:18px;height:18px;accent-color:#19c9b0;flex:none}
.onb-check span{display:grid;gap:2px;font-size:.88rem;font-weight:700;color:#e7f5f1}
.onb-check small{font-weight:500;color:var(--lp-muted);font-size:.76rem;line-height:1.45}
.onb-account-fields{margin-top:14px;padding-top:14px;border-top:1px solid var(--lp-line)}
.onb-account-fields[hidden]{display:none}
.onb-success{display:grid;gap:14px}
.onb-folio{display:inline-flex;align-items:center;gap:8px;width:fit-content;padding:8px 12px;border-radius:12px;border:1px solid rgba(25,201,176,.35);background:rgba(25,201,176,.1);color:#b4f8ec;font-weight:800;letter-spacing:.04em}
.onb-success h1{margin:0}
.onb-success p{margin:0;color:var(--lp-muted);font-size:.92rem;line-height:1.6}
.onb-success .btn{width:100%}
@media (max-width:860px){.onboarding-grid{grid-template-columns:minmax(0,1fr)}}
@media (max-width:520px){.onb-row,.onb-limits{grid-template-columns:minmax(0,1fr)}.onboarding-top{flex-wrap:wrap}}
@media (max-width:420px){.onb-cycle-grid{grid-template-columns:minmax(0,1fr)}}
</style>
</head>
<body class="landing onboarding-page">
<div class="onboarding-shell">
    <header class="onboarding-top">
        <a class="brand" href="{{ url('/') }}" aria-label="Mesa Pacífico, inicio">
            <span class="brand-mark" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 16c2.2-3 4.4-3 6.6 0s4.4 3 6.6 0"/><path d="M4 11c2.2-3 4.4-3 6.6 0s4.4 3 6.6 0"/><path d="M8 7.5V5M12 7V4M16 7.5V5"/></svg>
            </span>
            <span class="brand-name">Mesa <strong>Pacífico</strong></span>
        </a>
        <a class="onboarding-back" href="{{ url('/') }}#planes">← Volver a los planes</a>
    </header>

    @php
        $limitValue = function ($value, string $unlimited = 'Ilimitado', string $none = 'No incluido'): string {
            if ($value === null) {
                return $unlimited;
            }
            return (int) $value <= 0 ? $none : (string) (int) $value;
        };
    @endphp

    <div class="onboarding-grid">
        <section class="onb-card" aria-labelledby="onb-plan-title">
            <span class="onb-badge">{{ $plan['is_trial'] ? 'Prueba gratis' : 'Plan mensual' }}</span>
            <h1 id="onb-plan-title">{{ $plan['name'] }}</h1>
            @if($plan['tagline'] !== '')
                <p class="onb-tagline">{{ $plan['tagline'] }}</p>
            @endif
            <div class="onb-price">
                @if($plan['price'] > 0)
                    <strong>$ {{ $plan['price_formatted'] }}</strong>
                    <span>COP / {{ $plan['period'] }}</span>
                @else
                    <strong>Gratis</strong>
                    <span>{{ $plan['trial_days'] }} días de prueba</span>
                @endif
            </div>
            @if(count($plan['cycles']) > 0)
                <fieldset class="onb-cycles">
                    <legend>Ciclo de facturación</legend>
                    <div class="onb-cycle-grid">
                        @foreach($plan['cycles'] as $cycle)
                            <label class="onb-cycle {{ $cycle['is_default'] ? 'is-active' : '' }}">
                                <input type="radio" name="billing_cycle" value="{{ $cycle['key'] }}" form="planRequestForm" @checked($cycle['is_default'])
                                    data-cycle-option
                                    data-price="{{ $cycle['price_formatted'] }}"
                                    data-period="{{ $cycle['period'] }}"
                                    data-note="{{ $cycle['discount'] > 0 ? 'Ahorras '.$cycle['discount'].'% · equivale a $ '.$cycle['per_month_formatted'].' / mes' : 'Facturación mensual · sin permanencia' }}">
                                <span class="onb-cycle-label">{{ $cycle['label'] }}@if($cycle['discount'] > 0)<em>-{{ $cycle['discount'] }}%</em>@endif</span>
                                <span class="onb-cycle-price">$ {{ $cycle['price_formatted'] }}</span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>
            @endif
            <p class="onb-note" data-onb-note>{{ $plan['cycle_note'] }}</p>
            <ul class="onb-list">
                @foreach($plan['features'] as $feature)
                    <li><span class="dot" aria-hidden="true">✓</span><span>{{ $feature }}</span></li>
                @endforeach
            </ul>
            <div class="onb-limits">
                <div class="onb-limit"><span>Usuarios</span><strong>{{ $limitValue($plan['limits']['max_users']) }}</strong></div>
                <div class="onb-limit"><span>Sedes</span><strong>{{ $limitValue($plan['limits']['max_branches']) }}</strong></div>
                <div class="onb-limit"><span>Instancias WhatsApp</span><strong>{{ $limitValue($plan['limits']['max_whatsapp_instances']) }}</strong></div>
                <div class="onb-limit"><span>Bot de WhatsApp con IA</span><strong>{{ $plan['limits']['whatsapp_ai_bot'] ? 'Incluido' : 'No incluido' }}</strong></div>
                <div class="onb-limit"><span>Alertas de comprobantes</span><strong>{{ $plan['limits']['payment_proof_alerts'] ? 'Incluidas' : 'No incluidas' }}</strong></div>
                <div class="onb-limit"><span>Comisiones por pedido</span><strong>0%</strong></div>
            </div>
        </section>

        @if($submitted)
            <section class="onb-card onb-success" aria-labelledby="onb-success-title">
                <span class="onb-folio">Folio {{ $submitted->folio() }}</span>
                @if($submitted->accountCreated())
                    <span class="onb-badge">Cuenta piloto creada</span>
                    <h1 id="onb-success-title">Tu cuenta piloto está lista</h1>
                    <p>Recibimos tu solicitud para el <strong>{{ $submitted->planName() }}</strong> y creamos tu cuenta con acceso al panel.</p>
                    <p>Inicia sesión con <strong>{{ $submitted->email }}</strong> y el PIN de 4 dígitos que elegiste. Tu solicitud también llegó al panel de Mesa Pacífico para que podamos contactarte.</p>
                    @if($submitted->trial_ends_at)
                        <p>Tu prueba gratis está activa hasta el <strong>{{ $submitted->trial_ends_at->format('d/m/Y') }}</strong>.</p>
                    @endif
                    <a class="btn btn-primary btn-lg" href="{{ route('login') }}">Iniciar sesión en mi panel</a>
                    <a class="btn btn-secondary" href="{{ $submitted->whatsappUrl() }}" target="_blank" rel="noopener">Contactar a Mesa Pacífico por WhatsApp</a>
                    <a class="btn btn-secondary" href="{{ url('/') }}">Volver al inicio</a>
                @else
                    <h1 id="onb-success-title">Solicitud registrada</h1>
                    <p>Recibimos tu solicitud para el <strong>{{ $submitted->planName() }}</strong>.
                        @if($submitted->isTrial())
                            · Prueba gratis
                        @else
                            · {{ $submitted->billingCycleLabel() }} · $ {{ $submitted->cyclePriceFormatted() }} COP / {{ $submitted->cyclePeriodLabel() }}
                        @endif
                        . Escríbenos por WhatsApp con tu folio para activar la cuenta y coordinar los siguientes pasos.</p>
                    @if($submitted->trial_ends_at)
                        <p>Tu prueba gratis está reservada hasta el <strong>{{ $submitted->trial_ends_at->format('d/m/Y') }}</strong>.</p>
                    @endif
                    <a class="btn btn-primary btn-lg" href="{{ $submitted->whatsappUrl() }}" target="_blank" rel="noopener">Continuar por WhatsApp</a>
                    <a class="btn btn-secondary" href="{{ url('/') }}#planes">Ver otros planes</a>
                @endif
            </section>
        @else
            @php
                $isPilotPlan = $plan['slug'] === 'piloto';
                $createAccountOld = (bool) old('create_account', $isPilotPlan);
            @endphp
            <section class="onb-card" aria-labelledby="onb-form-title">
                <h1 id="onb-form-title" style="margin-top:0;font-size:1.45rem">Cuéntanos de tu restaurante</h1>
                <p class="onb-tagline">
                    @if($isPilotPlan)
                        Crea tu cuenta piloto ahora o envíanos la solicitud para contactarte por WhatsApp. Puedes elegir ambas opciones.
                    @else
                        Déjanos tus datos y te contactamos por WhatsApp para activar tu plan.
                    @endif
                </p>

                @if($errors->any())
                    <p class="onb-error" role="alert">{{ $errors->first() }}</p>
                @endif

                <form class="onb-form" id="planRequestForm" method="post" action="{{ route('planes.solicitar.store') }}" novalidate>
                    @csrf
                    <input type="hidden" name="plan_slug" value="{{ $plan['slug'] }}">
                    @if($plan['is_trial'])
                        <input type="hidden" name="trial" value="1">
                    @endif

                    @if($isPilotPlan)
                        <div class="onb-account-box">
                            <label class="onb-check">
                                <input type="checkbox" name="create_account" value="1" @checked($createAccountOld) data-create-account>
                                <span>
                                    <strong>Crear mi cuenta piloto ahora</strong>
                                    <small>Podrás iniciar sesión de inmediato con tu correo, contraseña y PIN. La solicitud también queda registrada para el panel de Mesa Pacífico.</small>
                                </span>
                            </label>
                            <div class="onb-account-fields" data-account-fields @if(! $createAccountOld) hidden @endif>
                                <div class="onb-row">
                                    <div class="onb-field">
                                        <label for="email">Correo para iniciar sesión *</label>
                                        <input id="email" name="email" type="email" maxlength="190" value="{{ old('email') }}" autocomplete="email" placeholder="nombre@dominio.com">
                                    </div>
                                    <div class="onb-field">
                                        <label for="pin">PIN de 4 dígitos *</label>
                                        <input id="pin" name="pin" type="text" inputmode="numeric" pattern="\d{4}" maxlength="4" value="{{ old('pin') }}" autocomplete="off" placeholder="Ej. 2468">
                                    </div>
                                </div>
                                <div class="onb-field">
                                    <label for="password">Contraseña (mínimo 8 caracteres) *</label>
                                    <input id="password" name="password" type="password" minlength="8" autocomplete="new-password">
                                </div>
                            </div>
                            <p class="onb-help">Si prefieres solo dejar tu solicitud, desmarca la casilla y te contactaremos por WhatsApp.</p>
                        </div>
                    @endif

                    <div class="onb-row">
                        <div class="onb-field">
                            <label for="restaurant_name">Nombre del restaurante *</label>
                            <input id="restaurant_name" name="restaurant_name" type="text" maxlength="150" value="{{ old('restaurant_name') }}" required autocomplete="organization">
                        </div>
                        <div class="onb-field">
                            <label for="owner_name">Tu nombre *</label>
                            <input id="owner_name" name="owner_name" type="text" maxlength="120" value="{{ old('owner_name') }}" required autocomplete="name">
                        </div>
                    </div>

                    <div class="onb-row">
                        <div class="onb-field">
                            <label for="phone">WhatsApp de contacto *</label>
                            <input id="phone" name="phone" type="tel" maxlength="40" value="{{ old('phone') }}" required autocomplete="tel" placeholder="Ej. 3001234567">
                        </div>
                        <div class="onb-field">
                            <label for="city">Ciudad</label>
                            <input id="city" name="city" type="text" maxlength="120" value="{{ old('city') }}" autocomplete="address-level2" placeholder="Ej. Tumaco">
                        </div>
                    </div>

                    <div class="onb-field">
                        <label for="notes">Notas (opcional)</label>
                        <textarea id="notes" name="notes" maxlength="2000" placeholder="Cuéntanos cuántas mesas tienes, si usas impresora o si quieres migrar tu carta.">{{ old('notes') }}</textarea>
                    </div>

                    <button class="btn btn-primary btn-lg" type="submit" data-onb-submit>
                        @if($isPilotPlan && $createAccountOld)
                            Crear cuenta piloto
                        @else
                            Enviar solicitud
                        @endif
                    </button>
                    <p class="onb-help">Al enviar guardamos tu solicitud con un folio y te mostramos un enlace directo a WhatsApp para continuar. No se realiza ningún cobro en este paso.</p>
                </form>
            </section>
        @endif
    </div>
</div>
<script>
(function () {
    var priceBox = document.querySelector('.onb-price');
    var numberEl = priceBox ? priceBox.querySelector('strong') : null;
    var periodEl = priceBox ? priceBox.querySelector('span') : null;
    var noteEl = document.querySelector('[data-onb-note]');
    var options = document.querySelectorAll('[data-cycle-option]');
    var accountToggle = document.querySelector('[data-create-account]');
    var accountFields = document.querySelector('[data-account-fields]');
    var submitBtn = document.querySelector('[data-onb-submit]');

    function syncAccountFields() {
        if (!accountToggle || !accountFields) return;
        var enabled = accountToggle.checked;
        accountFields.hidden = !enabled;
        accountFields.querySelectorAll('input').forEach(function (input) {
            input.disabled = !enabled;
        });
        if (submitBtn) {
            submitBtn.textContent = enabled ? 'Crear cuenta piloto' : 'Enviar solicitud';
        }
    }

    if (accountToggle && accountFields) {
        accountToggle.addEventListener('change', syncAccountFields);
        syncAccountFields();
    }

    options.forEach(function (input) {
        input.addEventListener('change', function () {
            if (!input.checked) return;

            document.querySelectorAll('.onb-cycle').forEach(function (label) {
                label.classList.toggle('is-active', label.contains(input));
            });

            if (priceBox) priceBox.classList.add('is-updating');
            if (noteEl) noteEl.classList.add('is-updating');

            window.setTimeout(function () {
                if (numberEl) numberEl.textContent = '$ ' + input.dataset.price;
                if (periodEl) periodEl.textContent = 'COP / ' + input.dataset.period;
                if (noteEl) noteEl.textContent = input.dataset.note || '';
                if (priceBox) priceBox.classList.remove('is-updating');
                if (noteEl) noteEl.classList.remove('is-updating');
            }, 140);
        });
    });
})();
</script>
@include('partials.error-focus')
</body>
</html>
