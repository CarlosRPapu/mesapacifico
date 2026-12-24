(() => {
  const rootEl = document.documentElement;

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
})();
