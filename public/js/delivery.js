(()=>{
 const root=document.querySelector('[data-delivery-root]');if(!root)return;
 const endpoint=root.dataset.endpoint;
 const restaurantId=Number(root.dataset.restaurantId);
 const canOrder=root.dataset.canOrder==='1';
 const hasWa=root.dataset.hasWa==='1';
 const waBase=root.dataset.waBase||'';
 const businessName=root.dataset.businessName||'';
 const cartKey=`delivery_cart_${restaurantId}`;
 const noteKey=`delivery_note_${restaurantId}`;
 const zoneKey=`delivery_zone_${restaurantId}`;
 const submitKey=`delivery_submit_key_${restaurantId}`;
 const reduced=window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
 const money=n=>new Intl.NumberFormat('es-CO',{style:'currency',currency:'COP',maximumFractionDigits:0}).format(Number(n)||0);
 const $=sel=>document.querySelector(sel);
 const escapeHtml=s=>String(s).replace(/[&<>'"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[c]));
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
 function clearSubmitKey(){try{localStorage.removeItem(submitKey);}catch(_){}}
 const products={};
 document.querySelectorAll('[data-product-json]').forEach(s=>{try{const p=JSON.parse(s.textContent);products[p.id]=p;}catch(_){}});
 const combos={};
 document.querySelectorAll('[data-combo-json]').forEach(s=>{try{const c=JSON.parse(s.textContent);combos[c.id]=c;}catch(_){}});

 const cartBar=$('#deliveryCartBar');
 const cartDialog=$('#deliveryCart');
 const cartItemsEl=$('#deliveryCartItems');
 const emptyEl=$('#deliveryCartEmpty');
 const zoneSelect=$('#deliveryZone');
 const nameInput=$('#deliveryName');
 const phoneInput=$('#deliveryPhone');
 const addressInput=$('#deliveryAddress');
 const notesInput=$('#deliveryNotes');
 const refInput=$('#deliveryRef');
 const mapEl=$('#deliveryMap');
 const mapStatus=$('#deliveryMapStatus');
 const pinStatus=$('#deliveryPinStatus');
 const searchMapBtn=$('#deliverySearchMap');
 const locateBtn=$('#deliveryLocate');
 const mapToggleBtn=$('#deliveryMapToggle');
 const latInput=$('#deliveryLat');
 const lngInput=$('#deliveryLng');
 const referenceInput=$('#deliveryReference');
 const productDialog=$('#deliveryProductDialog');
 const productImage=$('#deliveryProductImage');
 const productFallback=$('#deliveryProductFallback');
 const productTitle=$('#deliveryProductTitle');
 const productCategory=$('#deliveryProductCategory');
 const productDescription=$('#deliveryProductDescription');
 const productPrice=$('#deliveryProductPrice');
 const productQtyEl=$('#deliveryProductQty');
 const productNote=$('#deliveryProductNote');
 const productAddBtn=$('#deliveryProductAdd');
 const fb=$('[data-feedback]');
 const submitBtn=$('#deliverySubmit');
 const toastEl=$('#deliveryToast');

 let cart=[];
 try{cart=JSON.parse(localStorage.getItem(cartKey)||'[]');if(!Array.isArray(cart))cart=[];}catch(_){cart=[];}
 cart=cart.filter(i=>i&&(products[i.product_id]||combos[i.combo_id])).map(({product_id,combo_id,name,price,image,quantity,note})=>({product_id:product_id??null,combo_id:combo_id??null,name,price:Number(price)||0,image,quantity:Math.max(1,Number(quantity)||1),note:note||null}));

 let toastTimer=null;
 function toast(message,type='ok'){
   if(!toastEl)return;
   clearTimeout(toastTimer);
   toastEl.textContent=message;
   toastEl.dataset.type=type;
   toastEl.classList.add('show');
   toastTimer=setTimeout(()=>toastEl.classList.remove('show'),2000);
 }
 function save(){try{localStorage.setItem(cartKey,JSON.stringify(cart));}catch(_){}}
 function count(){return cart.reduce((n,i)=>n+i.quantity,0);}
 function subtotal(){return cart.reduce((s,i)=>s+i.price*i.quantity,0);}
 function zoneFee(){const opt=zoneSelect?.selectedOptions?.[0];return opt?Number(opt.dataset.fee)||0:0;}
 function total(){return subtotal()+zoneFee();}

 const DEFAULT_LAT=parseFloat(root.dataset.defaultLat)||4.7110;
 const DEFAULT_LNG=parseFloat(root.dataset.defaultLng)||-74.0721;
 const restLat=parseFloat(root.dataset.restaurantLat);
 const restLng=parseFloat(root.dataset.restaurantLng);
 const hasRestCoords=Number.isFinite(restLat)&&Number.isFinite(restLng)&&!(restLat===0&&restLng===0);
 let map=null,marker=null,mapVisible=false,pinConfirmed=false,locating=false;

 function updatePinStatus(){
   if(!pinStatus)return;
   if(pinConfirmed){
     pinStatus.textContent='📍 Ubicación confirmada en el mapa';
     pinStatus.classList.add('ok');
     pinStatus.classList.remove('warn');
   }else{
     pinStatus.textContent='⚠️ Falta marcar tu ubicación en el mapa';
     pinStatus.classList.add('warn');
     pinStatus.classList.remove('ok');
   }
 }

 function setMapStatus(text,type=''){
   if(!mapStatus)return;
   mapStatus.textContent=text;
   mapStatus.dataset.type=type;
 }
 function writePin(lat,lng){
   if(latInput)latInput.value=String(lat);
   if(lngInput)lngInput.value=String(lng);
 }
 function ensureMarker(lat,lng){
   const L=window.L;
   if(!L||!map)return null;
   if(marker){marker.setLatLng([lat,lng]);return marker;}
   marker=L.marker([lat,lng],{draggable:true}).addTo(map);
   marker.on('dragend',()=>{const p=marker.getLatLng();applyPin(p.lat,p.lng,false);setMapStatus('Pin actualizado. Revisa que sea tu dirección.','ok');});
   return marker;
 }
 function applyPin(lat,lng,center=true){
   if(!Number.isFinite(lat)||!Number.isFinite(lng))return;
   ensureMarker(lat,lng);
   if(center&&map)map.setView([lat,lng],Math.max(map.getZoom(),16));
   writePin(lat,lng);
   pinConfirmed=true;
   updatePinStatus();
 }
 function initMap(){
   if(map)return;
   const L=window.L;
   if(!L){
     if(mapEl)mapEl.innerHTML='<div style="padding:14px;color:#f0a6a6;font-size:.85rem">El mapa no está disponible ahora. Escribe tu dirección y el restaurante la usará.</div>';
     return;
   }
   const startLat=hasRestCoords?restLat:DEFAULT_LAT;
   const startLng=hasRestCoords?restLng:DEFAULT_LNG;
   map=L.map(mapEl,{scrollWheelZoom:false}).setView([startLat,startLng],15);
   L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,attribution:'&copy; OpenStreetMap'}).addTo(map);
   ensureMarker(startLat,startLng);
   map.on('click',event=>{applyPin(event.latlng.lat,event.latlng.lng);setMapStatus('Pin movido. Revisa que sea tu dirección.','ok');});
   setMapStatus(hasRestCoords?'Mapa centrado en el restaurante. Arrastra el pin a tu dirección.':'Mueve el pin a tu dirección o usa tu ubicación actual.','');
 }
 function openCart(){
   if(!cartDialog)return;
   if(!cartDialog.open)cartDialog.showModal();
   requestAnimationFrame(()=>{if(mapVisible){initMap();if(map)map.invalidateSize();}});
 }
 function showMap(){
   if(mapEl)mapEl.classList.remove('hidden');
   mapVisible=true;
   if(mapToggleBtn){mapToggleBtn.setAttribute('aria-expanded','true');mapToggleBtn.textContent='Ocultar mapa';}
   initMap();
   requestAnimationFrame(()=>{if(map)map.invalidateSize();});
 }
 function hideMap(){
   if(mapEl)mapEl.classList.add('hidden');
   mapVisible=false;
   if(mapToggleBtn){mapToggleBtn.setAttribute('aria-expanded','false');mapToggleBtn.textContent='Marcar punto en el mapa';}
 }

 function bumpQty(ctrl){
   if(!ctrl||reduced)return;
   const valueEl=ctrl.querySelector('[data-qty-value]');
   if(!valueEl)return;
   valueEl.classList.remove('is-bumped');
   void valueEl.offsetWidth;
   valueEl.classList.add('is-bumped');
   setTimeout(()=>valueEl.classList.remove('is-bumped'),220);
 }

 function cartItemFor(kind,id){
   const key=kind==='combo'?'combo_id':'product_id';
   return cart.find(i=>Number(i[key])===Number(id))||null;
 }

 function renderAddControls(){
   document.querySelectorAll('[data-add-control]').forEach(ctrl=>{
     const kind=ctrl.dataset.addKind==='combo'?'combo':'product';
     const id=Number(ctrl.dataset.addControl);
     const item=cartItemFor(kind,id);
     const qty=item?item.quantity:0;
     const addBtn=ctrl.querySelector('.add-trigger');
     const qtyBar=ctrl.querySelector('[data-qty-bar]');
     ctrl.classList.toggle('has-qty',qty>0);
     if(addBtn){
       addBtn.classList.toggle('hidden',qty>0);
       addBtn.disabled=!canOrder;
       if(!canOrder)addBtn.setAttribute('aria-disabled','true');
     }
     if(qtyBar)qtyBar.classList.toggle('hidden',qty===0);
     if(qty>0&&item){
       const valueEl=ctrl.querySelector('[data-qty-value]');if(valueEl)valueEl.textContent=String(qty);
     }
   });
   if(!canOrder){document.querySelectorAll('[data-add-product],[data-add-combo]').forEach(b=>{b.disabled=true;b.setAttribute('aria-disabled','true');});}
 }

 function changeItemQty(kind,id,delta){
   const item=cartItemFor(kind,id);
   if(!item)return;
   const next=Math.min(20,item.quantity+delta);
   if(next<=0){
     const idx=cart.indexOf(item);
     if(idx>=0)cart.splice(idx,1);
     toast(`${item.name} quitado del carrito`,'neutral');
   }else{
     item.quantity=next;
   }
   save();render();
   if(next>0)bumpQty(document.querySelector(`[data-add-control="${id}"][data-add-kind="${kind==='combo'?'combo':'product'}"]`));
 }
 function changeProductQty(id,delta){changeItemQty('product',id,delta);}

 function render(){
   if(!cart.length){
     cartItemsEl.innerHTML='';
     emptyEl.classList.remove('hidden');
   }else{
     emptyEl.classList.add('hidden');
     cartItemsEl.innerHTML=cart.map((item,idx)=>`<div class="cart-item"><div class="cart-thumb">${item.image?`<img src="${escapeHtml(item.image)}" alt="${escapeHtml(item.name)}">`:''}</div><div><strong>${escapeHtml(item.name)}</strong><div class="small muted">${money(item.price)} c/u</div>${item.note?`<div class="small muted" style="margin-top:2px">${escapeHtml(item.note)}</div>`:''}</div><div class="cart-controls"><div class="qty"><button type="button" data-dec="${idx}" aria-label="Quitar uno">−</button><strong>${item.quantity}</strong><button type="button" data-inc="${idx}" aria-label="Agregar uno">+</button></div><button type="button" class="remove-item" data-remove="${idx}">Quitar</button></div></div>`).join('');
   }
   renderAddControls();
   const items=count();
   if(cartBar){
     cartBar.classList.toggle('hidden',!canOrder||!cart.length);
     cartBar.querySelector('[data-cart-count]').textContent=items;
     cartBar.querySelector('[data-cart-total]').textContent=money(zoneSelect?.value?total():subtotal());
   }
   const sub=$('[data-subtotal]');if(sub)sub.textContent=money(subtotal());
   const fee=$('[data-shipping]');if(fee)fee.textContent=money(zoneFee());
   const tot=$('[data-total]');if(tot)tot.textContent=money(total());
   if(submitBtn)submitBtn.disabled=!canOrder||!cart.length||!zoneSelect||!zoneSelect.value;
   try{localStorage.setItem(zoneKey,zoneSelect?.value||'');}catch(_){}
 }

 function addProduct(id,quantity=1,note=null){
   if(!canOrder){toast('El servicio de domicilio no está disponible en este momento.','warn');return false;}
   const p=products[id];
   if(!p)return false;
   const qty=Math.max(1,Math.min(20,Number(quantity)||1));
   const cleanNote=(note||'').trim()||null;
   const existing=cart.find(i=>Number(i.product_id)===Number(id));
   if(existing){existing.quantity=Math.min(20,existing.quantity+qty);if(cleanNote)existing.note=cleanNote;}
   else{cart.push({product_id:p.id,combo_id:null,name:p.name,price:Number(p.price)||0,image:p.image,quantity:qty,note:cleanNote});}
   save();render();toast(`${p.name} agregado`);
   return true;
 }

 function addCombo(id,quantity=1){
   if(!canOrder){toast('El servicio de domicilio no está disponible en este momento.','warn');return false;}
   const c=combos[id];
   if(!c)return false;
   const qty=Math.max(1,Math.min(20,Number(quantity)||1));
   const existing=cart.find(i=>Number(i.combo_id)===Number(id));
   if(existing){existing.quantity=Math.min(20,existing.quantity+qty);}
   else{cart.push({product_id:null,combo_id:c.id,name:c.name,price:Number(c.price)||0,image:c.image,quantity:qty,note:null});}
   save();render();toast(`${c.name} agregado`);
   return true;
 }

 let selectedProduct=null,selectedQty=1;

 function openProduct(id){
   const p=products[id];
   if(!p)return;
   selectedProduct=p;
   selectedQty=1;
   if(productTitle)productTitle.textContent=p.name||'';
   if(productCategory)productCategory.textContent=p.category||'';
   if(productDescription)productDescription.textContent=p.description||'Sin descripción disponible.';
   if(productPrice)productPrice.textContent=money(p.price);
   if(productQtyEl)productQtyEl.textContent='1';
   if(productNote)productNote.value='';
   if(productImage){
     if(p.image){productImage.src=p.image;productImage.alt=p.name||'';productImage.style.display='';}
     else{productImage.removeAttribute('src');productImage.style.display='none';}
   }
   if(productFallback)productFallback.textContent=String(p.name||'P').trim().charAt(0).toUpperCase()||'P';
   if(productDialog&&!productDialog.open)productDialog.showModal();
 }
 function updateProductQty(delta){
   selectedQty=Math.max(1,Math.min(20,selectedQty+delta));
   if(productQtyEl)productQtyEl.textContent=String(selectedQty);
 }

 function clearErrors(){
   document.querySelectorAll('[data-error-for]').forEach(el=>{el.textContent='';});
   document.querySelectorAll('.is-invalid').forEach(el=>el.classList.remove('is-invalid'));
   if(fb)fb.textContent='';
 }
 function setError(key,message){
   const box=document.querySelector('[data-error-for="'+key+'"]');
   if(box)box.textContent=message;
   const field=key==='zone_id'?zoneSelect:key==='customer_name'?nameInput:key==='customer_phone'?phoneInput:key==='customer_address'?addressInput:null;
   if(field)field.classList.add('is-invalid');
 }
 function focusError(key){
   const target=key==='zone_id'?zoneSelect:key==='customer_name'?nameInput:key==='customer_phone'?phoneInput:key==='customer_address'?addressInput:key==='delivery_latitude'?mapEl:null;
   if(!target)return;
   target.scrollIntoView({behavior:reduced?'auto':'smooth',block:'center'});
   if(typeof target.focus==='function')target.focus({preventScroll:true});
 }
 function normalizeKey(key){
   if(key==='zone_id'||key==='customer_name'||key==='customer_phone'||key==='customer_address'||key==='payment_method')return key;
   if(key==='delivery_latitude'||key==='delivery_longitude'||key==='delivery_reference')return 'delivery_latitude';
   return null;
 }

 document.addEventListener('click',event=>{
   const addBtn=event.target.closest('[data-add-product]');
   if(addBtn){const added=addProduct(Number(addBtn.dataset.addProduct));if(added){const ctrl=addBtn.closest('[data-add-control]')||addBtn;ctrl.classList.add('is-added');bumpQty(ctrl);setTimeout(()=>ctrl.classList.remove('is-added'),420);}return;}

   const addComboBtn=event.target.closest('[data-add-combo]');
   if(addComboBtn){const added=addCombo(Number(addComboBtn.dataset.addCombo));if(added){const ctrl=addComboBtn.closest('[data-add-control]')||addComboBtn;ctrl.classList.add('is-added');bumpQty(ctrl);setTimeout(()=>ctrl.classList.remove('is-added'),420);}return;}

   const decCard=event.target.closest('[data-qty-dec]');
   if(decCard){changeProductQty(Number(decCard.dataset.qtyDec),-1);return;}

   const incCard=event.target.closest('[data-qty-inc]');
   if(incCard){changeProductQty(Number(incCard.dataset.qtyInc),1);return;}

   const decCombo=event.target.closest('[data-qty-dec-combo]');
   if(decCombo){changeItemQty('combo',Number(decCombo.dataset.qtyDecCombo),-1);return;}

   const incCombo=event.target.closest('[data-qty-inc-combo]');
   if(incCombo){changeItemQty('combo',Number(incCombo.dataset.qtyIncCombo),1);return;}

   const inc=event.target.closest('[data-inc]');
   if(inc){const i=Number(inc.dataset.inc);if(cart[i]){cart[i].quantity=Math.min(20,cart[i].quantity+1);save();render();}return;}

   const dec=event.target.closest('[data-dec]');
   if(dec){const i=Number(dec.dataset.dec);if(cart[i]){cart[i].quantity-=1;if(cart[i].quantity<=0)cart.splice(i,1);save();render();}return;}

   const remove=event.target.closest('[data-remove]');
   if(remove){const i=Number(remove.dataset.remove);cart.splice(i,1);save();render();return;}

   const openProductBtn=event.target.closest('[data-open-delivery-product]');
   if(openProductBtn){openProduct(Number(openProductBtn.dataset.openDeliveryProduct));return;}
   if(event.target.closest('[data-close-product]')){productDialog?.close();return;}

   if(event.target.closest('[data-open-cart]')){openCart();return;}
   if(event.target.closest('[data-close-cart]')){cartDialog?.close();return;}
 });

 mapToggleBtn?.addEventListener('click',()=>{mapVisible?hideMap():showMap();});
 $('#deliveryProductMinus')?.addEventListener('click',()=>updateProductQty(-1));
 $('#deliveryProductPlus')?.addEventListener('click',()=>updateProductQty(1));
 productAddBtn?.addEventListener('click',()=>{
   if(!selectedProduct)return;
   if(addProduct(selectedProduct.id,selectedQty,productNote?.value||null))productDialog?.close();
 });

 zoneSelect?.addEventListener('change',render);
 notesInput?.addEventListener('input',()=>{try{localStorage.setItem(noteKey,notesInput.value);}catch(_){}});

 if(notesInput)notesInput.value=localStorage.getItem(noteKey)||'';
 const savedZone=localStorage.getItem(zoneKey)||'';
 if(savedZone&&zoneSelect&&[...zoneSelect.options].some(o=>o.value===savedZone)){zoneSelect.value=savedZone;}

 refInput?.addEventListener('input',()=>{if(referenceInput)referenceInput.value=refInput.value;});

 searchMapBtn?.addEventListener('click',async()=>{
   const q=(refInput?.value||'').trim();
   if(!q){setMapStatus('Escribe una dirección o referencia para buscar en el mapa.','warn');refInput?.focus();return;}
   showMap();
   setMapStatus('Buscando en el mapa…','');
   try{
     const url='https://nominatim.openstreetmap.org/search?format=jsonv2&limit=1&accept-language=es&q='+encodeURIComponent(q);
     const res=await fetch(url,{headers:{'Accept':'application/json'}});
     if(!res.ok)throw new Error('nominatim');
     const data=await res.json();
     if(!Array.isArray(data)||!data.length){setMapStatus('No encontramos esa dirección. Prueba con calle y barrio, o mueve el pin manualmente.','warn');return;}
     const hit=data[0];
     const lat=Number(hit.lat),lng=Number(hit.lon);
     if(!Number.isFinite(lat)||!Number.isFinite(lng)){setMapStatus('La búsqueda no devolvió una ubicación válida. Mueve el pin manualmente.','warn');return;}
     initMap();
     applyPin(lat,lng);
     if(referenceInput)referenceInput.value=q;
     if(addressInput&&!addressInput.value.trim())addressInput.value=String(hit.display_name||q).slice(0,500);
     setMapStatus('Pin movido a: '+(hit.display_name||q),'ok');
   }catch(_){
     setMapStatus('No pudimos buscar la dirección ahora. Mueve el pin manualmente o inténtalo de nuevo.','warn');
   }
 });

 locateBtn?.addEventListener('click',()=>{
   if(locating)return;
   if(!navigator.geolocation){setMapStatus('Tu navegador no permite la ubicación actual. Mueve el pin manualmente.','warn');return;}
   showMap();
   if(!map){setMapStatus('El mapa no está disponible ahora. Escribe tu dirección y el restaurante la usará.','warn');return;}
   locating=true;
   const label=locateBtn.textContent;
   locateBtn.disabled=true;locateBtn.textContent='Ubicando…';
   const finish=()=>{locating=false;locateBtn.disabled=false;locateBtn.textContent=label;};
   setMapStatus('Obteniendo tu ubicación…','');
   navigator.geolocation.getCurrentPosition(
     position=>{finish();applyPin(position.coords.latitude,position.coords.longitude);setMapStatus('Ubicación actual aplicada. Ajusta el pin si hace falta.','ok');},
     ()=>{finish();setMapStatus('No pudimos obtener tu ubicación. Revisa los permisos o mueve el pin manualmente.','warn');},
     {enableHighAccuracy:true,timeout:10000,maximumAge:60000}
   );
 });

 const search=$('#deliverySearch');
 const clearSearch=$('#deliveryClearSearch');
 const catalog=root.querySelector('[data-delivery-catalog]');
 function animateVisibleCards(){
   if(reduced)return;
   const visible=[...root.querySelectorAll('[data-product-card]')].filter(card=>!card.classList.contains('hidden')).slice(0,18);
   if(!visible.length)return;
   visible.forEach(card=>card.classList.remove('filter-enter'));
   void visible[0].offsetWidth;
   visible.forEach((card,index)=>{
     window.MenuUI?.revealNow(card);
     card.style.setProperty('--enter-delay',`${Math.min(index,4)*20}ms`);
     card.classList.add('filter-enter');
   });
 }
 function applyFilters(animate=false){
   const q=(search?.value||'').trim().toLowerCase();
   const active=root.querySelector('[data-category-btn].active')?.dataset.category||'all';
   let visible=0;
   root.querySelectorAll('[data-product-card]').forEach(card=>{
     const hay=(card.dataset.search||'').toLowerCase();
     const cat=card.dataset.categoryName||'';
      const show=(!q||hay.includes(q))&&(active==='all'||cat===active);
      const wasHidden=card.classList.contains('hidden');
      card.classList.toggle('hidden',!show);
      if(show){visible++;if(wasHidden)window.MenuUI?.revealNow(card);}
    });
   root.querySelector('#deliveryEmpty')?.classList.toggle('hidden',visible>0);
   if(animate)animateVisibleCards();
 }
 search?.addEventListener('input',()=>{clearSearch?.classList.toggle('hidden',!(search.value||''));applyFilters();});
 clearSearch?.addEventListener('click',()=>{if(search)search.value='';clearSearch.classList.add('hidden');applyFilters(true);});
  root.querySelectorAll('[data-category-btn]').forEach(btn=>btn.addEventListener('click',()=>{
    root.querySelectorAll('[data-category-btn]').forEach(x=>x.classList.toggle('active',x===btn));
    btn.scrollIntoView({behavior:reduced?'auto':'smooth',block:'nearest',inline:'center'});
    applyFilters(true);
  }));

  if(!canOrder){document.querySelectorAll('[data-add-product],[data-add-combo]').forEach(b=>{b.disabled=true;b.setAttribute('aria-disabled','true');});}

 updatePinStatus();
 render();applyFilters();

 submitBtn?.addEventListener('click',async()=>{
   clearErrors();
   if(!canOrder){toast('El servicio de domicilio no está disponible en este momento.','warn');return;}
   if(!cart.length){if(fb)fb.textContent='Agrega al menos un producto antes de enviar el pedido.';return;}
   const zoneId=zoneSelect?.value;
   if(!zoneId){setError('zone_id','Selecciona tu zona de entrega para continuar.');focusError('zone_id');return;}
   const name=(nameInput?.value||'').trim();
   const phone=(phoneInput?.value||'').trim();
   const address=(addressInput?.value||'').trim();
   if(!name){setError('customer_name','Escribe tu nombre para continuar.');focusError('customer_name');return;}
   if(!phone){setError('customer_phone','Escribe tu teléfono para continuar.');focusError('customer_phone');return;}
   if(!address){setError('customer_address','Escribe tu dirección para continuar.');focusError('customer_address');return;}
   if(!pinConfirmed||!latInput?.value||!lngInput?.value){
     setError('delivery_latitude','Marca tu ubicación en el mapa antes de enviar el pedido.');
     showMap();
     setMapStatus('⚠️ Falta marcar tu ubicación: usa «Mi ubicación», busca tu dirección o toca el mapa.','warn');
     focusError('delivery_latitude');
     return;
   }
   const picker=document.querySelector('[data-payment-picker]');
   const method=picker&&window.PaymentMethodsUI?(window.PaymentMethodsUI.selected(picker)||'efectivo'):'efectivo';
   const digital=picker&&window.PaymentMethodsUI?window.PaymentMethodsUI.isDigital(picker):false;
   const proof=picker&&window.PaymentMethodsUI?window.PaymentMethodsUI.proofFile(picker):null;
   const cashAmount=picker&&window.PaymentMethodsUI?window.PaymentMethodsUI.cashAmount(picker):null;
   if(picker&&digital&&picker.dataset.proofRequired==='1'&&!proof){
     if(window.PaymentMethodsUI)window.PaymentMethodsUI.showError(picker,'Adjunta el comprobante (JPG, PNG o WEBP de hasta 5 MB) para continuar.');
     picker.scrollIntoView({behavior:reduced?'auto':'smooth',block:'center'});
     return;
   }
   if(picker&&window.PaymentMethodsUI)window.PaymentMethodsUI.showError(picker,'');
   const notes=(notesInput?.value||'').trim();
   const original=submitBtn.textContent;
   const latValue=latInput?.value?Number(latInput.value):NaN;
   const lngValue=lngInput?.value?Number(lngInput.value):NaN;
   const hasPin=Number.isFinite(latValue)&&Number.isFinite(lngValue);
   const mapReference=(refInput?.value||referenceInput?.value||'').trim()||null;
   submitBtn.disabled=true;submitBtn.textContent='Enviando…';
   const formData=new FormData();
   formData.append('restaurant_id',String(restaurantId));
   formData.append('items',JSON.stringify(cart.map(i=>i.combo_id?({combo_id:i.combo_id,quantity:i.quantity}):({product_id:i.product_id,quantity:i.quantity,notes:i.note||null}))));
   formData.append('zone_id',String(Number(zoneId)));
   formData.append('customer_name',name);
   formData.append('customer_phone',phone);
   formData.append('customer_address',address);
   if(hasPin){formData.append('delivery_latitude',String(latValue));formData.append('delivery_longitude',String(lngValue));}
   if(mapReference)formData.append('delivery_reference',mapReference);
   if(notes)formData.append('notes',notes);
   formData.append('payment_method',method);
   if(cashAmount!==null)formData.append('cash_amount',String(cashAmount));
    if(proof)formData.append('payment_proof',proof);
    formData.append('idempotency_key',getSubmitKey());
    try{
      const controller=new AbortController();
      const timeout=setTimeout(()=>controller.abort(),20000);
      let res;
      try{
        res=await fetch(endpoint,{method:'POST',headers:{'Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},body:formData,signal:controller.signal});
      }finally{clearTimeout(timeout);}
      const data=await res.json().catch(()=>({}));
     if(!res.ok){
       clearErrors();
       const errors=data.errors||{};
       let firstKey=null,general='';
       Object.keys(errors).forEach(key=>{
         const msg=Array.isArray(errors[key])?errors[key][0]:String(errors[key]);
         const mapped=normalizeKey(key);
         if(mapped){setError(mapped,msg);if(!firstKey)firstKey=mapped;}
         else if(!general){general=msg;}
       });
       if(firstKey){if(firstKey==='delivery_latitude'){showMap();setMapStatus('⚠️ Falta marcar tu ubicación: usa «Mi ubicación», busca tu dirección o toca el mapa.','warn');}focusError(firstKey);}
       else if(fb){fb.textContent=general||data.message||'No se pudo enviar el pedido. Revisa los datos e inténtalo de nuevo.';}
       submitBtn.disabled=false;submitBtn.textContent=original;return;
     }

     const token=data.order?.tracking_token||data.reference?.tracking_token||data.token||'';
     const orderNumber=data.order?.order_number||data.reference?.order_number||'';
     const totalValue=Number(data.order?.total??data.total??0);
     const methodLabel=picker?.querySelector('input[name="payment_method"]:checked')?.closest('.payment-option')?.textContent?.trim()||(method==='efectivo'?'Efectivo':'Transferencia');

      cart=[];save();render();clearSubmitKey();
      try{localStorage.removeItem(cartKey);localStorage.removeItem(noteKey);}catch(_){}
     cartDialog?.close();
     catalog?.classList.add('hidden');
     root.querySelector('.menu-tools')?.classList.add('hidden');
     cartBar?.classList.add('hidden');

     const success=document.getElementById('deliverySuccess');
     success?.classList.remove('hidden');
     const setText=(id,val)=>{const el=document.getElementById(id);if(el)el.textContent=val;};
     setText('successOrderNumber',orderNumber||'—');
     setText('successPaymentMethod',methodLabel);
     setText('successTotal',money(totalValue));
     const track=document.getElementById('successTracking');
     if(track&&token)track.href='/pedido/'+encodeURIComponent(token);

     const wa=document.getElementById('successWhatsapp');
     const noWa=document.getElementById('successNoWhatsapp');
     const notification=data.notification||{};
     const automatedSent=typeof data.whatsapp_sent==='boolean'?data.whatsapp_sent:(notification.success===true&&notification.driver&&notification.driver!=='wa_me');
     if(hasWa&&waBase&&!automatedSent){
       const msg=[
         'Nuevo pedido a domicilio '+(orderNumber||''),
         businessName?('Negocio: '+businessName):'',
         'Total: '+money(totalValue),
         'Método de pago: '+methodLabel,
         token?('Seguimiento: '+window.location.origin+'/pedido/'+token):'',
         'Quedo a la espera de la confirmación del pedido y del pago por WhatsApp.'
       ].filter(Boolean).join('\n');
       const waUrl=waBase+'?text='+encodeURIComponent(msg);
       if(wa){wa.href=waUrl;wa.classList.remove('hidden');}
       try{window.open(waUrl,'_blank','noopener');}catch(_){}
     }else{
       wa?.classList.add('hidden');
       if(!hasWa||!waBase)noWa?.classList.remove('hidden');
     }
     success?.scrollIntoView({behavior:reduced?'auto':'smooth',block:'start'});
   }catch(_){
     if(fb)fb.textContent='Error de conexión. Intenta nuevamente.';
     submitBtn.disabled=false;submitBtn.textContent=original;
   }
 });
})();
