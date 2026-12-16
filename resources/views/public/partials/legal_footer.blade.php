{{-- Enlaces legales discretos, presentes en todas las páginas públicas. --}}
<footer class="legal-footer" role="contentinfo">
    <span class="legal-copy">© {{ now()->year }} {{ config('app.name') }}</span>
    <nav class="legal-links" aria-label="Información legal">
        <a href="{{ route('legal.terms') }}">Términos y Condiciones</a>
        <span class="legal-sep" aria-hidden="true">·</span>
        <a href="{{ route('legal.privacy') }}">Política de Privacidad</a>
    </nav>
</footer>
