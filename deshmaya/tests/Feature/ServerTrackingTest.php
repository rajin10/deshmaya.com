<?php

namespace Tests\Feature;

use App\Services\ServerTrackingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ServerTrackingTest extends TestCase
{
    public function test_disabled_by_default_sends_nothing(): void
    {
        Http::fake();
        config(['site.analytics.server_tracking_enabled' => false]);

        app(ServerTrackingService::class)->quoteSubmitted(
            Request::create('/request-a-quote', 'POST'),
            ['email' => 'buyer@example.com', 'country' => 'United Kingdom']
        );

        Http::assertNothingSent();
    }

    public function test_enabled_without_secrets_sends_nothing(): void
    {
        Http::fake();
        config([
            'site.analytics.server_tracking_enabled' => true,
            'site.analytics.ga4_api_secret' => null,
            'site.analytics.meta_pixel_id' => null,
            'site.analytics.meta_capi_access_token' => null,
        ]);

        app(ServerTrackingService::class)->contactSubmitted(
            Request::create('/contact-us', 'POST'),
            ['email' => 'buyer@example.com', 'country' => 'Malaysia']
        );

        Http::assertNothingSent();
    }

    public function test_ga4_and_meta_share_browser_event_id_for_dedupe(): void
    {
        Http::fake();
        config([
            'site.analytics.server_tracking_enabled' => true,
            'site.analytics.ga4_measurement_id' => 'G-TEST123',
            'site.analytics.ga4_api_secret' => 'test-secret',
            'site.analytics.meta_pixel_id' => '1234567890',
            'site.analytics.meta_capi_access_token' => 'test-token',
        ]);
        $eventId = '123e4567-e89b-12d3-a456-426614174000';
        $request = Request::create('/request-a-quote', 'POST', [
            'analytics_event_id' => $eventId,
        ]);

        app(ServerTrackingService::class)->quoteSubmitted($request, [
            'email' => 'Buyer@Example.com',
            'phone' => '+44 20 7946 0958',
            'country' => 'United Kingdom',
            'product_name' => 'Pointed Gourd',
            'quantity' => 500,
            'unit' => 'kg',
        ]);

        Http::assertSent(fn ($r) => str_contains($r->url(), 'google-analytics.com/mp/collect')
            && $r['events'][0]['name'] === 'quote_submit'
            && $r['events'][0]['params']['event_id'] === $eventId
            && ! str_contains(json_encode($r->data()), 'Buyer@Example.com'));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'graph.facebook.com')
            && $r['data'][0]['event_name'] === 'Lead'
            && $r['data'][0]['event_id'] === $eventId
            && $r['data'][0]['user_data']['em'] === [hash('sha256', 'buyer@example.com')]);
    }

    public function test_invalid_event_id_is_replaced_with_uuid(): void
    {
        $request = Request::create('/', 'POST', ['analytics_event_id' => 'not-a-uuid']);
        $id = app(ServerTrackingService::class)->eventId($request);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id);
    }
}
