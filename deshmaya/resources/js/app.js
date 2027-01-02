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

const getBlogMetricCount = (container, metric) => {
    const value = container.querySelector(`[data-blog-metric="${metric}"]`);
    const count = Number(value?.dataset.blogMetricValue);
    if (!value || !Number.isSafeInteger(count) || count < 0) {
        throw new Error(`The blog ${metric} metric is missing a valid count.`);
    }

    return count;
};

const setBlogMetricCount = (container, metric, count) => {
    const value = container.querySelector(`[data-blog-metric="${metric}"]`);
    if (!value) throw new Error(`The blog ${metric} metric is missing.`);

    const label = metric === 'likes' ? 'like' : 'share';
    const formattedCount = new Intl.NumberFormat().format(count);
    value.dataset.blogMetricValue = String(count);
    value.textContent = formattedCount;

    const item = value.closest('.blog-metrics__item');
    const unit = item?.querySelector('span:last-child');
    if (unit) unit.textContent = `${label}${count === 1 ? '' : 's'}`;
    if (item) item.setAttribute('aria-label', `${formattedCount} ${label}${count === 1 ? '' : 's'}`);
};

const setBlogLikeState = (button, liked) => {
    const label = button.querySelector('[data-blog-like-label]');
    button.setAttribute('aria-pressed', String(liked));
    button.setAttribute('aria-label', liked ? 'Remove your like' : 'Like this article');
    button.classList.toggle('is-liked', liked);
    if (label) label.textContent = liked ? 'Remove your like' : 'Like this article';
};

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

document.addEventListener('submit', async (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.matches('[data-blog-like-form]')) return;

    event.preventDefault();
    if (form.dataset.pending === 'true') return;

    const button = form.querySelector('[data-blog-like-button]');
    const container = form.closest('[data-blog-engagement]');
    const feedback = container?.querySelector('[data-blog-engagement-feedback]');
    if (!(button instanceof HTMLButtonElement) || !container) return;

    const wasLiked = button.getAttribute('aria-pressed') === 'true';
    const previousCount = getBlogMetricCount(container, 'likes');
    const nextLiked = !wasLiked;

    form.dataset.pending = 'true';
    button.setAttribute('aria-busy', 'true');
    setBlogLikeState(button, nextLiked);
    setBlogMetricCount(container, 'likes', Math.max(0, previousCount + (nextLiked ? 1 : -1)));
    if (feedback) feedback.textContent = 'Saving your reaction…';
    button.classList.remove('is-loved');
    if (!reduceMotion) requestAnimationFrame(() => button.classList.add('is-loved'));

    try {
        const response = await fetch(form.action, {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: new FormData(form),
            credentials: 'same-origin',
        });
        const result = await response.json();
        if (!response.ok || typeof result.liked !== 'boolean' || !Number.isInteger(result.likes_count)) {
            throw new Error(`Like request failed with status ${response.status}.`);
        }

        setBlogMetricCount(container, 'likes', result.likes_count);
        setBlogLikeState(button, result.liked);
        if (feedback) feedback.textContent = result.liked ? 'Thanks for liking this article.' : 'Your like was removed.';
    } catch (error) {
        setBlogMetricCount(container, 'likes', previousCount);
        setBlogLikeState(button, wasLiked);
        button.classList.remove('is-loved');
        console.error('Unable to update the blog article like.', error);
        if (feedback) feedback.textContent = 'Your like could not be updated. Please try again.';
    } finally {
        delete form.dataset.pending;
        button.removeAttribute('aria-busy');
    }
});

const recordBlogShare = async (button) => {
    const container = button.closest('[data-blog-engagement]');
    const endpoint = button.dataset.shareEndpoint;
    const csrfToken = button.dataset.shareCsrf;
    if (!container || !endpoint || !csrfToken) {
        throw new Error('The blog share action is missing required details.');
    }

    const feedback = container.querySelector('[data-blog-engagement-feedback]');
    const revision = Number(button.dataset.shareRevision || 0) + 1;
    button.dataset.shareRevision = String(revision);
    setBlogMetricCount(container, 'shares', getBlogMetricCount(container, 'shares') + 1);
    if (feedback) feedback.textContent = 'Saving your share…';
    button.classList.remove('is-sharing');
    if (!reduceMotion) requestAnimationFrame(() => button.classList.add('is-sharing'));

    try {
        const response = await fetch(endpoint, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': csrfToken,
            },
            credentials: 'same-origin',
            keepalive: true,
        });
        const result = await response.json();
        if (!response.ok || !Number.isInteger(result.shares_count)) {
            throw new Error(`Share count request failed with status ${response.status}.`);
        }

        if (button.dataset.shareRevision === String(revision)) {
            setBlogMetricCount(container, 'shares', result.shares_count);
        }
        if (feedback) feedback.textContent = 'Thanks for sharing this article.';
    } catch (error) {
        setBlogMetricCount(container, 'shares', Math.max(0, getBlogMetricCount(container, 'shares') - 1));
        button.classList.remove('is-sharing');
        throw error;
    }
};

