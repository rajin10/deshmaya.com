@if (session('status'))
    <dialog
        class="quote-success-modal"
        data-quote-success-modal
        aria-labelledby="quote-success-title"
        aria-describedby="quote-success-message"
    >
        <div class="quote-success-modal__panel">
            <div class="quote-success-modal__brand">
                <img
                    src="{{ asset('images/deshmaya-footer-logo.jpeg') }}"
                    alt="{{ setting('general.site_name', 'Desh Maya') }}"
                    class="brand-lockup__image brand-lockup__image--footer"
                    width="200"
                    height="67"
                    decoding="async"
                >
            </div>
            <form method="dialog" class="quote-success-modal__close-form">
                <button type="submit" class="quote-success-modal__close" aria-label="Close confirmation" autofocus>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"></path></svg>
                </button>
            </form>

            <span class="quote-success-modal__icon" aria-hidden="true">
                <svg viewBox="0 0 24 24"><path d="m5 12.5 4.5 4.5L19 7"></path></svg>
            </span>
            <p class="quote-success-modal__eyebrow">Request received</p>
            <h2 id="quote-success-title">Thank you!</h2>
            <p id="quote-success-message" class="quote-success-modal__message">{{ session('status') }}</p>
            <p class="quote-success-modal__follow-up">Our export team will review your requirements and follow up with availability and packing details.</p>

            <form method="dialog" class="quote-success-modal__actions">
                <button type="submit" class="button button--primary button--wide">Continue browsing <span aria-hidden="true">→</span></button>
            </form>
        </div>
    </dialog>
@endif
