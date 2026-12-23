(() => {
  const rootEl = document.documentElement;
  const reduce = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
  const revealSelector = '[data-reveal], .search, .category-btn, .promo-strip, .empty-state, .feature-card, .combo-product, .menu-product, .menu-section-title';

  function revealNow(el) {
    if (!el) return;
    el.classList.add('is-visible');
  }

  window.MenuUI = Object.assign(window.MenuUI || {}, { revealNow });

  rootEl.classList.add('hero-ready');

  const heroMedia = document.querySelector('[data-hero-media]');
  const heroCover = heroMedia?.dataset.heroCover || '';
  if (heroMedia && heroCover) {
    const probe = new Image();
    probe.onerror = () => {
      heroMedia.classList.add('is-failed');
      const hero = heroMedia.closest('[data-home-hero]');
      if (hero) {
        hero.classList.remove('has-media');
        hero.classList.add('no-media');
      }
    };
    probe.src = heroCover;
  }

  document.querySelectorAll('.image-frame img').forEach(img => {
    const onFail = () => {
      img.style.display = 'none';
      img.closest('.image-frame')?.classList.add('image-failed');
    };
    if (img.complete && img.naturalWidth === 0) onFail();
    else img.addEventListener('error', onFail, { once: true });
  });

  if (reduce || !('IntersectionObserver' in window)) return;

  const nodes = [...document.querySelectorAll(revealSelector)];
  if (!nodes.length) return;

  const vh = window.innerHeight || 800;

  // Fase 1: solo lecturas de layout (sin escrituras intermedias).
  const rects = nodes.map(el => el.getBoundingClientRect());

  // Fase 2: escrituras, ya sin forzar reflow.
  nodes.forEach((el, i) => {
    if (el.dataset.revealReady) return;
    el.dataset.revealReady = '1';
    el.setAttribute('data-reveal', '');

    const rect = rects[i];
    if (rect.top < vh * 0.94 && rect.bottom > -60) {
      el.classList.add('is-visible');
    }
  });

  rootEl.classList.add('reveal-ready');

  const observer = new IntersectionObserver(entries => {
    entries.forEach(entry => {
      if (!entry.isIntersecting) return;
      entry.target.classList.add('is-visible');
      observer.unobserve(entry.target);
    });
  }, { rootMargin: '0px 0px 8% 0px', threshold: 0.01 });

  nodes.forEach(el => {
    if (!el.classList.contains('is-visible')) observer.observe(el);
  });
})();
