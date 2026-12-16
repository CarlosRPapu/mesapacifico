<?php
    $paymentMethods = $paymentMethods ?? [];
    $paymentProofRequired = $paymentProofRequired ?? false;
    $cashUnavailable = $cashUnavailable ?? false;
    $cashWindowLabel = $cashWindowLabel ?? null;
?>
@if($paymentMethods !== [] || $cashUnavailable)
    <div class="payment-picker" data-payment-picker data-proof-required="{{ $paymentProofRequired ? '1' : '0' }}">
        <p class="payment-picker-title">¿Cómo vas a pagar?</p>
        <div class="payment-options" role="radiogroup" aria-label="Medio de pago">
            @foreach($paymentMethods as $method)
                <label class="payment-option">
                    <input
                        type="radio"
                        name="payment_method"
                        value="{{ $method['key'] }}"
                        data-digital="{{ $method['digital'] ? '1' : '0' }}"
                        @checked($loop->first)
                    >
                    <span>{{ $method['label'] }}</span>
                </label>
            @endforeach
            @if($cashUnavailable)
                <label class="payment-option" aria-disabled="true" style="opacity:.45;cursor:not-allowed">
                    <input type="radio" name="payment_method" value="efectivo" data-digital="0" disabled>
                    <span>Efectivo (no disponible)</span>
                </label>
            @endif
        </div>
        @if($cashUnavailable)
            <small class="field-hint">En este horario solo aceptamos transferencia. El efectivo está disponible {{ $cashWindowLabel }}.</small>
        @endif

        @foreach($paymentMethods as $method)
            @if($method['digital'])
                <div class="payment-card" data-payment-card="{{ $method['key'] }}" hidden>
                    @if($method['titular'] !== '')
                        <div class="payment-row">
                            <div><span class="pay-lbl">Titular</span><strong>{{ $method['titular'] }}</strong></div>
                        </div>
                    @endif
                    @if($method['entidad'] !== '')
                        <div class="payment-row">
                            <div><span class="pay-lbl">Entidad / Billetera</span><strong>{{ $method['entidad'] }}</strong></div>
                        </div>
                    @endif
                    @if($method['llave'] !== '')
                        <div class="payment-row">
                            <div><span class="pay-lbl">{{ $method['llave_label'] }}</span><strong>{{ $method['llave'] }}</strong></div>
                            <button type="button" class="copy-btn" data-copy="{{ $method['llave'] }}" aria-label="Copiar {{ $method['llave_label'] }}">Copiar</button>
                        </div>
                    @endif
                    @if($method['numero'] !== '')
                        <div class="payment-row">
                            <div><span class="pay-lbl">{{ $method['numero_label'] }}</span><strong>{{ $method['numero'] }}</strong></div>
                            <button type="button" class="copy-btn" data-copy="{{ $method['numero'] }}" aria-label="Copiar {{ $method['numero_label'] }}">Copiar</button>
                        </div>
                    @endif
                    @if($method['instruccion'] !== '')
                        <p class="payment-note">{{ $method['instruccion'] }}</p>
                    @endif
                    @if($method['titular'] === '' && $method['entidad'] === '' && $method['llave'] === '' && $method['numero'] === '')
                        <p class="payment-note">El restaurante te compartirá los datos de pago por WhatsApp.</p>
                    @endif
                </div>
            @endif
        @endforeach

        <div class="payment-proof" data-proof-field hidden>
            <label>
                Comprobante de pago
                <small>{{ $paymentProofRequired ? 'Obligatorio para medios digitales.' : 'Opcional.' }} JPG, PNG o WEBP de hasta 5 MB.</small>
            </label>
            <input type="file" name="payment_proof" accept="image/jpeg,image/png,image/webp">
            <span class="payment-error" data-proof-error role="alert"></span>
        </div>

        <div class="payment-cash" data-cash-field hidden>
            <label>¿Con cuánto pagas? <small>(opcional)</small></label>
            <input type="number" name="cash_amount" min="0" step="100" inputmode="numeric" placeholder="Ej. 50000">
            <small>Te ayudamos a calcular el cambio aproximado.</small>
        </div>
    </div>
@endif
