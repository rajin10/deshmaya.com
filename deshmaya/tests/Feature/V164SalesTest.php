<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\ContactMessage;
use App\Models\QuoteRequest;
use App\Models\SalesTarget;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** V164 Sales: search trunk-0, ETA-clear twin, ext/UK-local dedupe, legacy target. */
class V164SalesTest extends TestCase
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
            'name' => 'Buyer', 'company' => 'Fresh Imports V164',
            'email' => 'buyer164@example.com',
            'country' => 'United Kingdom', 'product_name' => 'Mango',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'phone' => '01712345678',
        ], $extra));
    }

    public function test_v164_search_trunk_zero_and_00_forms(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Search V164');
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'Trunk Search V164',
            'phone' => '+447700900123',
            'email' => 'trunk164@example.com']);
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'Stored Trunk V164',
            'phone' => '+44 (0)7700 900124',
            'email' => 'stored164@example.com']);

        $this->actingAs($sales);
        // Trunk-0 / ext shoho search e intl stored milbe.
        foreach (['+44 (0)7700 900123', '+44 07700 900123',
            '+44 7700 900123 ext 89', '07700900123'] as $term) {
            $this->get('/sales/quotes?q='.urlencode($term))
                ->assertOk()->assertSee('Trunk Search V164')
                ->assertDontSee('Stored Trunk V164');
        }
        // 00 form e trunk shoho stored o milbe.
        $this->get('/sales/quotes?q='.urlencode('00447700900124'))
            ->assertOk()->assertSee('Stored Trunk V164')
            ->assertDontSee('Trunk Search V164');
    }

    public function test_v164_shipment_eta_clear_arrival_twin_duplicate(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Ship V164');
        $eta = now('Asia/Dhaka')->addDays(5)->toDateString();
        $arrival = now('Asia/Dhaka')->addDays(7)->toDateString();
        $first = Shipment::create([
            'product' => 'Mango V164', 'country' => 'United Kingdom',
            'status' => 'planned', 'eta' => $eta,
            'arrival_date' => $arrival, 'note' => 'Fresh V164',
            'created_by' => $om->id,
        ]);
        Shipment::create([
            'product' => 'Mango V164', 'country' => 'United Kingdom',
            'status' => 'planned', 'eta' => null,
            'arrival_date' => $arrival, 'note' => 'Fresh V164',
            'created_by' => $om->id,
        ]);

        // ETA clear korle arrival twin er hubohu duplicate —
        // badha, ETA jemon ache temon thakbe.
        $this->actingAs($om)->post(route('shipments.update', $first->id), [
            'status' => 'planned', 'eta' => '',
        ])->assertSessionHas('sales_error');
        $this->assertSame($eta, $first->fresh()->eta?->toDateString());

        // Twin na thakle ETA clear ekhono cholbe.
        $solo = Shipment::create([
            'product' => 'Solo Fruit V164', 'country' => 'Canada',
            'status' => 'planned', 'eta' => $eta,
            'arrival_date' => $arrival, 'note' => 'Solo V164',
            'created_by' => $om->id,
        ]);
        $this->post(route('shipments.update', $solo->id), [
            'status' => 'planned', 'eta' => '',
        ])->assertSessionHas('sales_status');
        $this->assertNull($solo->fresh()->eta);
    }

    public function test_v164_phone_extension_dedupes(): void
    {
        Mail::fake();
        $payload = ['name' => 'UK Buyer V164', 'company' => 'Fresh V164',
            'email' => 'ext164@example.com', 'country' => 'United Kingdom',
            'quantity' => 5, 'unit' => 'kg', 'message' => 'Hello V164'];
        $this->post(route('request-quote.submit'),
            $payload + ['phone' => '+44 7700 900123 ext 89']);
        $this->post(route('request-quote.submit'),
            $payload + ['phone' => '+44 7700 900123']);
        $this->assertSame(1, QuoteRequest::count());

        $contact = ['name' => 'UK Buyer V164', 'company' => 'Fresh V164',
            'country' => 'United Kingdom',
            'email' => 'extc164@example.com', 'message' => 'Hello V164'];
        $this->post(route('contact.submit'),
            $contact + ['phone' => '+44 7700 900123 x89']);
        $this->post(route('contact.submit'),
            $contact + ['phone' => '+447700900123']);
        $this->assertSame(1, ContactMessage::count());
    }

    public function test_v164_uk_local_phone_dedupes_with_intl(): void
    {
        Mail::fake();
        $payload = ['name' => 'UK Local V164', 'company' => 'Local V164',
            'email' => 'local164@example.com',
            'country' => 'United Kingdom',
            'quantity' => 5, 'unit' => 'kg', 'message' => 'Hello V164'];
        $this->post(route('request-quote.submit'),
            $payload + ['phone' => '07700 900123']);
        $this->post(route('request-quote.submit'),
            $payload + ['phone' => '+44 7700 900123']);
        $this->assertSame(1, QuoteRequest::count());

        // Country UK na hole bare number guess hobe na —
        // alada lead-i thakbe.
        $other = ['name' => 'Other Buyer V164', 'company' => 'Other V164',
            'email' => 'other164@example.com', 'country' => 'Canada',
            'quantity' => 5, 'unit' => 'kg', 'message' => 'Hello V164'];
        $this->post(route('request-quote.submit'),
            $other + ['phone' => '07700 900123']);
        $this->post(route('request-quote.submit'),
            $other + ['phone' => '+44 7700 900123']);
        $this->assertSame(3, QuoteRequest::count());
    }

    public function test_v164_legacy_big_target_unchanged_saves(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Target V164');
        $month = now('Asia/Dhaka')->format('Y-m');
        SalesTarget::create(['user_id' => $sales->id, 'month' => $month,
            'target_quotes' => 12000]);

        // Hubohu legacy value save cholbe, bodlano boro
        // value ekhono max e atkabe.
        $this->actingAs($sales)->post(route('sales-target.store'), [
            'target_quotes' => '12000', 'month' => $month,
        ])->assertSessionHasNoErrors()
            ->assertSessionHas('sales_status');
        $this->post(route('sales-target.store'), [
            'target_quotes' => '12001', 'month' => $month,
        ])->assertSessionHasErrors('target_quotes');
        $this->assertSame(12000, (int) SalesTarget::where(
            'user_id', $sales->id)->where('month', $month)
            ->value('target_quotes'));
    }
}
