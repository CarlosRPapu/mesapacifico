@extends('layouts.public')
@section('title', 'Política de Privacidad · '.config('app.name'))
@section('content')
@php($appName = config('app.name'))
@php($contact = config('mail.from.address') ?: 'hola@tudominio.com')
<div class="legal-shell">
    <article class="legal-card">
        <span class="eyebrow">Legal</span>
        <h1>Política de Privacidad</h1>
        <p class="legal-updated">Última actualización: {{ now()->translatedFormat('d \d\e F \d\e Y') }}</p>

        <p>
            Esta Política de Privacidad explica cómo {{ $appName }} trata los datos personales en
            cumplimiento de la Ley 1581 de 2012, el Decreto 1377 de 2013 y demás normas
            colombianas sobre protección de datos personales.
        </p>

        <section aria-labelledby="responsable">
            <h2 id="responsable">1. Responsable y encargado del tratamiento</h2>
            <p>
                {{ $appName }} provee el software de gestión de pedidos. Según el caso, actúa como
                encargado del tratamiento por cuenta del restaurante o como responsable de los
                datos necesarios para operar la plataforma. El restaurante, como dueño de la
                relación con el cliente, es responsable de la información que publica y de sus
                propios tratamientos.
            </p>
        </section>

        <section aria-labelledby="datos">
            <h2 id="datos">2. Datos personales que tratamos</h2>
            <ul>
                <li>Nombre del cliente.</li>
                <li>Número de teléfono (incluido el asociado a WhatsApp).</li>
                <li>Dirección de entrega y, cuando aplique, ubicación aproximada.</li>
                <li>Detalle de los pedidos: productos, cantidades, valores y observaciones.</li>
                <li>Información necesaria para atender el pedido y prestar soporte.</li>
            </ul>
        </section>

        <section aria-labelledby="finalidades">
            <h2 id="finalidades">3. Para qué usamos los datos</h2>
            <ul>
                <li>Gestionar, procesar y hacer seguimiento a los pedidos.</li>
                <li>Enviar avisos del pedido por WhatsApp o notificaciones.</li>
                <li>Coordinar entregas y confirmar la ubicación cuando corresponda.</li>
                <li>Atender consultas, reclamos y brindar soporte.</li>
                <li>Generar reportes, cierres y facturación para el restaurante.</li>
                <li>Mejorar la seguridad y el funcionamiento del servicio.</li>
            </ul>
        </section>

        <section aria-labelledby="no-venta">
            <h2 id="no-venta">4. No venta de datos</h2>
            <p>
                No vendemos, alquilamos ni comercializamos datos personales. Solo compartimos la
                información necesaria con el restaurante dueño del pedido y con proveedores
                tecnológicos que participan en la operación (por ejemplo, servicios de mensajería
                como WhatsApp/Meta), bajo finalidades vinculadas al pedido.
            </p>
        </section>

        <section aria-labelledby="derechos">
            <h2 id="derechos">5. Tus derechos como titular</h2>
            <p>De acuerdo con la Ley 1581 de 2012, puedes:</p>
            <ul>
                <li>Conocer, actualizar y rectificar tus datos personales.</li>
                <li>Solicitar la supresión (eliminación) de tus datos cuando sea procedente.</li>
                <li>Revocar la autorización otorgada para el tratamiento.</li>
                <li>Presentar quejas ante la Superintendencia de Industria y Comercio (SIC).</li>
            </ul>
            <p>
                Para ejercer estos derechos de consulta, rectificación o eliminación, escríbenos a
                <a href="mailto:{{ $contact }}">{{ $contact }}</a> indicando tu solicitud y los
                datos que deseas revisar. Responderemos dentro de los plazos legales.
            </p>
        </section>

        <section aria-labelledby="seguridad">
            <h2 id="seguridad">6. Seguridad y conservación</h2>
            <p>
                Aplicamos medidas razonables de seguridad para proteger la información. Conservamos
                los datos mientras sean necesarios para operar el servicio, atender obligaciones
                legales o resolver reclamaciones. Cuando dejan de ser necesarios, se eliminan o
                anonimizan conforme a la ley.
            </p>
            <p>
                Si el pedido involucra datos de menores de edad, se requiere la autorización de su
                representante legal.
            </p>
        </section>

        <section aria-labelledby="contacto-privacidad">
            <h2 id="contacto-privacidad">7. Contacto</h2>
            <p>
                Para consultas sobre esta política o sobre tus datos personales, escríbenos a
                <a href="mailto:{{ $contact }}">{{ $contact }}</a>.
            </p>
            <p class="legal-note">
                Consulta también nuestros
                <a href="{{ route('legal.terms') }}">Términos y Condiciones</a>.
            </p>
        </section>
    </article>
</div>
@endsection
