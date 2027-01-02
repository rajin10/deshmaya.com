<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\BdTarget;
use App\Models\Category;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\ShipmentCheck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/** V167 BD: orphan row adopt, departed owner reassign, gap rename/plural, shipped step lock. */
class V167BdTest extends TestCase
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
            'name' => 'Buyer', 'company' => 'Buyer Co V167',
            'email' => 'buyer167@example.com',
            'country' => 'United Kingdom', 'product_name' => 'Mango',
            'quantity' => 1, 'unit' => 'carton',
            'status' => 'new',
        ], $extra));
    }

    public function test_v167_orphan_partner_note_target_editable_and_adopted(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Orphan V167');
        $om = $this->staff(StaffRole::OperationManager, 'OM Orphan V167');
        $other = $this->staff(StaffRole::BusinessDevelopment, 'BD Other V167');
        $gone = $this->staff(StaffRole::BusinessDevelopment, 'BD Gone V167');
        $gone->delete();
        $inactive = $this->staff(StaffRole::BusinessDevelopment, 'BD Inactive V167');
        $inactive->forceFill(['is_active' => false])->save();
        $month = now('Asia/Dhaka')->format('Y-m');

        // Trashed malik er partner: onno BD status bodlabe, adopt hobe.
        $partner = BdPartner::create(['name' => 'Acme Foods V167',
            'country' => 'Malaysia', 'type' => 'importer',
            'status' => 'lead', 'created_by' => $gone->id]);
        $this->actingAs($bd)->post(route('bd.partners.status', $partner->id), [
            'status' => 'talking',
        ])->assertSessionHas('bd_status');
        $this->assertSame('talking', $partner->fresh()->status);
        $this->assertSame($bd->id, $partner->fresh()->created_by);

        // Inactive malik er note.
        $note = BdNote::create(['type' => 'market',
            'title' => 'Fair demand V167', 'body' => 'Mango demand',
            'country' => 'Malaysia', 'status' => 'open',
            'created_by' => $inactive->id]);
        $this->actingAs($bd)->post(route('bd.notes.status', $note->id), [
            'status' => 'done',
        ])->assertSessionHas('bd_status');
        $this->assertSame('done', $note->fresh()->status);
        $this->assertSame($bd->id, $note->fresh()->created_by);

        // created_by null target save + adopt.
        $target = BdTarget::create(['country' => 'Malaysia',
            'month' => $month, 'target_enquiries' => 10,
            'created_by' => null]);
        $this->actingAs($bd)->post(route('bd.targets.store'), [
            'country' => 'Malaysia', 'month' => $month,
            'target_enquiries' => 25,
        ])->assertSessionHas('bd_status', 'Target saved.');
        $this->assertSame(25, (int) $target->fresh()->target_enquiries);
        $this->assertSame($bd->id, $target->fresh()->created_by);

        // Orphan partner re-add update + adopt.
        $rePartner = BdPartner::create(['name' => 'Beta Foods V167',
            'country' => 'Malaysia', 'type' => 'importer',
            'status' => 'lead', 'contact_note' => 'Old note',
            'created_by' => null]);
        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'Beta Foods V167', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => 'talking',
            'contact_note' => 'New note V167',
        ])->assertSessionHas('bd_status', 'Partner updated.');
        $this->assertSame('talking', $rePartner->fresh()->status);
        $this->assertSame($bd->id, $rePartner->fresh()->created_by);

        // Orphan note re-add update + adopt.
        $reNote = BdNote::create(['type' => 'market',
            'title' => 'Fair plan V167', 'body' => 'Stall booking',
            'country' => 'Malaysia', 'status' => 'open',
            'created_by' => null]);
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'Fair plan V167',
            'body' => 'Stall booking', 'country' => 'Malaysia',
            'status' => 'done',
        ])->assertSessionHas('bd_status', 'Note updated.');
        $this->assertSame($bd->id, $reNote->fresh()->created_by);

        // Active malik er row ekhono lock.
        $activePartner = BdPartner::create(['name' => 'Gamma Foods V167',
            'country' => 'Malaysia', 'type' => 'importer',
            'status' => 'lead', 'created_by' => $other->id]);
        $this->actingAs($bd)->post(route('bd.partners.status', $activePartner->id), [
            'status' => 'talking',
        ])->assertSessionHas('bd_error',
            'Only the owner or OM can change this partner.');
        $this->assertSame($other->id, $activePartner->fresh()->created_by);

        $activeNote = BdNote::create(['type' => 'market',
            'title' => 'Active note V167', 'body' => 'Body',
            'country' => 'Malaysia', 'status' => 'open',
            'created_by' => $other->id]);
        $this->actingAs($bd)->post(route('bd.notes.status', $activeNote->id), [
            'status' => 'done',
        ])->assertSessionHas('bd_error',
            'Only the owner or OM can change this note.');

        BdTarget::create(['country' => 'Singapore', 'month' => $month,
            'target_enquiries' => 10, 'created_by' => $other->id]);
        $this->actingAs($bd)->post(route('bd.targets.store'), [
            'country' => 'Singapore', 'month' => $month,
            'target_enquiries' => 30,
        ])->assertSessionHas('bd_error',
            'Only the owner or OM can change this target.');

        // Orphan delete BD parbe na, OM parbe.
        $orphanPartner = BdPartner::create(['name' => 'Delta Foods V167',
            'country' => 'Malaysia', 'type' => 'importer',
            'status' => 'lead', 'created_by' => null]);
        $this->actingAs($bd)->post(route('bd.partners.delete', $orphanPartner->id))
            ->assertSessionHas('bd_error',
                'Only the owner or OM can delete this.');
        $this->assertNotNull($orphanPartner->fresh());
        $this->actingAs($om)->post(route('bd.partners.delete', $orphanPartner->id))
            ->assertSessionHas('bd_status', 'Partner deleted.');
        $this->assertNull($orphanPartner->fresh());
    }

    public function test_v167_departed_enquiry_owner_reassign_active_lock(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Assign V167');
        $salesNew = $this->staff(StaffRole::SalesManager, 'Sales New V167');
        $salesActive = $this->staff(StaffRole::SalesManager, 'Sales Active V167');
        $goneSales = $this->staff(StaffRole::SalesManager, 'Sales Gone V167');
        $goneSales->delete();
        $inactiveSales = $this->staff(StaffRole::SalesManager, 'Sales Inactive V167');
        $inactiveSales->forceFill(['is_active' => false])->save();
        $social = $this->staff(StaffRole::Social, 'Social Owner V167');

        // Trashed owner: BD reassign parbe.
        $quote = $this->quote(['assigned_to' => $goneSales->id]);
        $this->actingAs($bd)->post(route('bd.quotes.assign', $quote->id), [
            'assigned_to' => $salesNew->id,
        ])->assertSessionHas('bd_status', 'Enquiry updated.');
        $this->assertSame($salesNew->id, $quote->fresh()->assigned_to);

        // Trashed owner: BD unassign-o parbe.
        $quoteTwo = $this->quote(['assigned_to' => $goneSales->id]);
        $this->actingAs($bd)->post(route('bd.quotes.assign', $quoteTwo->id), [
            'assigned_to' => '',
        ])->assertSessionHas('bd_status', 'Enquiry updated.');
        $this->assertNull($quoteTwo->fresh()->assigned_to);

        // Inactive owner ar role-bodlano owner-o departed.
        $quoteThree = $this->quote(['assigned_to' => $inactiveSales->id]);
        $this->actingAs($bd)->post(route('bd.quotes.assign', $quoteThree->id), [
            'assigned_to' => $salesNew->id,
        ])->assertSessionHas('bd_status', 'Enquiry updated.');

        $quoteFour = $this->quote(['assigned_to' => $social->id]);
        $this->actingAs($bd)->post(route('bd.quotes.assign', $quoteFour->id), [
            'assigned_to' => $salesNew->id,
        ])->assertSessionHas('bd_status', 'Enquiry updated.');

        // Active Sales owner lock ek-i thakbe.
        $quoteFive = $this->quote(['assigned_to' => $salesActive->id]);
        $this->actingAs($bd)->post(route('bd.quotes.assign', $quoteFive->id), [
            'assigned_to' => $salesNew->id,
        ])->assertSessionHas('bd_error',
            'Already assigned. Ask OM to change owner.');
        $this->actingAs($bd)->post(route('bd.quotes.assign', $quoteFive->id), [
            'assigned_to' => '',
        ])->assertSessionHas('bd_error',
            'Already assigned. Ask OM to change owner.');
        $this->assertSame($salesActive->id, $quoteFive->fresh()->assigned_to);
    }

    public function test_v167_product_gap_rename_slug_plural_and_split(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Gap V167');
        $category = Category::create(['name' => 'Fresh Produce V167',
            'slug' => 'fresh-produce-v167', 'is_active' => true]);
        // Rename kora product: naam bodleche, slug e purono naam.
        foreach ([
            ['Premium Mango', 'mango'],
            ['Green Chilli', 'green-chilli'],
            ['Okra', 'okra'],
            ['Brinjal', 'brinjal'],
            ['Long Bean', 'long-bean'],
            ['Taro', 'taro'],
            ['Papaya', 'papaya'],
            ['A', 'a'],
        ] as [$name, $slug]) {
            Product::create(['name' => $name, 'slug' => $slug,
                'category_id' => $category->id, 'is_active' => true]);
        }
        $this->quote(['product_name' => 'Mangoes and Green Chillies']);
        $this->quote(['product_name' => 'Okra & Brinjals']);
        $this->quote(['product_name' => 'Long Beans + Taro']);

        Auth::login($bd);
        $page = new BdMarket;
        $page->mount();

        foreach (['Premium Mango', 'Green Chilli', 'Okra',
            'Brinjal', 'Long Bean', 'Taro'] as $matched) {
            $this->assertNotContains($matched, $page->productGap);
        }
        // Chaowa hoyni emon product gap ei thakbe; choto naam
        // ("A") false match e muche jabe na.
        $this->assertContains('Papaya', $page->productGap);
        $this->assertContains('A', $page->productGap);
    }

    public function test_v167_shipped_step_locked_document_open(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Ship V167');
        $shipment = fn (string $status) => Shipment::create([
            'product' => 'Mango V167', 'product_name' => 'Mango V167',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => $status,
            'created_by' => $quality->id,
        ]);

        $shipped = $shipment('shipped');
        $this->actingAs($quality)->post(route('export.shipments.check', $shipped->id), [
            'kind' => 'step', 'item_key' => 'grading', 'is_done' => 1,
        ])->assertSessionHas('quality_error',
            'Shipment already left — steps cannot change.');
        $this->assertSame(0, ShipmentCheck::count());

        // Document tick shipped eo cholbe.
        $this->actingAs($quality)->post(route('export.shipments.check', $shipped->id), [
            'kind' => 'document', 'item_key' => 'invoice', 'is_done' => 1,
        ])->assertSessionHas('quality_status');
        $this->assertTrue((bool) ShipmentCheck::first()->is_done);

        // In-transit eo step lock.
        $transit = $shipment('in_transit');
        $this->actingAs($quality)->post(route('export.shipments.check', $transit->id), [
            'kind' => 'step', 'item_key' => 'packing', 'is_done' => 1,
        ])->assertSessionHas('quality_error',
            'Shipment already left — steps cannot change.');

        // Packing obosthay step ekhono khola.
        $packing = $shipment('packing');
        $this->actingAs($quality)->post(route('export.shipments.check', $packing->id), [
            'kind' => 'step', 'item_key' => 'grading', 'is_done' => 1,
        ])->assertSessionHas('quality_status');
    }
}
