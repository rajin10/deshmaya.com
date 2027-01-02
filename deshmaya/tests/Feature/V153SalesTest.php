<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V153 Sales: BD closed owner, bool/float id, control char, trashed owner search, dedupe after deactivate. */
class V153SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function quote(array $extra = []): QuoteRequest
    {
        return QuoteRequest::create(array_merge([
            'name' => 'Buyer', 'company' => 'Fresh Imports V153',
            'email' => 'buyer153@example.com',
            'country' => 'United Kingdom', 'product_name' => 'Mango',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'phone' => '01712345678',
        ], $extra));
    }

    public function test_v153_bd_cannot_move_closed_quote_owner(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager BD V153');
        $owner = $this->staff(StaffRole::SalesManager, 'Owner BD V153');
        $other = $this->staff(StaffRole::SalesManager, 'Other BD V153');
        $quote = $this->quote(['assigned_to' => $owner->id,
            'status' => 'closed']);

        $this->actingAs($om)->post(route('bd.quotes.assign', $quote), [
            'assigned_to' => $other->id,
        ])->assertSessionHas('bd_error');
        $this->assertSame($owner->id, $quote->fresh()->assigned_to);
    }

    public function test_v153_bool_and_float_ids_rejected(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Bool V153');
        $quote = $this->quote();
        $this->actingAs($om)->postJson(
            route('quotes.assign', $quote),
            ['assigned_to' => true])->assertStatus(422);
        // json_encode(1.0) "1" hoye jay — raw JSON e
        // 1.0 pathalei float guard test hobe.
        $this->call('POST', route('quotes.assign', $quote),
            [], [], [], ['CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json'],
            '{"assigned_to":1.0}')->assertStatus(422);
        $this->assertNull($quote->fresh()->assigned_to);

        // Public quote product_id true hole product 1 bosbe na.
        $this->postJson('/request-a-quote', [
            'name' => 'Buyer Bool', 'email' => 'bool153@example.com',
            'country' => 'United Kingdom', 'product_id' => true,
            'quantity' => 5, 'unit' => 'kg',
        ])->assertStatus(422);
        $this->assertSame(1, QuoteRequest::count());
    }

    public function test_v153_control_characters_in_single_line_fields(): void
    {
        $this->post('/request-a-quote', [
            'name' => "John\r\nBcc: x@example.com",
            'email' => 'crlf153@example.com',
            'country' => 'United Kingdom',
            'quantity' => 5, 'unit' => 'kg',
        ])->assertSessionHasErrors('name');
        $this->post('/contact-us', [
            'name' => 'John', 'company' => "Fresh\r\nImports",
            'email' => 'crlf153b@example.com',
            'country' => 'United Kingdom', 'message' => "Line one\nLine two",
        ])->assertSessionHasErrors('company');
        $this->assertSame(0, QuoteRequest::count());
    }

    public function test_v153_trashed_owner_searchable_by_name(): void
    {
        $viewer = $this->staff(StaffRole::SalesManager, 'Viewer Search V153');
        $dead = $this->staff(StaffRole::SalesManager, 'Formerowner V153');
        $this->quote(['assigned_to' => $dead->id, 'status' => 'quoted',
            'product_name' => 'UniqueFormerV153']);
        $dead->delete();

        $this->actingAs($viewer)
            ->get('/sales/quotes?q='.urlencode('Formerowner V153'))
            ->assertOk()->assertSee('UniqueFormerV153');
    }

    public function test_v153_dedupe_after_product_deactivation(): void
    {
        $product = Product::factory()->create([
            'name' => 'Mango V153', 'is_active' => true]);
        $payload = [
            'name' => 'Buyer Dedupe', 'company' => 'Fresh Dedupe',
            'email' => 'dedupe153@example.com',
            'country' => 'United Kingdom',
            'product_id' => $product->id,
            'quantity' => 5, 'unit' => 'kg',
        ];
        $this->post('/request-a-quote', $payload)
            ->assertSessionHas('status');
        $this->assertSame(1, QuoteRequest::count());

        $product->forceFill(['is_active' => false])->save();
        $this->post('/request-a-quote', $payload)
            ->assertSessionHas('status');
        $this->assertSame(1, QuoteRequest::count());
    }
}
