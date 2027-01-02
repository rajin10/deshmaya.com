<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** V139 Sales A-Z recheck: dead-handler UI, parent category, subject cap. */
class V139SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staffUser(StaffRole $role, string $name = 'Staff'): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v139_dead_handler_contact_claimable_on_quotes_page(): void
    {
        // V138 controller claim khule dileo page locked dekhaito.
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V139');
        $dead = $this->staffUser(StaffRole::SalesManager, 'Dead Handler V139');
        $alive = $this->staffUser(StaffRole::SalesManager, 'Alive Handler V139');
        $deadContact = ContactMessage::create([
            'name' => 'Buyer Dead V139', 'email' => 'dead139@example.com',
            'message' => 'Hello', 'status' => 'read',
            'handled_by' => $dead->id]);
        $aliveContact = ContactMessage::create([
            'name' => 'Buyer Alive V139', 'email' => 'alive139@example.com',
            'message' => 'Hello', 'status' => 'read',
            'handled_by' => $alive->id]);
        $dead->delete();

        $this->actingAs($sales);
        $page = new \App\Filament\Staff\Pages\SalesQuotes;
        $page->mount();
        $contacts = array_column($page->contacts, null, 'id');
        $this->assertTrue($contacts[$deadContact->id]['can_edit']);
        $this->assertNull($contacts[$deadContact->id]['owner']);
        $this->assertSame('dead139@example.com',
            $contacts[$deadContact->id]['email']);
        // Alive handler ekhono locked-i thakbe.
        $this->assertFalse($contacts[$aliveContact->id]['can_edit']);
        $this->assertSame('Alive Handler V139',
            $contacts[$aliveContact->id]['owner']);
    }

    public function test_v139_parent_category_page_lists_its_products(): void
    {
        // Product parent category te bosle category link 404 dito.
        $parent = Category::create([
            'name' => 'Parent Produce V139', 'slug' => 'parent-produce-v139',
            'is_active' => true]);
        $child = Category::create([
            'parent_id' => $parent->id,
            'name' => 'Child Fruit V139', 'slug' => 'child-fruit-v139',
            'is_active' => true]);
        Product::create([
            'category_id' => $parent->id, 'name' => 'Parent Mango V139',
            'slug' => 'parent-mango-v139', 'is_active' => true]);
        Product::create([
            'category_id' => $child->id, 'name' => 'Child Papaya V139',
            'slug' => 'child-papaya-v139', 'is_active' => true]);

        $this->get(route('products.category', $parent->slug))
            ->assertOk()
            ->assertSee('Parent Mango V139')
            // V160: parent category page e child category
            // product o dekhabe (faka page na).
            ->assertSee('Child Papaya V139');
        $this->get(route('products.index', ['category' => $parent->slug]))
            ->assertOk()
            ->assertSee('Parent Mango V139')
            // V160: parent category page e child category
            // product o dekhabe (faka page na).
            ->assertSee('Child Papaya V139');
    }

    public function test_v139_invalid_legacy_role_denied_not_crash(): void
    {
        // Invalid role string e enum cast 500 dito.
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales Role V139');
        $legacy = $this->staffUser(StaffRole::SalesManager, 'Legacy Role V139');
        \Illuminate\Support\Facades\DB::table('users')
            ->where('id', $legacy->id)->update(['role' => 'legacy_role']);
        $quote = \App\Models\QuoteRequest::create([
            'name' => 'Buyer Role V139', 'email' => 'role139@example.com',
            'country' => 'United Kingdom', 'quantity' => 500,
            'unit' => 'kg', 'status' => 'new']);
        $this->actingAs($legacy->fresh())
            ->post(route('quotes.status', $quote->id), ['status' => 'closed'])
            ->assertSessionHas('quote_error');
        $this->assertSame('new', $quote->fresh()->status);

        // Invalid-role handler claim o atke thakbe na.
        $contact = ContactMessage::create([
            'name' => 'Buyer Role V139', 'email' => 'role139@example.com',
            'message' => 'Hello', 'status' => 'read',
            'handled_by' => $legacy->id]);
        $this->actingAs($sales)
            ->post(route('contacts.status', $contact->id),
                ['status' => 'replied'])
            ->assertSessionHas('quote_status');
        $this->assertSame($sales->id, $contact->fresh()->handled_by);
    }

    public function test_v139_contact_subject_never_over_column(): void
    {
        // Combining char width 0 — Str::limit char cap cross korto.
        Mail::fake();
        $this->post(route('contact.submit'), [
            'name' => 'Buyer V139',
            'company' => 'Imports V139',
            'country' => 'United Kingdom',
            'email' => 'buyer139@example.com',
            'products' => 'a'.str_repeat("\u{0301}", 200),
            'message' => 'Hello V139',
        ])->assertRedirect(route('contact'));

        $contact = ContactMessage::where(
            'email', 'buyer139@example.com')->firstOrFail();
        $this->assertLessThanOrEqual(180, mb_strlen($contact->subject));
    }
}
