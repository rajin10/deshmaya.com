<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\GreetingReminder;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V168 Sales: no-trunk search, shipment note audit, greeting edit. */
class V168SalesTest extends TestCase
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
            'name' => 'Buyer', 'company' => 'Fresh Imports V168',
            'email' => 'buyer168@example.com',
            'country' => 'Spain', 'product_name' => 'Mango',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'phone' => '612345678',
        ], $extra));
    }

    public function test_v168_no_trunk_intl_search_finds_bare_local(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Search V168');
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'Spain Co V168']);
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'Singapore Co V168', 'country' => 'Singapore',
            'phone' => '81234567', 'email' => 'sg168@example.com']);
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'Other Co V168', 'country' => 'Canada',
            'phone' => '4165550123', 'email' => 'ca168@example.com']);

        $this->actingAs($sales);
        $this->get('/sales/quotes?q='.urlencode('+34 612345678'))
            ->assertOk()->assertSee('Spain Co V168')
            ->assertDontSee('Other Co V168');
        $this->get('/sales/quotes?q='.urlencode('+65 81234567'))
            ->assertOk()->assertSee('Singapore Co V168');
        // Bhul length intl search e guess na.
        $this->get('/sales/quotes?q='.urlencode('+34 61234567'))
            ->assertOk()->assertDontSee('Spain Co V168');
    }

    public function test_v168_shipment_note_in_audit(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Ship V168');
        $eta = now('Asia/Dhaka')->addDays(5)->toDateString();
        $this->actingAs($om)->post(route('shipments.store'), [
            'product' => 'Audit Mango V168', 'country' => 'UK',
            'status' => 'held', 'eta' => $eta,
            'note' => 'Carton wet V168',
        ])->assertSessionHas('sales_status');
        $shipment = Shipment::firstOrFail();
        $created = AuditLog::where('action', 'shipment.created')
            ->latest('id')->first();
        $this->assertStringContainsString('Carton wet V168',
            (string) json_encode($created->after));

        $this->post(route('shipments.update', $shipment->id), [
            'status' => 'held', 'eta' => $eta,
            'note' => 'Carton dry now V168',
            'expected_updated_at' => $shipment->updated_at
                ->toDateTimeString(),
        ])->assertSessionHas('sales_status');
        $updated = AuditLog::where('action', 'shipment.updated')
            ->latest('id')->first();
        $this->assertStringContainsString('Carton wet V168',
            (string) json_encode($updated->before));
        $this->assertStringContainsString('Carton dry now V168',
            (string) json_encode($updated->after));
    }

    public function test_v168_greeting_edit_own_past_and_duplicate(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Greet V168');
        $other = $this->staff(StaffRole::SalesManager, 'Other Greet V168');
        $past = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Old Name V168',
            'remind_on' => now('Asia/Dhaka')->subDays(10)->toDateString(),
            'type' => 'birthday', 'note' => 'Old note',
        ]);
        // Past reminder er name edit cholbe (date ek-i).
        $this->actingAs($sales)->post(
            route('greeting-reminders.update', $past->id), [
                'name' => 'New Name V168',
                'remind_on' => $past->remind_on->toDateString(),
                'type' => 'birthday', 'note' => 'Old note',
            ])->assertSessionHas('sales_status');
        $this->assertSame('New Name V168', $past->fresh()->name);

        // Onner reminder edit hobe na.
        $this->actingAs($other)->post(
            route('greeting-reminders.update', $past->id), [
                'name' => 'Hijack V168',
            ])->assertSessionHas('sales_status');
        $this->assertSame('New Name V168', $past->fresh()->name);

        // Duplicate banano edit block.
        $future = now('Asia/Dhaka')->addDays(20)->toDateString();
        GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Twin V168',
            'remind_on' => $future, 'type' => 'eid', 'note' => 'Twin note',
        ]);
        $this->actingAs($sales)->post(
            route('greeting-reminders.update', $past->id), [
                'name' => 'Twin V168', 'remind_on' => $future,
                'type' => 'eid', 'note' => 'Twin note',
            ])->assertSessionHas('sales_error');
        $this->assertSame('New Name V168', $past->fresh()->name);
    }
}
