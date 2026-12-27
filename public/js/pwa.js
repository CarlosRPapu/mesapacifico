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

  const defaultConfig = {
    statusUrl: '/app/push/status',
    publicKeyUrl: '/app/push/public-key',
    subscriptionUrl: '/app/push/subscription',
    testUrl: '/app/push/test',
  };

  const configForCard = card => ({
    statusUrl: card?.dataset.statusUrl || defaultConfig.statusUrl,
    publicKeyUrl: card?.dataset.publicKeyUrl || defaultConfig.publicKeyUrl,
    subscriptionUrl: card?.dataset.subscriptionUrl || defaultConfig.subscriptionUrl,
    testUrl: card?.dataset.testUrl || defaultConfig.testUrl,
  });

  const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content || '';
  const jsonHeaders = () => ({
    'Content-Type': 'application/json',
    'Accept': 'application/json',
    'X-CSRF-TOKEN': csrfToken(),
  });

  const apiError = (response, data) => {
    const errors = data && data.errors && typeof data.errors === 'object'
      ? Object.values(data.errors).flat().find(Boolean)
      : null;
    const message = (data && data.message)
      || errors
      || 'El servidor respondió con un error (' + response.status + ').';
    const error = new Error(message);
    error.status = response.status;
    error.data = data || {};
    return error;
  };

  const requestJson = async (url, options = {}) => {
    let response;
    try {
      response = await fetch(url, {
        ...options,
        headers: {
          'Accept': 'application/json',
          ...(options.headers || {}),
        },
      });
    } catch (_) {
      const error = new Error('No se pudo conectar con el servidor. Revisa tu conexión e inténtalo de nuevo.');
      error.kind = 'network';
      throw error;
    }

    const data = await response.json().catch(() => ({}));
    if (!response.ok) throw apiError(response, data);
    return data;
  };

  const pushErrorMessage = (error, action) => {
    const name = error?.name || '';
    if (name === 'NotAllowedError') {
      return 'El navegador bloqueó las notificaciones. Habilita el permiso para este sitio y vuelve a intentarlo.';
    }
    if (name === 'AbortError') {
      return 'El navegador canceló la suscripción push. Inténtalo de nuevo.';
    }
    if (name === 'SecurityError') {
      return 'El navegador no permitió la suscripción por seguridad. Comprueba que la página use HTTPS.';
    }
    if (name === 'InvalidStateError') {
      return 'La suscripción push del navegador quedó en un estado inválido. Recarga la página e inténtalo de nuevo.';
    }
    if (error?.kind === 'network' || name === 'NetworkError') {
      return 'No se pudo conectar con el servidor. Revisa tu conexión e inténtalo de nuevo.';
    }
    return error?.message || ('No se pudieron ' + action + '.');
  };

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

  const sameApplicationKey = (subscription, publicKey) => {
    const currentKey = subscription?.options?.applicationServerKey;
    if (!currentKey) return true;
    const expected = urlBase64ToUint8Array(publicKey);
    const actual = new Uint8Array(currentKey);
    return expected.length === actual.length && expected.every((value, index) => value === actual[index]);
  };

  const isIos = () => /iphone|ipad|ipod/i.test(navigator.userAgent);
  const isStandalone = () =>
    window.matchMedia?.('(display-mode: standalone)').matches || window.navigator.standalone === true;

  const supportedEncodings = () =>
    (window.PushManager && Array.isArray(PushManager.supportedContentEncodings)
      ? PushManager.supportedContentEncodings
      : []);

  const stateLabels = {
    active: 'Activos en este dispositivo',
    granted: 'Sin activar',
    needs_resubscribe: 'Hay que renovar',
    not_registered: 'Pendiente de guardar',
    delivery_error: 'Con error de entrega',
    status_unavailable: 'No se pudo comprobar',
    server_unconfigured: 'No configurado',
    service_worker_error: 'Error del navegador',
    default: 'Sin activar',
    denied: 'Bloqueados por el navegador',
    unsupported: 'No disponible',
    insecure_context: 'Requiere HTTPS',
    ios_requires_pwa: 'Instala la app en iPhone/iPad',
    unknown: 'Estado desconocido',
  };

  const stateSummaries = {
    active: 'Este dispositivo recibirá avisos de pedidos, comandas y pedidos listos.',
    granted: 'Permiso concedido. Pulsa «Activar notificaciones» para registrar este dispositivo.',
    needs_resubscribe: 'La suscripción de este dispositivo está desactualizada. Pulsa «Reintentar» para renovarla.',
    not_registered: 'El navegador tiene una suscripción, pero el servidor no la reconoce para tu cuenta. Pulsa «Reintentar».',
    delivery_error: 'El servidor reportó un problema al entregar avisos a este dispositivo. Revisa el detalle y pulsa «Reintentar».',
    status_unavailable: 'No se pudo consultar el servidor para confirmar el estado de este dispositivo. Revisa tu conexión y pulsa «Reintentar».',
    server_unconfigured: 'Las notificaciones push no están configuradas en el servidor (faltan claves VAPID). Avisa al administrador.',
    service_worker_error: 'El navegador no pudo preparar el servicio de notificaciones. Recarga la página e inténtalo de nuevo.',
    default: 'Pulsa «Activar notificaciones» y acepta el permiso del navegador.',
    denied: 'Las notificaciones están bloqueadas para este sitio. Habilítalas desde los ajustes del navegador y pulsa «Reintentar».',
    unsupported: 'Este navegador no permite notificaciones push. Puedes usar la app normalmente.',
    insecure_context: 'Las notificaciones push requieren una conexión HTTPS.',
    ios_requires_pwa: 'En iPhone o iPad, instala la app desde Compartir → Añadir a pantalla de inicio y actívalas desde ahí.',
    unknown: 'No se pudo determinar el estado de las notificaciones.',
  };

  const stateTones = {
    active: 'success',
    granted: 'warning',
    needs_resubscribe: 'warning',
    not_registered: 'warning',
    default: 'warning',
    delivery_error: 'danger',
    status_unavailable: 'danger',
    server_unconfigured: 'danger',
    service_worker_error: 'danger',
    denied: 'danger',
    insecure_context: 'danger',
    ios_requires_pwa: 'warning',
    unsupported: 'neutral',
    unknown: 'neutral',
  };

  const formatDate = value => {
    if (!value) return '—';
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? '—' : date.toLocaleString();
  };

  window.PushNotifications = {
    async diagnose(config = defaultConfig) {
      let status = {};
      let statusError = '';

      try {
        const data = await requestJson(config.statusUrl);
        status = data.status || {};
      } catch (error) {
        statusError = pushErrorMessage(error, 'consultar el estado');
      }

      const base = {
        status,
        statusError,
        localSubscription: null,
        matchedSubscription: null,
        localError: '',
      };

      if (!window.isSecureContext) return { ...base, state: 'insecure_context' };
      if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
        return { ...base, state: isIos() && !isStandalone() ? 'ios_requires_pwa' : 'unsupported' };
      }
      if (isIos() && !isStandalone()) return { ...base, state: 'ios_requires_pwa' };
      if (!statusError && status.configured === false) return { ...base, state: 'server_unconfigured' };

      const permission = Notification.permission;
      if (permission === 'denied') return { ...base, state: 'denied' };
      if (permission === 'default') return { ...base, state: 'default' };

      const registration = await registerServiceWorker();
      if (!registration) return { ...base, state: 'service_worker_error' };

      let subscription = null;
      try {
        subscription = await registration.pushManager.getSubscription();
      } catch (error) {
        return { ...base, state: 'service_worker_error', localError: pushErrorMessage(error, 'consultar la suscripción') };
      }

      const localSubscription = subscription ? { endpoint: subscription.endpoint } : null;
      base.localSubscription = localSubscription;

      if (statusError) return { ...base, state: 'status_unavailable' };
      if (!subscription) return { ...base, state: 'granted' };
      if (status.configured !== true || !status.publicKey) return { ...base, state: 'server_unconfigured' };
      if (!sameApplicationKey(subscription, status.publicKey)) return { ...base, state: 'needs_resubscribe' };

      const subscriptions = Array.isArray(status.subscriptions) ? status.subscriptions : [];
      const matched = subscriptions.find(item => item && item.endpoint === subscription.endpoint) || null;
      base.matchedSubscription = matched;

      if (!matched) return { ...base, state: 'not_registered' };
      if (matched.active !== true || matched.last_error) return { ...base, state: 'delivery_error' };

      return { ...base, state: 'active' };
    },

    async refreshStatus(config = defaultConfig) {
      try {
        const data = await requestJson(config.statusUrl);
        return data.status || {};
      } catch (_) {
        return {};
      }
    },

    async enable(config = defaultConfig) {
      try {
        const before = await this.diagnose(config);
        if (before.state === 'active') {
          return { ok: true, state: 'active', status: before.status, message: 'Los avisos ya están activos en este dispositivo.' };
        }
        if (['ios_requires_pwa', 'unsupported', 'insecure_context', 'server_unconfigured', 'denied'].includes(before.state)) {
          return { ok: false, state: before.state, message: stateSummaries[before.state] };
        }

        const permission = Notification.permission === 'granted'
          ? 'granted'
          : await Notification.requestPermission();
        if (permission !== 'granted') {
          const state = permission === 'denied' ? 'denied' : 'default';
          return { ok: false, state, message: stateSummaries[state] };
        }

        const keyData = await requestJson(config.publicKeyUrl);
        if (keyData.configured === false || !keyData.publicKey) {
          return { ok: false, state: 'server_unconfigured', message: stateSummaries.server_unconfigured };
        }

        const registration = await registerServiceWorker();
        if (!registration) {
          return { ok: false, state: 'service_worker_error', message: stateSummaries.service_worker_error };
        }

        await navigator.serviceWorker.ready;
        let subscription = await registration.pushManager.getSubscription();
        if (subscription && !sameApplicationKey(subscription, keyData.publicKey)) {
          await subscription.unsubscribe();
          subscription = null;
        }

        if (!subscription) {
          subscription = await registration.pushManager.subscribe({
            userVisibleOnly: true,
            applicationServerKey: urlBase64ToUint8Array(keyData.publicKey),
          });
        }

        const json = subscription.toJSON();
        if (!json.endpoint || !json.keys?.p256dh || !json.keys?.auth) {
          return { ok: false, state: 'unknown', message: 'El navegador no entregó los datos completos de la suscripción push.' };
        }

        const encodings = supportedEncodings();
        const contentEncoding = encodings.includes('aes128gcm') ? 'aes128gcm' : (encodings[0] || null);

        await requestJson(config.subscriptionUrl, {
          method: 'POST',
          headers: jsonHeaders(),
          body: JSON.stringify({
            endpoint: json.endpoint,
            keys: json.keys,
            contentEncoding,
          }),
        });

        const after = await this.diagnose(config);
        if (after.state !== 'active') {
          return { ok: false, state: after.state, status: after.status, message: stateSummaries[after.state] || stateSummaries.unknown };
        }

        return { ok: true, state: 'active', status: after.status, message: 'Notificaciones activadas en este dispositivo.' };
      } catch (error) {
        return { ok: false, state: 'unknown', message: pushErrorMessage(error, 'activar los avisos en este dispositivo') };
      }
    },

    async disable(config = defaultConfig) {
      try {
        const registration = await registerServiceWorker();
        if (!registration) {
          return { ok: false, state: 'service_worker_error', message: stateSummaries.service_worker_error };
        }

        const subscription = await registration.pushManager.getSubscription().catch(() => null);
        if (!subscription?.endpoint) {
          const diagnosis = await this.diagnose(config);
          return { ok: false, state: diagnosis.state, status: diagnosis.status, message: 'Este dispositivo no tiene una suscripción push activa.' };
        }

        await requestJson(config.subscriptionUrl, {
          method: 'DELETE',
          headers: jsonHeaders(),
          body: JSON.stringify({ endpoint: subscription.endpoint }),
        });

        const unsubscribed = await subscription.unsubscribe();
        if (!unsubscribed) {
          return { ok: false, state: 'unknown', message: 'El servidor eliminó el registro, pero el navegador no confirmó la baja. Recarga la página.' };
        }

        const after = await this.diagnose(config);
        return { ok: true, state: after.state, status: after.status, message: 'Avisos desactivados en este dispositivo.' };
      } catch (error) {
        return { ok: false, state: 'unknown', message: pushErrorMessage(error, 'desactivar los avisos en este dispositivo') };
      }
    },

    async test(config = defaultConfig) {
      try {
        const result = await requestJson(config.testUrl, {
          method: 'POST',
          headers: jsonHeaders(),
          body: JSON.stringify({}),
        });
        const ok = result.ok === true;
        const message = result.message
          || (ok ? 'Notificación de prueba enviada.' : (Array.isArray(result.errors) && result.errors[0]) || 'No se pudo enviar la prueba.');
        return { ok, status: result.status, sent: result.sent || 0, failed: result.failed || 0, message };
      } catch (error) {
        return {
          ok: false,
          status: error.data?.status,
          sent: error.data?.sent || 0,
          failed: error.data?.failed || 0,
          message: pushErrorMessage(error, 'enviar la notificación de prueba'),
        };
      }
    },
  };

  window.enablePush = async () => {
    const result = await window.PushNotifications.enable();
    alert(result.message);
    document.querySelectorAll('[data-push-card]').forEach(card => initPushCard(card));
    return result;
  };

  const initPushCard = card => {
    if (card.dataset.pushReady === '1') return;
    card.dataset.pushReady = '1';

    const config = configForCard(card);
    const badge = card.querySelector('[data-push-badge]');
    const summary = card.querySelector('[data-push-summary]');
    const detail = card.querySelector('[data-push-detail]');
    const feedback = card.querySelector('[data-push-feedback]');
    const enableBtn = card.querySelector('[data-push-enable]');
    const testBtn = card.querySelector('[data-push-test]');
    const disableBtn = card.querySelector('[data-push-disable]');
    const refreshBtn = card.querySelector('[data-push-refresh]');
    let busy = false;

    const actionButtons = [enableBtn, testBtn, disableBtn, refreshBtn].filter(Boolean);

    const setBusy = value => {
      busy = value;
      card.setAttribute('aria-busy', value ? 'true' : 'false');
      actionButtons.forEach(button => { button.disabled = value; });
    };

    const render = async (message = '', isError = false) => {
      let diagnosis;
      try {
        diagnosis = await window.PushNotifications.diagnose(config);
      } catch (error) {
        diagnosis = {
          state: 'unknown',
          status: {},
          statusError: pushErrorMessage(error, 'consultar el estado'),
          localSubscription: null,
          matchedSubscription: null,
          localError: '',
        };
      }

      const state = diagnosis.state || 'unknown';
      const status = diagnosis.status || {};
      const matched = diagnosis.matchedSubscription;

      if (badge) {
        badge.textContent = stateLabels[state] || stateLabels.unknown;
        badge.dataset.tone = stateTones[state] || 'neutral';
      }
      if (summary) summary.textContent = stateSummaries[state] || stateSummaries.unknown;

      if (detail) {
        const lines = [];
        if (diagnosis.statusError) lines.push('No se pudo consultar el servidor: ' + diagnosis.statusError);
        if (status.configured === false) lines.push('Servidor: notificaciones push sin configurar (faltan claves VAPID).');
        if (diagnosis.localError) lines.push(diagnosis.localError);
        if (typeof status.subscriptionCount === 'number') lines.push('Dispositivos guardados en tu cuenta: ' + status.subscriptionCount);
        if (matched) {
          if (matched.last_success_at) lines.push('Última entrega correcta: ' + formatDate(matched.last_success_at));
          if (matched.last_failure_at) lines.push('Último fallo: ' + formatDate(matched.last_failure_at));
          if (matched.last_error) lines.push('Detalle del fallo: ' + matched.last_error);
        }
        const detailText = lines.join(' · ');
        detail.textContent = detailText;
        detail.hidden = detailText === '';
      }

      if (feedback) {
        feedback.textContent = message;
        feedback.hidden = message === '';
        feedback.classList.toggle('is-error', Boolean(isError));
        if (message) feedback.setAttribute('role', isError ? 'alert' : 'status');
      }

      const active = state === 'active';
      if (enableBtn) {
        enableBtn.hidden = ['active', 'unsupported', 'insecure_context', 'ios_requires_pwa'].includes(state);
        enableBtn.disabled = busy;
        enableBtn.textContent = ['granted', 'default'].includes(state) ? 'Activar notificaciones' : 'Reintentar';
      }
      if (testBtn) {
        testBtn.hidden = !active;
        testBtn.disabled = busy || status.configured !== true;
      }
      if (disableBtn) {
        const canDisable = Boolean(diagnosis.localSubscription)
          && ['active', 'needs_resubscribe', 'not_registered', 'delivery_error', 'status_unavailable'].includes(state);
        disableBtn.hidden = !canDisable;
        disableBtn.disabled = busy;
      }
      if (refreshBtn) refreshBtn.disabled = busy;
    };

    const run = async action => {
      if (busy) return;
      setBusy(true);
      const result = await action().catch(error => ({
        ok: false,
        message: pushErrorMessage(error, 'gestionar las notificaciones'),
      }));
      setBusy(false);
      await render(result.message || '', !result.ok);
    };

    enableBtn?.addEventListener('click', () => run(() => window.PushNotifications.enable(config)));
    disableBtn?.addEventListener('click', () => run(() => window.PushNotifications.disable(config)));
    testBtn?.addEventListener('click', () => run(() => window.PushNotifications.test(config)));
    refreshBtn?.addEventListener('click', () => run(async () => {
      const diagnosis = await window.PushNotifications.diagnose(config);
      if (diagnosis.statusError) return { ok: false, message: 'No se pudo actualizar el estado: ' + diagnosis.statusError };
      return { ok: true, message: 'Estado actualizado.' };
    }));

    render();
  };

  const boot = () => document.querySelectorAll('[data-push-card]').forEach(card => initPushCard(card));
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
})();
