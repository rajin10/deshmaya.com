<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Models\ContactMessage;
use App\Models\QuoteRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V146 Sales: closed owner lock, manager claim, owner search, follow-up reserve, trashed owner. */
class V146SalesTest extends TestCase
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
            'name' => 'Buyer', 'company' => 'Fresh Imports V146',
            'email' => 'buyer146s@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Mango', 'quantity' => 5,
            'unit' => 'kg', 'status' => 'new', 'phone' => '01712345678',
        ], $extra));
    }

    public function test_v146_closed_quote_owner_cannot_change(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Closed V146');
        $salesA = $this->staff(StaffRole::SalesManager, 'Sales A V146');
        $salesB = $this->staff(StaffRole::SalesManager, 'Sales B V146');
        $quote = $this->quote(['assigned_to' => $salesA->id, 'status' => 'closed']);

        $this->actingAs($om)->post(route('quotes.assign', $quote), [
            'assigned_to' => $salesB->id,
        ])->assertSessionHas('quote_error');
        $this->assertSame($salesA->id, $quote->fresh()->assigned_to);

        // Same-owner double submit ekhono success.
        $this->post(route('quotes.assign', $quote), [
            'assigned_to' => $salesA->id,
        ])->assertSessionHas('quote_status');
        $this->assertSame($salesA->id, $quote->fresh()->assigned_to);
    }

    public function test_v146_manager_first_touch_claims_quote_and_contact(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Claim V146');
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Claim V146');
        $quote = $this->quote(['status' => 'new']);
        $contact = ContactMessage::create([
            'name' => 'Buyer', 'company' => 'Claim Co V146',
            'country' => 'Canada', 'email' => 'claim146@example.com',
            'subject' => 'Hi', 'message' => 'Hello', 'status' => 'new',
        ]);

        $this->actingAs($om)->post(route('quotes.status', $quote), [
            'status' => 'reviewing',
        ])->assertSessionHas('quote_status');
        $this->assertSame($om->id, $quote->fresh()->assigned_to);

        $this->post(route('contacts.status', $contact), ['status' => 'read'])
            ->assertSessionHas('quote_status');
        $this->assertSame($om->id, $contact->fresh()->handled_by);

        // Sales ekhon duplicate reply path e dhukte parbe na.
        $this->actingAs($sales)->post(route('contacts.status', $contact), [
            'status' => 'replied',
        ])->assertSessionHas('quote_error');
        $this->assertSame('read', $contact->fresh()->status);
    }

    public function test_v146_owner_name_fragment_not_search_oracle(): void
    {
        $viewer = $this->staff(StaffRole::SalesManager, 'Viewer Search V146');
        $owner = $this->staff(StaffRole::SalesManager, 'Owner Search V146');
        DB::table('users')->where('id', $owner->id)
            ->update(['name' => '01712345678']);
        $this->quote([
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'product_name' => 'UniqueFruitV146',
            'email' => 'locked146@example.com',
        ]);

        $this->actingAs($viewer)->get('/sales/quotes?q=017123')
            ->assertOk()->assertDontSee('UniqueFruitV146');
    }

    public function test_v146_follow_up_overdue_reserve_slots(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Follow V146');
        $tomorrow = now('Asia/Dhaka')->addDay()->toDateString();
        for ($i = 0; $i < 20; $i++) {
            $this->quote([
                'assigned_to' => $sales->id, 'status' => 'reviewing',
                'email' => "soon{$i}v146@example.com",
                'follow_up_at' => $tomorrow,
            ]);
        }
        $overdue = $this->quote([
            'assigned_to' => $sales->id, 'status' => 'reviewing',
            'email' => 'overdue146@example.com',
            'follow_up_at' => now('Asia/Dhaka')->subDay()->toDateString(),
        ]);

        $this->actingAs($sales);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertContains($overdue->id,
            array_column($page->dueFollowUps, 'id'));
        $this->assertCount(20, $page->dueFollowUps);
    }

    public function test_v146_trashed_owner_label_and_claim(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Trashed V146');
        $owner = $this->staff(StaffRole::SalesManager, 'Owner Trashed V146');
        $quote = $this->quote(['assigned_to' => $owner->id, 'status' => 'quoted']);
        $owner->delete();

        $this->actingAs($sales);
        $page = new SalesQuotes;
        $page->mount();
        $row = collect($page->quotes)->firstWhere('id', $quote->id);
        $this->assertSame('Former owner #'.$owner->id.' (deleted)', $row['owner']);

        $this->post(route('quotes.assign', $quote), [
            'assigned_to' => $owner->id,
        ])->assertSessionHas('quote_status');
        $this->assertSame($sales->id, $quote->fresh()->assigned_to);
    }
}
