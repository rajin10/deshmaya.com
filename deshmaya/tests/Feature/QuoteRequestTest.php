<?php

namespace Tests\Feature;

use App\Mail\SubmissionNotification;
use App\Models\Category;
use App\Models\Product;
use App\Models\QuoteRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class QuoteRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_quote_form_prefills_an_active_product_from_its_slug(): void
    {
        $product = $this->createProduct('Export Mangoes');

        $this->get(route('request-quote', ['product' => $product->slug]))
            ->assertOk()
            ->assertSee('Export Mangoes')
            ->assertSee('value="'.$product->id.'" selected', false)
            ->assertDontSee('cf-turnstile')
            ->assertDontSee('Online form security is not configured');
    }

    public function test_valid_quote_request_is_stored_with_product_snapshot_and_notifies_admin(): void
    {
        $product = $this->createProduct('Export Mangoes');
        Mail::fake();

        $this->from(route('request-quote'))->post(route('request-quote.submit'), [
            'name' => 'Import Buyer',
            'company' => 'Global Foods',
            'email' => 'buyer@example.com',
            'phone' => '+880123456789',
            'country' => 'Canada',
            'product_id' => $product->id,
            'quantity' => '12.5',
            'unit' => 'tonnes',
            'message' => 'Please include shipping options.',
            'status' => 'quoted',
        ])->assertRedirect(route('request-quote'))
            ->assertSessionHas('status', 'Thank you. Your quote request has been received.');
        $this->get(route('request-quote'))
            ->assertOk()
            ->assertSee('data-quote-success-modal', false)
            ->assertSee('deshmaya-footer-logo.jpeg')
            ->assertSee('Thank you!');

        $this->assertDatabaseHas('quote_requests', [
            'name' => 'Import Buyer',
            'product_id' => $product->id,
            'product_name' => 'Export Mangoes',
            'quantity' => '12.500',
            'unit' => 'tonnes',
            'status' => QuoteRequest::STATUS_NEW,
        ]);
        Mail::assertQueued(
            SubmissionNotification::class,
            fn (SubmissionNotification $mail): bool => $mail->type === 'quote request'
                && $mail->submission['product_name'] === 'Export Mangoes',
        );
    }

    public function test_product_quote_request_returns_to_the_product_and_shows_confirmation(): void
    {
        $product = $this->createProduct('Export Mangoes');
        Mail::fake();

        $this->from(route('products.show', $product->slug))
            ->post(route('request-quote.submit'), [
                'name' => 'Import Buyer',
                'email' => 'buyer@example.com',
                'country' => 'Canada',
                'product_id' => $product->id,
                'quantity' => '12.5',
                'unit' => 'tonnes',
            ])
            ->assertRedirect(route('products.show', $product->slug))
            ->assertSessionHas('status', 'Thank you. Your quote request has been received.');

        $this->get(route('products.show', $product->slug))
            ->assertOk()
            ->assertSee('data-quote-success-modal', false)
            ->assertSee('Thank you!');
    }

    public function test_quote_honeypot_returns_to_the_originating_product_page(): void
    {
        $product = $this->createProduct('Export Mangoes');
        Mail::fake();

        $this->from(route('products.show', $product->slug))
            ->post(route('request-quote.submit'), ['website' => 'automated submission'])
            ->assertRedirect(route('products.show', $product->slug))
            ->assertSessionHas('status', 'Thank you. Your submission has been received.');

        $this->assertDatabaseCount('quote_requests', 0);
        Mail::assertNothingQueued();
    }

    public function test_quote_request_validation_rejects_invalid_quantity_and_preserves_inactive_product_lead(): void
    {
        // V134/V138: product page kholar pore product deactivate
        // hole lead hariye jabe na — product_id baad, naam
        // snapshot rekhe lead save hobe (SalesImprovementsTest
        // v138 dedupe test eo tai). Invalid quantity kintu
        // ekhono reject hobe.
        $product = $this->createProduct('Inactive Export Product', ['is_active' => false]);
        Mail::fake();

        $payload = [
            'name' => 'Import Buyer',
            'email' => 'buyer@example.com',
            'country' => 'Canada',
            'product_id' => $product->id,
            'unit' => 'kg',
        ];
        $this->post(route('request-quote.submit'), $payload + ['quantity' => '0'])
            ->assertSessionHasErrors(['quantity'])
            ->assertSessionDoesntHaveErrors(['product_id']);

        $this->assertDatabaseCount('quote_requests', 0);
        Mail::assertNothingQueued();

        $this->post(route('request-quote.submit'), $payload + ['quantity' => '10'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('quote_requests', [
            'email' => 'buyer@example.com',
            'product_id' => null,
            'product_name' => 'Inactive Export Product',
        ]);
        Mail::assertQueuedCount(1);
    }

    public function test_deleting_a_product_preserves_its_quote_product_snapshot(): void
    {
        $product = $this->createProduct('Export Mangoes');
        $quote = QuoteRequest::query()->create([
            'name' => 'Import Buyer',
            'email' => 'buyer@example.com',
            'country' => 'Canada',
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => '10',
            'unit' => 'kg',
        ]);

        $product->forceDelete();
        $quote->refresh();

        $this->assertNull($quote->product_id);
        $this->assertNull($quote->product);
        $this->assertSame('Export Mangoes', $quote->product_name);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createProduct(string $name, array $attributes = []): Product
    {
        $category = Category::query()->create([
            'name' => 'Quote category '.(Category::query()->count() + 1),
        ]);

        return Product::query()->create(array_merge([
            'category_id' => $category->id,
            'name' => $name,
        ], $attributes));
    }
}
