# Desh Maya — Server-side tracking (V201, local, push pending)

## Ki ready ache (code, default OFF)
- `ServerTrackingService`: quote/contact lead save hole server theke
  GA4 Measurement Protocol `quote_submit`/`contact_submit` ar Meta CAPI
  `Lead` event pathanor structure. Fail-open — tracking fail hole lead
  save/thank-you atkabe na.
- Deduplication: browser form submit e ekta `event_id` (UUID) banay,
  dataLayer event eo jay, hidden field `analytics_event_id` diye server
  eo jay. Browser + server copy ek-i `event_id`, tai GA4/Meta lead
  ekbar-i count korbe.
- Privacy: GA4 te name/email/phone/message jay na. Meta te email/phone
  SHA-256 hashed jay. Privacy policy te Analytics section add kora.
- Test: `ServerTrackingTest` 4/4 pass (off thakle kichu jay na, secret
  na thakle kichu jay na, dedupe event_id mile, invalid id replace hoy).

## Live korte ja lagbe (secret/hosting)
1. Push approval (Fahad) — code ekhon local commit ei ache.
2. GA4 API secret: GA4 Admin > Data Streams > deshmaya.com >
   Measurement Protocol API secrets > Create. Production `.env` e
   `GA4_API_SECRET=` bosate hobe (chat/sheet e secret na).
3. Meta pixel create (Fahad er browser e pixel terms accept baki) >
   Events Manager theke `META_PIXEL_ID` + `META_CAPI_ACCESS_TOKEN`.
4. Production `.env` e `SERVER_TRACKING_ENABLED=true`.
5. EEA/UK buyer der jonno consent choice honour kora — consent banner
   ekhono nai, tai enable korar age Fahad decision lagbe.

## sGTM (server GTM) hosting option — short research
- Cost chara full sGTM hoy na: tagging server chalate hosting lage.
  Google Cloud Run reference: ~$45/server/month, production e kompokkhe
  2 server = ~$90/month. Managed provider (Stape) free plan 10k
  request/month porjonto, paid ~$17/month theke (Dec 2026 list).
- Subdomain lagbe first-party benefit er jonno: `metrics.deshmaya.com`
  ba `sgtm.deshmaya.com` DNS record. Same-origin path
  (`deshmaya.com/metrics`) best practice kintu CDN/load balancer lage.
- Recommendation ekhon: sGTM hosting ekhon na. Browser GTM + Laravel
  server event (ei V201) diye lead tracking complete hobe cost chara.
  Ad spend barle tokhon Stape free/paid diye sGTM, subdomain shoho.
