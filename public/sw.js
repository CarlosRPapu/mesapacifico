const CACHE='phygital-v7';
const STATIC=['/icons/icon-192.png','/icons/icon-512.png','/manifest.webmanifest'];
// Rutas públicas que sí conviene conservar para que la carta y el estado del
// pedido sigan abriendo cuando el cliente pierde la señal. Nunca /app/.
const PUBLIC_NAV=['/menu/','/pedidos/','/pedido/','/u/','/ubicacion/'];
const isPublicNav=path=>PUBLIC_NAV.some(prefix=>path.startsWith(prefix));

self.addEventListener('install',event=>{
 event.waitUntil(caches.open(CACHE).then(cache=>cache.addAll(STATIC)).then(()=>self.skipWaiting()));
});

self.addEventListener('activate',event=>{
 event.waitUntil(Promise.all([
   caches.keys().then(keys=>Promise.all(keys.filter(k=>k.startsWith('phygital-')&&k!==CACHE).map(k=>caches.delete(k)))),
   self.clients.claim()
 ]));
});

self.addEventListener('fetch',event=>{
 const req=event.request;
 if(req.method!=='GET')return;
 const url=new URL(req.url);
 if(url.origin!==self.location.origin)return;

 // Navegaciones: red primero. Solo las rutas públicas se guardan para el modo
 // sin conexión; el panel autenticado (/app/) nunca se cachea.
 if(req.mode==='navigate'){
   if(isPublicNav(url.pathname)){
     event.respondWith(fetch(req).then(res=>{
       if(res.ok){const clone=res.clone();caches.open(CACHE).then(cache=>cache.put(req,clone));}
       return res;
     }).catch(()=>caches.match(req)));
   }else{
     event.respondWith(fetch(req).catch(()=>caches.match(req)));
   }
   return;
 }

 // Catálogo público: red primero, con la última copia como respaldo offline.
 if(/^\/menu\/[^/]+\/catalogo$/.test(url.pathname)){
   event.respondWith(fetch(req).then(res=>{
     if(res.ok){const clone=res.clone();caches.open(CACHE).then(cache=>cache.put(req,clone));}
     return res;
   }).catch(()=>caches.match(req)));
   return;
 }

 // CSS/JS: red primero para que una mejora visual no quede atrapada en una caché vieja.
 if(url.pathname.startsWith('/css/')||url.pathname.startsWith('/js/')){
   event.respondWith(fetch(req).then(res=>{
     const clone=res.clone();caches.open(CACHE).then(cache=>cache.put(req,clone));return res;
   }).catch(()=>caches.match(req)));
   return;
 }

 // Imágenes de productos y recursos estáticos: caché con actualización en segundo plano.
 if(url.pathname.startsWith('/storage/')||/\.(?:png|jpe?g|webp|gif|svg|ico|woff2?|ttf|otf)$/i.test(url.pathname)){
   event.respondWith(caches.match(req).then(cached=>{
     const network=fetch(req).then(res=>{if(res.ok){const clone=res.clone();caches.open(CACHE).then(cache=>cache.put(req,clone));}return res;}).catch(()=>cached);
     return cached||network;
   }));
 }
});

self.addEventListener('push',event=>{
 let data={title:'Nuevo pedido',body:'Tienes un nuevo pedido.',data:{url:'/app/pedidos'}};
 try{data={...data,...event.data.json()};}catch(_){}
 event.waitUntil(self.registration.showNotification(data.title,{body:data.body,icon:'/icons/icon-192.png',badge:'/icons/icon-192.png',data:data.data||{url:'/app/pedidos'}}));
});

self.addEventListener('notificationclick',event=>{
 event.notification.close();const url=event.notification.data?.url||'/app/pedidos';
 event.waitUntil(clients.matchAll({type:'window',includeUncontrolled:true}).then(list=>{
   for(const client of list){if('focus' in client){client.navigate(url);return client.focus();}}
   return clients.openWindow(url);
 }));
});
