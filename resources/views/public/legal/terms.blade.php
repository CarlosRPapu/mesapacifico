@extends('layouts.public')
@section('title', 'Términos y Condiciones · '.config('app.name'))
@section('content')
@php($appName = config('app.name'))
@php($contact = config('mail.from.address') ?: 'hola@tudominio.com')
<div class="legal-shell">
    <article class="legal-card">
        <span class="eyebrow">Legal</span>
        <h1>Términos y Condiciones</h1>
        <p class="legal-updated">Última actualización: {{ now()->translatedFormat('d \d\e F \d\e Y') }}</p>

        <p>
            Estos Términos y Condiciones regulan el uso de la plataforma de gestión de pedidos
            operada por {{ $appName }} (en adelante, «la plataforma»). Al usar el menú, hacer un
            pedido o utilizar cualquier función del servicio, aceptas estos términos.
        </p>

        <section aria-labelledby="rol-saas">
            <h2 id="rol-saas">1. Rol del software (SaaS)</h2>
            <p>
                La plataforma es únicamente una herramienta tecnológica de gestión. No es un
                restaurante, no prepara ni comercializa alimentos y no participa como parte en la
                relación entre el comercio y el cliente final.
            </p>
            <p>
                Cada restaurante es el único responsable de los precios, la descripción y la
                disponibilidad de los platos, la calidad de los productos, las entregas y sus
                tiempos, los cobros, la facturación y el cumplimiento de sus obligaciones legales
                y tributarias. Cualquier reclamación sobre el pedido debe dirigirse directamente
                al restaurante.
            </p>
        </section>

        <section aria-labelledby="whatsapp-bot">
            <h2 id="whatsapp-bot">2. Pedidos por WhatsApp y respuestas automatizadas</h2>
            <p>
                Al enviar un pedido por WhatsApp, NFC o QR, aceptas recibir avisos relacionados
                con el pedido (confirmación, preparación, entrega y cobro). Estos avisos pueden
                enviarse de forma manual o mediante respuestas automatizadas (bot).
            </p>
            <ul>
                <li>
                    El servicio depende de plataformas de terceros como Meta/WhatsApp y de los
                    operadores de red. No somos responsables de caídas, interrupciones, demoras,
                    mensajes no entregados o fallas de esos terceros.
                </li>
                <li>
                    No somos responsables de bloqueos, suspensiones o restricciones de la cuenta
                    de WhatsApp del comercio cuando deriven del mal uso del servicio por parte del
                    restaurante o de sus usuarios.
                </li>
                <li>
                    Los mensajes generados por el bot o por el comercio pueden contener errores de
                    redacción. Los comprobantes o imágenes enviados por el chat son responsabilidad
                    de quien los emite y pueden ser falsos o inexactos; el restaurante debe validar
                    cada pago antes de confirmar el pedido.
                </li>
            </ul>
        </section>

        <section aria-labelledby="pagos-cortes">
            <h2 id="pagos-cortes">3. Pagos, cobros y cortes</h2>
            <p>
                Los pagos en efectivo, por transferencia o por cualquier otro medio se realizan
                directamente entre el cliente y el restaurante. La plataforma no recibe, custodia,
                retiene ni administra fondos de ninguna de las partes.
            </p>
            <p>
                Las herramientas de corte de caja, cierres diarios e informes son de apoyo y
                pueden basarse en datos ingresados manualmente. La contabilidad oficial y la
                veracidad de los registros son responsabilidad exclusiva del restaurante.
            </p>
            <p>
                No seremos responsables por pérdidas o inconsistencias ocasionadas por caídas de
                internet, de energía eléctrica, fallas de equipos o de terceros que impidan
                registrar pedidos, cobros o cortes.
            </p>
        </section>

        <section aria-labelledby="uso-aceptable">
            <h2 id="uso-aceptable">4. Uso aceptable</h2>
            <ul>
                <li>Usar el servicio de forma lícita y respetuosa.</li>
                <li>No suplantar la identidad de otras personas o comercios.</li>
                <li>No intentar acceder sin autorización a cuentas, datos o sistemas.</li>
                <li>El comercio responde por la veracidad de la información que publica.</li>
            </ul>
        </section>

        <section aria-labelledby="disponibilidad">
            <h2 id="disponibilidad">5. Disponibilidad y cambios</h2>
            <p>
                El servicio se ofrece «tal cual» y puede cambiar, suspenderse o interrumpirse por
                mantenimiento o causas ajenas a nuestro control. Podemos actualizar estos términos;
                el uso continuado del servicio después de una actualización implica su aceptación.
            </p>
        </section>

        <section aria-labelledby="ley-contacto">
            <h2 id="ley-contacto">6. Ley aplicable y contacto</h2>
            <p>
                Estos términos se rigen por la legislación colombiana. Para consultas relacionadas
                con este documento, escríbenos a
                <a href="mailto:{{ $contact }}">{{ $contact }}</a>.
            </p>
            <p class="legal-note">
                El tratamiento de datos personales se describe en nuestra
                <a href="{{ route('legal.privacy') }}">Política de Privacidad</a>.
            </p>
        </section>
    </article>
</div>
@endsection
