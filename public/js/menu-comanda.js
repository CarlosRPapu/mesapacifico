/**
 * Comanda de staff: carrito local, dialogo de mesa/notas y envio idempotente.
 */
(() => {
    const MAX_QUANTITY = 20;

    function ready(fn) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn, { once: true });
        } else {
            fn();
        }
    }

    function createKey() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return `comanda-${window.crypto.randomUUID()}`;
        }

        return `comanda-${Date.now()}-${Math.random().toString(36).slice(2, 12)}`;
    }

    function formatMoney(value) {
        return `$${new Intl.NumberFormat('es-CO', { maximumFractionDigits: 0 }).format(Math.round(Number(value) || 0))}`;
    }

    ready(() => {
        const dialog = document.querySelector('[data-comanda-dialog]');
        const form = dialog ? dialog.querySelector('[data-comanda-form]') : null;

        if (!dialog || !form) {
            return;
        }

        const bar = document.querySelector('[data-comanda-bar]');
        const countEl = bar ? bar.querySelector('[data-comanda-count]') : null;
        const totalEl = bar ? bar.querySelector('[data-comanda-total]') : null;
        const linesEl = dialog.querySelector('[data-comanda-lines]');
        const emptyEl = dialog.querySelector('[data-comanda-empty]');
        const errorEl = dialog.querySelector('[data-comanda-error]');
        const summaryEl = dialog.querySelector('[data-comanda-summary]');
        const submitBtn = dialog.querySelector('[data-comanda-submit]');
        const idemInput = form.querySelector('[name="idempotency_key"]');
        const tableSelect = form.querySelector('[name="restaurant_table_id"]');
        const aliasInput = form.querySelector('[name="diner_alias"]');
        const notesInput = form.querySelector('[name="notes"]');
        const canViewMoney = dialog.dataset.canViewMoney === '1';
        const url = dialog.dataset.comandaUrl || '';

        let items = new Map();
        let toastTimer = null;

        if (idemInput) {
            idemInput.value = createKey();
        }

        function rotateKey() {
            if (idemInput) {
                idemInput.value = createKey();
            }
        }

        function updateItem(key, updater) {
            const next = new Map(items);
            const current = next.get(key);

            if (!current) {
                return;
            }

            updater(next, current);
            items = next;
        }

        function clearCart() {
            items = new Map();
            if (notesInput) {
                notesInput.value = '';
            }
            rotateKey();
            render();
        }

        function showError(message, focusEl) {
            if (!errorEl) {
                return;
            }

            errorEl.textContent = message;
            errorEl.hidden = false;

            if (focusEl && typeof focusEl.focus === 'function') {
                focusEl.focus();
            }
        }

        function hideError() {
            if (errorEl) {
                errorEl.hidden = true;
                errorEl.textContent = '';
            }
        }

        function showToast(message) {
            let toast = document.querySelector('[data-comanda-toast]');

            if (!toast) {
                toast = document.createElement('div');
                toast.className = 'flash comanda-toast';
                toast.dataset.comandaToast = '';
                toast.setAttribute('role', 'status');
                document.body.appendChild(toast);
            }

            toast.textContent = message;
            toast.hidden = false;
            window.clearTimeout(toastTimer);
            toastTimer = window.setTimeout(() => {
                toast.hidden = true;
            }, 3600);
        }

        function buildLine(item) {
            const key = String(item.productId);
            const line = document.createElement('div');
            line.className = 'comanda-line';
            line.dataset.comandaLine = key;

            const details = document.createElement('div');
            details.className = 'comanda-line-details';

            const name = document.createElement('strong');
            name.textContent = item.name;

            const meta = document.createElement('div');
            meta.className = 'small muted';
            meta.textContent = `${formatMoney(item.price)} c/u`;

            details.append(name, meta);

            const quantity = document.createElement('div');
            quantity.className = 'comanda-qty';

            const dec = document.createElement('button');
            dec.type = 'button';
            dec.className = 'btn btn-secondary btn-sm';
            dec.dataset.comandaDec = key;
            dec.setAttribute('aria-label', `Quitar uno de ${item.name}`);
            dec.textContent = '−';

            const value = document.createElement('strong');
            value.textContent = String(item.quantity);

            const inc = document.createElement('button');
            inc.type = 'button';
            inc.className = 'btn btn-secondary btn-sm';
            inc.dataset.comandaInc = key;
            inc.setAttribute('aria-label', `Agregar uno de ${item.name}`);
            inc.textContent = '+';

            quantity.append(dec, value, inc);

            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'btn btn-ghost btn-sm';
            remove.dataset.comandaRemove = key;
            remove.setAttribute('aria-label', `Quitar ${item.name} de la comanda`);
            remove.textContent = 'Quitar';

            const top = document.createElement('div');
            top.className = 'comanda-line-top';
            top.append(details, quantity, remove);

            const note = document.createElement('input');
            note.className = 'input';
            note.type = 'text';
            note.maxLength = 500;
            note.placeholder = 'Nota para cocina (opcional)';
            note.value = item.notes || '';
            note.dataset.comandaNote = key;
            note.setAttribute('aria-label', `Nota para ${item.name}`);

            line.append(top, note);

            return line;
        }

        function render() {
            const entries = Array.from(items.values());
            const count = entries.reduce((sum, item) => sum + item.quantity, 0);
            const total = entries.reduce((sum, item) => sum + item.price * item.quantity, 0);

            if (bar) {
                bar.hidden = count === 0;
            }

            if (countEl) {
                countEl.textContent = `${count} ${count === 1 ? 'plato' : 'platos'}`;
            }

            if (totalEl) {
                totalEl.hidden = !canViewMoney;
                totalEl.textContent = canViewMoney ? formatMoney(total) : '';
            }

            if (summaryEl) {
                summaryEl.textContent = count > 0
                    ? `${count} ${count === 1 ? 'plato' : 'platos'}${canViewMoney ? ` · ${formatMoney(total)}` : ''}`
                    : 'Agrega platos desde la carta.';
            }

            if (!linesEl) {
                return;
            }

            if (emptyEl) {
                emptyEl.hidden = count > 0;
            }

            linesEl.replaceChildren();
            entries.forEach((item) => linesEl.appendChild(buildLine(item)));
        }

        function addProduct(button) {
            const row = button.closest('[data-product-id]');

            if (!row || row.dataset.productAvailable !== '1') {
                return;
            }

            const productId = Number(button.dataset.comandaAdd || row.dataset.productId);
            const key = String(productId);
            const existing = items.get(key);

            if (existing && existing.quantity >= MAX_QUANTITY) {
                showToast(`Máximo ${MAX_QUANTITY} unidades de ${existing.name}.`);
                return;
            }

            const next = new Map(items);
            next.set(key, {
                productId,
                name: row.dataset.productName || 'Plato',
                price: Number(row.dataset.productPrice) || 0,
                quantity: existing ? existing.quantity + 1 : 1,
                notes: existing ? existing.notes : '',
            });
            items = next;
            rotateKey();
            render();
        }

        function openDialog() {
            hideError();
            render();

            if (typeof dialog.showModal === 'function') {
                dialog.showModal();
            } else {
                dialog.setAttribute('open', 'open');
            }

            if (tableSelect) {
                tableSelect.focus();
            }
        }

        function closeDialog() {
            if (typeof dialog.close === 'function') {
                dialog.close();
            } else {
                dialog.removeAttribute('open');
            }
        }

        document.addEventListener('click', (event) => {
            const target = event.target instanceof Element ? event.target : null;

            if (!target) {
                return;
            }

            const addBtn = target.closest('[data-comanda-add]');
            if (addBtn) {
                addProduct(addBtn);
                return;
            }

            if (target.closest('[data-comanda-open]')) {
                openDialog();
                return;
            }

            if (target.closest('[data-comanda-close]')) {
                closeDialog();
                return;
            }

            if (target.closest('[data-comanda-clear]')) {
                hideError();
                clearCart();
            }
        });

        if (linesEl) {
            linesEl.addEventListener('click', (event) => {
                const target = event.target instanceof Element ? event.target : null;

                if (!target) {
                    return;
                }

                const dec = target.closest('[data-comanda-dec]');
                if (dec) {
                    const key = dec.dataset.comandaDec;
                    updateItem(key, (next, current) => {
                        if (current.quantity <= 1) {
                            next.delete(key);
                        } else {
                            next.set(key, { ...current, quantity: current.quantity - 1 });
                        }
                    });
                    rotateKey();
                    render();
                    linesEl.querySelector(`[data-comanda-line="${key}"] [data-comanda-dec], [data-comanda-line="${key}"] [data-comanda-remove]`)?.focus();
                    return;
                }

                const inc = target.closest('[data-comanda-inc]');
                if (inc) {
                    const key = inc.dataset.comandaInc;
                    const current = items.get(key);

                    if (current && current.quantity >= MAX_QUANTITY) {
                        showToast(`Máximo ${MAX_QUANTITY} unidades de ${current.name}.`);
                        return;
                    }

                    updateItem(key, (next, item) => {
                        next.set(key, { ...item, quantity: item.quantity + 1 });
                    });
                    rotateKey();
                    render();
                    linesEl.querySelector(`[data-comanda-line="${key}"] [data-comanda-inc]`)?.focus();
                    return;
                }

                const remove = target.closest('[data-comanda-remove]');
                if (remove) {
                    const key = remove.dataset.comandaRemove;
                    updateItem(key, (next) => next.delete(key));
                    rotateKey();
                    render();
                    linesEl.querySelector('[data-comanda-close]')?.focus();
                }
            });

            linesEl.addEventListener('input', (event) => {
                const target = event.target instanceof Element ? event.target : null;
                const note = target ? target.closest('[data-comanda-note]') : null;

                if (!note) {
                    return;
                }

                const key = note.dataset.comandaNote;
                updateItem(key, (next, current) => {
                    next.set(key, { ...current, notes: note.value.slice(0, 500) });
                });
                rotateKey();
            });
        }

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            hideError();

            const tableId = Number(tableSelect ? tableSelect.value : 0);

            if (!tableId) {
                showError('Selecciona la mesa de la comanda.', tableSelect);
                return;
            }

            const entries = Array.from(items.values());

            if (entries.length === 0) {
                showError('Agrega al menos un plato antes de enviar la comanda.', tableSelect);
                return;
            }

            if (!idemInput || !idemInput.value) {
                rotateKey();
            }

            const payload = {
                restaurant_table_id: tableId,
                items: entries.map((item) => ({
                    product_id: item.productId,
                    quantity: item.quantity,
                    notes: item.notes.trim() || null,
                })),
                notes: notesInput && notesInput.value.trim() !== '' ? notesInput.value.trim() : null,
                diner_alias: aliasInput && aliasInput.value.trim() !== '' ? aliasInput.value.trim() : null,
                idempotency_key: idemInput ? idemInput.value : createKey(),
            };

            const previousLabel = submitBtn ? submitBtn.textContent : '';
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.textContent = 'Enviando...';
            }

            try {
                const response = await fetch(url, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify(payload),
                });

                let data = null;
                try {
                    data = await response.json();
                } catch (parseError) {
                    data = null;
                }

                if (!response.ok) {
                    if (response.status === 419) {
                        throw new Error('Tu sesión expiró. Recarga la página e inténtalo de nuevo.');
                    }

                    const errors = data && data.errors ? Object.values(data.errors).flat() : [];
                    throw new Error(errors[0] || (data && data.message) || 'No se pudo enviar la comanda.');
                }

                items = new Map();
                if (notesInput) {
                    notesInput.value = '';
                }
                rotateKey();
                render();
                closeDialog();
                showToast((data && data.message) || 'Comanda enviada a cocina.');
            } catch (error) {
                showError(error instanceof Error ? error.message : 'No se pudo enviar la comanda.');
            } finally {
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.textContent = previousLabel;
                }
            }
        });

        render();
    });
})();
