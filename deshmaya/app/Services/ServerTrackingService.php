<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Server-side tracking (V201 preparation, default OFF).
 *
 * Browser events already fire through GTM (V200). This service adds the
 * server copy of quote/contact lead events so ad-blockers or a closed tab
 * do not lose the conversion:
 *  - GA4 Measurement Protocol (needs GA4_API_SECRET from GA4 Admin >
 *    Data Streams > Measurement Protocol API secrets).
 *  - Meta Conversions API (needs META_PIXEL_ID + META_CAPI_ACCESS_TOKEN
 *    from Events Manager; pixel creation is still pending Fahad's terms
 *    acceptance, so this stays off until then).
 *
 * Deduplication: the browser generates one event_id per form submit,
 * pushes it to dataLayer AND sends it as the hidden `analytics_event_id`
 * field, so browser + server copies share the same event_id and GA4/Meta
 * count the lead once.
 *
 * Privacy/consent: nothing is sent unless SERVER_TRACKING_ENABLED=true
 * AND the matching secret is configured. Only hashed email/phone leave
 * the server for Meta; GA4 receives no name/email/phone/message text.
 * Do not enable before the privacy policy names GA4/Meta server events
 * and, for EEA/UK buyers, a consent choice is honoured.
 */
class ServerTrackingService
{
    /** Quote form saved -> server lead event. Fail-open: never breaks a lead. */
    public function quoteSubmitted(Request $request, array $data): void
    {
        $this->send($request, 'quote_submit', 'Lead', [
            'country' => $data['country'] ?? null,
            'product_name' => $data['product_name'] ?? null,
            'quantity' => isset($data['quantity']) ? (float) $data['quantity'] : null,
            'unit' => $data['unit'] ?? null,
        ], $data);
    }

    /** Contact form saved -> server lead event. Fail-open. */
    public function contactSubmitted(Request $request, array $data): void
    {
        $this->send($request, 'contact_submit', 'Lead', [
            'country' => $data['country'] ?? null,
            'products' => $data['products'] ?? null,
        ], $data);
    }

    private function send(Request $request, string $gaEvent, string $metaEvent, array $params, array $data): void
    {
        if (! config('site.analytics.server_tracking_enabled')) {
            return;
        }

        try {
            $eventId = $this->eventId($request);
            $this->sendGa4($request, $gaEvent, $eventId, $params);
            $this->sendMeta($request, $metaEvent, $eventId, $params, $data);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Browser-supplied UUID wins (dedupe); otherwise mint one server-side. */
    public function eventId(Request $request): string
    {
        $candidate = $request->input('analytics_event_id');

        return is_string($candidate) && Str::isUuid($candidate)
            ? $candidate
            : (string) Str::uuid();
    }

    private function sendGa4(Request $request, string $event, string $eventId, array $params): void
    {
        $measurementId = config('site.analytics.ga4_measurement_id');
        $apiSecret = config('site.analytics.ga4_api_secret');
        if (! $measurementId || ! $apiSecret) {
            return;
        }

        Http::timeout(3)->post(
            'https://www.google-analytics.com/mp/collect?'.http_build_query([
                'measurement_id' => $measurementId,
                'api_secret' => $apiSecret,
            ]),
            [
                // GA4 client id from the _ga cookie when present so the
                // server event joins the same user/session as the browser.
                'client_id' => $this->gaClientId($request) ?? $eventId,
                'events' => [[
                    'name' => $event,
                    'params' => array_filter($params + [
                        'event_id' => $eventId,
                        'page_location' => $request->headers->get('referer'),
                        'engagement_time_msec' => 1,
                    ], fn ($v) => $v !== null && $v !== ''),
                ]],
            ]
        );
    }

    private function sendMeta(Request $request, string $event, string $eventId, array $params, array $data): void
    {
        $pixelId = config('site.analytics.meta_pixel_id');
        $token = config('site.analytics.meta_capi_access_token');
        if (! $pixelId || ! $token) {
            return;
        }

        $userData = array_filter([
            'em' => isset($data['email']) ? [hash('sha256', Str::lower(trim($data['email'])))] : null,
            'ph' => ! empty($data['phone'])
                ? [hash('sha256', preg_replace('/\D+/', '', $data['phone']))]
                : null,
            'country' => isset($data['country'])
                ? [hash('sha256', Str::lower(trim($data['country'])))]
                : null,
            'client_ip_address' => $request->ip(),
            'client_user_agent' => $request->userAgent(),
            'fbp' => $request->cookie('_fbp'),
            'fbc' => $request->cookie('_fbc'),
        ], fn ($v) => $v !== null && $v !== '');

        Http::timeout(3)->post(
            "https://graph.facebook.com/v21.0/{$pixelId}/events",
            [
                'access_token' => $token,
                'data' => [[
                    'event_name' => $event,
                    'event_time' => now()->timestamp,
                    'event_id' => $eventId,
                    'action_source' => 'website',
                    'event_source_url' => $request->headers->get('referer'),
                    'user_data' => $userData,
                    'custom_data' => array_filter($params, fn ($v) => $v !== null && $v !== ''),
                ]],
            ]
        );
    }

    private function gaClientId(Request $request): ?string
    {
        $ga = $request->cookie('_ga');
        if (! is_string($ga)) {
            return null;
        }
        // _ga cookie format: GA1.1.<client_id_part1>.<part2>
        $parts = explode('.', $ga);

        return count($parts) >= 4 ? $parts[2].'.'.$parts[3] : null;
    }
}
