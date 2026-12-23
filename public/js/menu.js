(()=>{
 const root=document.querySelector('[data-menu-root]'); if(!root)return;
 const restaurantId=root.dataset.restaurantId;
 const tableId=root.dataset.tableId||'0';
 const tableToken=root.dataset.tableToken||'';
 const canOrder=root.dataset.canOrder==='1';
 const serviceActive=root.dataset.serviceActive==='1';
 const cannotOrderMessage=serviceActive?'Para enviar un pedido, abre el menú desde el NFC o QR de tu mesa.':'Los pedidos están temporalmente inactivos.';
 const origin=root.dataset.origin||'direct';
 const sessionToken=root.dataset.sessionToken||'';
 const cartKey=`cart_${restaurantId}_${tableId}`;
 const noteKey=`order_note_${restaurantId}_${tableId}`;
 const lastOrderKey=`last_order_${restaurantId}_${tableId}`;
 const submitKey=`order_submit_key_${restaurantId}_${tableId}`;
 const queueKey=`order_queue_${restaurantId}_${tableId}`;
 const guestKey=`guest_token_${restaurantId}_${tableId}`;
 const aliasKey=`guest_alias_${restaurantId}_${tableId}`;
 const catalogKey=`menu_catalog_${restaurantId}`;
 const catalogUrl=root.dataset.catalogUrl||'';
 const reducedMotion=window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;

 const productDialog=document.getElementById('productDialog');
 const cartDialog=document.getElementById('cartDialog');
 const search=document.getElementById('menuSearch');
 const clearSearch=document.getElementById('clearSearch');
 const featuredSection=document.getElementById('featuredSection');
 const catalogSection=document.getElementById('catalogSection');
 const catalogTitle=document.getElementById('catalogTitle');
 const catalogEyebrow=document.getElementById('catalogEyebrow');
 const catalogMeta=document.getElementById('catalogMeta');
 const emptyState=document.getElementById('emptyState');
 const menuTools=document.querySelector('.menu-tools');
 const cartBar=document.getElementById('cartBar');
 const toastEl=document.getElementById('menuToast');
 const orderNotes=document.getElementById('orderNotes');
 const orderAlias=document.getElementById('orderAlias');
 const offlineBanner=document.getElementById('offlineBanner');
 const offlineQueueCount=document.getElementById('offlineQueueCount');
 const categoryButtons=[...document.querySelectorAll('[data-category-btn]')];
 const productCards=[...document.querySelectorAll('[data-product-card]')];
 const products={};
 document.querySelectorAll('[data-product-json]').forEach(s=>{try{const p=JSON.parse(s.textContent);products[p.id]=p;}catch(_){}});
 const combos={};
 document.querySelectorAll('[data-combo-json]').forEach(s=>{try{const c=JSON.parse(s.textContent);combos[c.id]=c;}catch(_){}});

 let cart=[];
 try{cart=JSON.parse(localStorage.getItem(cartKey)||'[]');if(!Array.isArray(cart))cart=[];}catch{cart=[];}
 // Compatibilidad con carritos de versiones anteriores: ya no usamos notas por producto.
 cart=cart.map(({product_id,combo_id,name,price,image,quantity,promotion})=>({product_id:product_id??null,combo_id:combo_id??null,name,price:Number(price),image,quantity,promotion:promotion||null}));
 let selected=null,selectedQty=1,toastTimer=null;

 const money=n=>new Intl.NumberFormat('es-CO',{style:'currency',currency:'COP',maximumFractionDigits:0}).format(Number(n)||0);
 const normalize=s=>String(s||'').normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase();
 const escapeHtml=s=>String(s).replace(/[&<>'"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[c]));
 const wait=ms=>new Promise(resolve=>setTimeout(resolve,ms));

 function toast(message,type='ok'){
   if(!toastEl)return;
   clearTimeout(toastTimer);
   toastEl.textContent=message;
   toastEl.dataset.type=type;
   toastEl.classList.add('show');
   toastTimer=setTimeout(()=>toastEl.classList.remove('show'),2200);
 }

 function pressPulse(el,className='is-pulsing'){
   if(!el||reducedMotion)return;
   el.classList.remove(className);
   void el.offsetWidth;
   el.classList.add(className);
   setTimeout(()=>el.classList.remove(className),420);
 }

 function bumpQty(ctrl){
   if(!ctrl||reducedMotion)return;
   const valueEl=ctrl.querySelector('[data-qty-value]');
   if(!valueEl)return;
   valueEl.classList.remove('is-bumped');
   void valueEl.offsetWidth;
   valueEl.classList.add('is-bumped');
   setTimeout(()=>valueEl.classList.remove('is-bumped'),220);
 }

 function persist(){
   localStorage.setItem(cartKey,JSON.stringify(cart));
   renderCartBar();
 }

 function cartItemFor(kind,id){
   const key=kind==='combo'?'combo_id':'product_id';
   return cart.find(x=>Number(x[key])===Number(id))||null;
 }

 function renderAddControls(){
   document.querySelectorAll('[data-add-control]').forEach(ctrl=>{
     const kind=ctrl.dataset.addKind==='combo'?'combo':'product';
     const id=ctrl.dataset.addControl;
     const item=cartItemFor(kind,id);
     const qty=item?item.quantity:0;
     const addBtn=ctrl.querySelector('.add-trigger');
     const qtyBar=ctrl.querySelector('[data-qty-bar]');
     ctrl.classList.toggle('has-qty',qty>0);
     if(addBtn)addBtn.classList.toggle('hidden',qty>0);
     if(qtyBar)qtyBar.classList.toggle('hidden',qty===0);
     if(qty>0&&item){
       const valueEl=ctrl.querySelector('[data-qty-value]');if(valueEl)valueEl.textContent=String(qty);
     }
   });
 }

 function changeCartQty(kind,id,delta){
   const item=cartItemFor(kind,id);
   if(!item)return;
   const next=Math.min(20,item.quantity+delta);
   if(next<=0){
     const idx=cart.indexOf(item);
     if(idx>=0)cart.splice(idx,1);
     toast(`${item.name} quitado del pedido`,'neutral');
    }else{
      item.quantity=next;
    }
    persist();
    if(next>0){
      const ctrl=document.querySelector(`[data-add-control="${id}"][data-add-kind="${kind==='combo'?'combo':'product'}"]`);
      bumpQty(ctrl);
    }
  }

 function renderCartBar(){
   const qty=cart.reduce((a,b)=>a+b.quantity,0);
   const total=cart.reduce((a,b)=>a+b.quantity*Number(b.price),0);
   document.getElementById('cartCount').textContent=qty;
   document.getElementById('cartTotal').textContent=money(total);
   cartBar.classList.toggle('hidden',qty===0);
   renderAddControls();
 }

  function addToCart(product,quantity=1,sourceButton=null){
    if(!canOrder){toast(cannotOrderMessage,'warn');return false;}
    const existing=cart.find(x=>Number(x.product_id)===Number(product.id));
    if(existing){existing.quantity=Math.min(20,existing.quantity+quantity);existing.promotion=product.promotion||existing.promotion||null;}
    else cart.push({product_id:product.id,name:product.name,price:Number(product.price),image:product.image,quantity:Math.min(20,quantity),promotion:product.promotion||null});
    persist();
    const pulseTarget=sourceButton?.closest?.('[data-add-control]')||sourceButton;
    pressPulse(pulseTarget,'is-added');
    bumpQty(pulseTarget);
    pressPulse(cartBar,'is-pulsing');
    const promo=product.promotion;
    if(promo){
      const qty=cart.find(x=>Number(x.product_id)===Number(product.id))?.quantity||quantity;
      const missing=Math.max(0,(Number(promo.min_quantity)||1)-qty);
      if(missing>0)toast(`${product.name} agregado. Agrega ${missing} más y aprovecha ${promo.label}.`,'neutral');
      else toast(`${product.name} agregado. Promo ${promo.label} aplicada al confirmar.`);
    }else{
      toast(`${product.name} agregado al pedido`);
    }
    return true;
  }

  // Los combos comparten el mismo carrito que los platos: se guardan con
  // combo_id para que el backend cobre el precio fijo del combo y descuente el
  // stock de cada componente.
  function addComboToCart(combo,quantity=1,sourceButton=null){
    if(!canOrder){toast(cannotOrderMessage,'warn');return false;}
    const existing=cart.find(x=>Number(x.combo_id)===Number(combo.id));
    if(existing){existing.quantity=Math.min(20,existing.quantity+quantity);}
    else cart.push({product_id:null,combo_id:combo.id,name:combo.name,price:Number(combo.price),image:combo.image,quantity:Math.min(20,quantity),promotion:null});
    persist();
    const pulseTarget=sourceButton?.closest?.('[data-add-control]')||sourceButton;
    pressPulse(pulseTarget,'is-added');
    bumpQty(pulseTarget);
    pressPulse(cartBar,'is-pulsing');
    toast(`${combo.name} agregado al pedido`);
    return true;
  }

  // La misma clave de idempotencia se reutiliza mientras el envío no se
  // confirme, para que un reintento por internet lento no duplique el pedido.
  function getSubmitKey(){
    let key='';
    try{key=localStorage.getItem(submitKey)||'';}catch(_){}
    key=key.trim();
    if(!key){
      key=window.crypto?.randomUUID?window.crypto.randomUUID():String(Date.now())+'-'+Math.random().toString(36).slice(2);
      try{localStorage.setItem(submitKey,key);}catch(_){}
    }
    return key;
  }

 function clearSubmitKey(){
   try{localStorage.removeItem(submitKey);}catch(_){}
 }

 function getGuestToken(){
   let token='';
   try{token=localStorage.getItem(guestKey)||'';}catch(_){}
   token=token.trim();
   if(!token){
     token=window.crypto?.randomUUID?window.crypto.randomUUID():String(Date.now())+'-'+Math.random().toString(36).slice(2);
     try{localStorage.setItem(guestKey,token);}catch(_){}
   }
   return token;
 }

 function currentAlias(){
   return (orderAlias?.value||'').trim();
 }

 function openProduct(id){
   selected=products[id];if(!selected)return;
   selectedQty=1;
   document.getElementById('dialogQty').textContent='1';
   document.getElementById('dialogName').textContent=selected.name;
   document.getElementById('dialogDescription').textContent=selected.description||'';
   document.getElementById('dialogPrice').textContent=money(selected.price);
   const img=document.getElementById('dialogImage');
   if(selected.image){img.src=selected.image;img.alt=selected.name;img.style.display='block';}
   else{img.removeAttribute('src');img.alt='';img.style.display='none';}
   updateDialog();
   productDialog.classList.remove('closing');
   productDialog.showModal();
 }

 async function closeDialog(dialog){
   if(!dialog?.open)return;
   if(reducedMotion){dialog.close();return;}
   dialog.classList.add('closing');
   await wait(140);
   dialog.close();dialog.classList.remove('closing');
 }

 function updateDialog(){
   document.getElementById('dialogQty').textContent=selectedQty;
   document.getElementById('dialogAdd').textContent=(canOrder?'Agregar al pedido · ':'Solo consulta · ')+money(Number(selected.price)*selectedQty);
 }

 function setCategory(value,{clearQuery=false,scrollButton=false}={}){
   root.dataset.category=value;
   if(clearQuery&&search){search.value='';clearSearch?.classList.add('hidden');}
   categoryButtons.forEach(b=>{const active=b.dataset.category===value;b.classList.toggle('active',active);b.setAttribute('aria-pressed',active?'true':'false');});
   if(scrollButton){categoryButtons.find(b=>b.dataset.category===value)?.scrollIntoView({behavior:reducedMotion?'auto':'smooth',block:'nearest',inline:'center'});}
   filter(true);
 }

 function setAllCategoryWithoutFiltering(){
   root.dataset.category='all';
   categoryButtons.forEach(b=>{const active=b.dataset.category==='all';b.classList.toggle('active',active);b.setAttribute('aria-pressed',active?'true':'false');});
 }

 function animateVisibleCards(){
   if(reducedMotion)return;
   const visible=productCards.filter(card=>!card.classList.contains('hidden')).slice(0,18);
   if(!visible.length)return;
   // Una sola lectura de layout para reiniciar todas las animaciones.
   visible.forEach(card=>card.classList.remove('filter-enter'));
   void visible[0].offsetWidth;
   visible.forEach((card,index)=>{
     window.MenuUI?.revealNow(card);
     card.style.setProperty('--enter-delay',`${Math.min(index,8)*42}ms`);
     card.style.willChange='transform, opacity';
     card.classList.add('filter-enter');
   });
 }

 function filter(animate=false){
   const raw=search?.value.trim()||'';
   const q=normalize(raw);
   const cat=root.dataset.category||'all';
   let visible=0,currentCategory='Todos';
   const activeBtn=categoryButtons.find(b=>b.dataset.category===cat);if(activeBtn)currentCategory=activeBtn.dataset.categoryName||activeBtn.textContent.trim();
   productCards.forEach(card=>{
     const categoryMatch=cat==='all'||card.dataset.category===cat;
     const searchMatch=!q||normalize(card.dataset.search).includes(q);
     const show=categoryMatch&&searchMatch;
     card.classList.toggle('hidden',!show);
     if(show)visible++;
   });
   const hasFilter=cat!=='all'||q!=='';
   featuredSection?.classList.toggle('hidden',hasFilter);
   clearSearch?.classList.toggle('hidden',q==='');
   emptyState?.classList.toggle('hidden',visible!==0);
   if(q){catalogEyebrow.textContent='Búsqueda';catalogTitle.textContent=`Resultados para “${raw}”`;catalogMeta.textContent=`${visible} ${visible===1?'resultado':'resultados'}`;}
   else if(cat!=='all'){catalogEyebrow.textContent='Categoría';catalogTitle.textContent=currentCategory;catalogMeta.textContent=`${visible} ${visible===1?'opción':'opciones'}`;}
   else{catalogEyebrow.textContent='Carta completa';catalogTitle.textContent='Nuestro menú';catalogMeta.textContent=`${visible} ${visible===1?'opción':'opciones'}`;}
   if(animate)animateVisibleCards();
 }

 root.addEventListener('click',event=>{
   const decProduct=event.target.closest('[data-qty-dec-product]');
   if(decProduct){event.stopPropagation();changeCartQty('product',decProduct.dataset.qtyDecProduct,-1);return;}
   const incProduct=event.target.closest('[data-qty-inc-product]');
   if(incProduct){event.stopPropagation();changeCartQty('product',incProduct.dataset.qtyIncProduct,1);return;}
   const decCombo=event.target.closest('[data-qty-dec-combo]');
   if(decCombo){event.stopPropagation();changeCartQty('combo',decCombo.dataset.qtyDecCombo,-1);return;}
   const incCombo=event.target.closest('[data-qty-inc-combo]');
   if(incCombo){event.stopPropagation();changeCartQty('combo',incCombo.dataset.qtyIncCombo,1);return;}
 });
 document.querySelectorAll('[data-add-product]').forEach(b=>b.addEventListener('click',event=>{
   event.stopPropagation();
   const product=products[b.dataset.addProduct];if(product)addToCart(product,1,b);
 }));
 document.querySelectorAll('[data-add-combo]').forEach(b=>b.addEventListener('click',event=>{
   event.stopPropagation();
   const combo=combos[b.dataset.addCombo];if(combo)addComboToCart(combo,1,b);
 }));
 document.querySelectorAll('[data-open-product]').forEach(b=>b.addEventListener('click',()=>openProduct(b.dataset.openProduct)));
 document.getElementById('qtyMinus').addEventListener('click',e=>{selectedQty=Math.max(1,selectedQty-1);updateDialog();pressPulse(e.currentTarget);});
 document.getElementById('qtyPlus').addEventListener('click',e=>{selectedQty=Math.min(20,selectedQty+1);updateDialog();pressPulse(e.currentTarget);});
 document.getElementById('dialogAdd').addEventListener('click',async e=>{
   if(!selected)return;
   if(addToCart(selected,selectedQty,e.currentTarget))await closeDialog(productDialog);
 });
 document.getElementById('closeProduct').addEventListener('click',()=>closeDialog(productDialog));
 cartBar.addEventListener('click',()=>{renderCartDialog();cartDialog.classList.remove('closing');cartDialog.showModal();});
 document.getElementById('closeCart').addEventListener('click',()=>closeDialog(cartDialog));

 function renderCartDialog(){
   const box=document.getElementById('cartItems');box.innerHTML='';
   cart.forEach((item,i)=>{
     const row=document.createElement('div');row.className='cart-item';
     row.innerHTML=`<div class="cart-thumb">${item.image?`<img src="${escapeHtml(item.image)}" alt="" width="64" height="64" decoding="async">`:''}</div><div><strong>${escapeHtml(item.name)}</strong><div class="menu-price">${money(item.price)}</div></div><div class="cart-controls"><div class="qty"><button type="button" data-minus="${i}" aria-label="Quitar una unidad">−</button><strong>${item.quantity}</strong><button type="button" data-plus="${i}" aria-label="Agregar una unidad">+</button></div><button type="button" class="remove-item" data-remove="${i}">Quitar</button></div>`;
     box.appendChild(row);
   });
   box.querySelectorAll('[data-minus]').forEach(b=>b.onclick=()=>{const i=+b.dataset.minus;cart[i].quantity--;if(cart[i].quantity<1)cart.splice(i,1);persist();renderCartDialog();});
   box.querySelectorAll('[data-plus]').forEach(b=>b.onclick=()=>{const i=+b.dataset.plus;cart[i].quantity=Math.min(20,cart[i].quantity+1);persist();renderCartDialog();});
   box.querySelectorAll('[data-remove]').forEach(b=>b.onclick=()=>{cart.splice(+b.dataset.remove,1);persist();renderCartDialog();toast('Producto quitado','neutral');if(!cart.length)closeDialog(cartDialog);});
    document.getElementById('cartDialogTotal').textContent=money(cart.reduce((a,b)=>a+b.quantity*Number(b.price),0));
    renderCartPromotion();
    if(orderNotes)orderNotes.value=localStorage.getItem(noteKey)||'';
  }

  function renderCartPromotion(){
    const el=document.getElementById('cartPromotion');
    if(!el)return;
    let applied=null,near=null;
    cart.forEach(item=>{
      const promo=item.promotion;
      if(!promo)return;
      const minimum=Math.max(1,Number(promo.min_quantity)||1);
      const missing=Math.max(0,minimum-Number(item.quantity));
      const savings=Number(promo.estimated_savings)||0;
      if(missing===0){if(!applied||savings>applied.savings)applied={label:promo.label,savings};}
      else if(!near||savings>near.savings)near={label:promo.label,savings,missing};
    });
    if(applied){
      el.hidden=false;
      el.innerHTML=`<strong>Promo ${escapeHtml(applied.label)}</strong><span>Ahorro estimado: ${money(applied.savings)}. El descuento se confirma al enviar el pedido.</span>`;
    }else if(near){
      el.hidden=false;
      el.innerHTML=`<strong>Aprovecha ${escapeHtml(near.label)}</strong><span>Agrega ${near.missing} ${near.missing===1?'unidad más':'unidades más'} y ahorra hasta ${money(near.savings)}.</span>`;
    }else{
      el.hidden=true;el.textContent='';
    }
  }

  orderNotes?.addEventListener('input',()=>localStorage.setItem(noteKey,orderNotes.value));
  if(orderAlias){
    try{orderAlias.value=localStorage.getItem(aliasKey)||'';}catch(_){}
    orderAlias.addEventListener('input',()=>{try{localStorage.setItem(aliasKey,orderAlias.value.trim());}catch(_){}});
  }

  const isOnline=()=>navigator.onLine!==false;
  const readQueue=()=>{try{const q=JSON.parse(localStorage.getItem(queueKey)||'[]');return Array.isArray(q)?q:[];}catch(_){return[];}};
  function writeQueue(q){try{localStorage.setItem(queueKey,JSON.stringify(q));}catch(_){}updateOfflineBanner();}
  function buildFormData(p){
    const formData=new FormData();
    formData.append('items',JSON.stringify(p.items));
    if(p.notes)formData.append('notes',p.notes);
    if(p.payment_method)formData.append('payment_method',p.payment_method);
    if(p.cash_amount!==null&&p.cash_amount!==undefined)formData.append('cash_amount',String(p.cash_amount));
    if(p.idempotency_key)formData.append('idempotency_key',p.idempotency_key);
    if(p.diner_alias)formData.append('diner_alias',p.diner_alias);
    if(p.guest_token)formData.append('guest_token',p.guest_token);
    if(p.origin)formData.append('origin',p.origin);
    if(p.session_token)formData.append('session_token',p.session_token);
    return formData;
  }
  async function postOrder(token,payload){
    const controller=new AbortController();
    const timeout=setTimeout(()=>controller.abort(),20000);
    try{
      return await fetch(`/pedidos/dine_in/${encodeURIComponent(token)}`,{
        method:'POST',
        headers:{'Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},
        body:buildFormData(payload),signal:controller.signal
      });
    } finally {clearTimeout(timeout);}
  }
  function updateOfflineBanner(){
    const pending=readQueue().length;
    if(offlineBanner)offlineBanner.hidden=isOnline();
    if(offlineQueueCount){
      offlineQueueCount.hidden=pending===0;
      offlineQueueCount.textContent=pending===1?'1 pendiente':`${pending} pendientes`;
    }
  }
  function enqueueOrder(payload){
    const q=readQueue();
    q.push({...payload,token:tableToken,created_at:Date.now()});
    writeQueue(q);
    localStorage.removeItem(cartKey);localStorage.removeItem(noteKey);clearSubmitKey();
    cart=[];renderCartBar();
    if(cartDialog?.open)closeDialog(cartDialog);
    toast('Pedido guardado. Se enviará automáticamente cuando vuelva la conexión.','warn');
  }
  let syncingQueue=false;
  async function syncQueue(){
    if(syncingQueue||!isOnline()){updateOfflineBanner();return;}
    let q=readQueue();
    if(!q.length){updateOfflineBanner();return;}
    syncingQueue=true;
    try{
      while(q.length&&isOnline()){
        let res;
        try{res=await postOrder(q[0].token,q[0]);}
        catch(_){break;}
        if(res.ok){
          const data=await res.json().catch(()=>({}));
          const token=data.order?.tracking_token||data.reference?.tracking_token||data.token;
          if(token)localStorage.setItem(lastOrderKey,token);
          q.shift();writeQueue(q);
          toast('Pedido pendiente enviado ✓');
        }else if(res.status>=400&&res.status<500&&res.status!==408&&res.status!==429){
          q.shift();writeQueue(q);
          toast('Un pedido guardado fue rechazado por el restaurante.','error');
        }else{break;}
      }
    }finally{syncingQueue=false;updateOfflineBanner();}
  }
  async function primeCatalogCache(){
    if(!catalogUrl)return;
    let cached=null;try{cached=JSON.parse(localStorage.getItem(catalogKey)||'null');}catch(_){cached=null;}
    const headers={'Accept':'application/json'};
    if(cached?.etag)headers['If-None-Match']=cached.etag;
    try{
      const res=await fetch(catalogUrl,{headers});
      if(res.status===304)return;
      if(!res.ok)return;
      const payload=await res.json().catch(()=>null);
      if(!payload)return;
      try{localStorage.setItem(catalogKey,JSON.stringify({etag:res.headers.get('ETag'),version:payload.version,payload,saved_at:Date.now()}));}catch(_){}
      if(payload.version)root.dataset.catalogVersion=payload.version;
    }catch(_){/* sin red: seguimos con la copia local del navegador */}
  }

  document.getElementById('sendOrder').addEventListener('click',async()=>{
    if(!cart.length){toast('Agrega al menos un producto antes de enviar.','warn');return;}
    if(!canOrder||!tableToken){toast(cannotOrderMessage,'warn');return;}
    const btn=document.getElementById('sendOrder');
    const picker=document.querySelector('[data-payment-picker]');
    const method=picker&&window.PaymentMethodsUI?window.PaymentMethodsUI.selected(picker):null;
    const digital=picker&&window.PaymentMethodsUI?window.PaymentMethodsUI.isDigital(picker):false;
    const proof=picker&&window.PaymentMethodsUI?window.PaymentMethodsUI.proofFile(picker):null;
    const cashAmount=picker&&window.PaymentMethodsUI?window.PaymentMethodsUI.cashAmount(picker):null;
    if(picker&&digital&&picker.dataset.proofRequired==='1'&&!proof&&isOnline()){
      if(window.PaymentMethodsUI)window.PaymentMethodsUI.showError(picker,'Adjunta el comprobante (JPG, PNG o WEBP de hasta 5 MB) para continuar.');
      picker.scrollIntoView({behavior:reducedMotion?'auto':'smooth',block:'center'});
      return;
    }
    if(picker&&digital&&picker.dataset.proofRequired==='1'&&!isOnline()){
      toast('Sin conexión no podemos adjuntar el comprobante. Reconéctate o elige otro medio de pago.','warn');
      return;
    }
    if(picker&&window.PaymentMethodsUI)window.PaymentMethodsUI.showError(picker,'');
    const payload={items:cart.map(x=>x.combo_id?({combo_id:x.combo_id,quantity:x.quantity}):({product_id:x.product_id,quantity:x.quantity})),notes:(orderNotes?.value||'').trim(),payment_method:method,cash_amount:cashAmount,idempotency_key:getSubmitKey(),diner_alias:currentAlias()||null,guest_token:getGuestToken(),origin,session_token:sessionToken||null};
    if(!isOnline()){enqueueOrder(payload);return;}
    btn.disabled=true;btn.classList.add('is-loading');btn.dataset.originalText=btn.dataset.originalText||'Enviar pedido';btn.textContent='Enviando pedido…';
    try{
      const formData=buildFormData(payload);
      if(proof)formData.append('payment_proof',proof);
      const controller=new AbortController();
      const timeout=setTimeout(()=>controller.abort(),20000);
      let res;
      try{
        res=await fetch(`/pedidos/dine_in/${encodeURIComponent(tableToken)}`,{
          method:'POST',headers:{'Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},
          body:formData,signal:controller.signal
        });
      }finally{clearTimeout(timeout);}
      const data=await res.json().catch(()=>({}));
      if(!res.ok){
        const message=(data.errors?Object.values(data.errors).flat()[0]:data.message)||'No se pudo enviar el pedido.';
        throw new Error(message);
      }
      const token=data.order?.tracking_token||data.reference?.tracking_token||data.token;
      if(!token)throw new Error('No se pudo obtener la referencia del pedido.');
      localStorage.removeItem(cartKey);localStorage.removeItem(noteKey);clearSubmitKey();localStorage.setItem(lastOrderKey,token);
      btn.textContent='Pedido enviado ✓';btn.classList.remove('is-loading');btn.classList.add('is-success');
      await wait(reducedMotion?50:420);location.href=`/pedido/${encodeURIComponent(token)}`;
    }catch(e){
      if(!isOnline()||e.name==='AbortError'||e instanceof TypeError){enqueueOrder(payload);btn.disabled=false;btn.classList.remove('is-loading');btn.textContent='Enviar pedido';return;}
      toast(e.message||'No se pudo enviar el pedido.','error');btn.disabled=false;btn.classList.remove('is-loading');btn.textContent='Enviar pedido';
    }
  });

 search?.addEventListener('input',()=>{
   if(search.value.trim()&&root.dataset.category!=='all')setAllCategoryWithoutFiltering();
   filter(false);
 });
 search?.addEventListener('search',()=>filter(true));
 clearSearch?.addEventListener('click',()=>{search.value='';search.focus();filter(true);});
 categoryButtons.forEach(b=>b.addEventListener('click',()=>setCategory(b.dataset.category,{clearQuery:true,scrollButton:true})));
 document.getElementById('showAllProducts')?.addEventListener('click',()=>{setCategory('all',{clearQuery:true});catalogSection?.scrollIntoView({behavior:reducedMotion?'auto':'smooth',block:'start'});});
 document.getElementById('resetFilters')?.addEventListener('click',()=>setCategory('all',{clearQuery:true}));
 document.querySelectorAll('.product-photo img, .feature-photo img, .dialog-hero img').forEach(img=>{img.addEventListener('error',()=>{img.style.display='none';});});

 // Da profundidad al bloque pegajoso al desplazarse sin medir el DOM en cada scroll.
 if(menuTools){
   const sentinel=document.createElement('div');
   sentinel.setAttribute('aria-hidden','true');
   sentinel.style.cssText='height:0;margin:0;padding:0;border:0;pointer-events:none';
   menuTools.parentNode?.insertBefore(sentinel,menuTools);
   if('IntersectionObserver' in window){
     new IntersectionObserver(entries=>{
       const entry=entries[entries.length-1];
       if(entry)menuTools.classList.toggle('is-stuck',!entry.isIntersecting);
     },{rootMargin:'-69px 0px 0px 0px'}).observe(sentinel);
   }
 }

 // Cerrar diálogos tocando fuera del contenido.
 [productDialog,cartDialog].forEach(dialog=>dialog?.addEventListener('click',e=>{if(e.target===dialog)closeDialog(dialog);}));

 const token=localStorage.getItem(lastOrderKey);
 if(token){fetch(`/pedido/${token}/status`,{headers:{'Accept':'application/json'}}).then(r=>r.ok?r.json():Promise.reject()).then(s=>{if(!['delivered','paid','cancelled'].includes(s.status)){const banner=document.getElementById('activeOrder');banner.classList.remove('hide');banner.querySelector('a').href=`/pedido/${token}`;}else{localStorage.removeItem(lastOrderKey);}}).catch(()=>localStorage.removeItem(lastOrderKey));}

  window.addEventListener('online',()=>{updateOfflineBanner();syncQueue();});
  window.addEventListener('offline',updateOfflineBanner);
  setInterval(()=>{if(isOnline())syncQueue();},30000);

  renderCartBar();filter(false);updateOfflineBanner();syncQueue();primeCatalogCache();
})();
