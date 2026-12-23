(() => {
  const rootEl = document.documentElement;
  const reduce = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
  const revealSelector = '[data-reveal], .search, .category-btn, .promo-strip, .empty-state, .feature-card, .combo-product, .menu-product, .menu-section-title';

  function revealNow(el) {
    if (!el) return;
    el.style.willChange = 'transform, opacity';
    el.classList.add('is-visible');
  }

  const releaseLayer = event => {
    const el = event.target;
    if (!el?.style?.willChange) return;
    if (el.getAnimations && el.getAnimations().some(anim => anim.playState === 'running')) return;
    el.style.willChange = 'auto';
  };
  document.addEventListener('animationend', releaseLayer, { passive: true });
  document.addEventListener('animationcancel', releaseLayer, { passive: true });

  window.MenuUI = Object.assign(window.MenuUI || {}, { revealNow });

  if (reduce) {
    rootEl.classList.add('hero-ready');
  } else {
    requestAnimationFrame(() => {
      requestAnimationFrame(() => rootEl.classList.add('hero-ready'));
    });
  }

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

  const topbar = document.querySelector('.menu-top');
  const hero = document.querySelector('[data-home-hero]');
  const scene = document.querySelector('.ambient-scene');
  let ticking = false;
  let metricsDirty = true;
  let heroMetrics = null;
  let viewportHeight = window.innerHeight || 800;
  let viewportWidth = window.innerWidth || 0;
  let pendingViewport = false;
  let compactState = null;
  let heroInView = null;
  let lastParallaxY = null;
  const PARALLAX_STEP = 4;
  const sceneY = { '--scene-y-1': null, '--scene-y-2': null, '--scene-y-3': null };
  const heroY = { '--hero-media-y': null, '--hero-copy-y': null };

  // Única lectura de layout: al cargar y al redimensionar. El scroll usa la copia.
  const refreshMetrics = () => {
    viewportHeight = window.innerHeight || 800;
    lastParallaxY = null;
    if (!hero) return;
    const rect = hero.getBoundingClientRect();
    heroMetrics = { top: rect.top + (window.scrollY || 0), height: rect.height };
  };

  const setVar = (el, store, name, value) => {
    const rounded = Math.round(value);
    if (store[name] === rounded) return;
    store[name] = rounded;
    el.style.setProperty(name, `${rounded}px`);
  };

  const updateScroll = () => {
    ticking = false;
    // La barra de Chrome solo cambia el alto: se actualiza sin volver a medir layout.
    if (pendingViewport) {
      pendingViewport = false;
      viewportHeight = window.innerHeight || 800;
    }
    if (metricsDirty) {
      metricsDirty = false;
      refreshMetrics();
    }
    const y = window.scrollY || 0;

    if (topbar) {
      // Histéresis: evita que el estado compacto parpadee alrededor del umbral.
      const compact = compactState ? y > 8 : y > 24;
      if (compact !== compactState) {
        compactState = compact;
        topbar.classList.toggle('is-compact', compact);
      }
    }

    if (reduce) return;

    const parallaxDue = lastParallaxY === null || Math.abs(y - lastParallaxY) >= PARALLAX_STEP;
    if (parallaxDue) {
      lastParallaxY = y;
      if (scene) {
        setVar(scene, sceneY, '--scene-y-1', -Math.min(190, y * 0.12));
        setVar(scene, sceneY, '--scene-y-2', -Math.min(145, y * 0.08));
        setVar(scene, sceneY, '--scene-y-3', Math.min(105, y * 0.055));
      }
    }

    if (!hero || !heroMetrics) return;
    const rectTop = heroMetrics.top - y;
    const visible = rectTop + heroMetrics.height > -160 && rectTop < viewportHeight + 160;
    if (visible !== heroInView) {
      heroInView = visible;
      hero.classList.toggle('hero-inview', visible);
    }
    if (!visible || !parallaxDue) return;

    const progress = Math.max(-1, Math.min(1, (rectTop + heroMetrics.height / 2 - viewportHeight / 2) / Math.max(viewportHeight, 1)));
    setVar(hero, heroY, '--hero-media-y', progress * -36);
    setVar(hero, heroY, '--hero-copy-y', progress * -14);
  };

  const schedule = () => {
    if (ticking) return;
    ticking = true;
    requestAnimationFrame(updateScroll);
  };

  const invalidateMetrics = () => {
    metricsDirty = true;
    schedule();
  };

  // Al mostrarse/ocultarse la barra de Chrome solo cambia la altura: no se remide el hero.
  const onResize = () => {
    pendingViewport = true;
    const width = window.innerWidth || 0;
    if (width !== viewportWidth) {
      viewportWidth = width;
      metricsDirty = true;
    }
    schedule();
  };

  window.addEventListener('scroll', schedule, { passive: true });
  window.addEventListener('resize', onResize, { passive: true });
  window.addEventListener('load', invalidateMetrics);
  document.fonts?.ready?.then(invalidateMetrics);
  updateScroll();

  if (reduce || !('IntersectionObserver' in window)) return;

  const nodes = [...document.querySelectorAll(revealSelector)];
  if (!nodes.length) return;

  const groups = new Map();
  const vh = window.innerHeight || 800;

  // Fase 1: solo lecturas de layout (sin escrituras intermedias).
  const rects = nodes.map(el => el.getBoundingClientRect());

  // Fase 2: escrituras, ya sin forzar reflow.
  nodes.forEach((el, i) => {
    if (el.dataset.revealReady) return;
    el.dataset.revealReady = '1';
    el.setAttribute('data-reveal', '');

    const parent = el.parentElement || rootEl;
    const index = groups.get(parent) || 0;
    groups.set(parent, index + 1);

    const isCategory = el.classList.contains('category-btn');
    const isStatic = el.classList.contains('search') || el.classList.contains('menu-section-title');
    const delay = isCategory ? Math.min(index, 8) * 30 : isStatic ? Math.min(index, 3) * 38 : (index % 6) * 64;
    el.style.setProperty('--reveal-delay', `${delay}ms`);

    const rect = rects[i];
    if (rect.top < vh * 0.94 && rect.bottom > -60) {
      el.style.willChange = 'transform, opacity';
      el.classList.add('is-visible');
    }
  });

  rootEl.classList.add('reveal-ready');

  const observer = new IntersectionObserver(entries => {
    entries.forEach(entry => {
      if (!entry.isIntersecting) return;
      entry.target.style.willChange = 'transform, opacity';
      entry.target.classList.add('is-visible');
      observer.unobserve(entry.target);
    });
  }, { rootMargin: '0px 0px -10% 0px', threshold: 0.01 });

  nodes.forEach(el => {
    if (!el.classList.contains('is-visible')) observer.observe(el);
  });
})();
