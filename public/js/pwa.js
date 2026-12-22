(()=>{
 let deferredPrompt=null;
 window.addEventListener('beforeinstallprompt',event=>{
   event.preventDefault();deferredPrompt=event;
   document.querySelectorAll('[data-install-app]').forEach(button=>button.classList.remove('hide'));
 });

 window.installRestaurantApp=async()=>{
   if(deferredPrompt){deferredPrompt.prompt();await deferredPrompt.userChoice;deferredPrompt=null;return;}
   const isiOS=/iphone|ipad|ipod/i.test(navigator.userAgent);
   alert(isiOS?'En iPhone: abre Compartir y elige “Añadir a pantalla de inicio”.':'Abre el menú del navegador y selecciona “Instalar aplicación” o “Añadir a pantalla de inicio”.');
 };

 if('serviceWorker' in navigator){
   window.addEventListener('load',async()=>{
     try{
       const registration=await navigator.serviceWorker.register('/sw.js',{updateViaCache:'none'});
       const checkForUpdate=()=>registration.update().catch(()=>{});
       checkForUpdate();
       document.addEventListener('visibilitychange',()=>{if(document.visibilityState==='visible')checkForUpdate();});
       window.addEventListener('online',checkForUpdate);
     }catch(_){}
   });
 }

 window.enablePush=async()=>{
   if(!('serviceWorker' in navigator)||!('PushManager' in window)||!('Notification' in window)){alert('Este navegador no permite notificaciones push.');return;}
   const permission=await Notification.requestPermission();if(permission!=='granted')return;
   try{
     const keyRes=await fetch('/app/push/public-key',{headers:{'Accept':'application/json'}});const {publicKey}=await keyRes.json();
     if(!publicKey){alert('Las notificaciones push todavía no están configuradas. Puedes seguir usando los pedidos normalmente en local.');return;}
     const reg=await navigator.serviceWorker.ready;
     const sub=await reg.pushManager.subscribe({userVisibleOnly:true,applicationServerKey:urlBase64ToUint8Array(publicKey)});
     const json=sub.toJSON();
     await fetch('/app/push/subscription',{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},body:JSON.stringify({endpoint:json.endpoint,keys:json.keys,contentEncoding:(PushManager.supportedContentEncodings||[])[0]||null})});
     alert('Avisos activados.');
   }catch(_){alert('No se pudieron activar los avisos en este dispositivo. El sistema seguirá funcionando sin ellos.');}
 };

 function urlBase64ToUint8Array(base64String){const padding='='.repeat((4-base64String.length%4)%4);const base64=(base64String+padding).replace(/-/g,'+').replace(/_/g,'/');const raw=atob(base64);return Uint8Array.from([...raw].map(c=>c.charCodeAt(0)));}
})();
