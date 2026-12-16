@php
    $reviewUrl = $order->restaurant?->business?->reviewUrl();
    $completed = in_array($order->status, ['delivered', 'paid', 'completed'], true);
@endphp
@if($reviewUrl)
    <section id="reviewInvite" class="review-invite" @if(! $completed) hidden @endif>
        <div class="review-stars" aria-hidden="true">★★★★★</div>
        <div class="review-copy">
            <strong>¿Cómo fue tu experiencia?</strong>
            <p>Tu opinión ayuda a {{ $order->restaurant->business->name }} a mejorar. ¡Déjanos una reseña!</p>
        </div>
        <a class="review-btn" href="{{ $reviewUrl }}" target="_blank" rel="noopener">Calificar en Google</a>
    </section>
@endif
