<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\ContactMessage;
use App\Models\QualityCheck;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** V167 Sales: hold reason, shipment alias, U.K, search alias, SG bare. */
class V167SalesTest extends TestCase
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
            'name' => 'Buyer', 'company' => 'Fresh Imports V167',
            'email' => 'buyer167@example.com',
            'country' => 'United Kingdom', 'product_name' => 'Mango',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'phone' => '01712345678',
        ], $extra));
    }

    public function test_v167_held_shipment_needs_note_and_shows_hold_reason(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Hold V167');
        $eta = now('Asia/Dhaka')->addDays(5)->toDateString();
        $this->actingAs($om);

        // Held create e note na thakle badha.
        $this->post(route('shipments.store'), [
            'product' => 'Held Mango V167', 'country' => 'UK',
            'status' => 'held', 'eta' => $eta, 'note' => '',
        ])->assertSessionHas('sales_error');
        $this->assertSame(0, Shipment::count());
        $this->post(route('shipments.store'), [
            'product' => 'Held Mango V167', 'country' => 'UK',
            'status' => 'held', 'eta' => $eta,
            'note' => 'Carton wet V167',
        ])->assertSessionHas('sales_status');
        $this->assertSame(1, Shipment::count());

        // Update e held korte note lagbe; existing note
        // thakle setai cholbe, faka pathale muche jabe na.
        $papaya = Shipment::create([
            'product' => 'Update Papaya V167', 'country' => 'Canada',
            'status' => 'planned', 'eta' => $eta,
            'created_by' => $om->id,
        ]);
        $this->post(route('shipments.update', $papaya->id), [
            'status' => 'held', 'eta' => $eta, 'note' => '',
        ])->assertSessionHas('sales_error');
        $this->assertSame('planned', $papaya->fresh()->status);
        $this->post(route('shipments.update', $papaya->id), [
            'status' => 'held', 'eta' => $eta,
            'note' => 'Seal broken V167',
        ])->assertSessionHas('sales_status');
        $this->assertSame('Seal broken V167', $papaya->fresh()->note);
        $later = now('Asia/Dhaka')->addDays(7)->toDateString();
        $this->post(route('shipments.update', $papaya->id), [
            'status' => 'held', 'eta' => $later, 'note' => '',
        ])->assertSessionHas('sales_status');
        $this->assertSame('Seal broken V167', $papaya->fresh()->note);

        $banana = Shipment::create([
            'product' => 'Noted Banana V167', 'country' => 'Canada',
            'status' => 'planned', 'eta' => $eta,
            'note' => 'Already noted V167', 'created_by' => $om->id,
        ]);
        $this->post(route('shipments.update', $banana->id), [
            'status' => 'held', 'eta' => $eta, 'note' => '',
        ])->assertSessionHas('sales_status');
        $this->assertSame('held', $banana->fresh()->status);

        // Card e latest hold QC note-i Hold reason, masked.
        $guava = Shipment::create([
            'product' => 'Qc Guava V167', 'country' => 'Canada',
            'status' => 'held', 'eta' => $eta,
            'note' => 'Qc note V167', 'created_by' => $om->id,
        ]);
        QualityCheck::create(['shipment_id' => $guava->id,
            'product' => 'Qc Guava V167', 'decision' => 'hold',
            'note' => 'Old reason V167', 'checked_by' => $om->id]);
        QualityCheck::create(['shipment_id' => $guava->id,
            'product' => 'Qc Guava V167', 'decision' => 'hold',
            'note' => 'Mould V167 call 01712345678',
            'checked_by' => $om->id]);
        $this->get('/sales/sales-tools')->assertOk()
            ->assertSee('Hold reason:')
            ->assertSee('Mould V167')
            ->assertDontSee('Old reason V167')
            ->assertDontSee('01712345678');
    }

    public function test_v167_shipment_country_alias_duplicate(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Alias V167');
        $eta = now('Asia/Dhaka')->addDays(5)->toDateString();
        $this->actingAs($om);

        // Store: UK ar United Kingdom ek-i consignment.
        $this->post(route('shipments.store'), [
            'product' => 'Alias Mango V167', 'country' => 'UK',
            'status' => 'planned', 'eta' => $eta, 'note' => 'Fresh V167',
        ])->assertSessionHas('sales_status');
        $this->post(route('shipments.store'), [
            'product' => 'Alias Mango V167',
            'country' => 'United Kingdom',
            'status' => 'planned', 'eta' => $eta, 'note' => 'Fresh V167',
        ])->assertSessionHas('sales_error');
        $this->assertSame(1, Shipment::count());

        // Update: ETA miliye England twin er duplicate hobe na.
        $first = Shipment::create([
            'product' => 'Twin Papaya V167', 'country' => 'England',
            'status' => 'planned', 'eta' => $eta,
            'note' => 'Twin V167', 'created_by' => $om->id,
        ]);
        $second = Shipment::create([
            'product' => 'Twin Papaya V167', 'country' => 'UK',
            'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDays(9)->toDateString(),
            'note' => 'Twin V167', 'created_by' => $om->id,
        ]);
        $this->post(route('shipments.update', $second->id), [
            'status' => 'planned', 'eta' => $eta, 'note' => '',
        ])->assertSessionHas('sales_error');
        $this->assertNotSame($eta, $second->fresh()->eta?->toDateString());
        $this->assertSame($eta, $first->fresh()->eta?->toDateString());
    }

    public function test_v167_dotted_and_hyphen_country_dedupes_and_button(): void
    {
        Mail::fake();
        $payload = ['name' => 'UK Buyer V167', 'company' => 'Dot Co V167',
            'email' => 'dot167@example.com',
            'quantity' => 5, 'unit' => 'kg', 'message' => 'Hello V167'];
        $this->post(route('request-quote.submit'), $payload + [
            'country' => 'U.K', 'phone' => '07700 900123']);
        $this->post(route('request-quote.submit'), $payload + [
            'country' => 'united-kingdom',
            'phone' => '+44 7700 900123']);
        $this->assertSame(1, QuoteRequest::count());

        $contact = ['name' => 'UK Contact V167', 'company' => 'Dot Co V167',
            'email' => 'dotc167@example.com', 'message' => 'Hello V167'];
        $this->post(route('contact.submit'), $contact + [
            'country' => 'England.', 'phone' => '07700 900124']);
        $this->post(route('contact.submit'), $contact + [
            'country' => 'UK', 'phone' => '+44 7700 900124']);
        $this->assertSame(1, ContactMessage::count());

        // U.K country teo UK local number er button thakbe.
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Dot V167');
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'Dot Button V167', 'country' => 'U.K',
            'phone' => '07700 900125', 'email' => 'btn167@example.com']);
        $this->actingAs($sales)->get('/sales/quotes')->assertOk()
            ->assertSee('wa.me/447700900125');
    }

    public function test_v167_quote_search_country_alias(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Search V167');
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'England Co V167', 'country' => 'England',
            'email' => 'eng167@example.com']);
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'Kingdom Co V167',
            'country' => 'United Kingdom',
            'email' => 'king167@example.com']);
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'Canada Co V167', 'country' => 'Canada',
            'email' => 'can167@example.com']);

        $this->actingAs($sales);
        foreach (['UK', 'England'] as $term) {
            $this->get('/sales/quotes?q='.urlencode($term))
                ->assertOk()
                ->assertSee('England Co V167')
                ->assertSee('Kingdom Co V167')
                ->assertDontSee('Canada Co V167');
        }
    }

    public function test_v167_bare_ten_digit_intl_button_country_gated(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Bare V167');
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'SG Bare V167', 'country' => 'Singapore',
            'phone' => '6591234567', 'email' => 'sg167@example.com']);
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'NO Bare V167', 'country' => 'Norway',
            'phone' => '4712345678', 'email' => 'no167@example.com']);
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'DK Bare V167', 'country' => 'Denmark',
            'phone' => '4512345678', 'email' => 'dk167@example.com']);
        // Ek-i shape Germany country hole guess na.
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'DE Bare V167', 'country' => 'Germany',
            'phone' => '6587654321', 'email' => 'de167@example.com']);

        $this->actingAs($sales)->get('/sales/quotes')->assertOk()
            ->assertSee('wa.me/6591234567')
            ->assertSee('tel:+6591234567')
            ->assertSee('wa.me/4712345678')
            ->assertSee('wa.me/4512345678')
            ->assertDontSee('wa.me/6587654321')
            ->assertDontSee('tel:+6587654321');
    }
}
