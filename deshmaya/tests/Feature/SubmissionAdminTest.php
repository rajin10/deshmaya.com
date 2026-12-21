<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\ContactMessages\Pages\ListContactMessages;
use App\Filament\Admin\Resources\QuoteRequests\Pages\ListQuoteRequests;
use App\Models\BlogSubmission;
use App\Models\ContactMessage;
use App\Models\QuoteRequest;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class SubmissionAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_dashboard_shows_submission_counts_and_latest_records(): void
    {
        $admin = $this->createAdmin();
        $this->travelTo(Carbon::parse('2026-12-15 18:30:00', 'UTC'));
        $contact = ContactMessage::query()->create([
            'name' => 'Contact Buyer',
            'email' => 'contact@example.com',
            'subject' => 'Product enquiry',
            'message' => 'Please send a catalogue.',
        ]);
        $quote = QuoteRequest::query()->create([
            'name' => 'Quote Buyer',
            'email' => 'quote@example.com',
            'country' => 'Canada',
            'product_name' => 'Export Mangoes',
            'quantity' => '100',
            'unit' => 'kg',
        ]);
        $blogSubmission = BlogSubmission::query()->create([
            'title' => 'Planning a better export',
            'author_name' => 'Guest Writer',
            'author_email' => 'guest@example.com',
            'excerpt' => 'A practical lesson for export teams.',
            'body' => 'A detailed account from a grower.',
            'journal_image_key' => 'sourcing',
        ]);

        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertSee('New contact messages')
            ->assertSee('New quote requests')
            ->assertSee('Pending blog stories')
            ->assertSee('Latest submissions')
            ->assertSee($contact->name)
            ->assertSee($quote->name)
            ->assertSee($blogSubmission->title)
            ->assertSee('Export Mangoes')
            ->assertSee('Dec 16, 2026 00:30')
            ->assertDontSee('Dec 15, 2026 18:30');
    }

    public function test_quote_request_date_filter_uses_dhaka_calendar_day(): void
    {
        $admin = $this->createAdmin();
        $beforeDhakaDay = QuoteRequest::query()->create([
            'name' => 'Before Dhaka Day',
            'email' => 'before@example.com',
            'country' => 'Canada',
            'quantity' => '10',
            'unit' => 'kg',
        ]);
        $onDhakaDay = QuoteRequest::query()->create([
            'name' => 'On Dhaka Day',
            'email' => 'on@example.com',
            'country' => 'Canada',
            'quantity' => '10',
            'unit' => 'kg',
        ]);

        DB::table('quote_requests')->where('id', $beforeDhakaDay->id)->update([
            'created_at' => '2026-12-15 17:59:59',
        ]);
        DB::table('quote_requests')->where('id', $onDhakaDay->id)->update([
            'created_at' => '2026-12-15 18:00:00',
        ]);

        Filament::setCurrentPanel('admin');

        Livewire::actingAs($admin)
            ->test(ListQuoteRequests::class)
            ->filterTable('created_at', [
                'from' => '2026-12-16',
                'until' => '2026-12-16',
            ])
            ->assertCanSeeTableRecords([$onDhakaDay])
            ->assertSee('Dec 16, 2026 00:00:00')
            ->assertCanNotSeeTableRecords([$beforeDhakaDay]);
    }

    public function test_contact_message_date_filter_uses_dhaka_calendar_day(): void
    {
        $admin = $this->createAdmin();
        $beforeDhakaDay = ContactMessage::query()->create([
            'name' => 'Before Dhaka Day',
            'email' => 'before@example.com',
            'subject' => 'Enquiry',
            'message' => 'Please send a catalogue.',
        ]);
        $onDhakaDay = ContactMessage::query()->create([
            'name' => 'On Dhaka Day',
            'email' => 'on@example.com',
            'subject' => 'Enquiry',
            'message' => 'Please send a catalogue.',
        ]);

        DB::table('contact_messages')->where('id', $beforeDhakaDay->id)->update([
            'created_at' => '2026-12-15 17:59:59',
        ]);
        DB::table('contact_messages')->where('id', $onDhakaDay->id)->update([
            'created_at' => '2026-12-15 18:00:00',
        ]);

        Filament::setCurrentPanel('admin');

        Livewire::actingAs($admin)
            ->test(ListContactMessages::class)
            ->filterTable('created_at', [
                'from' => '2026-12-16',
                'until' => '2026-12-16',
            ])
            ->assertCanSeeTableRecords([$onDhakaDay])
            ->assertCanNotSeeTableRecords([$beforeDhakaDay]);
    }

    public function test_admin_can_find_and_update_submission_statuses(): void
    {
        $admin = $this->createAdmin();
        $contact = ContactMessage::query()->create([
            'name' => 'Contact Buyer',
            'email' => 'contact@example.com',
            'subject' => 'Product enquiry',
            'message' => 'Please send a catalogue.',
        ]);
        $quote = QuoteRequest::query()->create([
            'name' => 'Quote Buyer',
            'email' => 'quote@example.com',
            'country' => 'Canada',
            'quantity' => '10',
            'unit' => 'kg',
        ]);
        Filament::setCurrentPanel('admin');

        Livewire::actingAs($admin)
            ->test(ListContactMessages::class)
            ->assertCanSeeTableRecords([$contact])
            ->assertTableHeaderActionsExistInOrder(['export'])
            ->callTableAction('update_status', $contact, data: ['status' => ContactMessage::STATUS_REPLIED])
            ->assertHasNoTableActionErrors();

        $this->assertDatabaseHas('contact_messages', [
            'id' => $contact->id,
            'status' => ContactMessage::STATUS_REPLIED,
        ]);

        Livewire::actingAs($admin)
            ->test(ListQuoteRequests::class)
            ->assertCanSeeTableRecords([$quote])
            ->assertTableHeaderActionsExistInOrder(['export'])
            ->callTableAction('update_status', $quote, data: ['status' => QuoteRequest::STATUS_QUOTED])
            ->assertHasNoTableActionErrors();

        $this->assertDatabaseHas('quote_requests', [
            'id' => $quote->id,
            'status' => QuoteRequest::STATUS_QUOTED,
        ]);
    }

    private function createAdmin(): User
    {
        $admin = User::query()->create([
            'name' => 'Submission Admin',
            'email' => 'submission-admin@example.com',
            'password' => 'test-password',
        ]);
        $admin->forceFill(['is_admin' => true])->save();

        return $admin;
    }
}
