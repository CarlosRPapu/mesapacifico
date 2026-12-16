{{--
    Lleva al usuario al primer campo con error:
    - abre la pestaña/acordeón (<details>) o modal (<dialog>) que lo contiene
    - hace scroll suave hasta el campo
    - enfoca el input con error
    Se incluye en los layouts. No hace nada si no hay error visible.
--}}
@if(isset($errors) && $errors->any())
<script>
(() => {
    const isVisible = (el) => {
        if (el.closest('.hidden')) return false;
        return true;
    };

    const focusFirstError = () => {
        let candidates = Array.from(document.querySelectorAll('.is-invalid')).filter(isVisible);
        if (!candidates.length) {
            candidates = Array.from(document.querySelectorAll('.field-error')).filter(isVisible);
        }
        const field = candidates[0];
        if (!field) return;

        const input = field.matches('input, select, textarea')
            ? field
            : field.querySelector('input, select, textarea') || field;

        let node = input;
        while (node && node !== document.body) {
            if (node.tagName === 'DETAILS') node.open = true;
            node = node.parentElement;
        }

        const dialog = input.closest('dialog');
        if (dialog && !dialog.open && typeof dialog.showModal === 'function') {
            try { dialog.showModal(); } catch (_) { dialog.setAttribute('open', ''); }
        }

        const target = input.closest('label') || input;
        if (typeof target.scrollIntoView === 'function') {
            target.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }

        const focusable = input.matches('input, select, textarea, button, [tabindex]')
            ? input
            : input.querySelector('input, select, textarea, button, [tabindex]');

        if (focusable && typeof focusable.focus === 'function') {
            focusable.focus({ preventScroll: true });
        }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', focusFirstError, { once: true });
    } else {
        focusFirstError();
    }
})();
</script>
@endif
