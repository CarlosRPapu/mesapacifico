(() => {
  const rootEl = document.documentElement;
  const reduce = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
  const revealSelector = '[data-reveal], .search, .category-btn, .promo-strip, .empty-state, .feature-card, .combo-product, .menu-product, .menu-section-title';

  function revealNow(el) {
    if (!el) return;
    el.classList.add('is-visible');
  }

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

  const updateScroll = () => {
    ticking = false;
    const y = window.scrollY || 0;
    const vh = window.innerHeight || 800;

    if (topbar) {
      const compact = y > 16;
      topbar.classList.toggle('is-compact', compact);
      rootEl.classList.toggle('top-compact', compact);
    }

    if (reduce) return;

    if (scene) {
      scene.style.setProperty('--scene-y-1', `${(-Math.min(190, y * 0.12)).toFixed(2)}px`);
      scene.style.setProperty('--scene-y-2', `${(-Math.min(145, y * 0.08)).toFixed(2)}px`);
      scene.style.setProperty('--scene-y-3', `${Math.min(105, y * 0.055).toFixed(2)}px`);
    }

    if (!hero) return;
    const rect = hero.getBoundingClientRect();
    if (rect.bottom < -160 || rect.top > vh + 160) return;

    const progress = Math.max(-1, Math.min(1, (rect.top + rect.height / 2 - vh / 2) / Math.max(vh, 1)));
    hero.style.setProperty('--hero-media-y', `${(progress * -36).toFixed(2)}px`);
    hero.style.setProperty('--hero-copy-y', `${(progress * -14).toFixed(2)}px`);
  };

  const schedule = () => {
    if (ticking) return;
    ticking = true;
    requestAnimationFrame(updateScroll);
  };

  window.addEventListener('scroll', schedule, { passive: true });
  window.addEventListener('resize', schedule, { passive: true });
  updateScroll();

  if (reduce || !('IntersectionObserver' in window)) return;

  const nodes = [...document.querySelectorAll(revealSelector)];
  if (!nodes.length) return;

  const groups = new Map();
  const vh = window.innerHeight || 800;

  nodes.forEach(el => {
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

    const rect = el.getBoundingClientRect();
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
  }, { rootMargin: '0px 0px -10% 0px', threshold: 0.01 });

  nodes.forEach(el => {
    if (!el.classList.contains('is-visible')) observer.observe(el);
  });
})();
