<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\BdNote;
use App\Models\BdTarget;
use App\Models\Category;
use App\Models\Product;
use App\Models\QaReview;
use App\Models\Task;
use App\Models\User;
use App\Services\QualityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V160 BD/Quality: parent category, singleLine, target split, QA replay. */
class V160BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v160_parent_category_shows_child_products(): void
    {
        $parent = Category::create(['name' => 'Fresh Produce V160',
            'slug' => 'fresh-produce-v160', 'is_active' => true]);
        $child = Category::create(['name' => 'Vegetables V160',
            'slug' => 'vegetables-v160', 'parent_id' => $parent->id,
            'is_active' => true]);
        Product::create(['name' => 'Okra V160', 'slug' => 'okra-v160',
            'category_id' => $child->id, 'is_active' => true]);

        $this->get(route('products.category',
            ['slug' => 'fresh-produce-v160']))
            ->assertOk()->assertSee('Okra V160');
    }

    public function test_v160_single_line_notes_and_target_country(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Line V160');
        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'Acme V160', 'country' => 'Malaysia',
            'contact_note' => "Note\r\nInjected",
        ])->assertSessionHasErrors('contact_note');
        $this->post(route('bd.targets.store'), [
            'country' => "Malaysia\r\nInjected",
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'target_enquiries' => 10,
        ])->assertSessionHasErrors('country');
        $this->assertSame(0, BdTarget::count());
    }

    public function test_v160_target_cross_split_blocked(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Split V160');
        BdNote::create(['type' => 'market', 'title' => 'john@',
            'status' => 'open', 'created_by' => $bd->id]);

        $this->actingAs($bd)->post(route('bd.targets.store'), [
            'country' => 'gmail.com',
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'target_enquiries' => 10,
        ])->assertSessionHas('bd_error');
        $this->assertSame(0, BdTarget::count());

        // Normal target ager motoi save hobe.
        $this->post(route('bd.targets.store'), [
            'country' => 'Malaysia',
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'target_enquiries' => 10,
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, BdTarget::count());
    }

    public function test_v160_qa_replay_expires_and_cancelled_not_success(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM QA V160');
        $worker = $this->staff(StaffRole::Social, 'Worker QA V160');
        $task = Task::create(['title' => 'V160 qa task',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal']);
        $quality = app(QualityService::class);
        $review = $quality->review($om, $task, 'approved', 5,
            [], null, 'Clean V160');

        // Sathe sathe replay success (double-submit).
        $again = $quality->review($om, $task->fresh(), 'approved', 5,
            [], null, 'Clean V160');
        $this->assertSame($review->id, $again->id);

        // Task cancelled hole purono review success na.
        $task->fresh()->forceFill(['status' => 'cancelled'])->save();
        try {
            $quality->review($om, $task->fresh(), 'approved', 5,
                [], null, 'Clean V160');
            $this->fail('Cancelled task replay success holo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('submitted work',
                $e->getMessage());
        }
        $this->assertSame(1, QaReview::count());
    }
}
