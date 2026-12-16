/**
 * Foto rápida: selector de presets + subida propia para platos.
 *
 * Cada diálogo [data-photo-dialog] conoce el nombre/categoría del plato y pide
 * al endpoint las imágenes sugeridas. Al elegir un preset se guarda su clave en
 * el input oculto [data-photo-preset]; la copia real al almacenamiento del
 * restaurante se hace en el servidor al guardar.
 */
(() => {
    const MAX_LIMIT = 8;

    function ready(fn) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn, { once: true });
        } else {
            fn();
        }
    }

    function findDialog(id) {
        return id ? document.getElementById(id) : null;
    }

    function query(dialog, selector) {
        return dialog ? dialog.querySelector(selector) : null;
    }

    function setPreview(dialog, url) {
        const box = query(dialog, '[data-photo-preview]');
        const img = query(dialog, '[data-photo-preview-img]');

        if (!box || !img) {
            return;
        }

        if (url) {
            img.src = url;
            img.hidden = false;
            box.hidden = false;
        } else {
            img.removeAttribute('src');
            img.hidden = true;
            box.hidden = true;
        }
    }

    function externalThumb(dialog) {
        const trigger = dialog ? dialog.__trigger : null;
        const selector = trigger ? trigger.getAttribute('data-thumb') : null;

        if (!selector) {
            return null;
        }

        return document.querySelector(selector);
    }

    function setThumb(dialog, url) {
        const container = externalThumb(dialog);

        if (!container) {
            return;
        }

        let img = container.querySelector('img');

        if (!img) {
            img = document.createElement('img');
            img.alt = '';
            container.appendChild(img);
        }

        if (url) {
            img.src = url;
            img.hidden = false;
        } else {
            img.removeAttribute('src');
            img.hidden = true;
        }

        const placeholder = container.querySelector('[data-photo-placeholder]');

        if (placeholder) {
            placeholder.hidden = !!url;
        }
    }

    function setSelected(dialog, key) {
        dialog.querySelectorAll('.photo-card').forEach((card) => {
            card.classList.toggle('is-selected', card.getAttribute('data-preset-key') === key);
        });
    }

    function renderPresets(dialog, items) {
        const grid = query(dialog, '[data-photo-grid]');

        if (!grid) {
            return;
        }

        grid.innerHTML = '';

        if (!items.length) {
            const empty = document.createElement('div');
            empty.className = 'small muted';
            empty.textContent = 'No hay fotos de referencia todavía. Puedes subir la tuya.';
            grid.appendChild(empty);
            return;
        }

        items.forEach((item) => {
            const card = document.createElement('button');
            card.type = 'button';
            card.className = 'photo-card';
            card.setAttribute('data-preset-key', item.key);
            card.setAttribute('data-preset-url', item.url);
            card.setAttribute('data-preset-name', item.name);

            const thumb = document.createElement('span');
            thumb.className = 'thumb';

            const img = document.createElement('img');
            img.loading = 'lazy';
            img.src = item.url;
            img.alt = item.name;
            thumb.appendChild(img);

            const caption = document.createElement('span');
            caption.className = 'caption';
            caption.textContent = item.name;

            card.appendChild(thumb);
            card.appendChild(caption);
            grid.appendChild(card);
        });
    }

    async function loadPresets(dialog) {
        if (dialog.__loaded) {
            return;
        }

        dialog.__loaded = true;

        const grid = query(dialog, '[data-photo-grid]');
        const url = dialog.getAttribute('data-suggest-url');

        if (grid) {
            grid.innerHTML = '<div class="small muted">Cargando fotos sugeridas…</div>';
        }

        if (!url) {
            renderPresets(dialog, []);
            return;
        }

        const params = new URLSearchParams({
            name: dialog.getAttribute('data-dish-name') || '',
            category: dialog.getAttribute('data-dish-category') || '',
            limit: String(MAX_LIMIT),
        });

        try {
            const response = await fetch(url + '?' + params.toString(), {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error('status ' + response.status);
            }

            const payload = await response.json();
            renderPresets(dialog, Array.isArray(payload.data) ? payload.data : []);
        } catch (error) {
            dialog.__loaded = false;

            if (grid) {
                grid.innerHTML = '<div class="small muted">No se pudieron cargar las fotos sugeridas. Sube tu propia imagen.</div>';
            }
        }
    }

    function selectPreset(dialog, card) {
        const key = card.getAttribute('data-preset-key') || '';
        const url = card.getAttribute('data-preset-url') || '';
        const presetInput = query(dialog, '[data-photo-preset]');
        const fileInput = query(dialog, '[data-photo-file]');
        const label = query(dialog, '[data-photo-filename]');

        if (presetInput) {
            presetInput.value = key;
        }

        if (fileInput) {
            fileInput.value = '';
        }

        if (label) {
            label.textContent = '';
        }

        setSelected(dialog, key);
        setPreview(dialog, url);
        setThumb(dialog, url);

        if (dialog.getAttribute('data-auto-submit') === '1') {
            const form = dialog.querySelector('[data-photo-form]');

            if (form) {
                if (typeof form.requestSubmit === 'function') {
                    form.requestSubmit();
                } else {
                    form.submit();
                }
            }

            return;
        }

        dialog.close();
    }

    function onFileChange(dialog, input) {
        const presetInput = query(dialog, '[data-photo-preset]');
        const label = query(dialog, '[data-photo-filename]');
        const file = input.files && input.files[0] ? input.files[0] : null;

        if (presetInput) {
            presetInput.value = '';
        }

        setSelected(dialog, '');

        if (!file) {
            setPreview(dialog, null);
            setThumb(dialog, null);

            if (label) {
                label.textContent = '';
            }

            return;
        }

        const objectUrl = URL.createObjectURL(file);
        setPreview(dialog, objectUrl);
        setThumb(dialog, objectUrl);

        if (label) {
            label.textContent = file.name;
        }
    }

    function clearSelection(dialog) {
        const presetInput = query(dialog, '[data-photo-preset]');
        const fileInput = query(dialog, '[data-photo-file]');
        const label = query(dialog, '[data-photo-filename]');

        if (presetInput) {
            presetInput.value = '';
        }

        if (fileInput) {
            fileInput.value = '';
        }

        if (label) {
            label.textContent = '';
        }

        setSelected(dialog, '');
        setPreview(dialog, null);
        setThumb(dialog, null);
    }

    ready(() => {
        document.addEventListener('click', (event) => {
            const target = event.target instanceof Element ? event.target : null;

            if (!target) {
                return;
            }

            const openTrigger = target.closest('[data-photo-open]');

            if (openTrigger) {
                event.preventDefault();

                const dialog = findDialog(openTrigger.getAttribute('data-photo-open'));

                if (!dialog || typeof dialog.showModal !== 'function') {
                    return;
                }

                dialog.__trigger = openTrigger;
                loadPresets(dialog);

                if (!dialog.open) {
                    dialog.showModal();
                }

                return;
            }

            const closeButton = target.closest('[data-photo-close]');

            if (closeButton) {
                const dialog = closeButton.closest('[data-photo-dialog]');

                if (dialog) {
                    dialog.close();
                }

                return;
            }

            const clearButton = target.closest('[data-photo-clear]');

            if (clearButton) {
                const dialog = clearButton.closest('[data-photo-dialog]');

                if (dialog) {
                    clearSelection(dialog);
                }

                return;
            }

            const card = target.closest('.photo-card');

            if (card) {
                const dialog = card.closest('[data-photo-dialog]');

                if (dialog) {
                    selectPreset(dialog, card);
                }
            }
        });

        document.addEventListener('change', (event) => {
            const target = event.target instanceof Element ? event.target : null;
            const input = target ? target.closest('[data-photo-file]') : null;

            if (!input) {
                return;
            }

            const dialog = input.closest('[data-photo-dialog]');

            if (dialog) {
                onFileChange(dialog, input);
            }
        });

        // Cerrar al hacer clic en el fondo (fuera del rectángulo del diálogo).
        document.addEventListener('click', (event) => {
            const dialog = event.target instanceof Element && event.target.matches('[data-photo-dialog]')
                ? event.target
                : null;

            if (!dialog) {
                return;
            }

            const rect = dialog.getBoundingClientRect();
            const outside = event.clientX < rect.left
                || event.clientX > rect.right
                || event.clientY < rect.top
                || event.clientY > rect.bottom;

            if (outside) {
                dialog.close();
            }
        });
    });
})();
