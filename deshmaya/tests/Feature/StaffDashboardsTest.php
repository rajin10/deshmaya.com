<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\User;
use Database\Seeders\StaffUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StaffDashboardsTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_staff_role_can_access_only_its_own_dashboard(): void
    {
        $panels = [
            StaffRole::OperationManager->value => '/operations',
            StaffRole::SalesManager->value => '/sales',
            StaffRole::BusinessDevelopment->value => '/business-development',
            StaffRole::QualityExport->value => '/quality-export',
        ];

        foreach ($panels as $roleValue => $ownPath) {
            $user = User::factory()->create();
            $user->forceFill(['role' => StaffRole::from($roleValue)])->save();

            $this->actingAs($user)->get($ownPath)->assertOk();

            foreach (array_diff($panels, [$roleValue => $ownPath]) as $otherPath) {
                // OM can open Sales + BD to check; Sales/BD stay in own panel.
                if ($roleValue === StaffRole::OperationManager->value) {
                    $this->get($otherPath)->assertOk();
                } else {
                    $this->get($otherPath)->assertForbidden();
                }
            }

            $this->get('/admin')->assertForbidden();
        }
    }

    public function test_admin_panel_remains_exclusive_to_admins(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();

        $this->actingAs($admin)->get('/admin')->assertOk();
        // V123: admin can also open Operations (owner lock-out
        // guard), plus preview Sales + BD + Quality dashboards.
        $this->get('/operations')->assertOk();
        $this->get('/sales')->assertOk();
        $this->get('/business-development')->assertOk();
        $this->get('/quality-export')->assertOk();
    }

    public function test_staff_panels_provide_login_and_password_reset_pages(): void
    {
        foreach (['/operations', '/sales', '/business-development', '/quality-export'] as $path) {
            $this->get("{$path}/login")->assertRedirect('/sync');
            $this->get("{$path}/password-reset/request")->assertOk();
        }
    }

    public function test_staff_seeder_applies_each_role_specific_password(): void
    {
        config()->set('staff.passwords', [
            'operation_manager' => 'Operation!Pass2026',
            'sales_manager' => 'Sales!Pass2026',
            'business_development' => 'Business!Pass2026',
            'team_member' => 'Team!Pass2026',
        ]);

        $this->seed(StaffUsersSeeder::class);

        $staff = [
            'fahad@deshmaya.com' => ['Fahad Khan Rajin', StaffRole::OperationManager],
            'sales@deshmaya.com' => ['Rawnak', StaffRole::SalesManager],
            'bably@deshmaya.com' => ['Bably', StaffRole::TeamMember],
            'arko@deshmaya.com' => ['Arko', StaffRole::QualityExport],
        ];

        foreach ($staff as $email => [$name, $role]) {
            $user = User::query()->where('email', $email)->firstOrFail();

            $this->assertSame($name, $user->name);
            $this->assertSame($role, $user->role);
            $this->assertFalse($user->is_admin);
        }

        $this->seed(StaffUsersSeeder::class);

        $passwords = [
            'fahad@deshmaya.com' => 'Operation!Pass2026',
            'sales@deshmaya.com' => 'Sales!Pass2026',
            'bably@deshmaya.com' => 'Team!Pass2026',
        ];

        foreach ($passwords as $email => $password) {
            $user = User::query()->where('email', $email)->firstOrFail();
            $this->assertTrue(password_verify($password, $user->password));
        }
    }

    public function test_sales_and_business_development_chrome_stays_inside_own_panel(): void
    {
        foreach ([StaffRole::SalesManager->value => '/sales', StaffRole::BusinessDevelopment->value => '/business-development'] as $roleValue => $path) {
            $user = User::factory()->create(['name' => 'Own Panel User']);
            $user->forceFill(['role' => StaffRole::from($roleValue)])->save();

            $this->actingAs($user)->get($path)
                ->assertOk()
                ->assertSee('Own Panel User')
                ->assertSee($path.'/logout', false)
                ->assertDontSee('/operations/my-tasks', false)
                ->assertDontSee('/operations/inbox', false)
                ->assertDontSee('/operations/attendance', false)
                ->assertDontSee('/operations/logout', false);
        }
    }

    public function test_sales_home_shows_task_actions_and_checkout_state(): void
    {
        $user = User::factory()->create();
        $user->forceFill([
            'role' => StaffRole::SalesManager,
            'designation' => 'Sales Lead',
        ])->save();
        \App\Models\Task::create([
            'title' => 'Reply to buyer', 'assigned_to' => $user->id,
            'assigned_by' => $user->id, 'status' => 'new', 'priority' => 'high',
        ]);
        \App\Models\AttendanceSession::create([
            'user_id' => $user->id, 'work_date' => now('Asia/Dhaka')->toDateString(),
            'check_in_at' => now()->subHours(8), 'check_out_at' => now(),
            'status' => 'present',
        ]);

        $this->actingAs($user)->get('/sales')
            ->assertOk()
            ->assertSee('SALES LEAD')
            ->assertSee('Reply to buyer')
            ->assertSee('Accept')
            ->assertSee('Checked out')
            ->assertDontSee('>Check-in</button>', false);
    }

    public function test_notification_items_carry_swipe_key_and_badge_total(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => StaffRole::BusinessDevelopment])->save();
        \App\Models\Task::create([
            'title' => 'Late partner follow-up', 'assigned_to' => $user->id,
            'assigned_by' => $user->id, 'status' => 'in_progress',
            'priority' => 'high', 'due_at' => now()->subDay(),
        ]);

        $this->actingAs($user)->get('/business-development')
            ->assertOk()
            ->assertSee('dm-notif-item', false)
            ->assertSee('data-key="overdue-', false)
            ->assertSee('data-total=', false)
            ->assertSee('Swipe or tap Read / Working');
    }

    public function test_sales_quotes_and_bd_market_pages(): void
    {
        $quote = \App\Models\QuoteRequest::create([
            'name' => 'Buyer One', 'company' => 'Fresh Imports',
            'email' => 'buyer@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Green chilli', 'quantity' => 500, 'unit' => 'kg',
            'status' => 'new',
        ]);
        $sales = User::factory()->create();
        $sales->forceFill(['role' => StaffRole::SalesManager])->save();
        $bd = User::factory()->create();
        $bd->forceFill(['role' => StaffRole::BusinessDevelopment])->save();

        $this->actingAs($sales)->get('/sales/quotes')
            ->assertOk()->assertSee('Fresh Imports')->assertSee('Green chilli');
        $this->actingAs($bd)->get('/sales/quotes')->assertForbidden();
        $this->actingAs($bd)->get('/business-development/market')
            ->assertOk()->assertSee('United Kingdom')->assertSee('Top products');
        $this->actingAs($sales)->get('/business-development/market')->assertForbidden();

        $this->actingAs($bd)->post(route('quotes.status', $quote->id), ['status' => 'quoted'])
            ->assertSessionHas('quote_error');
        $this->assertSame('new', $quote->fresh()->status);

        $this->actingAs($sales)->post(route('quotes.status', $quote->id), ['status' => 'reviewing'])
            ->assertRedirect()->assertSessionHas('quote_status');
        $this->assertSame('reviewing', $quote->fresh()->status);
    }

    public function test_sales_and_bd_have_own_inbox_daily_update_and_attendance(): void
    {
        foreach ([StaffRole::SalesManager->value => '/sales', StaffRole::BusinessDevelopment->value => '/business-development'] as $roleValue => $path) {
            $user = User::factory()->create(['name' => 'Own Page User']);
            $user->forceFill(['role' => StaffRole::from($roleValue)])->save();

            $this->actingAs($user)->get($path)
                ->assertOk()
                ->assertSee($path.'/inbox', false)
                ->assertSee($path.'/daily-updates', false)
                ->assertSee($path.'/attendance', false)
                ->assertDontSee('/operations/inbox', false);
            $this->get($path.'/inbox')->assertOk()->assertSee('Inbox');
            $this->get($path.'/daily-updates')->assertOk();
            // Own attendance only: no team table for staff.
            $this->get($path.'/attendance')->assertOk()->assertSee('My attendance');
        }

        $sales = User::factory()->create();
        $sales->forceFill(['role' => StaffRole::SalesManager])->save();
        $this->actingAs($sales)->get('/business-development/inbox')->assertForbidden();
        $this->get('/operations/inbox')->assertForbidden();
    }

    public function test_checklist_tick_updates_progress_and_blocks_others(): void
    {
        $sales = User::factory()->create();
        $sales->forceFill(['role' => StaffRole::SalesManager])->save();
        $other = User::factory()->create();
        $other->forceFill(['role' => StaffRole::BusinessDevelopment])->save();
        $task = \App\Models\Task::create([
            'title' => 'Call buyer', 'assigned_to' => $sales->id,
            'assigned_by' => $sales->id, 'status' => 'in_progress', 'priority' => 'normal',
        ]);
        $a = $task->checklist()->create(['label' => 'Prepare price', 'sort' => 0]);
        $task->checklist()->create(['label' => 'Send quote', 'sort' => 1]);

        $this->actingAs($sales)->get('/sales')->assertOk()->assertSee('Prepare price');
        $this->post(route('checklist.toggle', $a->id))->assertRedirect()->assertSessionHas('task_status');
        $this->assertTrue($a->fresh()->is_done);
        $this->assertSame(50, $task->fresh()->progress_percent);

        $this->actingAs($other)->post(route('checklist.toggle', $a->id))
            ->assertRedirect()->assertSessionHas('task_error');
        $this->assertTrue($a->fresh()->is_done);
    }

    public function test_invalid_attendance_date_falls_back_instead_of_error(): void
    {
        $sales = User::factory()->create();
        $sales->forceFill(['role' => StaffRole::SalesManager])->save();

        $this->actingAs($sales)->get('/sales/attendance?date=2026-99-99')->assertOk();
        $this->get('/sales/attendance?date=2026-02-31')->assertOk();
    }

    public function test_sales_quote_search_and_bd_market_range(): void
    {
        \App\Models\QuoteRequest::create([
            'name' => 'Buyer One', 'company' => 'Fresh Imports',
            'email' => 'buyer@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Green chilli', 'quantity' => 500, 'unit' => 'kg', 'status' => 'new',
            'phone' => '01712345678',
        ]);
        \App\Models\QuoteRequest::create([
            'name' => 'Buyer Two', 'company' => 'Desert Foods',
            'email' => 'two@example.com', 'country' => 'Saudi Arabia',
            'product_name' => 'Potato', 'quantity' => 500, 'unit' => 'kg', 'status' => 'closed',
        ]);
        $sales = User::factory()->create();
        $sales->forceFill(['role' => StaffRole::SalesManager])->save();
        $bd = User::factory()->create();
        $bd->forceFill(['role' => StaffRole::BusinessDevelopment])->save();

        $this->actingAs($sales)->get('/sales/quotes?q=chilli')
            ->assertOk()->assertSee('Fresh Imports')->assertDontSee('Desert Foods')
            ->assertSee('https://wa.me/8801712345678', false);
        $this->get('/sales/quotes?status=closed')
            ->assertOk()->assertSee('Desert Foods')->assertDontSee('Fresh Imports');
        $this->actingAs($bd)->get('/business-development/market?days=7')
            ->assertOk()->assertSee('Quotes 7d');
        $this->get('/business-development/market?days=999')
            ->assertOk()->assertSee('Quotes 90d');
    }

    public function test_sales_contact_status_and_bd_conversion_cards(): void
    {
        $contact = \App\Models\ContactMessage::create([
            'name' => 'Buyer One', 'company' => 'Fresh Imports',
            'email' => 'buyer@example.com', 'country' => 'United Kingdom',
            'subject' => 'Green chilli enquiry', 'message' => 'Need green chilli.', 'status' => 'new',
        ]);
        \App\Models\QuoteRequest::create([
            'name' => 'Buyer One', 'company' => 'Fresh Imports',
            'email' => 'buyer@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Green chilli', 'quantity' => 500, 'unit' => 'kg', 'status' => 'quoted',
        ]);
        $sales = User::factory()->create();
        $sales->forceFill(['role' => StaffRole::SalesManager])->save();
        $bd = User::factory()->create();
        $bd->forceFill(['role' => StaffRole::BusinessDevelopment])->save();

        $this->actingAs($bd)->post(route('contacts.status', $contact->id), ['status' => 'read'])
            ->assertSessionHas('quote_error');
        $this->assertSame('new', $contact->fresh()->status);

        $this->actingAs($sales)->post(route('contacts.status', $contact->id), ['status' => 'replied'])
            ->assertRedirect()->assertSessionHas('quote_status');
        $this->assertSame('replied', $contact->fresh()->status);
        $this->assertNotNull($contact->fresh()->read_at);

        $this->actingAs($sales)->get('/sales/quotes?page=999')
            ->assertOk()->assertSee('1 quotes');
        $this->actingAs($bd)->get('/business-development/market')
            ->assertOk()->assertSee('Quoted/closed')->assertSee('100%')
            ->assertSee('vs before');
    }

    public function test_v38_business_overview_counts_and_page_titles(): void
    {
        \App\Models\QuoteRequest::create([
            'name' => 'Buyer One', 'company' => 'Fresh Imports',
            'email' => 'buyer@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Green chilli', 'quantity' => 500, 'unit' => 'kg', 'status' => 'new',
        ]);
        $om = User::factory()->create();
        $om->forceFill(['role' => StaffRole::OperationManager])->save();

        // Aggregate cards show real counts; sr-only h1 names the page.
        $this->actingAs($om)->get('/operations/business')
            ->assertOk()
            ->assertSee('<h1 class="dm-sr-only">Business Overview</h1>', false)
            ->assertSee('Quote requests')
            ->assertSee('1 new — organise in Work Intake');
        $this->get('/operations')
            ->assertOk()
            ->assertSee('<h1 class="dm-sr-only">Overview</h1>', false)
            ->assertSee('Dhaka');
        $this->get('/sales/quotes')
            ->assertOk()
            ->assertSee('<h1 class="dm-sr-only">Quotes</h1>', false);
        $this->get('/business-development/market')
            ->assertOk()
            ->assertSee('<h1 class="dm-sr-only">Market</h1>', false)
            ->assertSee('Quotes 90d');
    }

    public function test_v39_v41_employee_search_broadcast_checks_sales_30d_bd_country_csv(): void
    {
        $old = \App\Models\QuoteRequest::create([
            'name' => 'Old Buyer', 'company' => 'Old Imports',
            'email' => 'old@example.com', 'country' => 'Saudi Arabia',
            'product_name' => 'Potato', 'quantity' => 500, 'unit' => 'kg', 'status' => 'new',
        ]);
        $old->forceFill(['created_at' => now()->subDays(40)])->save();
        \App\Models\QuoteRequest::create([
            'name' => 'Buyer One', 'company' => 'Fresh Imports',
            'email' => 'buyer@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Green chilli', 'quantity' => 500, 'unit' => 'kg', 'status' => 'quoted',
        ]);
        $om = User::factory()->create();
        $om->forceFill(['role' => StaffRole::OperationManager])->save();
        $sales = User::factory()->create();
        $sales->forceFill(['role' => StaffRole::SalesManager])->save();
        $bd = User::factory()->create();
        $bd->forceFill(['role' => StaffRole::BusinessDevelopment])->save();

        // OM: employee search + add link, broadcast people are checkboxes.
        $this->actingAs($om)->get('/operations/employees')
            ->assertOk()->assertSee('dm-employee-search', false)
            ->assertSee('Add via Import');
        $this->get('/operations/broadcast')
            ->assertOk()->assertSee('name="user_ids[]"', false)
            ->assertSee('dm-people-check', false);

        // Sales pulse counts last 30 days only: old "new" quote excluded.
        $this->actingAs($sales)->get('/sales/quotes')
            ->assertOk()->assertSee('last 30 days')
            ->assertSee('<strong>0</strong> New', false)
            ->assertSee('<strong>1</strong> Quoted', false);

        // BD: country filter narrows latest list, CSV button present.
        $this->actingAs($bd)->get('/business-development/market?country='.urlencode('United Kingdom'))
            ->assertOk()->assertSee('Green chilli')->assertDontSee('Fresh Imports')->assertDontSee('Old Imports')
            ->assertSee('Download CSV')->assertSee('Show all countries');
    }

    public function test_v43_footer_labels_mark_all_read_and_system_health(): void
    {
        $om = User::factory()->create();
        $om->forceFill(['role' => StaffRole::OperationManager, 'name' => 'OM Person'])->save();
        $sales = User::factory()->create();
        $sales->forceFill(['role' => StaffRole::SalesManager, 'name' => 'Sales Person'])->save();

        // Footer small labels + mark-all-read on every dashboard chrome.
        $this->actingAs($sales)->get('/sales')
            ->assertOk()->assertSee('<small>Home</small>', false)
            ->assertSee('<small>Check-in</small>', false)
            ->assertSee('Sales Person')
            ->assertSee('Your tasks, check-in and updates');
        $this->actingAs($om)->get('/operations/system-health')
            ->assertOk()->assertSee('Cache store')->assertSee('write/read ok')
            ->assertSee('Queue connection');
    }

    public function test_v44_v47_table_labels_input_limits_break_leave_overtime(): void
    {
        $om = User::factory()->create();
        $om->forceFill(['role' => StaffRole::OperationManager, 'name' => 'OM Person'])->save();
        $sales = User::factory()->create();
        $sales->forceFill(['role' => StaffRole::SalesManager, 'name' => 'Sales Person'])->save();

        // V44/V45/V46: mobile table labels, input limits, old input kept.
        $this->actingAs($om)->get('/operations/employees')
            ->assertOk()->assertSee('data-label="Person"', false)
            ->assertSee('<th scope="col">Role</th>', false);
        $this->get('/operations/payments')
            ->assertOk()->assertSee('name="party_name"', false)
            ->assertSee('maxlength="255" aria-label="Party name"', false);

        // V47: checked-in staff get break button + leave/overtime forms.
        \App\Models\AttendanceSession::create([
            'user_id' => $sales->id,
            'work_date' => app(\App\Services\AttendanceService::class)->workDate(),
            'check_in_at' => now(), 'status' => 'present',
        ]);
        $this->actingAs($sales)->get('/sales/attendance')
            ->assertOk()->assertSee('Start break')
            ->assertSee('Leave request')->assertSee('Request leave')
            ->assertSee('Overtime request')->assertSee('Request overtime')
            ->assertSee('data-label="Date"', false);

        // Sales can actually send a leave request to the OM queue.
        $this->post(route('leave-requests.store'), [
            'type' => 'casual',
            'from_date' => now()->addDay()->toDateString(),
            'reason' => 'Family work',
        ])->assertSessionHas('approval_status');
        $this->assertDatabaseHas('leave_requests', ['user_id' => $sales->id, 'status' => 'pending']);
    }

    public function test_v103_quality_hold_guard_note_cap_and_sales_shipment_fallback(): void
    {
        $quality = User::factory()->create();
        $quality->forceFill(['role' => StaffRole::QualityExport])->save();
        $delivered = \App\Models\Shipment::create([
            'product' => 'Done Ship', 'country' => 'United Kingdom',
            'status' => 'delivered',
        ]);
        $packing = \App\Models\Shipment::create([
            'product_name' => 'BD Field Ship', 'destination' => 'Malaysia',
            'status' => 'packing', 'note' => str_repeat('x', 490),
            'arrival_date' => now('Asia/Dhaka')->addDays(9)->toDateString(),
        ]);

        $this->actingAs($quality);
        $page = new \App\Filament\Staff\Pages\QualityExportOps;
        $page->mount();
        // Delivered shipment hold hobe na, status noshto hobe na.
        $page->toggleHold($delivered->id);
        $this->assertSame('delivered', $delivered->fresh()->status);
        // Packing hold hobe, note 500 char cap er vitore thakbe.
        $page->toggleHold($packing->id);
        $this->assertSame('held', $packing->fresh()->status);
        $this->assertLessThanOrEqual(500, mb_strlen((string) $packing->fresh()->note));

        // BD-field shipment Sales list e faka dekhabe na.
        $sales = User::factory()->create();
        $sales->forceFill(['role' => StaffRole::SalesManager])->save();
        $this->actingAs($sales);
        $salesPage = new \App\Filament\Staff\Pages\SalesTools;
        $salesPage->mount();
        $row = collect($salesPage->shipments)->firstWhere('id', $packing->id);
        $this->assertSame('BD Field Ship', $row['product']);
        $this->assertSame('Malaysia', $row['country']);
        // V106: arrival_date stays its own labelled field;
        // it is not copied into ETA (eta_raw would go stale).
        $this->assertNull($row['eta']);
        $this->assertNotNull($row['arrival']);
    }

    public function test_quality_premium_overview_access_charts_and_demo_tiles(): void
    {
        $quality = User::factory()->create();
        $quality->forceFill(['role' => StaffRole::QualityExport])->save();

        // New access pages open in the quality panel.
        foreach (['quality-export-ops', 'quality-review', 'sop-assets', 'inbox',
            'team-channel', 'announcements', 'daily-updates', 'attendance', 'my-payslip'] as $slug) {
            $this->actingAs($quality)->get("/quality-export/{$slug}")->assertOk();
        }

        // Empty system: charts show labelled demo rows.
        $this->actingAs($quality);
        $page = new \App\Filament\Staff\Pages\QualityExportOps;
        $page->mount();
        $this->assertTrue($page->charts['pipeline']['demo']);
        $this->assertTrue($page->charts['qa']['demo']);
        $this->assertGreaterThan(0, $page->charts['pipeline']['rows'][1]['total']);
        $this->get('/quality-export/quality-export-ops')
            ->assertOk()->assertSee('Demo data');

        // Real shipment: demo gone, real count in chart.
        \App\Models\Shipment::create([
            'product' => 'Real Ship', 'country' => 'United Kingdom', 'status' => 'packing',
        ]);
        $page->mount();
        $this->assertFalse($page->charts['pipeline']['demo']);
        $this->assertFalse($page->charts['destinations']['demo']);
        $packing = collect($page->charts['pipeline']['rows'])->firstWhere('label', 'Packing');
        $this->assertSame(1, $packing['total']);
        $this->assertSame('United Kingdom', $page->charts['destinations']['rows'][0]['label']);
    }

    public function test_my_profile_personal_info_and_password(): void
    {
        $quality = User::factory()->create(['name' => 'Arko']);
        $quality->forceFill(['role' => StaffRole::QualityExport])->save();
        $other = User::factory()->create(['name' => 'Other Person']);
        $other->forceFill(['role' => StaffRole::SalesManager])->save();

        foreach (['/quality-export/my-profile', '/sales/my-profile'] as $path) {
            $this->actingAs($path === '/sales/my-profile' ? $other : $quality)
                ->get($path)->assertOk()->assertSee('My personal information');
        }
        $this->actingAs($quality)->get('/business-development/my-profile')->assertForbidden();

        // Own name/phone update; email/designation input ignored.
        $this->actingAs($quality)->post('/profile/update', [
            'name' => 'Arko Updated', 'phone' => '+880 1711-111111',
            'email' => 'hacked@example.com', 'designation' => 'Boss',
        ])->assertSessionHas('profile_status');
        $this->assertSame('Arko Updated', $quality->fresh()->name);
        $this->assertSame('+880 1711-111111', $quality->fresh()->phone);
        $this->assertNotSame('hacked@example.com', $quality->fresh()->email);
        $this->assertSame('Other Person', $other->fresh()->name);

        // Wrong current password: change fails, old password stays.
        $this->actingAs($quality)->post('/profile/password', [
            'current_password' => 'wrong-password',
            'password' => 'new-secret-123', 'password_confirmation' => 'new-secret-123',
        ])->assertSessionHasErrors('current_password');
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('password', $quality->fresh()->password));

        // Correct current password: change works.
        $this->actingAs($quality)->post('/profile/password', [
            'current_password' => 'password',
            'password' => 'new-secret-123', 'password_confirmation' => 'new-secret-123',
        ])->assertSessionHas('profile_status');
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('new-secret-123', $quality->fresh()->password));
    }

    public function test_export_operation_system_quality_only(): void
    {
        $quality = User::factory()->create();
        $quality->forceFill(['role' => StaffRole::QualityExport])->save();
        $sales = User::factory()->create();
        $sales->forceFill(['role' => StaffRole::SalesManager])->save();

        // Shipment create from Quality panel flow.
        $this->actingAs($quality)->post('/export/shipments', [
            'product' => 'Green chilli', 'destination' => 'United Kingdom',
            'origin' => 'Bangladesh', 'status' => 'planned', 'eta' => '2027-01-10',
        ])->assertSessionHas('quality_status');
        $shipment = \App\Models\Shipment::first();
        $this->assertNotNull($shipment);
        $this->assertSame('Green chilli', $shipment->product_name);
        $this->assertSame('United Kingdom', $shipment->country);

        // Step + document tick with who/when.
        $this->actingAs($quality)->post("/export/shipments/{$shipment->id}/check", [
            'kind' => 'step', 'item_key' => 'grading',
        ])->assertSessionHas('quality_status');
        $this->actingAs($quality)->post("/export/shipments/{$shipment->id}/check", [
            'kind' => 'document', 'item_key' => 'invoice',
        ])->assertSessionHas('quality_status');
        $this->assertDatabaseHas('shipment_checks', [
            'shipment_id' => $shipment->id, 'kind' => 'step',
            'item_key' => 'grading', 'is_done' => 1, 'done_by' => $quality->id,
        ]);
        $this->assertDatabaseHas('shipment_checks', [
            'shipment_id' => $shipment->id, 'kind' => 'document',
            'item_key' => 'invoice', 'is_done' => 1,
        ]);

        // Overview shows real progress, no demo for export card.
        $page = new \App\Filament\Staff\Pages\QualityExportOps;
        $page->mount();
        $this->assertFalse($page->exportProgress['demo']);
        $this->assertSame(17, $page->shipments[0]['steps_percent']);
        $this->assertSame(20, $page->shipments[0]['documents_percent']);

        // Quality check save + hold decision holds the shipment.
        $this->actingAs($quality)->post('/export/quality-checks', [
            'shipment_id' => $shipment->id, 'product' => 'Green chilli',
            'grade' => 'A grade', 'note' => 'Moisture ok', 'decision' => 'hold', 'score' => 3,
        ])->assertSessionHas('quality_status');
        $this->assertDatabaseHas('quality_checks', [
            'product' => 'Green chilli', 'decision' => 'hold', 'score' => 3,
            'checked_by' => $quality->id,
        ]);
        $this->assertSame('held', $shipment->fresh()->status);

        // Other role: no export access.
        $this->actingAs($sales)->post('/export/shipments', [
            'product' => 'Nope', 'status' => 'planned',
        ])->assertForbidden();
        $this->actingAs($sales)->post("/export/shipments/{$shipment->id}/check", [
            'kind' => 'step', 'item_key' => 'packing',
        ])->assertForbidden();
        $this->actingAs($sales)->post('/export/quality-checks', [
            'product' => 'Nope', 'decision' => 'pass',
        ])->assertForbidden();
    }

    public function test_v104_shipment_clear_dates_phone_and_remember_token(): void
    {
        $quality = User::factory()->create();
        $quality->forceFill(['role' => StaffRole::QualityExport])->save();

        $shipment = \App\Models\Shipment::create([
            'product' => 'Green chilli', 'product_name' => 'Green chilli',
            'destination' => 'United Kingdom', 'country' => 'United Kingdom',
            'origin' => 'Bangladesh', 'status' => 'packing',
            'departure_date' => '2027-01-05', 'arrival_date' => '2027-01-12',
            'eta' => '2027-01-12', 'note' => 'Old note',
        ]);

        // V104: edit e faka field mane clear — destination/country,
        // origin, ETA, note sob muche jabe, product/status thakbe.
        $this->actingAs($quality)->post("/export/shipments/{$shipment->id}/update", [
            'product' => 'Green chilli', 'destination' => '', 'origin' => '',
            'status' => 'packing', 'departure_date' => '2027-01-05',
            'arrival_date' => '', 'eta' => '', 'note' => '',
        ])->assertSessionHas('quality_status');
        $fresh = $shipment->fresh();
        $this->assertNull($fresh->destination);
        $this->assertNull($fresh->country);
        $this->assertNull($fresh->origin);
        $this->assertNull($fresh->arrival_date);
        $this->assertNull($fresh->eta);
        $this->assertNull($fresh->note);
        $this->assertSame('Green chilli', $fresh->product_name);
        $this->assertSame('packing', $fresh->status);

        // V104: arrival departure er age hole create/edit dutotei atkabe.
        $this->actingAs($quality)->post('/export/shipments', [
            'product' => 'Mango', 'status' => 'planned',
            'departure_date' => '2027-02-10', 'arrival_date' => '2027-02-01',
        ])->assertSessionHasErrors('arrival_date');
        $this->assertSame(1, \App\Models\Shipment::count());

        $this->actingAs($quality)->post("/export/shipments/{$shipment->id}/update", [
            'product' => 'Green chilli', 'status' => 'packing',
            'arrival_date' => '2027-01-01',
        ])->assertSessionHasErrors('arrival_date');
        $this->assertNull($shipment->fresh()->arrival_date);

        // V104: digit chara phone pass korbe na, thik phone pass korbe.
        $this->actingAs($quality)->post('/profile/update', [
            'name' => 'Quality Person', 'phone' => '+-----',
        ])->assertSessionHasErrors('phone');
        $this->actingAs($quality)->post('/profile/update', [
            'name' => 'Quality Person', 'phone' => '+880 1711-111111',
        ])->assertSessionHas('profile_status');
        $this->assertSame('+880 1711-111111', $quality->fresh()->phone);

        // V104: password bodlale purono remember-me token batil.
        $quality->forceFill(['remember_token' => 'old-remember-token'])->save();
        $this->actingAs($quality)->post('/profile/password', [
            'current_password' => 'password',
            'password' => 'new-secret-456', 'password_confirmation' => 'new-secret-456',
        ])->assertSessionHas('profile_status');
        $this->assertNotSame('old-remember-token', $quality->fresh()->remember_token);
        $this->assertNotEmpty($quality->fresh()->remember_token);
    }

    public function test_v105_due_timezone_daily_freeze_salary_blank_and_contact_guard(): void
    {
        $om = User::factory()->create();
        $om->forceFill(['role' => StaffRole::OperationManager, 'is_active' => true])->save();
        $worker = User::factory()->create();
        $worker->forceFill(['role' => StaffRole::Creative, 'is_active' => true])->save();
        $quality = User::factory()->create();
        $quality->forceFill(['role' => StaffRole::QualityExport, 'is_active' => true])->save();

        // V105: convert-to-task due_at Dhaka 18:00 mane UTC 12:00.
        $conversations = app(\App\Services\ConversationService::class);
        $direct = $conversations->directBetween($om, $worker);
        $message = $conversations->send($worker, $direct, 'Photo pack ready');
        $this->actingAs($om)->post("/messages/{$message->id}/convert-to-task", [
            'assigned_to' => $worker->id, 'due_at' => '2026-12-31T18:00',
        ])->assertSessionHas('conversation_status');
        $task = \App\Models\Task::where('assigned_to', $worker->id)->latest('id')->firstOrFail();
        $this->assertSame('2026-12-31 12:00:00', $task->due_at->format('Y-m-d H:i:s'));

        // V105: reassign e due_at faka dile clear hobe.
        $this->actingAs($om)->post("/tasks/{$task->id}/reassign", [
            'due_at' => '', 'reason' => 'No deadline now',
        ])->assertSessionHas('task_status');
        $this->assertNull($task->fresh()->due_at);

        // V105: daily update backdate hobe na, submitted freeze.
        $yesterday = now('Asia/Dhaka')->subDay()->toDateString();
        $this->actingAs($worker)->post('/daily-updates', [
            'done' => 'Old work', 'status' => 'submitted', 'work_date' => $yesterday,
        ])->assertSessionHas('daily_update_error');
        $this->assertDatabaseMissing('daily_updates', ['user_id' => $worker->id, 'done' => 'Old work']);
        $this->actingAs($worker)->post('/daily-updates', [
            'done' => 'Today work', 'status' => 'submitted',
        ])->assertSessionHas('daily_update_status');
        $this->actingAs($worker)->post('/daily-updates', [
            'done' => 'Changed after submit', 'status' => 'draft',
        ])->assertSessionHas('daily_update_error');
        $this->assertDatabaseHas('daily_updates', [
            'user_id' => $worker->id, 'done' => 'Today work', 'status' => 'submitted',
        ]);

        // V105: salary form blank optional mane keep, 0 mane clear.
        $payroll = app(\App\Services\PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 30000, 'allowances_total' => 5000,
            'overtime_rate_per_hour' => 200, 'deductions_total' => 1000, 'mode' => 'fixed',
        ]);
        $this->actingAs($om)->post('/salary/structures', [
            'user_id' => $worker->id, 'basic' => 31000,
            'allowances_total' => '', 'overtime_rate_per_hour' => '',
            'deductions_total' => '', 'mode' => '',
        ])->assertSessionHas('money_status');
        $structure = \App\Models\SalaryStructure::where('user_id', $worker->id)->firstOrFail();
        $this->assertSame('5000.00', (string) $structure->allowances_total);
        $this->assertSame('200.00', (string) $structure->overtime_rate_per_hour);
        $this->assertSame('1000.00', (string) $structure->deductions_total);
        $this->assertSame('fixed', $structure->mode);

        // V105: net er cheye boro deduction atkabe.
        $run = $payroll->generateRun($om, now('Asia/Dhaka')->format('Y-m'));
        $payslip = $run->payslips->firstWhere('user_id', $worker->id);
        $this->actingAs($om)->post("/payslips/{$payslip->id}/adjust", [
            'type' => 'deduction', 'amount' => 999999, 'reason' => 'Too much',
        ])->assertSessionHas('money_error');
        $this->assertSame((string) $payslip->net, (string) $payslip->fresh()->net);

        // V105: Quality shipment/quality-check e phone/email na.
        $this->actingAs($quality)->post('/export/shipments', [
            'product' => 'Mango', 'status' => 'planned',
            'note' => 'Buyer +880 1711-111111',
        ])->assertSessionHasErrors('note');
        $this->assertDatabaseMissing('shipments', ['product' => 'Mango']);
        $this->actingAs($quality)->post('/export/quality-checks', [
            'product' => 'Mango', 'decision' => 'pass',
            'note' => 'mail buyer@example.com',
        ])->assertSessionHasErrors('note');
        $this->assertDatabaseMissing('quality_checks', ['product' => 'Mango']);
    }

    public function test_v106_destination_duplicate_and_profile_photo_phone(): void
    {
        // V106 Quality/Profile: destination 100 cap, duplicate
        // shipment/quality check, phone absent keep, photo remove.
        $quality = User::factory()->create();
        $quality->forceFill([
            'role' => StaffRole::QualityExport, 'is_active' => true,
        ])->save();

        $this->actingAs($quality)->post('/export/shipments', [
            'product' => 'Mango V106', 'status' => 'planned',
            'destination' => str_repeat('a', 110),
        ])->assertSessionHasErrors('destination');
        $this->assertDatabaseMissing('shipments',
            ['product_name' => 'Mango V106']);

        $payload = [
            'product' => 'Mango V106', 'status' => 'planned',
            'destination' => 'United Kingdom', 'eta' => '2027-01-10',
        ];
        $this->actingAs($quality)->post('/export/shipments', $payload)
            ->assertSessionHas('quality_status');
        $this->actingAs($quality)->post('/export/shipments', $payload)
            ->assertSessionHas('quality_error');
        $this->assertSame(1, \App\Models\Shipment::where(
            'product_name', 'Mango V106')->count());

        $check = ['product' => 'Mango V106', 'decision' => 'pass'];
        $this->actingAs($quality)->post('/export/quality-checks', $check)
            ->assertSessionHas('quality_status');
        $this->actingAs($quality)->post('/export/quality-checks', $check)
            ->assertSessionHas('quality_error');
        $this->assertSame(1, \App\Models\QualityCheck::where(
            'product', 'Mango V106')->count());

        $user = User::factory()->create(['name' => 'Profile V106']);
        $user->forceFill([
            'role' => StaffRole::SalesManager, 'is_active' => true,
            'phone' => '+8801712345678',
            'photo_path' => 'profile/v106.jpg',
        ])->save();
        $this->actingAs($user)->post('/profile/update', [
            'name' => 'Profile V106 New',
        ])->assertSessionHas('profile_status');
        $this->assertSame('+8801712345678', $user->fresh()->phone);
        $this->assertSame('profile/v106.jpg', $user->fresh()->photo_path);

        $this->actingAs($user)->post('/profile/update', [
            'name' => 'Profile V106 New', 'phone' => '',
            'remove_photo' => '1',
        ])->assertSessionHas('profile_status');
        $this->assertNull($user->fresh()->phone);
        $this->assertNull($user->fresh()->photo_path);
    }

}
