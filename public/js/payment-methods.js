(() => {
  function fallbackCopy(text) {
    const area = document.createElement('textarea');
    area.value = text;
    area.setAttribute('readonly', '');
    area.style.position = 'fixed';
    area.style.top = '-1000px';
    area.style.opacity = '0';
    document.body.appendChild(area);
    area.select();
    try {
      document.execCommand('copy');
    } catch (_) {}
    document.body.removeChild(area);
  }

  function setup(root) {
    if (!root || root.dataset.bound === '1') return;
    root.dataset.bound = '1';

    const radios = Array.from(root.querySelectorAll('input[name="payment_method"]'));
    const proof = root.querySelector('[data-proof-field]');
    const cash = root.querySelector('[data-cash-field]');

    const selected = () => root.querySelector('input[name="payment_method"]:checked');

    function sync() {
      const current = selected();
      const key = current ? current.value : '';
      root.querySelectorAll('[data-payment-card]').forEach((card) => {
        card.hidden = card.getAttribute('data-payment-card') !== key;
      });
      const digital = !!(current && current.getAttribute('data-digital') === '1');
      if (proof) proof.hidden = !digital;
      if (cash) cash.hidden = key !== 'efectivo';
    }

    radios.forEach((radio) => radio.addEventListener('change', sync));

    root.querySelectorAll('[data-copy]').forEach((button) => {
      button.addEventListener('click', () => {
        const text = button.getAttribute('data-copy') || '';
        const done = () => {
          if (button.dataset.busy === '1') return;
          button.dataset.busy = '1';
          const original = button.textContent;
          button.textContent = 'Copiado';
          button.classList.add('is-copied');
          setTimeout(() => {
            button.textContent = original;
            button.classList.remove('is-copied');
            button.dataset.busy = '0';
          }, 1500);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(text).then(done).catch(() => {
            fallbackCopy(text);
            done();
          });
        } else {
          fallbackCopy(text);
          done();
        }
      });
    });

    sync();
  }

  document.querySelectorAll('[data-payment-picker]').forEach(setup);

  window.PaymentMethodsUI = {
    setup,
    initAll: () => document.querySelectorAll('[data-payment-picker]').forEach(setup),
    selected(root) {
      const current = root.querySelector('input[name="payment_method"]:checked');
      return current ? current.value : null;
    },
    isDigital(root) {
      const current = root.querySelector('input[name="payment_method"]:checked');
      return !!(current && current.getAttribute('data-digital') === '1');
    },
    proofFile(root) {
      const input = root.querySelector('input[name="payment_proof"]');
      return input && input.files && input.files[0] ? input.files[0] : null;
    },
    cashAmount(root) {
      const input = root.querySelector('input[name="cash_amount"]');
      if (!input || input.value === '') return null;
      const value = Number(input.value);
      return Number.isFinite(value) ? value : null;
    },
    showError(root, message) {
      const box = root.querySelector('[data-proof-error]');
      if (box) box.textContent = message || '';
    },
  };
})();
