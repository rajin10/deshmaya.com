# Desh Maya — Change Log

## 2 January 2027 — Technical SEO audit + fix V203 (local, push pending)

- **Audit:** title/meta/H1/canonical/OG/Twitter/schema/sitemap/robots/internal link/alt/CWV/mobile/hreflang/404 check. Ja thik chilo change hoyni. Full table `deshmaya-docs/technical-seo-audit-v203.md`.
- **Fix:** category page alada title/meta/H1, brand-duplicate title thik, Twitter title/description, og:site_name/locale/article meta, meta robots (submit form + 404/500 noindex), journal pagination canonical, BreadcrumbList + WebSite/SearchAction schema, Organization @id/contactPoint/logo ImageObject, Product url/countryOfOrigin, BlogPosting publisher logo, How We Export FAQ + FAQPage schema, 404 internal link, robots/sitemap cache header.
- **Speed:** heavy PNG webp (2.6MB→245KB, 848KB→89KB, 2.5MB→203KB), x-picture webp sibling + width/height (CLS), home video poster + preload metadata.
- **Held:** product price schema (quote-based, fake price na), hreflang (single language), www/https live check, missing banner asset, video compress decision, 1200×630 OG image.
- Push Fahad-er approval chara hobe na.

## 2 January 2027 — Terms of Trade page (local, push pending)

- **/terms page:** quote-based terms, MOQ/price/payment invent na kore proforma invoice e agree hobe bola. Footer link + sitemap e add. Test pass.
- Push Fahad-er approval chara hobe na.

## 2 January 2027 — Server-side tracking preparation (local, push pending)

- **ServerTrackingService:** quote/contact lead er server copy GA4 Measurement Protocol + Meta CAPI diye pathanor structure, default OFF, fail-open. Browser+server ek-i `event_id` diye deduplication.
- **Secret lagbe live korte:** GA4 API secret, Meta pixel ID + CAPI token production `.env` e; `SERVER_TRACKING_ENABLED=true`. Secret value code/sheet e bosano hoyni.
- **sGTM hosting:** cost chara hoy na (Cloud Run ~$90/month, Stape free 10k req). Ekhon Laravel server event-i cost-free path. Detail `deshmaya-docs/server-side-tracking.md`.
- Privacy policy te Analytics section. Push Fahad-er approval chara hobe na.

## 2 January 2027 — Analytics events, GTM diye GA4 (local, push pending)

- **GA4 ekhon GTM diye:** direct gtag sorano hoyeche jeno duplicate page_view na hoy. GTM container `GTM-KG5JDGSB`-te GA4 Configuration tag (Measurement ID `G-24J7MS7M1K`) baniye publish korte hobe — publish na hole GA4 data asbe na.
- **dataLayer event code:** `whatsapp_click`, `phone_click`, `email_click`, `quote_click`, `quote_submit`, `contact_submit`, `product_view` (product slug shoho). GTM-e prottek event-er jonno GA4 Event tag + Custom Event trigger lagbe.
- Push Fahad-er approval chara hobe na.

## 2 January 2027 — Analytics integration (local, push pending)

- **Google Tag Manager:** container `GTM-KG5JDGSB`, head snippet + body noscript, `config/site.php` analytics theke env diye change kora jay.
- **Google Analytics 4:** property `572190324`, Measurement ID `G-24J7MS7M1K`, direct gtag diye load (GTM container-e alada GA4 tag bosale duplicate hobe, bosano jabe na).
- **Google Search Console:** property `https://deshmaya.com/`, HTML meta verification tag head-e bosano, push hole Verify kora jabe.
- Account gulo rajin.mine theke khola, pore Desh Maya Gmail-e add/owner transfer hobe. Push Fahad-er approval chara hobe na.

## 2 January 2027 — Website improvement + 85 test failures fixed

Fahad-er nirdeshe (2 Jan 2027) ei batch-e ja hoyeche:

- **85 test failure fix:** prothom full test-e 1373 pass / 85 fail chilo. Root cause group: quote quantity/unit khali thakle record atke jeto (nullable migration), dashboard status message-er session key omil, payroll advance/release purono test banam notun niyom, date-rot (Jan 2027), page lekha bodle jaway purono test omil, graph label over-masking. Test delete/skip kora hoyni.
- **Sustainability page** (`/sustainability`): Sustainable Fresh Produce Exporter from Bangladesh — Less Waste More Freshness (cold chain), Seasonal Sourcing, Jute & Responsible Packing, Farmer First. SEO title/meta/H1/alt/internal link, nav/footer, homepage strip, sitemap. Proman chara organic/carbon-neutral/zero-waste/plastic-free dabi nei.
- **Favicon:** logo-r sobuj patar mark diye favicon.ico, 16/32, Apple touch 180, Android 192/512, manifest, theme-color.
- **Social links:** settings-driven (admin Business settings theke ek jaygay boshaile footer + contact page-e update). Facebook default bosano, Instagram/LinkedIn admin theke boshailei official icon show hobe.
- **Buttons/links/animations:** dead link nei, CTA sothik page-e, hover/press animation, reduced-motion respect.
- **Contact form:** buyer-friendly validation message, mobile keyboard hint, clear placeholder.
- **Single blog page:** share button (Facebook/LinkedIn/WhatsApp), previous/next article, buyer CTA (Quote/Products/WhatsApp).
- **Mobile:** overflow bondho, tap target boro, Our Export Journey section-er mobile animation/color fix.
- **Homepage hero:** 2 button ekhon hidden (`config/site.php` te `show_hero_actions` true korlei ferot asbe).
- WEB-08 skipped (Fahad-er nirdesh).

Gate: full test 0 fail holei push.
