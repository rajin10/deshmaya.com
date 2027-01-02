<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\GreetingReminder;
use App\Models\QualityCheck;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V170 Sales: Latvia/+7 search, greeting legacy, hold reason. */
class V170SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v170_latvia_and_plus7_search_bare_local(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Search V170');
        $base = ['name' => 'Buyer', 'product_name' => 'Mango',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'assigned_to' => $sales->id];
        QuoteRequest::create($base + [
            'company' => 'Latvia Co V170', 'country' => 'Latvia',
            'email' => 'lv170@example.com', 'phone' => '21234567',
        ]);
        QuoteRequest::create($base + [
            'company' => 'Plus Seven Co V170', 'country' => 'Kazakhstan',
            'email' => 'kz170@example.com', 'phone' => '89161234567',
        ]);

        $this->actingAs($sales);
        $this->get('/sales/quotes?q='.urlencode('+371 21234567'))
            ->assertOk()->assertSee('Latvia Co V170');
        $this->get('/sales/quotes?q='.urlencode('+7 916 123-45-67'))
            ->assertOk()->assertSee('Plus Seven Co V170');
    }

    public function test_v170_greeting_legacy_fields_unchanged_edit(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Greet V170');
        $name = str_repeat('A', 181);
        $note = str_repeat('n', 501);
        $reminder = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => $name,
            'remind_on' => '2040-01-01', 'type' => 'birthday',
            'note' => $note,
        ]);
        // Legacy field hubhu rekhe type bodlano cholbe.
        $this->actingAs($sales)->post(
            route('greeting-reminders.update', $reminder->id), [
                'name' => $name, 'remind_on' => '2040-01-01',
                'type' => 'eid', 'note' => $note,
            ])->assertSessionHas('sales_status');
        $this->assertSame('eid', $reminder->fresh()->type);
        $this->assertSame($name, $reminder->fresh()->name);

        // Bodlano lomba name ekhono validation e atkabe.
        $this->post(route('greeting-reminders.update', $reminder->id), [
            'name' => str_repeat('B', 181),
            'remind_on' => '2040-01-01', 'type' => 'eid', 'note' => $note,
        ])->assertSessionHasErrors('name');
        $this->assertSame($name, $reminder->fresh()->name);
    }

    public function test_v170_reheld_shipment_hides_old_hold_reason(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Hold V170');
        $eta = now('Asia/Dhaka')->addDays(5)->toDateString();
        $shipment = Shipment::create([
            'product' => 'Rehold Mango V170',
            'product_name' => 'Rehold Mango V170', 'country' => 'UK',
            'destination' => 'UK', 'status' => 'held', 'eta' => $eta,
            'note' => 'New reason V170', 'created_by' => $om->id,
        ]);
        $check = QualityCheck::create([
            'shipment_id' => $shipment->id, 'product' => 'Rehold Mango V170',
            'decision' => 'hold', 'note' => 'Old reason V170',
            'checked_by' => $om->id,
        ]);
        $check->forceFill(['created_at' => now()->subDays(2)])->save();
        AuditLog::create([
            'actor_id' => $om->id,
            'action' => 'shipment.quality_hold_released',
            'subject_type' => Shipment::class,
            'subject_id' => $shipment->id,
        ]);

        // Control: release chara cholti QC reason dekhabe.
        $control = Shipment::create([
            'product' => 'Control Mango V170',
            'product_name' => 'Control Mango V170', 'country' => 'UK',
            'destination' => 'UK', 'status' => 'held', 'eta' => $eta,
            'created_by' => $om->id,
        ]);
        QualityCheck::create([
            'shipment_id' => $control->id, 'product' => 'Control Mango V170',
            'decision' => 'hold', 'note' => 'Current reason V170',
            'checked_by' => $om->id,
        ]);

        $this->actingAs($om)->get('/sales/sales-tools')
            ->assertOk()
            ->assertSee('New reason V170')
            ->assertSee('Current reason V170')
            ->assertDontSee('Old reason V170');
    }
}
