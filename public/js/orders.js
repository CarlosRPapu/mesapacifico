(()=>{
 const root=document.querySelector('[data-orders-root]'); if(!root)return;
 const reducedMotion=window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
 let lastPending=Number(root.dataset.pending||0);
 const tabs=[...document.querySelectorAll('[data-order-filter]')];
 const cards=[...document.querySelectorAll('[data-order-card]')];
 const empty=document.querySelector('[data-filter-empty]');
 const filterKey='restaurant_order_filter';

 function matches(status,filter){
   if(filter==='pending')return status==='pending';
   if(filter==='preparing')return status==='preparing';
   if(filter==='ready')return status==='ready';
   return !['paid','cancelled'].includes(status);
 }
 function applyFilter(filter){
   let visible=0;
   tabs.forEach(tab=>{const active=tab.dataset.orderFilter===filter;tab.classList.toggle('active',active);tab.setAttribute('aria-pressed',active?'true':'false');});
   cards.forEach((card,index)=>{
     const show=matches(card.dataset.status,filter);card.classList.toggle('hide',!show);
     if(show){visible++;if(!reducedMotion){card.style.setProperty('--order-delay',`${Math.min(index,6)*28}ms`);card.classList.remove('order-enter');void card.offsetWidth;card.classList.add('order-enter');}}
   });
   empty?.classList.toggle('hide',visible!==0);
   try{sessionStorage.setItem(filterKey,filter);}catch(_){ }
 }
 tabs.forEach(tab=>tab.addEventListener('click',()=>applyFilter(tab.dataset.orderFilter)));
 let initial='active';try{initial=sessionStorage.getItem(filterKey)||'active';}catch(_){}
 if(!tabs.some(t=>t.dataset.orderFilter===initial))initial='active';applyFilter(initial);

 async function poll(){
   try{
     const r=await fetch('/app/pedidos/poll',{headers:{Accept:'application/json'}});if(!r.ok)return;
     const d=await r.json();
     if(d.pending>lastPending){beep();root.classList.add('has-new-order');setTimeout(()=>root.classList.remove('has-new-order'),900);if(document.visibilityState==='hidden'&&'Notification'in window&&Notification.permission==='granted')new Notification('Nuevo pedido',{body:'Tienes un nuevo pedido por atender.'});}
     lastPending=d.pending;document.querySelectorAll('[data-pending-count]').forEach(x=>x.textContent=d.pending);
   }catch(_){}
 }
 function beep(){try{const C=window.AudioContext||window.webkitAudioContext;const c=new C(),o=c.createOscillator(),g=c.createGain();o.frequency.value=880;g.gain.value=.08;o.connect(g);g.connect(c.destination);o.start();setTimeout(()=>{o.stop();c.close();},220);}catch(_){}}
 setInterval(poll,8000);

 document.querySelectorAll('[data-eta-form]').forEach(form=>{
   const etaButtons=[...form.querySelectorAll('[data-eta]')];
   etaButtons.forEach(btn=>btn.addEventListener('click',()=>{
     const v=Number(btn.dataset.eta);form.querySelector('[name=estimated_minutes]').value=v;
     etaButtons.forEach(x=>x.classList.toggle('active',x===btn));
   }));
   form.addEventListener('submit',event=>{
     const submitter=event.submitter;if(!submitter)return;

     // El botón pulsado lleva el estado en name="status". Si lo deshabilitamos
     // antes de que el navegador serialice el formulario, ese valor deja de enviarse.
     // Copiamos primero la acción a un campo oculto para que siempre llegue al servidor.
     let statusInput=form.querySelector('[data-status-shadow]');
     if(!statusInput){
       statusInput=document.createElement('input');
       statusInput.type='hidden';
       statusInput.name='status';
       statusInput.dataset.statusShadow='1';
       form.appendChild(statusInput);
     }
     statusInput.value=submitter.value;

     form.querySelectorAll('button').forEach(b=>b.disabled=true);
     submitter.classList.add('is-working');
     submitter.dataset.original=submitter.textContent;
     submitter.textContent=submitter.value==='preparing'?'Aceptando…':submitter.value==='ready'?'Marcando listo…':submitter.value==='paid'?'Confirmando pago…':'Actualizando…';
   });
 });
})();
