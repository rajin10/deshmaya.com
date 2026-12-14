import Alpine from 'alpinejs';
import Lenis from 'lenis';
import 'lenis/dist/lenis.css';

document.documentElement.classList.add('js');

window.Alpine = Alpine;
Alpine.start();

document.querySelectorAll('dialog[data-quote-success-modal]').forEach((dialog) => {
    if (!(dialog instanceof HTMLDialogElement)) return;

    dialog.showModal();
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) dialog.close();
    });
});

const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

const handleProduceImageError = (image) => {
    if (image.dataset.fallbackSrc && image.dataset.fallbackAttempted !== 'true') {
        image.dataset.fallbackAttempted = 'true';
        image.src = image.dataset.fallbackSrc;
        return;
    }

    image.classList.add('is-unavailable');
    image.closest('.produce-marquee__media')?.classList.add('has-unavailable-image');
};

document.addEventListener('error', (event) => {
    if (event.target instanceof HTMLImageElement && event.target.hasAttribute('data-produce-image')) {
        handleProduceImageError(event.target);
    }
}, true);

document.querySelectorAll('img[data-produce-image]').forEach((image) => {
    if (image.complete && image.naturalWidth === 0) handleProduceImageError(image);
});

document.querySelectorAll('.produce-marquee').forEach((marquee) => {
    const viewport = marquee.querySelector('.produce-marquee__viewport');
    const track = marquee.querySelector('.produce-marquee__track');
    const group = marquee.querySelector('.produce-marquee__group:not([aria-hidden="true"])');
    const controls = [...marquee.querySelectorAll('[data-produce-direction]')];
    if (!viewport || !track || !group) return;

    const updateControls = () => {
        controls.forEach((control) => {
            const direction = Number(control.dataset.produceDirection);
            control.disabled = direction < 0
                ? viewport.scrollLeft <= 1
                : viewport.scrollLeft + viewport.clientWidth >= viewport.scrollWidth - 1;
        });
    };

    const enterManualMode = () => {
        if (marquee.classList.contains('is-manual')) return;
        const viewportLeft = viewport.getBoundingClientRect().left;
        const trackLeft = track.getBoundingClientRect().left;
        const offset = Math.max(0, viewportLeft - trackLeft);
        marquee.classList.add('is-manual');
        viewport.scrollLeft = offset;
    };

    controls.forEach((control) => {
        control.addEventListener('click', () => {
            enterManualMode();
            const item = group.querySelector('.produce-marquee__item');
            if (!item) return;

            const gap = Number.parseFloat(getComputedStyle(group).columnGap) || 0;
            const direction = Number(control.dataset.produceDirection);
            viewport.scrollBy({ left: direction * (item.getBoundingClientRect().width + gap), behavior: 'smooth' });
        });
    });

    viewport.addEventListener('scroll', () => {
        if (!marquee.classList.contains('is-manual') && viewport.scrollLeft > 0) enterManualMode();
        updateControls();
    }, { passive: true });
    updateControls();
});

// Loader: hide after window load, but never before data-min and never later than data-max.
const loader = document.getElementById('site-loader');
if (loader) {
    const min = Number(loader.dataset.min) || 600;
    const max = Number(loader.dataset.max) || 3000;
    const started = performance.now();
    let done = false;
    const hide = () => {
        if (done) return;
        done = true;
        loader.classList.add('is-hidden');
        try { sessionStorage.setItem('loaderSeen', '1'); } catch (e) {}
        setTimeout(() => loader.remove(), 700);
    };
    window.addEventListener('load', () => setTimeout(hide, Math.max(0, min - (performance.now() - started))));
    setTimeout(hide, max);
}

// Smooth scroll
if (!reduceMotion) {
    const lenis = new Lenis({ duration: 1.1, smoothWheel: true });
    const raf = (time) => { lenis.raf(time); requestAnimationFrame(raf); };
    requestAnimationFrame(raf);
    window.lenis = lenis;
}

// Scroll reveal
const revealEls = document.querySelectorAll('[data-reveal]');
if ('IntersectionObserver' in window && !reduceMotion) {
    const io = new IntersectionObserver((entries) => {
        entries.forEach((e) => {
            if (e.isIntersecting) { e.target.classList.add('is-visible'); io.unobserve(e.target); }
        });
    }, { rootMargin: '0px 0px -8% 0px', threshold: 0.08 });
    revealEls.forEach((el) => io.observe(el));
} else {
    revealEls.forEach((el) => el.classList.add('is-visible'));
}
