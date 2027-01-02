<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\GreetingReminder;
use App\Models\Shipment;
use App\Models\User;
use App\Support\StaleStamp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V169 Sales: shipment note duplicate/stamp, greeting clear/legacy type. */
class V169SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v169_shipment_note_only_edit_no_duplicate(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Dup V169');
        $eta = now('Asia/Dhaka')->addDays(5)->toDateString();
        $base = ['product' => 'Dup Mango V169',
            'product_name' => 'Dup Mango V169', 'country' => 'UK',
            'destination' => 'UK', 'status' => 'planned', 'eta' => $eta,
            'created_by' => $om->id];
        Shipment::create($base + ['note' => 'Note A V169']);
        $second = Shipment::create($base + ['note' => 'Note B V169']);
        $this->actingAs($om)->post(
            route('shipments.update', $second->id), [
                'status' => 'planned', 'eta' => $eta,
                'note' => 'Note A V169',
                'expected_updated_at' => $second->updated_at
                    ->toDateTimeString(),
            ])->assertSessionHas('sales_error');
        $this->assertSame('Note B V169', $second->fresh()->note);
    }

    public function test_v169_shipment_stamp_covers_note(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Stamp V169');
        $eta = now('Asia/Dhaka')->addDays(5)->toDateString();
        $shipment = Shipment::create([
            'product' => 'Stamp Mango V169',
            'product_name' => 'Stamp Mango V169', 'country' => 'UK',
            'destination' => 'UK', 'status' => 'held', 'eta' => $eta,
            'note' => 'First reason V169', 'created_by' => $om->id,
        ]);
        $stamp = StaleStamp::make($shipment, StaleStamp::SHIPMENT);
        // Ek-i second e onno tab note bodle dilo.
        $shipment->forceFill(['note' => 'Second reason V169',
            'updated_at' => $shipment->updated_at])->save();
        $this->actingAs($om)->post(
            route('shipments.update', $shipment->id), [
                'status' => 'held', 'eta' => $eta,
                'note' => 'Stale reason V169',
                'expected_updated_at' => $stamp,
            ])->assertSessionHas('sales_error');
        $this->assertSame('Second reason V169', $shipment->fresh()->note);
    }

    public function test_v169_greeting_note_clear_and_legacy_type(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Greet V169');
        $reminder = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Buyer V169',
            'remind_on' => now('Asia/Dhaka')->addDays(9)->toDateString(),
            'type' => 'anniversary', 'note' => 'Old note V169',
        ]);
        $this->actingAs($sales)->get('/sales/sales-tools')
            ->assertOk()->assertSee('Current: Anniversary');
        // Note faka = clear, type faka = legacy type-i thakbe.
        $this->post(route('greeting-reminders.update', $reminder->id), [
            'name' => 'Buyer V169',
            'remind_on' => $reminder->remind_on->toDateString(),
            'type' => '', 'note' => '',
        ])->assertSessionHas('sales_status');
        $this->assertNull($reminder->fresh()->note);
        $this->assertSame('anniversary', $reminder->fresh()->type);
    }
}
