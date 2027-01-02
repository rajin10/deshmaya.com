<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\ContactMessage;
use App\Models\GreetingReminder;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V190 Sales: NBSP status lock/count/filter, greeting annual, search, shipment hold. */
class V190SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function quote(User $owner, string $status, string $email): QuoteRequest
    {
        $quote = QuoteRequest::create([
            'name' => 'Buyer V190', 'company' => 'Imports V190',
            'email' => $email, 'country' => 'Malaysia',
            'product_name' => 'Mango', 'quantity' => 100, 'unit' => 'kg',
            'status' => 'new', 'assigned_to' => $owner->id,
        ]);
        DB::table('quote_requests')->where('id', $quote->id)
            ->update(['status' => $status]);

        return $quote->fresh();
    }

    public function test_v190_nbsp_closed_quote_lock_count_filter_followup(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Closed V190');
        $closed = $this->quote($sales, "\u{00A0}closed\u{00A0}", 'closed190@example.com');
        DB::table('quote_requests')->where('id', $closed->id)->update([
            'follow_up_at' => now('Asia/Dhaka')->toDateString(),
        ]);
        $blank = $this->quote($sales, "\u{00A0}", 'blank190@example.com');

        $this->assertTrue($closed->fresh()->isClosed());
        $this->actingAs($sales);
        request()->query->replace(['status' => 'closed']);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertSame(1, $page->counts['closed']);
        $this->assertSame(1, $page->counts['new']);
        $this->assertSame(0, $page->followUpTotal);
        $row = collect($page->quotes)->firstWhere('id', $closed->id);
        $this->assertNotNull($row);
        $this->assertSame('closed', $row['status']);
        $this->assertFalse($row['can_edit']);
        $this->assertNull(collect($page->quotes)->firstWhere('id', $blank->id));
    }

    public function test_v190_nbsp_replied_contact_lock_and_order(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Contact V190');
        $replied = ContactMessage::create([
            'name' => 'Replied V190', 'email' => 'replied190@example.com',
            'country' => 'Malaysia', 'subject' => 'Mango', 'message' => 'Hi', 'status' => 'read',
        ]);
        DB::table('contact_messages')->where('id', $replied->id)
            ->update(['status' => "\u{00A0}replied\u{00A0}"]);
        $blank = ContactMessage::create([
            'name' => 'Blank V190', 'email' => 'blankc190@example.com',
            'country' => 'Malaysia', 'subject' => 'Okra', 'message' => 'Hi', 'status' => 'read',
        ]);
        DB::table('contact_messages')->where('id', $blank->id)
            ->update(['status' => "\u{00A0}"]);

        $this->assertTrue($replied->fresh()->isReplied());
        $this->actingAs($sales);
        request()->query->replace([]);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertSame($blank->id, $page->contacts[0]['id']);
        $this->assertSame('new', $page->contacts[0]['status']);
        $row = collect($page->contacts)->firstWhere('id', $replied->id);
        $this->assertSame('replied', $row['status']);
        $this->assertFalse($row['can_edit']);
    }

    public function test_v190_nbsp_greeting_annual_and_duplicate(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Greet V190');
        $past = now('Asia/Dhaka')->subYear()->addDays(5);
        $reminder = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Birthday Buyer V190',
            'remind_on' => $past->toDateString(), 'type' => 'birthday',
            'note' => 'Hello',
        ]);
        DB::table('greeting_reminders')->where('id', $reminder->id)
            ->update(['type' => "\u{00A0}birthday\u{00A0}"]);

        $this->actingAs($sales);
        request()->query->replace([]);
        $page = new SalesTools;
        $page->mount();
        $row = collect($page->greetings)->firstWhere('id', $reminder->id);
        $this->assertNotNull($row);
        $this->assertSame('birthday', $row['type_value']);
        $this->assertSame(1, $page->dueGreetingsTotal);

        $this->post(route('greeting-reminders.store'), [
            'name' => 'Birthday Buyer V190',
            'remind_on' => $past->copy()->addYear()->toDateString(),
            'type' => 'birthday', 'note' => 'Hello',
        ])->assertSessionHas('sales_error');
        $this->assertSame(1, GreetingReminder::count());
    }

    public function test_v190_nbsp_search_and_page_params(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Search V190');
        $other = $this->staff(StaffRole::SalesManager, 'Sales Other V190');
        $locked = $this->quote($other, 'closed', 'locked190@example.com');

        $this->actingAs($sales);
        request()->query->replace([
            'q' => "\u{00A0}", 'page' => "\u{00A0}1\u{00A0}",
        ]);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertSame('', $page->search);
        $this->assertNotNull(collect($page->quotes)->firstWhere('id', $locked->id));

        request()->query->replace(['quote' => "\u{00A0}{$locked->id}\u{200B}"]);
        $exact = new SalesQuotes;
        $exact->mount();
        $this->assertSame($locked->id, $exact->quoteId);
    }

    public function test_v190_nbsp_held_shipment_guard(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Ship V190');
        $shipment = Shipment::create([
            'product' => 'Mango Held V190', 'product_name' => 'Mango Held V190',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'held', 'note' => 'Quality check',
            'eta' => now('Asia/Dhaka')->addDays(3)->toDateString(),
            'created_by' => $om->id,
        ]);
        DB::table('shipments')->where('id', $shipment->id)
            ->update(['status' => "\u{00A0}held\u{00A0}"]);

        $this->actingAs($om)->post(route('shipments.update', $shipment->id), [
            'product' => 'Mango Held V190', 'destination' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'shipped',
            'eta' => now('Asia/Dhaka')->addDays(3)->toDateString(),
            'note' => 'Quality check',
        ])->assertSessionHas('sales_error');
        $this->assertSame("\u{00A0}held\u{00A0}",
            DB::table('shipments')->where('id', $shipment->id)->value('status'));
    }
}
