# Desh Maya — Technical SEO Audit (V203, 2 Jan 2027, local, push pending)

Check-first audit: ja thik chilo change kora hoyni, ja baki chilo fix hoyeche.
Push Fahad-er approval chara hobe na.

## Already correct (change hoyni)

| Item | State |
|---|---|
| Title/meta description | Prottek public page e unique section, layout e brand suffix |
| H1 | Prottek page e single H1 (test diye guard kora) |
| Canonical | Self-canonical, query string bad |
| OG basic | og:type/title/description/image, blog e article type |
| Organization schema | Name/url/logo/email/phone/address/sameAs (settings theke) |
| Product schema | Name/sku/description/category/image/brand |
| BlogPosting schema | Headline/date/author/publisher/image |
| Sitemap | Static + active category/product/published post, inactive bad |
| Robots | Admin/operations/sales/BD/quality-export/sync disallow, sitemap line |
| Redirect | Purono /certification* → /journal* 301, trailing slash 301 (.htaccess) |
| Image alt | Public image e alt ache; banner alt="" decorative (H1 pashe ache) |
| Mobile | Viewport meta, responsive CSS, tap target 44px+, overflow guard |
| Internal linking | Nav/footer sob page, product related, blog related, category pill |
| Favicon/manifest/theme-color | Sob size shoho ache |
| Analytics/GSC/Meta verification | GTM, GSC meta, facebook-domain-verification head e |

## Fixed in V203

| Item | Fix |
|---|---|
| Category duplicate title/meta/H1 | `/products/category/{slug}` ekhon nijer title ("Fresh Fruits Exporter from Bangladesh"), meta ar H1 pay; /products title o keyword shoho |
| Brand duplicate title | Journal "Desh Maya Journal \| Desh Maya" ar submit "Share Your Story \| Desh Maya Journal \| Desh Maya" thik |
| Twitter card | twitter:title/description/image:alt add (age sudhu card+image) |
| OG complete | og:site_name, og:locale en_GB, dynamic og:image:alt, blog e article:published/modified/section |
| Meta robots | Default index/follow/max-image-preview:large; journal submit form + 404/500 noindex,follow |
| Canonical pagination | Journal ?page=2+ nijer canonical; search/filter query canonical e thake na |
| BreadcrumbList schema | Sob public route e route onujayi (product/blog/category shoho); products listing e visible breadcrumb o add |
| WebSite schema | @id, publisher Organization, SearchAction (/products?q=) |
| Organization schema | @id, logo ImageObject (absolute URL), contactPoint sales |
| Product schema | url + countryOfOrigin BD add |
| BlogPosting schema | Publisher logo + @id, articleSection, inLanguage, author Person/Organization thik type |
| FAQ | How We Export page e visible FAQ (5 question, site er already-bola fact) + FAQPage schema ek-i array theke |
| 404 internal linking | Home charao Products/Quote/Contact link |
| Robots/sitemap cache | Cache-Control public max-age=3600; robots e /up disallow |
| Heavy image (CWV) | about-us-hero.png 2.6MB→webp 245KB, export-markets banner 848KB→89KB, market-reach.png 2.5MB→203KB; x-picture sibling .webp thakle serve kore, png fallback thake |
| CLS | x-picture local image e width/height auto; market map + home video te dimension |
| Home video | Poster (55KB webp frame) + preload metadata (age preload auto, 11MB) |
| GTM preconnect | Head e preconnect googletagmanager |

## Held (decision/asset lagbe, invent kora hoyni)

| Item | Karon |
|---|---|
| Product offers/price schema | Price quote-based, season onujayi bodlay — fake price bosale Google penalty risk. Fixed price list hole tokhon offers add hobe |
| hreflang | Site single-language English, onno language version nei — hreflang lagbe na. Bangla version hole en/bn/x-default add hobe |
| www/https redirect | Server/cPanel level; code e canonical request host use kore. Production e www→non-www (ba ulto) 301 ache kina push er por live check lagbe |
| Missing banner image | quality-packaging.jpg, request-quote.jpg, features/quote-produce.jpg, quality/*.jpg file nei — placeholder dekhay, broken img/404 na. Graphics team er asset lagbe |
| Home video compress | 1920×1080, 11MB, 5.4Mbps. 1280×720 re-encode e ~70% kombe kintu boro screen e quality kombe — Fahad decision |
| OG image 1200×630 | Default share image logo (866×288). Dedicated 1200×630 OG banner graphics team theke lagbe, admin SEO settings e boshailei hobe |
| Parent category page | Sitemap e sudhu child category (thik), kintu parent slug page indexable duplicate listing — product breadcrumb parent e gele link hoy. Parent page noindex ba child e redirect decision baki |
| Image sitemap / lastmod static | Google changefreq/priority ignore kore; static page lastmod fake date bosano hoyni |

## Test

- `tests/Feature/TechnicalSeoTest.php` — 10 test, 60 assertion pass.
- Full suite gate: push er age 0 fail thakte hobe.
