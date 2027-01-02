<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Models\BdNote;
use App\Models\QaReview;
use App\Models\QualityCheck;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use App\Support\ContactGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V154 BD/Quality: cross-mask keep, bool/float id, spelled graph, domain fragment, draft, null date. */
class V154BdTest extends TestCase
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
            'name' => 'Buyer', 'company' => 'Buyer Co V154',
            'email' => 'buyer154@example.com',
            'country' => 'United Kingdom', 'product_name' => 'Mango',
            'status' => 'new',
        ], $extra));
    }

    protected function shipment(User $by, array $extra = []): Shipment
    {
        return Shipment::create(array_merge([
            'product' => 'Papaya', 'product_name' => 'Papaya',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'packing',
            'created_by' => $by->id,
        ], $extra));
    }

    public function test_v154_cross_masked_destination_kept_on_eta_edit(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Cross V154');
        // Destination half, onno shipment er note e baki half —
        // page input faka dekhay, ETA-only save e muchbe na.
        $shipment = $this->shipment($quality, [
            'destination' => '01712', 'country' => '01712',
        ]);
        $this->shipment($quality, [
            'product' => 'Mango', 'product_name' => 'Mango',
            'note' => '345678',
        ]);
        $eta = now('Asia/Dhaka')->addDays(10)->toDateString();

        $this->actingAs($quality)->post(
            route('export.shipments.update', $shipment), [
                'product' => 'Papaya', 'destination' => '',
                'origin' => 'Dhaka', 'note' => '',
                'status' => 'packing', 'eta' => $eta,
            ])->assertSessionHas('quality_status');
        $fresh = $shipment->fresh();
        $this->assertSame($eta, $fresh->eta?->toDateString());
        $this->assertSame('01712', $fresh->destination);
        $this->assertSame('01712', $fresh->country);

        // Sadharon destination ichcha kore faka kora ekhono cholbe.
        $normal = $this->shipment($quality, [
            'product' => 'Banana', 'product_name' => 'Banana',
        ]);
        $this->post(route('export.shipments.update', $normal), [
            'product' => 'Banana', 'destination' => '',
            'origin' => 'Dhaka', 'note' => '',
            'status' => 'packing',
            'eta' => now('Asia/Dhaka')->addDays(12)->toDateString(),
        ])->assertSessionHas('quality_status');
        $this->assertNull($normal->fresh()->destination);
        $this->assertNull($normal->fresh()->country);
    }

    public function test_v154_bool_float_qc_and_qa_score_rejected(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Bool V154');
        $shipment = $this->shipment($quality);
        $json = ['CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json'];
        foreach ([true, 1.0] as $bad) {
            // 1.0 json_encode e "1" — raw JSON lagbe.
            if (is_float($bad)) {
                $this->actingAs($quality)->call('POST',
                    route('export.quality-checks.store'),
                    [], [], [], $json,
                    '{"shipment_id":1.0,"product":"Papaya",'
                    .'"decision":"pass","score":5}')
                    ->assertStatus(422);
                $this->call('POST',
                    route('export.quality-checks.store'),
                    [], [], [], $json,
                    '{"shipment_id":'.$shipment->id
                    .',"product":"Papaya","decision":"pass",'
                    .'"score":1.0}')->assertStatus(422);
                continue;
            }
            $this->actingAs($quality)->postJson(
                route('export.quality-checks.store'), [
                    'shipment_id' => $bad, 'product' => 'Papaya',
                    'decision' => 'pass', 'score' => 5,
                ])->assertStatus(422);
            $this->postJson(route('export.quality-checks.store'), [
                'shipment_id' => $shipment->id, 'product' => 'Papaya',
                'decision' => 'pass', 'score' => $bad,
            ])->assertStatus(422);
        }
        $this->assertSame(0, QualityCheck::count());

        // Asol int score ekhono save hobe.
        $this->post(route('export.quality-checks.store'), [
            'shipment_id' => $shipment->id, 'product' => 'Papaya',
            'decision' => 'pass', 'score' => 5,
        ])->assertSessionHas('quality_status');
        $this->assertSame(1, QualityCheck::count());

        $om = $this->staff(StaffRole::OperationManager, 'OM Bool V154');
        $worker = $this->staff(StaffRole::Social, 'Worker Bool V154');
        $task = Task::create(['title' => 'V154 approve task',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal']);
        $this->actingAs($om)->postJson(
            route('tasks.qa-review', $task->id),
            ['decision' => 'approved', 'score' => true])
            ->assertStatus(422);
        $this->call('POST', route('tasks.qa-review', $task->id),
            [], [], [], $json,
            '{"decision":"approved","score":1.0}')
            ->assertStatus(422);
        $this->assertSame(0, QaReview::count());
        $this->post(route('tasks.qa-review', $task->id),
            ['decision' => 'approved', 'score' => 5])
            ->assertSessionHas('quality_status');
        $this->assertSame(1, QaReview::count());
    }

    public function test_v154_spelled_digit_halves_hidden_in_graph(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Spell V154');
        $this->quote([
            'country' => 'zero one seven one two',
            'product_name' => 'three four five six seven eight',
        ]);
        $this->quote();

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $countries = array_column($page->byCountry, 'label');
        $products = array_column($page->byProduct, 'label');
        $this->assertNotContains('zero one seven one two', $countries);
        $this->assertNotContains(
            'three four five six seven eight', $products);
        $this->assertContains('Hidden', $countries);
        $this->assertContains('Hidden', $products);
        $this->assertContains('United Kingdom', $countries);
        $this->assertContains('Mango', $products);
        $this->assertNotContains('zero one seven one two',
            array_column($page->newMarkets, 'label'));
    }

    public function test_v154_long_field_domain_fragment_cross_checked(): void
    {
        $long = str_repeat('Mango fair update from the market. ', 3);
        $fragments = ContactGuard::fragments($long.'gmail.com john|at|');
        $this->assertContains('gmail.com', $fragments);
        $this->assertContains('john|at|', $fragments);
        // Sadharon lomba lekha te fragment hobe na.
        $this->assertSame([], ContactGuard::fragments($long));

        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Domain V154');
        BdNote::create([
            'type' => 'market', 'title' => 'Fair note V154',
            'body' => $long.'gmail.com', 'created_by' => $bd->id,
        ]);
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'john@',
        ])->assertSessionHas('bd_error');
        $this->assertSame(1, BdNote::count());

        // Sadharon note ekhono save hobe.
        $this->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'Fair update V154',
        ])->assertSessionHas('bd_status');
        $this->assertSame(2, BdNote::count());
    }

    public function test_v154_draft_rule_symbol_at_and_spelled_words(): void
    {
        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/bd-market.blade.php'));
        $this->assertStringContainsString('[|:;~#=]at[|:;~#=]', $blade);
        $this->assertStringContainsString('[|:;~#=]dot[|:;~#=]', $blade);
        $this->assertStringContainsString('dmSpelled', $blade);
        $this->assertStringContainsString('shunno', $blade);
        $this->assertStringContainsString('শূন্য', $blade);
    }

    public function test_v154_null_created_at_enquiry_in_new_markets(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Null V154');
        $legacy = $this->quote(['country' => 'Malaysia']);
        QuoteRequest::query()->whereKey($legacy->id)
            ->update(['created_at' => null]);
        $future = $this->quote([
            'country' => 'Singapore', 'product_name' => 'Papaya',
        ]);
        QuoteRequest::query()->whereKey($future->id)
            ->update(['created_at' => now()->addDay()]);
        $this->quote();

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $markets = array_column($page->newMarkets, 'label');
        $this->assertContains('Malaysia', $markets);
        $this->assertContains('United Kingdom', $markets);
        $this->assertNotContains('Singapore', $markets);
    }
}
