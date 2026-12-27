(() => {
  let deferredPrompt = null;

  window.addEventListener('beforeinstallprompt', event => {
    event.preventDefault();
    deferredPrompt = event;
    document.querySelectorAll('[data-install-app]').forEach(button => button.classList.remove('hide'));
  });

  window.installRestaurantApp = async () => {
    if (deferredPrompt) {
      deferredPrompt.prompt();
      await deferredPrompt.userChoice;
      deferredPrompt = null;
      return;
    }
    const isiOS = /iphone|ipad|ipod/i.test(navigator.userAgent);
    alert(isiOS
      ? 'En iPhone: abre Compartir y elige “Añadir a pantalla de inicio”.'
      : 'Abre el menú del navegador y selecciona “Instalar aplicación” o “Añadir a pantalla de inicio”.');
  };

  const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content || '';
  const jsonHeaders = () => ({
    'Content-Type': 'application/json',
    'Accept': 'application/json',
    'X-CSRF-TOKEN': csrfToken(),
  });

  let swRegistrationPromise = null;

  const registerServiceWorker = () => {
    if (!('serviceWorker' in navigator)) return Promise.resolve(null);
    if (!swRegistrationPromise) {
      swRegistrationPromise = navigator.serviceWorker
        .register('/sw.js', { updateViaCache: 'none' })
        .then(registration => {
          const checkForUpdate = () => registration.update().catch(() => {});
          checkForUpdate();
          document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') checkForUpdate();
          });
          window.addEventListener('online', checkForUpdate);
          return registration;
        })
        .catch(() => null);
    }
    return swRegistrationPromise;
  };

  if ('serviceWorker' in navigator) {
    window.addEventListener('load', registerServiceWorker);
  }

  function urlBase64ToUint8Array(base64String) {
    const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
    const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
    const raw = atob(base64);
    return Uint8Array.from([...raw].map(c => c.charCodeAt(0)));
  }

  const isIos = () => /iphone|ipad|ipod/i.test(navigator.userAgent);
  const isStandalone = () =>
    window.matchMedia?.('(display-mode: standalone)').matches || window.navigator.standalone === true;

  const supportedEncodings = () =>
    (window.PushManager && Array.isArray(PushManager.supportedContentEncodings)
      ? PushManager.supportedContentEncodings
      : []);

  const detectDeviceState = async () => {
    if (!window.isSecureContext) return 'insecure_context';
    if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
      return isIos() && !isStandalone() ? 'ios_requires_pwa' : 'unsupported';
    }
    if (isIos() && !isStandalone()) return 'ios_requires_pwa';

    const permission = Notification.permission;
    if (permission === 'denied') return 'denied';
    if (permission === 'default') return 'default';

    const registration = await registerServiceWorker();
    if (!registration) return 'unsupported';

    const subscription = await registration.pushManager.getSubscription().catch(() => null);
    if (!subscription) return 'granted';

    const keyRes = await fetch('/app/push/public-key', { headers: { 'Accept': 'application/json' } });
    const keyData = await keyRes.json().catch(() => ({}));
    if (!keyData.publicKey) return 'granted';

    const currentKey = subscription.options?.applicationServerKey;
    if (currentKey) {
      const expected = urlBase64ToUint8Array(keyData.publicKey);
      const actual = new Uint8Array(currentKey);
      if (expected.length !== actual.length || expected.some((value, index) => value !== actual[index])) {
        return 'needs_resubscribe';
      }
    }

    return 'active';
  };

  const stateLabels = {
    active: 'Activos en este dispositivo',
    granted: 'Permiso concedido, sin suscripción',
    needs_resubscribe: 'Suscripción desactualizada',
    default: 'Sin activar',
    denied: 'Bloqueados por el navegador',
    unsupported: 'No disponible en este navegador',
    insecure_context: 'Requiere HTTPS',
    ios_requires_pwa: 'Instala la app en iPhone/iPad',
    unknown: 'Estado desconocido',
  };

  const stateDetails = {
    active: 'Este dispositivo recibirá avisos de pedidos, comandas y pedidos listos.',
    granted: 'Pulsa «Activar avisos» para registrar este dispositivo.',
    needs_resubscribe: 'Pulsa «Activar avisos» para renovar la suscripción de este dispositivo.',
    default: 'Pulsa «Activar avisos» y acepta el permiso del navegador.',
    denied: 'Activa las notificaciones para este sitio desde los ajustes del navegador y vuelve a intentarlo.',
    unsupported: 'Este navegador no permite notificaciones push. Puedes usar la app normalmente.',
    insecure_context: 'Las notificaciones push requieren una conexión HTTPS.',
    ios_requires_pwa: 'En iPhone o iPad, instala la app desde Compartir → Añadir a pantalla de inicio y actívalos desde ahí.',
    unknown: 'No se pudo determinar el estado de las notificaciones.',
  };

  const formatDate = value => {
    if (!value) return '—';
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? '—' : date.toLocaleString();
  };

  window.PushNotifications = {
    async refreshStatus() {
      try {
        const response = await fetch('/app/push/status', { headers: { 'Accept': 'application/json' } });
        if (!response.ok) throw new Error('status');
        const data = await response.json();
        return data.status || {};
      } catch (_) {
        return {};
      }
    },

    async diagnose() {
      const state = await detectDeviceState();
      const status = await this.refreshStatus();
      return { state, status };
    },

    async enable() {
      try {
        const state = await detectDeviceState();
        if (state === 'ios_requires_pwa' || state === 'unsupported' || state === 'insecure_context') {
          return { ok: false, state, message: stateDetails[state] };
        }

        const permission = Notification.permission === 'granted'
          ? 'granted'
          : await Notification.requestPermission();
        if (permission !== 'granted') {
          return { ok: false, state: permission === 'denied' ? 'denied' : 'default', message: stateDetails[permission === 'denied' ? 'denied' : 'default'] };
        }

        const keyRes = await fetch('/app/push/public-key', { headers: { 'Accept': 'application/json' } });
        const keyData = await keyRes.json().catch(() => ({}));
        if (!keyData.publicKey) {
          return { ok: false, state: 'unsupported', message: 'Las notificaciones push no están configuradas en el servidor.' };
        }

        const registration = await registerServiceWorker();
        if (!registration) {
          return { ok: false, state: 'unsupported', message: stateDetails.unsupported };
        }
        await navigator.serviceWorker.ready;

        let subscription = await registration.pushManager.getSubscription();
        if (subscription) {
          const currentKey = subscription.options?.applicationServerKey;
          if (currentKey) {
            const expected = urlBase64ToUint8Array(keyData.publicKey);
            const actual = new Uint8Array(currentKey);
            const same = expected.length === actual.length && expected.every((value, index) => value === actual[index]);
            if (!same) {
              await subscription.unsubscribe().catch(() => {});
              subscription = null;
            }
          }
        }

        if (!subscription) {
          subscription = await registration.pushManager.subscribe({
            userVisibleOnly: true,
            applicationServerKey: urlBase64ToUint8Array(keyData.publicKey),
          });
        }

        const json = subscription.toJSON();
        const encodings = supportedEncodings();
        const contentEncoding = encodings.includes('aes128gcm') ? 'aes128gcm' : (encodings[0] || null);

        const response = await fetch('/app/push/subscription', {
          method: 'POST',
          headers: jsonHeaders(),
          body: JSON.stringify({
            endpoint: json.endpoint,
            keys: json.keys,
            contentEncoding,
          }),
        });
        const result = await response.json().catch(() => ({}));
        if (!response.ok) {
          return { ok: false, state: 'unknown', message: result.message || 'No se pudo guardar la suscripción en el servidor.' };
        }

        const state = await detectDeviceState();
        return { ok: true, state, status: result.status, message: 'Avisos activados en este dispositivo.' };
      } catch (_) {
        return { ok: false, state: 'unknown', message: 'No se pudieron activar los avisos en este dispositivo.' };
      }
    },

    async disable() {
      try {
        const registration = await registerServiceWorker();
        const subscription = registration ? await registration.pushManager.getSubscription().catch(() => null) : null;
        const endpoint = subscription?.endpoint;

        if (endpoint) {
          await fetch('/app/push/subscription', {
            method: 'DELETE',
            headers: jsonHeaders(),
            body: JSON.stringify({ endpoint }),
          }).catch(() => {});
          await subscription.unsubscribe().catch(() => {});
        }

        const state = await detectDeviceState();
        return { ok: true, state, message: 'Avisos desactivados en este dispositivo.' };
      } catch (_) {
        return { ok: false, state: 'unknown', message: 'No se pudieron desactivar los avisos en este dispositivo.' };
      }
    },

    async test() {
      try {
        const response = await fetch('/app/push/test', {
          method: 'POST',
          headers: jsonHeaders(),
          body: JSON.stringify({}),
        });
        const result = await response.json().catch(() => ({}));
        const ok = response.ok && result.ok === true;
        const message = result.message
          || (ok ? 'Notificación de prueba enviada.' : (Array.isArray(result.errors) && result.errors[0]) || 'No se pudo enviar la prueba.');
        return { ok, status: result.status, sent: result.sent || 0, failed: result.failed || 0, message };
      } catch (_) {
        return { ok: false, message: 'No se pudo conectar con el servidor para enviar la prueba.' };
      }
    },
  };

  window.enablePush = async () => {
    const result = await window.PushNotifications.enable();
    if (!result.ok) alert(result.message);
    else alert(result.message);
    document.querySelectorAll('[data-push-card]').forEach(card => initPushCard(card));
    return result;
  };

  const initPushCard = card => {
    const badge = card.querySelector('[data-push-badge]');
    const summary = card.querySelector('[data-push-summary]');
    const detail = card.querySelector('[data-push-detail]');
    const feedback = card.querySelector('[data-push-feedback]');
    const enableBtn = card.querySelector('[data-push-enable]');
    const testBtn = card.querySelector('[data-push-test]');
    const disableBtn = card.querySelector('[data-push-disable]');
    const refreshBtn = card.querySelector('[data-push-refresh]');
    if (card.dataset.pushReady === '1') return;
    card.dataset.pushReady = '1';

    const setBusy = busy => {
      [enableBtn, testBtn, disableBtn, refreshBtn].forEach(btn => { if (btn) btn.disabled = busy; });
    };

    const render = async (message = '', isError = false) => {
      const { state, status } = await window.PushNotifications.diagnose();
      const label = stateLabels[state] || stateLabels.unknown;
      if (badge) {
        badge.textContent = label;
        badge.className = 'badge ' + (state === 'active' ? 'paid' : (state === 'denied' || state === 'unsupported' || state === 'insecure_context' || state === 'ios_requires_pwa' ? 'pending' : 'pending'));
      }
      if (summary) summary.textContent = stateDetails[state] || stateDetails.unknown;

      if (detail) {
        const server = status || {};
        const lines = [];
        if (server.configured === false) lines.push('Servidor: push no configurado (faltan claves VAPID).');
        if (typeof server.subscriptionCount === 'number') lines.push('Suscripciones guardadas: ' + server.subscriptionCount);
        if (server.last_success_at) lines.push('Última entrega correcta: ' + formatDate(server.last_success_at));
        if (server.last_failure_at) lines.push('Último fallo: ' + formatDate(server.last_failure_at));
        if (server.last_error) lines.push('Detalle: ' + server.last_error);
        detail.textContent = lines.join(' · ');
      }

      if (enableBtn) {
        enableBtn.disabled = ['unsupported', 'insecure_context', 'ios_requires_pwa'].includes(state);
        enableBtn.textContent = state === 'active' || state === 'needs_resubscribe' ? 'Renovar avisos' : 'Activar avisos';
      }
      if (testBtn) testBtn.disabled = !(state === 'active') || (status && status.configured === false);
      if (disableBtn) disableBtn.disabled = !(state === 'active' || state === 'needs_resubscribe');

      if (feedback) {
        feedback.textContent = message;
        feedback.style.color = isError ? '#fca5a5' : '';
      }
    };

    const run = async action => {
      setBusy(true);
      try {
        const result = await action();
        await render(result.message || '', !result.ok);
      } catch (_) {
        await render('Ocurrió un error inesperado al gestionar los avisos.', true);
      } finally {
        setBusy(false);
      }
    };

    enableBtn?.addEventListener('click', () => run(() => window.PushNotifications.enable()));
    disableBtn?.addEventListener('click', () => run(() => window.PushNotifications.disable()));
    testBtn?.addEventListener('click', () => run(() => window.PushNotifications.test()));
    refreshBtn?.addEventListener('click', () => run(async () => ({ ok: true, message: 'Estado actualizado.' })));

    render();
  };

  const boot = () => document.querySelectorAll('[data-push-card]').forEach(card => initPushCard(card));
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
})();