document.querySelectorAll('[data-blog-share]').forEach((button) => {
    if (!(button instanceof HTMLButtonElement)) return;

    button.addEventListener('click', async () => {
        const container = button.closest('[data-blog-engagement]');
        const feedback = container?.querySelector('[data-blog-engagement-feedback]');
        const shareTitle = button.dataset.shareTitle;
        const shareText = button.dataset.shareText;
        const shareUrl = button.dataset.shareUrl;
        const dialog = container?.querySelector('[data-blog-share-dialog]');
        if (!shareTitle || !shareText || !shareUrl || !(dialog instanceof HTMLDialogElement)) return;

        if (feedback) feedback.textContent = '';

        if (navigator.share) {
            button.disabled = true;

            try {
                await navigator.share({ title: shareTitle, text: shareText, url: shareUrl });
            } catch (error) {
                if (error instanceof DOMException && error.name === 'AbortError') {
                    button.disabled = false;
                    return;
                }

                console.error('Unable to complete the blog share action.', error);
                if (feedback) feedback.textContent = 'The article could not be shared. Please try another option.';
                button.disabled = false;
                return;
            }

            try {
                await recordBlogShare(button);
            } catch (error) {
                console.error('The article was shared but its count could not be saved.', error);
                if (feedback) feedback.textContent = 'The article was shared, but its count could not be saved.';
            } finally {
                button.disabled = false;
            }

            return;
        }

        dialog.showModal();
    });
});

document.querySelectorAll('[data-blog-share-dialog]').forEach((dialog) => {
    if (!(dialog instanceof HTMLDialogElement)) return;

    dialog.querySelector('[data-blog-share-close]')?.addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) dialog.close();
    });
});

document.querySelectorAll('[data-blog-share-link]').forEach((link) => {
    link.addEventListener('click', () => {
        const button = link.closest('[data-blog-engagement]')?.querySelector('[data-blog-share]');
        if (!(button instanceof HTMLButtonElement)) return;

        const dialog = link.closest('[data-blog-share-dialog]');
        if (dialog instanceof HTMLDialogElement) dialog.close();

        recordBlogShare(button).catch((error) => {
            console.error('The share link opened but its count could not be saved.', error);
            const feedback = button.closest('[data-blog-engagement]')?.querySelector('[data-blog-engagement-feedback]');
            if (feedback) feedback.textContent = 'The share opened, but its count could not be saved.';
        });
    });
});

document.querySelectorAll('[data-blog-share-copy]').forEach((button) => {
    if (!(button instanceof HTMLButtonElement)) return;

    button.addEventListener('click', async () => {
        const container = button.closest('[data-blog-engagement]');
        const shareButton = container?.querySelector('[data-blog-share]');
        const urlInput = container?.querySelector('[data-blog-share-url]');
        const feedback = container?.querySelector('[data-blog-engagement-feedback]');
        if (!(shareButton instanceof HTMLButtonElement) || !(urlInput instanceof HTMLInputElement)) return;

        if (!navigator.clipboard?.writeText) {
            urlInput.focus();
            urlInput.select();
            if (feedback) feedback.textContent = 'Link selected. Copy it to share.';
            return;
        }

        button.disabled = true;

        try {
            await navigator.clipboard.writeText(urlInput.value);
        } catch (error) {
            console.error('Unable to copy the blog article link.', error);
            if (feedback) feedback.textContent = 'The link could not be copied. Select it above and copy it manually.';
            button.disabled = false;
            return;
        }

        try {
            await recordBlogShare(shareButton);
            if (feedback) feedback.textContent = 'Article link copied.';
        } catch (error) {
            console.error('The link was copied but its share count could not be saved.', error);
            if (feedback) feedback.textContent = 'The link was copied, but its count could not be saved.';
        } finally {
            button.disabled = false;
        }
    });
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


// Hero video: respect prefers-reduced-motion (poster stays visible).
if (reduceMotion) {
    document.querySelectorAll('video[autoplay]').forEach((video) => {
        video.removeAttribute('autoplay');
        video.pause();
    });
}

// Generic form submit loading state: disable the submit button(s) and
// mark the form busy so a slow connection cannot double-submit.
// Blog like forms handle their own pending state above.
document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) return;
    if (form.matches('[data-blog-like-form]') || form.method.toLowerCase() !== 'post') return;
    if (form.dataset.submitting === 'true') {
        event.preventDefault();
        return;
    }
    form.dataset.submitting = 'true';
    form.setAttribute('aria-busy', 'true');
    form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach((button) => {
        button.disabled = true;
        button.classList.add('is-submitting');
        if (button instanceof HTMLButtonElement && !button.dataset.originalText) {
            button.dataset.originalText = button.textContent.trim();
            button.textContent = 'Sending…';
        }
    });
});
