<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\GreetingReminder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** V178 Sales: greeting due-soon 300-cap undercount fix. */
class V178SalesTest extends TestCase
{
    use RefreshDatabase;

    public function test_v178_due_soon_counts_beyond_300_annual(): void
    {
        $this->travelTo(Carbon::parse('2027-01-01 10:00', 'Asia/Dhaka'));
        $sales = User::factory()->create(['name' => 'Sales Greet V178']);
        $sales->forceFill(['role' => StaffRole::SalesManager,
            'is_active' => true])->save();

        // 305 past annual (next occurrence 10 Jan, due soon)
        // + 5 future-year annual (next occurrence 12 Jan).
        // Age limit(300) te count 300 te atke jeto.
        $rows = [];
        for ($i = 1; $i <= 305; $i++) {
            $rows[] = ['user_id' => $sales->id,
                'name' => 'Buyer Past V178 '.$i,
                'remind_on' => '2020-01-10', 'type' => 'birthday',
                'note' => 'Cake', 'created_at' => now(),
                'updated_at' => now()];
        }
        for ($i = 1; $i <= 5; $i++) {
            $rows[] = ['user_id' => $sales->id,
                'name' => 'Buyer Future V178 '.$i,
                'remind_on' => '2029-01-12', 'type' => 'birthday',
                'note' => 'Cake', 'created_at' => now(),
                'updated_at' => now()];
        }
        GreetingReminder::insert($rows);

        $this->actingAs($sales);
        $tools = new SalesTools;
        $tools->mount();

        $this->assertSame(310, $tools->dueGreetingsTotal);
        $this->assertCount(20, $tools->dueGreetings);
        $this->assertSame(310, $tools->greetingsTotal);
    }
}
