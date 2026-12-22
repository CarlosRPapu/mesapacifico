(() => {
    'use strict';

    window.__landingReady = true;

    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    const header = document.getElementById('siteHeader');

    /* ---------- Navbar: estado al hacer scroll + enlace activo ---------- */
    const navLinks = Array.from(document.querySelectorAll('[data-nav-link]'));
    const sections = navLinks
        .map((link) => {
            const href = link.getAttribute('href');
            return href ? document.querySelector(href) : null;
        })
        .filter(Boolean);

    let scrollTicking = false;

    const updateOnScroll = () => {
        const y = window.scrollY || window.pageYOffset || 0;
        if (header) {
            header.classList.toggle('is-scrolled', y > 12);
        }

        let activeHref = '';
        const offset = (header ? header.offsetHeight : 72) + 96;
        sections.forEach((section) => {
            if (section.getBoundingClientRect().top - offset <= 0) {
                activeHref = '#' + section.id;
            }
        });

        navLinks.forEach((link) => {
            const isActive = link.getAttribute('href') === activeHref;
            link.classList.toggle('is-active', isActive);
            if (isActive) {
                link.setAttribute('aria-current', 'true');
            } else {
                link.removeAttribute('aria-current');
            }
        });

        scrollTicking = false;
    };

    const onScroll = () => {
        if (scrollTicking) return;
        scrollTicking = true;
        window.requestAnimationFrame(updateOnScroll);
    };

    window.addEventListener('scroll', onScroll, { passive: true });
    window.addEventListener('resize', onScroll, { passive: true });
    updateOnScroll();

    /* ---------- Menú móvil ---------- */
    const navToggle = document.querySelector('[data-nav-toggle]');
    const mobileMenu = document.querySelector('[data-mobile-menu]');

    const setMenu = (open) => {
        if (!navToggle || !mobileMenu) return;
        navToggle.setAttribute('aria-expanded', String(open));
        navToggle.setAttribute('aria-label', open ? 'Cerrar menú' : 'Abrir menú');
        navToggle.classList.toggle('is-open', open);
        mobileMenu.classList.toggle('is-open', open);
        mobileMenu.setAttribute('aria-hidden', String(!open));
    };

    if (navToggle && mobileMenu) {
        navToggle.addEventListener('click', () => {
            setMenu(navToggle.getAttribute('aria-expanded') !== 'true');
        });

        mobileMenu.querySelectorAll('a').forEach((link) => {
            link.addEventListener('click', () => setMenu(false));
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') setMenu(false);
        });

        document.addEventListener('click', (event) => {
            if (!mobileMenu.classList.contains('is-open')) return;
            if (mobileMenu.contains(event.target) || navToggle.contains(event.target)) return;
            setMenu(false);
        });

        const desktopQuery = window.matchMedia('(min-width: 921px)');
        const closeOnDesktop = (event) => {
            if (event.matches) setMenu(false);
        };
        if (typeof desktopQuery.addEventListener === 'function') {
            desktopQuery.addEventListener('change', closeOnDesktop);
        } else if (typeof desktopQuery.addListener === 'function') {
            desktopQuery.addListener(closeOnDesktop);
        }
    }

    /* ---------- Scroll suave respetando movimiento reducido ---------- */
    document.querySelectorAll('a[href^="#"]').forEach((anchor) => {
        anchor.addEventListener('click', (event) => {
            const href = anchor.getAttribute('href');
            if (!href || href === '#') return;

            const target = document.querySelector(href);
            if (!target) return;

            event.preventDefault();
            target.scrollIntoView({
                behavior: reducedMotion.matches ? 'auto' : 'smooth',
                block: 'start',
            });

            if (window.history && typeof window.history.replaceState === 'function') {
                window.history.replaceState(null, '', href);
            }

            if (navToggle && navToggle.getAttribute('aria-expanded') === 'true') {
                setMenu(false);
            }
        });
    });

    /* ---------- Scroll reveal una sola vez ---------- */
    const revealItems = Array.from(document.querySelectorAll('[data-reveal]'));

    const revealAll = () => {
        revealItems.forEach((el) => el.classList.add('is-visible'));
    };

    if (reducedMotion.matches || !('IntersectionObserver' in window)) {
        revealAll();
    } else {
        const revealObserver = new IntersectionObserver((entries, observer) => {
            entries.forEach((entry) => {
                if (!entry.isIntersecting) return;
                entry.target.classList.add('is-visible');
                observer.unobserve(entry.target);
            });
        }, {
            threshold: 0.12,
            rootMargin: '0px 0px -6% 0px',
        });

        revealItems.forEach((el) => revealObserver.observe(el));

        const onMotionChange = (event) => {
            if (event.matches) {
                revealObserver.disconnect();
                revealAll();
            }
        };
        if (typeof reducedMotion.addEventListener === 'function') {
            reducedMotion.addEventListener('change', onMotionChange);
        } else if (typeof reducedMotion.addListener === 'function') {
            reducedMotion.addListener(onMotionChange);
        }
    }

    /* ---------- Toggle de facturación ---------- */
    const billing = document.querySelector('[data-billing-toggle]');
    const planCards = Array.from(document.querySelectorAll('[data-plan-card]'));

    const cycleKeys = {
        monthly: 'Monthly',
        quarterly: 'Quarterly',
        semiannual: 'Semiannual',
    };

    if (billing && planCards.length) {
        const options = Array.from(billing.querySelectorAll('[data-cycle]'));

        const syncPlanLinks = (cycle) => {
            document.querySelectorAll('.plan-cta').forEach((link) => {
                try {
                    const url = new URL(link.getAttribute('href'), window.location.origin);
                    const plan = url.searchParams.get('plan');
                    url.search = '';
                    if (plan) url.searchParams.set('plan', plan);
                    if (cycle && cycle !== 'monthly') url.searchParams.set('ciclo', cycle);
                    link.setAttribute('href', url.pathname + (url.search ? url.search : ''));
                } catch (error) {
                    // Mantiene el enlace original si el navegador no soporta URL.
                }
            });
        };

        const applyCycle = (cycle, option, index) => {
            billing.style.setProperty('--billing-index', String(index));

            options.forEach((btn) => {
                const isActive = btn === option;
                btn.classList.toggle('is-active', isActive);
                btn.setAttribute('aria-pressed', String(isActive));
            });

            syncPlanLinks(cycle);

            const key = cycleKeys[cycle];
            if (!key) return;

            const swapDelay = reducedMotion.matches ? 0 : 140;

            planCards.forEach((card) => {
                const price = card.dataset['price' + key];
                if (!price) return;

                const note = card.dataset['note' + key] || '';
                const period = card.dataset['period' + key] || '';
                const numberEl = card.querySelector('.plan-price-number');
                const noteEl = card.querySelector('.plan-note');
                const periodEl = card.querySelector('.plan-period');
                if (!numberEl) return;

                if (card._priceTimer) window.clearTimeout(card._priceTimer);

                card.classList.add('is-updating');
                card._priceTimer = window.setTimeout(() => {
                    numberEl.textContent = price;
                    if (noteEl) noteEl.textContent = note;
                    if (periodEl && period) periodEl.textContent = 'COP / ' + period;
                    window.requestAnimationFrame(() => card.classList.remove('is-updating'));
                }, swapDelay);
            });
        };

        options.forEach((option, index) => {
            option.addEventListener('click', () => {
                const cycle = option.dataset.cycle;
                if (cycle) applyCycle(cycle, option, index);
            });
        });
    }

    /* ---------- Acordeón FAQ ---------- */
    const faqItems = Array.from(document.querySelectorAll('[data-faq]'));

    const setFaqState = (item, open) => {
        const button = item.querySelector('.faq-question');
        const answer = item.querySelector('.faq-answer');
        item.classList.toggle('is-open', open);
        if (button) button.setAttribute('aria-expanded', String(open));
        if (answer) answer.setAttribute('aria-hidden', String(!open));
    };

    faqItems.forEach((item) => {
        const button = item.querySelector('.faq-question');
        if (!button) return;

        button.addEventListener('click', () => {
            const willOpen = !item.classList.contains('is-open');
            faqItems.forEach((other) => {
                if (other !== item) setFaqState(other, false);
            });
            setFaqState(item, willOpen);
        });
    });
})();
