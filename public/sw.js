const VERSION = 'v10';
const CACHE = `mesapacifico-${VERSION}`;
const LEGACY_PREFIXES = ['mesapacifico-', 'phygital-'];
const PRECACHE = ['/manifest.webmanifest', '/icons/icon-192.png', '/icons/icon-512.png'];
// Rutas públicas que conviene conservar para que la carta y el estado del
// pedido sigan abriendo cuando el cliente pierde la señal. Nunca /app/.
const PUBLIC_EXACT = ['/', '/solicitar', '/prueba-gratis', '/terminos', '/privacidad'];
const PUBLIC_NAV = ['/menu/', '/mesa/', '/pedidos/', '/pedido/', '/u/', '/ubicacion/', '/l/'];
const PRIVATE_EXACT = ['/app', '/admin', '/login', '/pin', '/plan-expirado'];
const PRIVATE_PREFIXES = ['/app/', '/admin/', '/webhooks/', '/api/'];
const NETWORK_TIMEOUT_MS = 4500;
const OFFLINE_BODY = 'Sin conexión';

const isPublicNav = path =>
  PUBLIC_EXACT.includes(path) || PUBLIC_NAV.some(prefix => path.startsWith(prefix));

const isPrivatePath = path =>
  PRIVATE_EXACT.includes(path) || PRIVATE_PREFIXES.some(prefix => path.startsWith(prefix));

self.addEventListener('install', event => {
  event.waitUntil(
    caches.open(CACHE)
      .then(cache => Promise.all(PRECACHE.map(url => cache.add(url).catch(() => null))))
      .then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', event => {
  event.waitUntil(
    caches.keys()
      .then(keys => Promise.all(
        keys
          .filter(key => LEGACY_PREFIXES.some(prefix => key.startsWith(prefix)) && key !== CACHE)
          .map(key => caches.delete(key))
      ))
      .then(() => self.clients.claim())
  );
});

function offlineResponse() {
  return new Response(OFFLINE_BODY, {
    status: 503,
    statusText: 'Offline',
    headers: { 'Content-Type': 'text/plain; charset=utf-8' },
  });
}

function storeInCache(request, response) {
  const copy = response.clone();
  caches.open(CACHE).then(cache => cache.put(request, copy)).catch(() => {});
}

function networkFirst(request) {
  return new Promise(resolve => {
    let settled = false;
    const controller = new AbortController();
    const timer = setTimeout(() => {
      if (!settled) controller.abort();
    }, NETWORK_TIMEOUT_MS);

    const finish = response => {
      if (settled) return;
      settled = true;
      clearTimeout(timer);
      resolve(response);
    };

    const fallback = () => {
      caches.match(request)
        .then(cached => finish(cached || offlineResponse()))
        .catch(() => finish(offlineResponse()));
    };

    fetch(request, { signal: controller.signal, cache: 'no-cache' })
      .then(response => {
        if (response.ok) {
          storeInCache(request, response);
          finish(response);
          return;
        }
        if (response.status >= 500) {
          caches.match(request)
            .then(cached => finish(cached || response))
            .catch(() => finish(response));
          return;
        }
        finish(response);
      })
      .catch(fallback);
  });
}

function staleWhileRevalidate(request) {
  return caches.match(request).then(cached => {
    const network = fetch(request)
      .then(response => {
        if (response.ok) storeInCache(request, response);
        return response;
      })
      .catch(() => cached || offlineResponse());

    return cached || network;
  });
}

self.addEventListener('fetch', event => {
  const request = event.request;
  if (request.method !== 'GET') return;

  const url = new URL(request.url);
  if (url.origin !== self.location.origin) return;

  const path = url.pathname;

  // El panel autenticado, admin, webhooks y endpoints de sesión nunca se cachean.
  if (isPrivatePath(path)) return;

  // Navegación pública (landing, solicitud, carta, pedidos): red primero.
  // Así cada dispositivo recibe el HTML nuevo sin purgar cachés manualmente.
  if (request.mode === 'navigate') {
    if (isPublicNav(path)) {
      event.respondWith(networkFirst(request));
    }
    return;
  }

  // Catálogo público: red primero, con la última copia como respaldo offline.
  if (/^\/menu\/[^/]+\/catalogo$/.test(path)) {
    event.respondWith(networkFirst(request));
    return;
  }

  // CSS/JS/manifest: red primero para que una mejora no quede atrapada en caché vieja.
  if (path.startsWith('/css/') || path.startsWith('/js/') || path === '/manifest.webmanifest') {
    event.respondWith(networkFirst(request));
    return;
  }

  // Fotos subidas (logos, portadas, productos): red primero para reflejar
  // cambios de inmediato, con copia local como respaldo sin conexión.
  if (path.startsWith('/storage/')) {
    event.respondWith(networkFirst(request));
    return;
  }

  // Iconos, fuentes y recursos estáticos: caché con actualización en segundo plano.
  if (/\.(?:png|jpe?g|webp|gif|svg|ico|woff2?|ttf|otf)$/i.test(path)) {
    event.respondWith(staleWhileRevalidate(request));
  }
});

self.addEventListener('push', event => {
  let data = { title: 'Nuevo pedido', body: 'Tienes un nuevo pedido.', data: { url: '/app/operacion/pedidos' } };
  try { data = { ...data, ...event.data.json() }; } catch (_) {}

  const payload = data.data && typeof data.data === 'object' ? data.data : {};
  const url = payload.url || data.url || '/app/operacion/pedidos';

  event.waitUntil(self.registration.showNotification(data.title || 'Nuevo pedido', {
    body: data.body || 'Tienes un nuevo pedido.',
    icon: data.icon || '/icons/icon-192.png',
    badge: data.badge || '/icons/icon-192.png',
    tag: data.tag || payload.tag || undefined,
    renotify: Boolean(data.renotify ?? data.tag ?? payload.tag),
    data: { ...payload, url },
  }));
});

self.addEventListener('notificationclick', event => {
  event.notification.close();
  const url = event.notification.data?.url || '/app/operacion/pedidos';
  event.waitUntil(clients.matchAll({ type: 'window', includeUncontrolled: true }).then(list => {
    for (const client of list) {
      if ('focus' in client) {
        client.navigate(url);
        return client.focus();
      }
    }
    return clients.openWindow(url);
  }));
});
