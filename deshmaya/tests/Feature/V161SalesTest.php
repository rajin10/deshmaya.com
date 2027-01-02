<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\User;
use App\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** V161 Sales: trunk-0 dedupe, shipment twin, convert admin mask. */
class V161SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v161_quote_trunk_zero_phone_dedupes(): void
    {
        Mail::fake();
        $payload = ['name' => 'UK Buyer V161', 'company' => 'Fresh V161',
            'email' => 'uk161@example.com', 'country' => 'United Kingdom',
            'quantity' => 5, 'unit' => 'kg', 'message' => 'Hello V161'];
        $this->post(route('request-quote.submit'),
            $payload + ['phone' => '+44 (0)7700 900123']);
        $this->post(route('request-quote.submit'),
            $payload + ['phone' => '+44 7700 900123']);
        $this->assertSame(1, QuoteRequest::count());
    }

    public function test_v161_shipment_whitespace_twin_duplicate(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Ship V161');
        Shipment::create(['product' => '   ', 'product_name' => 'Mango V161',
            'country' => '  ', 'destination' => 'United Kingdom',
            'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDays(3)->toDateString()]);
        $this->actingAs($sales)->post(route('shipments.store'), [
            'product' => 'Mango V161', 'country' => 'United Kingdom',
            'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDays(3)->toDateString(),
        ])->assertSessionHas('sales_error');
        $this->assertSame(1, Shipment::count());
    }

    public function test_v161_convert_to_admin_not_masked(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Conv V161');
        $admin = User::factory()->create(['name' => 'Admin Conv V161']);
        $admin->forceFill(['is_admin' => true, 'is_active' => true])->save();
        $service = app(ConversationService::class);
        $direct = $service->directBetween($om, $admin);
        $message = $service->send($om, $direct,
            'Call buyer 01712345678 today V161');
        $task = $service->convertMessageToTask($om, $message, $admin->id);
        $this->assertStringContainsString('01712345678',
            $task->title.' '.(string) $task->brief);
    }
}
