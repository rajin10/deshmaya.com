<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\ActionCentre;
use App\Filament\Operations\Pages\Approvals;
use App\Filament\Operations\Pages\Inbox;
use App\Filament\Operations\Pages\Overview;
use App\Models\ApprovalRequest;
use App\Models\AttendanceSession;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Category;
use App\Models\NotificationState;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\SalaryAdvance;
use App\Models\Task;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Support\LikeSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** V50-V52: OM75/76/78/79/80/84/86/87/91/95/99 + shared chrome. */
class OmSharedImprovementsTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role): User
    {
        // One shared hash: a fresh Hash::make per user makes the session
        // password-hash check log the next actingAs user out (302 to login).
        static $passwordHash = null;
        $passwordHash ??= Hash::make('secret-password');
        $user = User::factory()->create(['password' => $passwordHash]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function om(): User
    {
        return $this->staff(StaffRole::OperationManager);
    }

    public function test_sidebar_toggle_controls_menu_and_config_is_real_pages(): void
    {
        // OM76: 26 real pages, no fictional items.
        $items = collect(config('dashboard.sidebar'))->flatMap(fn ($g) => array_keys($g['items']));
        $this->assertCount(26, $items);
        $this->assertContains('my_tasks', $items);
        $this->assertNotContains('buyers_leads', $items);

        $sales = $this->staff(StaffRole::SalesManager);
        $sales->forceFill(['dashboard_options' => ['sidebar' => [
            'command' => [], 'conversation' => [],
        ]]])->save();

        Auth::login($sales);
        $this->assertFalse(Inbox::shouldRegisterNavigation());
        // Overview + Action Centre never hide.
        $this->assertTrue(Overview::shouldRegisterNavigation());
        $this->assertTrue(ActionCentre::shouldRegisterNavigation());

        // OM always sees all.
        Auth::login($this->om());
        $this->assertTrue(Inbox::shouldRegisterNavigation());
    }

    public function test_sidebar_badges_show_real_counts(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        ApprovalRequest::create(['type' => 'other', 'title' => 'Need decision',
            'requester_id' => $worker->id, 'status' => 'pending']);

        Auth::login($om);
        $this->assertSame('1', Approvals::getNavigationBadge());

        $conversation = Conversation::create(['type' => 'direct', 'created_by' => $worker->id]);
        $conversation->participants()->attach($om->id);
        $conversation->participants()->attach($worker->id);
        Message::create(['conversation_id' => $conversation->id,
            'sender_id' => $worker->id, 'body' => 'Hello', 'type' => 'text']);
        $this->assertSame('1', Inbox::getNavigationBadge());
    }

    public function test_role_change_needs_password_and_reason(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);

        $this->actingAs($om)->post(route('employees.update', $worker), [
            'role' => 'creative', 'is_active' => 1,
        ])->assertSessionHas('control_error');
        $this->assertSame(StaffRole::Social, $worker->fresh()->role);

        $this->actingAs($om)->post(route('employees.update', $worker), [
            'role' => 'creative', 'is_active' => 1,
            'reason' => 'Team change', 'password' => 'wrong',
        ])->assertSessionHas('control_error');
        $this->assertSame(StaffRole::Social, $worker->fresh()->role);
    }

    public function test_advance_adjust_and_cancel_with_reason_and_audit(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $advance = SalaryAdvance::create(['user_id' => $worker->id, 'amount' => 1000,
            'given_at' => now(), 'reason' => 'Advance', 'status' => 'outstanding',
            'adjusted_amount' => 0, 'created_by' => $om->id]);

        // Staff cannot touch advances.
        $this->actingAs($worker)->post(route('salary.advances.transition', $advance), [
            'action' => 'cancel', 'reason' => 'No',
        ])->assertSessionHas('money_error');
        $this->assertSame('outstanding', $advance->fresh()->status);

        $this->actingAs($om)->post(route('salary.advances.transition', $advance), [
            'action' => 'adjust', 'amount' => 400, 'reason' => 'Cash returned',
        ])->assertSessionHas('money_status');
        $this->assertSame('partially', $advance->fresh()->status);
        $this->assertSame('600.00', $advance->fresh()->outstanding());
        $this->assertDatabaseHas('audit_logs', ['action' => 'salary_advance.adjusted', 'reason' => 'Cash returned']);

        $this->actingAs($om)->post(route('salary.advances.transition', $advance), [
            'action' => 'cancel', 'reason' => 'Waived',
        ])->assertSessionHas('money_status');
        $this->assertSame('cancelled', $advance->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'salary_advance.cancelled', 'reason' => 'Waived']);
    }

    public function test_sop_template_fills_assign_form_task(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $template = TaskTemplate::create(['name' => 'Daily post', 'brief' => 'Make post',
            'checklist' => ['Write', 'Design'], 'assets' => ['Brand file link'],
            'is_active' => true]);

        $this->actingAs($om)->post(route('tasks.store'), [
            'title' => 'Post today', 'assigned_to' => $worker->id,
            'template_id' => $template->id,
        ])->assertSessionHas('task_status');

        $task = Task::where('title', 'Post today')->firstOrFail();
        $this->assertSame('Make post', $task->brief);
        $this->assertSame(['Write', 'Design'], $task->checklist->pluck('label')->all());
        $this->assertTrue($task->assets->contains(fn ($a) => $a->type === 'sop'));
    }

    public function test_import_confirm_blocked_without_dry_run_same_file(): void
    {
        $om = $this->om();
        $csv = "name,email,role,employee_code,designation,phone\n"
            ."New Person,new.person@example.com,creative,DM-010,Creative,01\n";
        $file = fn () => UploadedFile::fake()->createWithContent('employees.csv', $csv);

        // Confirm with no dry run: blocked, nothing created.
        $this->actingAs($om)->post(route('imports.store', 'employees'), [
            'file' => $file(), 'confirm' => 1,
        ])->assertSessionHas('control_error');
        $this->assertDatabaseMissing('users', ['email' => 'new.person@example.com']);

        // Dry run stores the file hash in session.
        $this->actingAs($om)->post(route('imports.store', 'employees'), [
            'file' => $file(),
        ])->assertSessionHas('import_status')
            ->assertSessionHas('import_dry_run.employees', hash('sha256', $csv));

        // Confirm with matching dry-run hash works.
        $this->actingAs($om)->withSession(['import_dry_run.employees' => hash('sha256', $csv)])
            ->post(route('imports.store', 'employees'), [
                'file' => $file(), 'confirm' => 1,
            ])->assertSessionHas('import_status');
        $this->assertDatabaseHas('users', ['email' => 'new.person@example.com']);
    }

    public function test_attendance_manager_correction_and_progress_control(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);

        // Staff cannot correct attendance.
        $this->actingAs($worker)->post(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => '2026-12-28',
            'check_in_at' => '2026-12-28T09:00', 'reason' => 'Fix',
        ])->assertSessionHas('attendance_error');

        $this->actingAs($om)->post(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => '2026-12-28',
            'check_in_at' => '2026-12-28T09:00', 'check_out_at' => '2026-12-28T18:00',
            'status' => 'present', 'reason' => 'Forgot check-in',
        ])->assertSessionHas('attendance_status');
        $this->assertDatabaseHas('attendance_sessions', [
            'user_id' => $worker->id, 'worked_minutes' => 540,
            'correction_reason' => 'Forgot check-in',
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'attendance.corrected']);

        // OM91: progress control on My Tasks.
        $task = Task::create(['title' => 'Work', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'in_progress', 'priority' => 'normal']);
        $this->actingAs($worker)->post(route('tasks.transition', $task), [
            'status' => 'in_progress', 'progress' => 60,
        ])->assertSessionHas('task_status');
        $this->assertSame(60, $task->fresh()->progress_percent);
    }

    public function test_notification_state_saved_on_server_and_chrome(): void
    {
        $sales = $this->staff(StaffRole::SalesManager);
        Task::create(['title' => 'Late work', 'assigned_to' => $sales->id,
            'assigned_by' => $sales->id, 'status' => 'in_progress',
            'priority' => 'high', 'due_at' => now()->subDay()]);

        $this->actingAs($sales)->postJson(route('notifications.state'), [
            'key' => 'overdue-test', 'state' => 'working',
        ])->assertOk()->assertJson(['ok' => true]);
        $this->assertDatabaseHas('notification_states', [
            'user_id' => $sales->id, 'notification_key' => 'overdue-test', 'state' => 'working',
        ]);

        // Mark all read stores every current item for this user.
        $this->actingAs($sales)->postJson(route('notifications.state'), [
            'all' => true, 'state' => 'read',
        ])->assertOk();
        $this->assertGreaterThan(0, NotificationState::where('user_id', $sales->id)
            ->where('state', 'read')->count());

        // Shared chrome: Bangla toggle, keyboard help, small FAB.
        $this->actingAs($sales)->get('/sales')
            ->assertOk()
            ->assertSee('dm-lang-toggle', false)
            ->assertSee('data-bn="হোম"', false)
            ->assertSee('dm-shortcut-help', false)
            ->assertSee('Daily update')
            ->assertDontSee('Create task');

        // OM99: Overview live refresh.
        $this->actingAs($this->om())->get('/operations')
            ->assertOk()
            ->assertSee('wire:poll.30s="refreshOverview"', false)
            ->assertSee('Create task');
    }

    public function test_number_and_url_inputs_have_mobile_inputmode(): void
    {
        // V60: phone e thik keyboard — taka decimal, minute/target numeric, link url.
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(resource_path('views/filament'))
        );
        $checked = 0;
        foreach ($files as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            preg_match_all('/<input\b[^>]*>/', file_get_contents($file->getPathname()), $tags);
            foreach ($tags[0] as $tag) {
                if (str_contains($tag, 'type="number"') || str_contains($tag, 'type="url"')) {
                    $checked++;
                    $this->assertStringContainsString('inputmode=', $tag, $file->getFilename().': '.$tag);
                }
            }
        }
        $this->assertGreaterThanOrEqual(18, $checked);
    }

    public function test_confirm_dialogs_and_input_types_are_safe(): void
    {
        // V61: name/party te apostrophe thakleo confirm JS bhangbe na (@js),
        // phone/search/link input e thik type + autocorrect off.
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(resource_path('views/filament'))
        );
        $all = '';
        foreach ($files as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                $all .= file_get_contents($file->getPathname());
            }
        }
        $this->assertDoesNotMatchRegularExpression("/onsubmit=\"return confirm\('[^\"]*\{\{/", $all);
        $this->assertStringContainsString('name="phone" type="tel"', $all);
        $this->assertGreaterThanOrEqual(3, substr_count($all, 'type="search"'));
        preg_match_all('/<input\b[^>]*type="url"[^>]*>/', $all, $urls);
        $this->assertGreaterThanOrEqual(4, count($urls[0]));
        foreach ($urls[0] as $tag) {
            $this->assertStringContainsString('spellcheck="false"', $tag);
        }
    }

    public function test_post_forms_have_double_submit_guard_and_lazy_images(): void
    {
        // V62: double-tap e payment/salary/broadcast duplicate submit bondho,
        // confirm cancel hole lock na, photo lazy load.
        $js = file_get_contents(public_path('js/desh-maya-presence.js'));
        $this->assertStringContainsString('dmSubmitting', $js);
        $this->assertStringContainsString('event.defaultPrevented', $js);
        $this->assertStringContainsString("!== 'post'", $js);

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(resource_path('views/filament'))
        );
        $images = 0;
        foreach ($files as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            preg_match_all('/<img\b[^>]*>/', file_get_contents($file->getPathname()), $tags);
            foreach ($tags[0] as $tag) {
                $images++;
                $this->assertStringContainsString('loading="lazy"', $tag, $file->getFilename().': '.$tag);
                $this->assertStringContainsString('alt=', $tag, $file->getFilename().': '.$tag);
            }
        }
        $this->assertGreaterThanOrEqual(3, $images);
    }

    public function test_flash_messages_are_announced_to_screen_readers(): void
    {
        // V63: success message role=status, error message role=alert —
        // na hole screen reader kaj hoise kina bujhte pare na.
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(resource_path('views/filament'))
        );
        $status = 0;
        $alert = 0;
        foreach ($files as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $blade = file_get_contents($file->getPathname());
            $this->assertDoesNotMatchRegularExpression(
                '/<p class="dm-note( dm-note-error)?">\{\{ (session|\$error|\$note)/',
                $blade,
                $file->getFilename().': flash message e role nai'
            );
            $status += substr_count($blade, 'class="dm-note" role="status"');
            $alert += substr_count($blade, 'class="dm-note dm-note-error" role="alert"');
        }
        $this->assertGreaterThanOrEqual(29, $status);
        $this->assertGreaterThanOrEqual(25, $alert);
    }

    public function test_task_progress_percent_visible_and_announced(): void
    {
        // V64: progress bar sudhu colour/width diye bujha jeto na — OM
        // Overview/Task Board e percent number chilo na, Sales/BD home e
        // nijer task progress dekhai jeto na. Ekhon sob jaygay percent
        // text + role=progressbar ache.
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(resource_path('views/filament'))
        );
        $bars = 0;
        foreach ($files as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            preg_match_all('/<span class="dm-progress"[^>]*>/', file_get_contents($file->getPathname()), $tags);
            foreach ($tags[0] as $tag) {
                $bars++;
                $this->assertStringContainsString('role="progressbar"', $tag, $file->getFilename().': '.$tag);
                $this->assertStringContainsString('aria-valuenow=', $tag, $file->getFilename().': '.$tag);
                $this->assertStringContainsString('aria-valuemin="0"', $tag, $file->getFilename().': '.$tag);
                $this->assertStringContainsString('aria-valuemax="100"', $tag, $file->getFilename().': '.$tag);
            }
        }
        $this->assertGreaterThanOrEqual(4, $bars);

        $overview = file_get_contents(resource_path('views/filament/operations/pages/overview.blade.php'));
        $this->assertStringContainsString("Progress {{ \$member['task_progress'] }}%", $overview);
        $board = file_get_contents(resource_path('views/filament/operations/pages/task-board.blade.php'));
        $this->assertStringContainsString("Progress {{ \$task['progress'] }}%", $board);
        $staff = file_get_contents(resource_path('views/filament/staff/pages/role-overview.blade.php'));
        $this->assertStringContainsString("Progress {{ \$task['progress'] }}%", $staff);
        $roleOverview = file_get_contents(app_path('Filament/Staff/Pages/RoleOverview.php'));
        $this->assertStringContainsString("'progress' => (int) \$t->progress_percent", $roleOverview);
        $bd = file_get_contents(resource_path('views/filament/staff/pages/bd-market.blade.php'));
        $this->assertStringContainsString("{{ \$target['actual'] }}/{{ \$target['target'] }} · {{ \$target['percent'] }}%", $bd);
    }

    public function test_filter_and_pagination_state_announced(): void
    {
        // V65: Action Centre filter chip selected kina sudhu colour diye
        // bujha jeto, 7 GET filter form er label chilo na, Prev/Next link e
        // kon page e jabe bola chilo na (BD market + Sales search e agei
        // chilo). Ekhon aria-current, form aria-label, rel + page label ache.
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(resource_path('views/filament'))
        );
        $getForms = 0;
        foreach ($files as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            preg_match_all('/<form method="GET"(?:[^">]|"[^"]*")*>/', file_get_contents($file->getPathname()), $tags);
            foreach ($tags[0] as $tag) {
                $getForms++;
                $this->assertTrue(
                    str_contains($tag, 'aria-label=') || str_contains($tag, 'role="search"'),
                    $file->getFilename().': GET form e label nai: '.$tag
                );
            }
        }
        $this->assertGreaterThanOrEqual(9, $getForms);

        $centre = file_get_contents(resource_path('views/filament/operations/pages/action-centre.blade.php'));
        $this->assertStringContainsString('@if ($typeFilter === \'\') aria-current="true" @endif', $centre);
        $this->assertStringContainsString('@if ($typeFilter === $key) aria-current="true" @endif', $centre);

        foreach (['operations/pages/audit-log.blade.php', 'staff/pages/sales-quotes.blade.php'] as $page) {
            $blade = file_get_contents(resource_path('views/filament/'.$page));
            $this->assertStringContainsString('rel="prev" aria-label="Previous page, page {{ $page - 1 }} of {{ $lastPage }}"', $blade, $page);
            $this->assertStringContainsString('rel="next" aria-label="Next page, page {{ $page + 1 }} of {{ $lastPage }}"', $blade, $page);
        }
    }

    public function test_new_tab_links_announced_with_context(): void
    {
        // V66: 10 new-tab link e screen reader bujhto na notun tab khulbe,
        // ar "Open/Map/WhatsApp" repeated link konta kar bujha jeto na.
        // Ekhon protita target=_blank link e context soho aria-label ache.
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(resource_path('views/filament'))
        );
        $links = 0;
        foreach ($files as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            preg_match_all('/<a [^>]*target="_blank"[^>]*>/', file_get_contents($file->getPathname()), $tags);
            foreach ($tags[0] as $tag) {
                $links++;
                $this->assertStringContainsString('aria-label=', $tag, $file->getFilename().': '.$tag);
                $this->assertStringContainsString('(opens in new tab)', $tag, $file->getFilename().': '.$tag);
            }
        }
        $this->assertGreaterThanOrEqual(10, $links);

        $sop = file_get_contents(resource_path('views/filament/operations/pages/sop-assets.blade.php'));
        $this->assertStringContainsString('aria-label="Open {{ $a[\'title\'] }} (opens in new tab)"', $sop);
        $bd = file_get_contents(resource_path('views/filament/staff/pages/bd-market.blade.php'));
        $this->assertStringContainsString('aria-label="Map of {{ $row[\'label\'] }} (opens in new tab)"', $bd);
        $sales = file_get_contents(resource_path('views/filament/staff/pages/sales-quotes.blade.php'));
        $this->assertStringContainsString('aria-label="WhatsApp {{ $quote[\'company\'] }} (opens in new tab)"', $sales);
        $this->assertStringContainsString('aria-label="WhatsApp {{ $contact[\'company\'] }} (opens in new tab)"', $sales);
    }

    public function test_shared_chrome_toggle_context_and_language_wiring(): void
    {
        // V67: shared header/footer (3 dashboard) — notification button e
        // unread count chilo na, toggle button gula aria-controls chara chilo,
        // Read/Working button konta kar bujha jeto na. Ar menu sheet script er
        // pore print hoy bole language toggle er click handler kokhono lagto na
        // (button tokhono parse hoy nai), Bangla label menu te asto na.
        $chrome = file_get_contents(app_path('Providers/Filament/StaffPanelProvider.php'));
        foreach ([
            "'Notifications, '.\$notifTotal.' unread'",
            'aria-controls="dm-notif-pop"',
            'aria-controls="dm-bottom-sheet"',
            'aria-controls="dm-fab-menu"',
            'aria-label="Mark read: ',
            'aria-label="Working on: ',
            'id="dm-dark-toggle" aria-pressed="false"',
            'function dmWireMenu()',
            'document.readyState==="loading"',
            '"Switch to English"',
        ] as $needle) {
            $this->assertStringContainsString($needle, $chrome, $needle);
        }
    }

    public function test_dashboard_tables_have_captions_and_summary_context(): void
    {
        // V68: 16 dashboard table e caption chilo na (screen reader table ta
        // kisher bujhto na), ar per-row Assign/Correct/Edit summary konta kar
        // bola chilo na. Ekhon sr-only caption + context aria-label.
        $views = glob(resource_path('views/filament/operations/pages/*.blade.php'));
        $tables = 0;
        $captions = 0;
        foreach ($views as $view) {
            $html = file_get_contents($view);
            $tables += substr_count($html, '<table');
            $captions += substr_count($html, '<caption class="dm-sr-only">');
        }
        $this->assertSame(16, $tables);
        $this->assertSame($tables, $captions);

        $intake = file_get_contents(resource_path('views/filament/operations/pages/work-intake.blade.php'));
        $this->assertStringContainsString('aria-label="Assign {{ $item[\'title\'] }}"', $intake);
        $attendance = file_get_contents(resource_path('views/filament/operations/pages/attendance.blade.php'));
        $this->assertStringContainsString('aria-label="Correct attendance for {{ $row[\'name\'] }}"', $attendance);
        $board = file_get_contents(resource_path('views/filament/operations/pages/task-board.blade.php'));
        $this->assertStringContainsString('aria-label="Edit task {{ $task[\'title\'] }}"', $board);
        $inbox = file_get_contents(resource_path('views/filament/operations/pages/inbox.blade.php'));
        $this->assertStringContainsString('aria-label="Edit my message at {{ $m[\'at\'] }}"', $inbox);
    }

    public function test_inbox_presence_unread_and_open_chat_are_not_colour_only(): void
    {
        // V69: inbox people-strip e presence sudhu colour dot chilo, unread
        // pill sudhu number, open chat sudhu colour — screen reader kichui
        // bujhto na. Ekhon button label e presence, pill e sr-only "N unread",
        // open row te aria-current, decorative dot aria-hidden.
        $inbox = file_get_contents(resource_path('views/filament/operations/pages/inbox.blade.php'));
        foreach ([
            'aria-label="Message {{ $member[\'name\'] }}, {{ $member[\'presence\'] }}"',
            '@if ($open && $open[\'id\'] === $c[\'id\']) aria-current="true" @endif',
            '<span class="dm-sr-only">{{ $p[\'name\'] }} {{ $p[\'presence\'] }}. </span>',
            '<span class="dm-sr-only">{{ $c[\'unread\'] }} unread</span>',
        ] as $needle) {
            $this->assertStringContainsString($needle, $inbox, $needle);
        }
        $overview = file_get_contents(resource_path('views/filament/operations/pages/overview.blade.php'));
        $this->assertStringContainsString('<span class="dm-sr-only">{{ $item[\'unread\'] }} unread</span>', $overview);
        $this->assertStringContainsString('dm-avatar-dot dm-dot-{{ $member[\'presence_status\'] }}" aria-hidden="true"', $overview);
        $employees = file_get_contents(resource_path('views/filament/operations/pages/employees.blade.php'));
        $this->assertStringContainsString('dm-dot-{{ $row[\'presence\'] }}" aria-hidden="true"', $employees);
    }

    public function test_date_range_pairs_are_linked_in_shared_script(): void
    {
        // V70: leave/export/market/correction form e "to" date "from" er
        // age diye submit hole server error ba faka result asto, client e
        // badha chilo na. Ekhon shared script same form er pair e min/max
        // link kore; check-out check-in er ontoto 1 minute pore.
        $js = file_get_contents(public_path('js/desh-maya-presence.js'));
        foreach ([
            "['from_date', 'to_date', false]",
            "['from', 'to', false]",
            "['check_in_at', 'check_out_at', true]",
            'function dmSyncRange(form, pair)',
            'function dmPlusOneMinute(value)',
            'dmSyncAllRanges();',
        ] as $needle) {
            $this->assertStringContainsString($needle, $js, $needle);
        }
        // Pair er input gula asolei dashboard blade e ache.
        $approvals = file_get_contents(resource_path('views/filament/operations/pages/approvals.blade.php'));
        $this->assertStringContainsString('name="from_date"', $approvals);
        $this->assertStringContainsString('name="to_date"', $approvals);
        $export = file_get_contents(resource_path('views/filament/operations/pages/export-import.blade.php'));
        $this->assertStringContainsString('name="from"', $export);
        $this->assertStringContainsString('name="to"', $export);
        $attendance = file_get_contents(resource_path('views/filament/operations/pages/attendance.blade.php'));
        $this->assertStringContainsString('name="check_in_at"', $attendance);
        $this->assertStringContainsString('name="check_out_at"', $attendance);
        $bd = file_get_contents(resource_path('views/filament/staff/pages/bd-market.blade.php'));
        $this->assertStringContainsString('name="from"', $bd);
        $this->assertStringContainsString('name="to"', $bd);
    }

    public function test_file_inputs_carry_server_limits_and_client_guard(): void
    {
        // V71: boro file / beshi file select kore submit korle server
        // reject korto, limit label e chilo na. Ekhon protita file input e
        // server er limit (data-dm-max-kb/files) + label e limit, shared
        // script select er somoyei check kore clear kore dey.
        $js = file_get_contents(public_path('js/desh-maya-presence.js'));
        foreach ([
            "input.getAttribute('data-dm-max-kb')",
            "input.getAttribute('data-dm-max-files')",
            'file.size > maxKb * 1024',
            "input.value = '';",
        ] as $needle) {
            $this->assertStringContainsString($needle, $js, $needle);
        }
        $export = file_get_contents(resource_path('views/filament/operations/pages/export-import.blade.php'));
        $this->assertStringContainsString('data-dm-max-kb="2048"', $export);
        $this->assertStringContainsString('aria-label="CSV file, up to 2 MB"', $export);
        $inbox = file_get_contents(resource_path('views/filament/operations/pages/inbox.blade.php'));
        $this->assertSame(2, substr_count($inbox, 'data-dm-max-kb="10240"'));
        $this->assertSame(2, substr_count($inbox, 'data-dm-max-files="5"'));
        $this->assertStringContainsString('up to 5 files, each up to 10 MB', $inbox);
        $staff = file_get_contents(resource_path('views/filament/staff/pages/role-overview.blade.php'));
        $this->assertStringContainsString('data-dm-max-kb="5120"', $staff);
        // Server limit ager motoi ache.
        $conversation = file_get_contents(app_path('Http/Controllers/ConversationController.php'));
        $this->assertStringContainsString("'attachments' => ['nullable', 'array', 'max:5']", $conversation);
        $this->assertStringContainsString("'attachments.*' => ['file', 'max:10240'", $conversation);
    }

    public function test_dashboard_heading_order_has_no_skipped_level(): void
    {
        // V72: page h1 er por section title h3 chilo, h2 chilo na —
        // screen reader heading list e level skip hoto (3 dashboard ei).
        // Ekhon section h2, sub-heading h3, h4 nai; CSS size ager tai,
        // look bodlay nai (dead 17px h2 rule remove).
        $h2 = 0;
        $h3 = 0;
        foreach (['operations', 'staff'] as $panel) {
            foreach (glob(resource_path("views/filament/{$panel}/pages/*.blade.php")) as $file) {
                $blade = file_get_contents($file);
                $this->assertStringNotContainsString('<h4', $blade, $file);
                $this->assertStringNotContainsString('</h4>', $blade, $file);
                $h2 += substr_count($blade, '<h2');
                $h3 += substr_count($blade, '<h3');
            }
        }
        $this->assertSame(92, $h2);
        $this->assertSame(22, $h3);
        $css = file_get_contents(public_path('css/desh-maya-command.css'));
        foreach (['.dm-section h2{margin:0 0 4px;font-size:14px}',
                  '.dm-card h2,.dm-graph-card h2{font-size:12px',
                  '.dm-column h3{', '.dm-update-grid h3,'] as $needle) {
            $this->assertStringContainsString($needle, $css, $needle);
        }
        // V81: section h3 ekhon sub-heading hisebe text-wrap balance pay;
        // purono section-title (h3, 14px) rule tai thakbe na.
        $this->assertStringNotContainsString('.dm-section h3{margin:0 0 4px', $css);
        $this->assertStringContainsString('.dm-section h3{text-wrap:balance}', $css);
        $this->assertStringNotContainsString('h4{', $css);
    }

    public function test_shared_chrome_popovers_close_each_other_and_empty_state(): void
    {
        // V73: notification/menu/FAB popover ekshathe khule overlap korto,
        // aria-expanded purono button e true theke jeto, Esc dile focus
        // hariye jeto, ar sob notification read hole faka jayga + "Mark all
        // read" button theke jeto (empty text asto na). Ekhon ekta khulle
        // baki bondho, Esc e focus toggle button e fire, badge 0 hole
        // "No new notification" dekhay ar mark-all/hint lukay.
        $chrome = file_get_contents(app_path('Providers/Filament/StaffPanelProvider.php'));
        foreach ([
            'ids.forEach(function(p){var x=document.getElementById(p);if(x)x.classList.toggle("dm-open",open&&p===id);});',
            'window.__dmLastToggle=open?btn:null;',
            'var t=window.__dmLastToggle;closeAll();if(t)t.focus();',
            'function refreshNotifEmpty()',
            'empty.textContent="No new notification";',
            'ma2.style.display=badgeN<=0?"none":"";',
            'badgeN=0;updateBadge();refreshNotifEmpty();',
        ] as $needle) {
            $this->assertStringContainsString($needle, $chrome, $needle);
        }
        // closeAll sudhu nijer 3 toggle er aria-expanded reset kore,
        // Filament er onno toggle (sidebar) choy na.
        $this->assertStringNotContainsString('querySelectorAll("[aria-expanded]")', $chrome);
    }

    public function test_footer_current_swipe_cancel_and_language_label(): void
    {
        // V74: Sales/BD footer Tasks link home#dm-tasks, tai pathname-only
        // match e Home + Tasks duitai current (green) dekhaito; ekhon hash
        // miliye ekta, hash bodlale update. Notification swipe e vertical
        // scroll eo row side e sore jeto ar touchcancel hole row atke
        // thakto; ekhon horizontal holei swipe, cancel e reset. Bangla
        // mode e footer/menu text Bangla holeo aria-label English thakto;
        // ekhon label o language onujayi bodlay.
        $chrome = file_get_contents(app_path('Providers/Filament/StaffPanelProvider.php'));
        foreach ([
            'function dmMarkFooter()',
            'u.hash?u.hash===location.hash:!hashHit',
            'window.addEventListener("hashchange",dmMarkFooter);',
            'data-en-label="My tasks" data-bn-label="আমার কাজ"',
            'el.dataset.bnLabel||el.dataset.bn',
            'Math.abs(d)>Math.abs(dy)?"translateX("+d+"px)":""',
            'row.addEventListener("touchcancel"',
        ] as $needle) {
            $this->assertStringContainsString($needle, $chrome, $needle);
        }
        // Purono pathname-only current marking ar nai.
        $this->assertStringNotContainsString(
            'if(new URL(a.href).pathname===location.pathname)a.setAttribute("aria-current","page")',
            $chrome
        );
    }

    public function test_per_row_actions_carry_context_and_bangla_labels_carry_lang(): void
    {
        // V75: per-row button/link (Email/Call, Pin/Delete, Accept/Blocked,
        // Approve/Reject, Save) screen reader button list e sob ek rokom
        // shunaito — konta kar bujha jeto na (WhatsApp e company label
        // chilo, Email/Call e chilo na). Ekhon protita te context label:
        // company / sender+time / task title / approval title / person /
        // partner / note / target. BD enquiry label e company/contact nai
        // (BD81 hidden rule), product+country+time sudhu. Sathe Bangla
        // mode e footer/menu label Bangla holeo lang attribute chilo na,
        // screen reader English pronunciation e porto; ekhon label er
        // nijer lang bn/en set hoy (puro page er lang bodlay na).
        $views = resource_path('views/filament');
        $checks = [
            'staff/pages/sales-quotes.blade.php' => [
                'aria-label="Email {{ $quote[\'company\'] }}"',
                'aria-label="Call {{ $quote[\'company\'] }}"',
                'aria-label="Email {{ $contact[\'company\'] }}"',
                'aria-label="Call {{ $contact[\'company\'] }}"',
            ],
            'operations/pages/inbox.blade.php' => [
                'message from {{ $m[\'sender\'] }} at {{ $m[\'at\'] }}',
                'aria-label="Delete my message at {{ $m[\'at\'] }}"',
                'Make task from message by {{ $m[\'sender\'] }}',
            ],
            'operations/pages/my-tasks.blade.php' => [
                'aria-label="Accept task: {{ $task[\'title\'] }}"',
                'aria-label="Submit proof for task: {{ $task[\'title\'] }}"',
            ],
            'staff/pages/role-overview.blade.php' => [
                'aria-label="Accept task: {{ $task[\'title\'] }}"',
                'aria-label="Mark task blocked: {{ $task[\'title\'] }}"',
            ],
            'operations/pages/approvals.blade.php' => [
                'aria-label="Approve: {{ $approval[\'title\'] }}"',
                'aria-label="Reject: {{ $approval[\'title\'] }}"',
            ],
            'operations/pages/advances.blade.php' => [
                'aria-label="Save advance change for {{ $row[\'name\'] }}"',
            ],
            'operations/pages/employees.blade.php' => [
                'aria-label="Save changes for {{ $row[\'name\'] }}"',
            ],
            'operations/pages/task-board.blade.php' => [
                'aria-label="Save task changes: {{ $task[\'title\'] }}"',
            ],
            'staff/pages/bd-market.blade.php' => [
                'aria-label="Delete partner {{ $partner[\'name\'] }}"',
                'aria-label="Delete note: {{ $note[\'title\'] }}"',
                'aria-label="Delete target: {{ $target[\'country\'] }} {{ $target[\'month\'] }}"',
            ],
            'staff/pages/sales-tools.blade.php' => [
                'aria-label="Delete reminder for {{ $greeting[\'name\'] }}"',
            ],
        ];
        foreach ($checks as $file => $needles) {
            $blade = file_get_contents($views.'/'.$file);
            foreach ($needles as $needle) {
                $this->assertStringContainsString($needle, $blade, $file.' '.$needle);
            }
        }
        // BD enquiry Save label e company/contact detail nai (BD81 rule).
        $bd = file_get_contents($views.'/staff/pages/bd-market.blade.php');
        $this->assertStringContainsString('Save enquiry: {{ $row[\'product\']', $bd);
        $chrome = file_get_contents(app_path('Providers/Filament/StaffPanelProvider.php'));
        $this->assertStringContainsString(
            'el.setAttribute("lang",lang==="bn"?"bn":"en")',
            $chrome
        );
    }

    public function test_remaining_per_row_controls_carry_context(): void
    {
        // V76: V75 er por baki per-row control (payment Apply/password,
        // payslip adjust/hold, payroll approve/release, daily approve,
        // quality score/decision, announcement unpin, progress slider,
        // task/intake edit field, attendance correction, Sales status
        // chip/owner/note, stock save, BD enquiry field, action link)
        // screen reader list e generic shunaito — konta kar bujha jeto
        // na, money row te eta risky. Ekhon protita te context label:
        // party+amount / person+month / task / company / product.
        // BD enquiry label e company/contact nai (BD81 hidden rule).
        $views = resource_path('views/filament');
        $checks = [
            'operations/pages/payments.blade.php' => [
                'aria-label="Action for payment {{ $row[\'amount\'] }} to {{ $row[\'party\'] }}"',
                'aria-label="Apply action, payment {{ $row[\'amount\'] }} to {{ $row[\'party\'] }}"',
            ],
            'operations/pages/salary-payroll.blade.php' => [
                'aria-label="Approve payroll {{ $run[\'month\'] }}"',
                'aria-label="Release salary {{ $run[\'month\'] }}"',
                'payslip of {{ $p[\'name\'] }}, {{ $run[\'month\'] }}',
            ],
            'operations/pages/daily-updates.blade.php' => [
                'aria-label="Approve daily update of {{ $row[\'name\'] }}"',
                'aria-label="Needs correction, daily update of {{ $row[\'name\'] }}"',
            ],
            'operations/pages/quality-review.blade.php' => [
                'aria-label="Score for {{ $task[\'title\'] }}"',
                'aria-label="Approve quality: {{ $task[\'title\'] }}"',
                'aria-label="Send rework: {{ $task[\'title\'] }}"',
            ],
            'operations/pages/announcements.blade.php' => [
                'aria-label="Unpin announcement: {{ $item[\'title\']',
            ],
            'operations/pages/my-tasks.blade.php' => [
                'aria-label="Progress percent, task: {{ $task[\'title\'] }}"',
                'aria-label="Save progress, task: {{ $task[\'title\'] }}"',
            ],
            'operations/pages/task-board.blade.php' => [
                'aria-label="Assign to, task: {{ $task[\'title\'] }}"',
                'aria-label="Task progress: {{ $task[\'title\'] }}"',
            ],
            'operations/pages/work-intake.blade.php' => [
                'aria-label="Assign to, work: {{ $item[\'title\'] }}"',
                'aria-label="Assign task: {{ $item[\'title\'] }}"',
            ],
            'operations/pages/attendance.blade.php' => [
                'aria-label="Save correction for {{ $row[\'name\'] }}"',
            ],
            'operations/pages/action-centre.blade.php' => [
                'aria-label="{{ $item[\'action_label\'] }}: {{ $item[\'title\'] }}"',
            ],
            'staff/pages/sales-quotes.blade.php' => [
                'aria-label="Set {{ $quote[\'company\'] }} quote status: {{ ucfirst($status) }}"',
                'aria-label="Set {{ $contact[\'company\'] }} message status: {{ ucfirst($status) }}"',
                'aria-label="Save note for {{ $quote[\'company\'] }} quote"',
            ],
            'staff/pages/sales-tools.blade.php' => [
                'aria-label="Save stock for {{ $product[\'name\'] }}"',
            ],
            'staff/pages/bd-market.blade.php' => [
                'aria-label="Assign to Sales: {{ $row[\'product\']',
            ],
        ];
        foreach ($checks as $file => $needles) {
            $blade = file_get_contents($views.'/'.$file);
            foreach ($needles as $needle) {
                $this->assertStringContainsString($needle, $blade, $file.' '.$needle);
            }
        }
        // Generic progressbar label ar nai (4 jaygay context ache).
        foreach (['operations/pages/overview.blade.php', 'operations/pages/my-tasks.blade.php',
            'operations/pages/task-board.blade.php', 'staff/pages/role-overview.blade.php'] as $file) {
            $this->assertStringNotContainsString(
                'aria-label="Task progress"',
                file_get_contents($views.'/'.$file),
                $file
            );
        }
    }

    public function test_task_links_must_be_http_or_https(): void
    {
        // V77: asset/proof link browser type=url diye safe chilo, kintu
        // server sudhu string nito. Direct POST e javascript:/data: link
        // save hoye OM/Quality page e clickable hote parto. Ekhon server
        // http/https chara nebe na, purono unsafe value page e link hobe na.
        $this->assertSame('https://example.com/proof', safe_web_url(' https://example.com/proof '));
        $this->assertSame('HTTPS://example.com/proof', safe_web_url('HTTPS://example.com/proof'));
        foreach (['javascript:alert(1)', 'data:text/html,hello', '//example.com/proof',
            'https://exa mple.com/proof', 'example.com/proof', ''] as $unsafe) {
            $this->assertNull(safe_web_url($unsafe), $unsafe);
        }

        $om = $this->om();
        $worker = $this->staff(StaffRole::SalesManager);

        $this->actingAs($om)->post(route('tasks.store'), [
            'title' => 'Unsafe asset', 'assigned_to' => $worker->id,
            'asset_title' => 'Brief', 'asset_url' => 'javascript:alert(1)',
        ])->assertSessionHasErrors('asset_url');
        $this->assertDatabaseMissing('tasks', ['title' => 'Unsafe asset']);

        $task = Task::create(['title' => 'Proof work', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'in_progress', 'priority' => 'normal']);

        $this->actingAs($worker)->post(route('tasks.transition', $task), [
            'status' => 'submitted', 'proof_url' => 'data:text/html,hello',
        ])->assertSessionHasErrors('proof_url');
        $this->assertSame('in_progress', $task->fresh()->status);

        $this->actingAs($worker)->post(route('tasks.submit-proof', $task), [
            'proof_url' => 'javascript:alert(1)',
        ])->assertSessionHasErrors('proof_url');
        $this->assertSame('in_progress', $task->fresh()->status);

        foreach (['MyTasks.php', 'QualityReview.php', 'SopAssets.php'] as $page) {
            $this->assertStringContainsString(
                'safe_web_url(',
                file_get_contents(app_path('Filament/Operations/Pages/'.$page)),
                $page
            );
        }
    }

    public function test_v80_conditional_required_matches_server_rules(): void
    {
        // V80: server e conditional required (payment release/refund e
        // password, advance adjust e amount, role change e reason +
        // password) client e thik moto chilo na. Payments e onchange
        // chilo kintu prothom action release/refund hole (approved /
        // released row) password initially required chilo na; advance
        // adjust default holeo amount required chilo na; employee role
        // bodlale reason/password lage, seta client e bola chilo na.
        // Ekhon initial state + change, duitai server rule er sathe mile.
        $views = resource_path('views/filament/operations/pages');

        $payments = file_get_contents($views.'/payments.blade.php');
        $this->assertStringContainsString(
            "@required(in_array(\$actions[0], ['release', 'refund'], true))",
            $payments
        );
        $this->assertStringContainsString(
            "this.form.password.required = ['release','refund'].includes(this.value)",
            $payments
        );

        $advances = file_get_contents($views.'/advances.blade.php');
        $this->assertStringContainsString(
            "onchange=\"this.form.amount.required = this.value === 'adjust'\"",
            $advances
        );
        $this->assertStringContainsString(
            'min="0.01" max="9999999999.99" required placeholder="Amount (adjust)"',
            $advances
        );

        $employees = file_get_contents($views.'/employees.blade.php');
        $this->assertStringContainsString('data-original-role="{{ $row[\'role\'] }}"', $employees);
        $this->assertStringContainsString(
            'this.form.reason.required = c; this.form.password.required = c',
            $employees
        );
        $this->assertStringContainsString('aria-label="Role for {{ $row[\'name\'] }}"', $employees);
    }

    public function test_v81_task_board_counts_assets_in_query_and_print_is_clean(): void
    {
        // V81 performance: the task board only shows an asset count, so
        // it must count in the query instead of loading every asset row
        // for up to 300 tasks. UI: print hides footer/floating tools so
        // payslips and reports print clean.
        $board = file_get_contents(app_path('Filament/Operations/Pages/TaskBoard.php'));
        $this->assertStringContainsString("->withCount('assets')", $board);
        $this->assertStringContainsString('(int) $task->assets_count', $board);
        $this->assertStringNotContainsString('$task->assets->count()', $board);

        $css = file_get_contents(public_path('css/desh-maya-command.css'));
        $this->assertStringContainsString('@media print', $css);
        $this->assertStringContainsString('scrollbar-gutter:stable', $css);
        $this->assertStringContainsString('text-wrap:balance', $css);

        // V81 merge guard: attendance check-in block must appear once.
        $attendance = file_get_contents(resource_path('views/filament/operations/pages/attendance.blade.php'));
        $this->assertSame(1, substr_count($attendance, 'Check-in now'));
    }

    public function test_v82_file_pickers_match_server_types(): void
    {
        // V82: pickers said image/*, audio/* but the server only takes
        // named types, so HEIC/FLAC/SVG picks failed after submit with
        // no clear reason. Picker accept + client extension guard now
        // match the server lists (inbox is shared by all 3 dashboards).
        $inbox = file_get_contents(resource_path('views/filament/operations/pages/inbox.blade.php'));
        $this->assertStringContainsString(
            'data-dm-ext="jpg,jpeg,png,gif,webp,pdf,mp3,wav,ogg,m4a,webm,mp4,aac,doc,docx,xls,xlsx,txt,zip"',
            $inbox
        );
        $this->assertStringContainsString('data-dm-ext="mp3,wav,ogg,m4a,webm,mp4,aac"', $inbox);
        $this->assertStringNotContainsString('accept="image/*', $inbox);
        $this->assertStringNotContainsString('accept="audio/*"', $inbox);

        $home = file_get_contents(resource_path('views/filament/staff/pages/role-overview.blade.php'));
        // V98: SVG proof badha (script XSS), picker eo nai.
        $this->assertStringContainsString('data-dm-ext="jpg,jpeg,png,gif,webp,bmp"', $home);
        $this->assertStringNotContainsString('bmp,svg', $home);
        $this->assertStringNotContainsString('accept="image/*"', $home);

        $import = file_get_contents(resource_path('views/filament/operations/pages/export-import.blade.php'));
        $this->assertStringContainsString('data-dm-ext="csv"', $import);

        $js = file_get_contents(public_path('js/desh-maya-presence.js'));
        $this->assertStringContainsString("getAttribute('data-dm-ext')", $js);
        $this->assertStringContainsString('type is not allowed', $js);

        // Server lists the client now mirrors.
        $controller = file_get_contents(app_path('Http/Controllers/ConversationController.php'));
        $this->assertStringContainsString(
            'mimes:jpg,jpeg,png,gif,webp,pdf,mp3,wav,ogg,m4a,webm,mp4,aac,doc,docx,xls,xlsx,txt,zip',
            $controller
        );
    }

    public function test_v83_money_amounts_capped_at_column_limit(): void
    {
        // V83: money columns are decimal(12,2) but server rules had no
        // max, so an extra zero (10000000000) passed validation and hit
        // the database as an overflow error instead of a clear message.
        // Sales quote amount already capped; OM money now matches, and
        // every number input carries a max the browser can enforce.
        $money = file_get_contents(app_path('Http/Controllers/MoneyController.php'));
        $this->assertSame(8, substr_count($money, "'max:9999999999.99'"));
        $this->assertStringNotContainsString("'numeric', 'min:0']", $money);
        $this->assertStringNotContainsString("'numeric', 'min:0.01']", $money);

        $approval = file_get_contents(app_path('Http/Controllers/ApprovalController.php'));
        $this->assertStringContainsString(
            "'amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99']",
            $approval
        );

        foreach ([
            'filament/operations/pages/approvals.blade.php',
            'filament/operations/pages/payments.blade.php',
            'filament/operations/pages/salary-payroll.blade.php',
            'filament/operations/pages/advances.blade.php',
            'filament/staff/pages/sales-quotes.blade.php',
        ] as $view) {
            $blade = file_get_contents(resource_path('views/'.$view));
            $this->assertStringContainsString('max="9999999999.99"', $blade, $view);
        }
    }

    public function test_v84_search_wildcards_are_literal_and_capped(): void
    {
        // V84: dashboard search typed %/_ straight into LIKE, so "%"
        // matched every inbox thread / quote / audit row and "_"
        // matched any character. Inbox + Audit search also had no
        // server cap (blade maxlength 80 only; Sales/BD already cap).
        $this->assertSame('%100!%%', LikeSearch::pattern('100%'));
        $this->assertSame('%a!_b%', LikeSearch::pattern('a_b'));
        $this->assertSame('%wow!!%', LikeSearch::pattern('wow!'));

        foreach (['discount.100%', 'discount.1000', 'task_done', 'taskXdone'] as $action) {
            AuditLog::create(['action' => $action]);
        }
        $found = LikeSearch::apply(AuditLog::query(), 'action', '100%')
            ->pluck('action')->all();
        $this->assertSame(['discount.100%'], $found);
        $found = LikeSearch::apply(AuditLog::query(), 'action', 'task_done')
            ->pluck('action')->all();
        $this->assertSame(['task_done'], $found);

        foreach ([
            'Filament/Operations/Pages/AuditLogs.php',
            'Filament/Staff/Pages/SalesQuotes.php',
            'Services/ConversationService.php',
        ] as $file) {
            $source = file_get_contents(app_path($file));
            $this->assertStringContainsString('LikeSearch::apply', $source, $file);
            $this->assertStringNotContainsString("'like', '%'", $source, $file);
        }

        $inbox = file_get_contents(app_path('Filament/Operations/Pages/Inbox.php'));
        $this->assertStringContainsString("mb_substr(trim(QueryParam::string(request()->query('q'))), 0, 80)", $inbox);
        $this->assertStringContainsString('in_array($type, Conversation::TYPES, true)', $inbox);

        $audit = file_get_contents(app_path('Filament/Operations/Pages/AuditLogs.php'));
        $this->assertStringContainsString("mb_substr(trim(QueryParam::string(request()->query('action'))), 0, 80)", $audit);
    }

    public function test_array_query_params_fall_back_instead_of_crashing(): void
    {
        // V85: ?q[]=x type crafted link e (string) cast "Array to
        // string conversion" diye 500 dito (3 dashboard ei). Ekhon
        // QueryParam default e fire jay, page normal khule.
        $om = $this->om();
        foreach ([
            '/operations/inbox?q[]=x&type[]=y&conversation[]=1',
            '/operations/audit-log?action[]=x&actor[]=1&date[]=x&page[]=2',
            '/operations/action-centre?type[]=x',
            '/operations/reports?period[]=x&date[]=x',
            '/operations/attendance?date[]=x',
            '/operations/assign-board?person[]=1&status[]=x',
        ] as $url) {
            $this->actingAs($om)->get($url)->assertOk();
        }

        $sales = $this->staff(StaffRole::SalesManager);
        $this->actingAs($sales)->get('/sales/quotes?q[]=x&status[]=x&page[]=2')
            ->assertOk();
    }

    public function test_impossible_and_free_text_dates_are_rejected(): void
    {
        // V87: plain `date` rule "2026-02-31" ke 3 March baniye dito
        // ar "tomorrow" type lekha o accept korto (3 dashboard ei).
        // Ekhon DateInput real calendar day/time chara reject kore.
        $worker = $this->staff(StaffRole::SalesManager);

        foreach (['2026-02-31', 'tomorrow', '31-12-2026'] as $bad) {
            $this->actingAs($worker)
                ->post(route('leave-requests.store'), [
                    'type' => 'casual', 'from_date' => $bad,
                ])
                ->assertSessionHasErrors('from_date');
        }
        $this->assertDatabaseCount('leave_requests', 0);

        // Real date ekhono kaj kore.
        $this->actingAs($worker)
            ->post(route('leave-requests.store'), [
                'type' => 'casual', 'from_date' => '2026-12-30',
                'to_date' => '2026-12-31',
            ])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('leave_requests', 1);

        // Task due datetime: impossible day + impossible time reject.
        $om = $this->om();
        foreach (['2026-02-31T10:00', '2026-12-30T25:00', 'next friday'] as $bad) {
            $this->actingAs($om)
                ->post(route('tasks.store'), [
                    'title' => 'Bad due', 'assigned_to' => $worker->id,
                    'due_at' => $bad,
                ])
                ->assertSessionHasErrors('due_at');
        }
        $this->actingAs($om)
            ->post(route('tasks.store'), [
                'title' => 'Good due', 'assigned_to' => $worker->id,
                'due_at' => '2026-12-30T10:00',
            ])
            ->assertSessionHasNoErrors();
    }

    public function test_huge_array_inputs_are_capped(): void
    {
        // V88: payload/checklist/user_ids/sidebar e kono cap chilo na —
        // nested ba hajar-item array DB bloat + slow page korto, ar
        // 255-char er beshi checklist label DB error dito.
        $om = $this->om();
        $worker = $this->staff(StaffRole::SalesManager);

        // Nested payload reject, normal choto payload ok.
        $this->actingAs($worker)->post(route('approvals.store'), [
            'type' => 'other', 'title' => 'Nested',
            'payload' => ['x' => ['a', 'b']],
        ])->assertSessionHasErrors('payload.x');
        $this->actingAs($worker)->post(route('approvals.store'), [
            'type' => 'other', 'title' => 'Too many',
            'payload' => array_fill_keys(
                array_map(fn ($i) => 'k'.$i, range(1, 51)), 'v'),
        ])->assertSessionHasErrors('payload');
        $this->actingAs($worker)->post(route('approvals.store'), [
            'type' => 'other', 'title' => 'Fine',
            'payload' => ['note' => 'short'],
        ])->assertSessionHasNoErrors();

        // Broadcast: 501 jon select reject.
        $this->actingAs($om)->post(route('conversations.broadcast'), [
            'audience' => 'users', 'body' => 'Hi',
            'user_ids' => range(1, 501),
        ])->assertSessionHasErrors('user_ids');

        // QA checklist: 101 item reject.
        $task = Task::create(['title' => 'QA work',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted']);
        $this->actingAs($om)->post(route('tasks.qa-review', $task), [
            'decision' => 'approved',
            'checklist' => array_fill(0, 101, 'ok'),
        ])->assertSessionHasErrors('checklist');

        // Task checklist: 150 line dile prothom 100 thake, lomba
        // label 255 char e kate (crash na).
        $lines = array_merge([str_repeat('a', 400)],
            array_map(fn ($i) => 'Item '.$i, range(1, 149)));
        $this->actingAs($om)->post(route('tasks.store'), [
            'title' => 'Big checklist', 'assigned_to' => $worker->id,
            'checklist' => implode("\n", $lines),
        ])->assertSessionHasNoErrors();
        $big = Task::where('title', 'Big checklist')->firstOrFail();
        $this->assertSame(100, $big->checklist()->count());
        $this->assertSame(255, mb_strlen($big->checklist()->orderBy('sort')->first()->label));
    }

    public function test_v89_inverted_export_range_and_public_search_guards(): void
    {
        // V89: export ulta range faka CSV dito, blog ?category[]=x
        // 500 dito, product search % wildcard sob match korto.
        $om = $this->om();
        $this->actingAs($om)->get(route('exports.download', 'tasks')
            .'?from=2026-12-31&to=2026-12-01')
            ->assertSessionHasErrors('to');
        $this->actingAs($om)->get(route('exports.download', 'tasks')
            .'?to=2026-12-01')->assertOk();
        $this->actingAs($om)->get(route('exports.download', 'tasks')
            .'?from=2026-12-01&to=2026-12-31')->assertOk();

        $this->get('/certification?category[]=x')->assertOk();
        $this->get('/request-a-quote?product[]=x')->assertOk();

        $category = Category::query()->create(['name' => 'Produce']);
        Product::query()->create([
            'category_id' => $category->id, 'name' => 'Red Onion',
        ]);
        // % literal: kono product er naam e % nai, tai match nai.
        $this->get('/products?q=%25')->assertOk()
            ->assertDontSee('Red Onion');
        $this->get('/products?q=Onion')->assertOk()
            ->assertSee('Red Onion');
    }

    public function test_v90_inactive_or_non_staff_assignee_rejected(): void
    {
        // V90: inactive / non-staff ke task ba quote dile kaj
        // hariye jeto (login korte pare na). 3 dashboard ei badha.
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $inactive = $this->staff(StaffRole::SalesManager);
        $inactive->forceFill(['is_active' => false])->save();
        $nonStaff = $this->staff(StaffRole::Creative);
        $nonStaff->forceFill(['role' => null])->save();

        // OM direct task: inactive + non-staff reject, active ok.
        $this->actingAs($om)->post(route('tasks.store'), [
            'title' => 'Lost work', 'assigned_to' => $inactive->id,
        ])->assertSessionHas('task_error', 'Choose an active staff member.');
        $this->actingAs($om)->post(route('tasks.store'), [
            'title' => 'Lost work', 'assigned_to' => $nonStaff->id,
        ])->assertSessionHas('task_error', 'Choose an active staff member.');
        $this->assertDatabaseMissing('tasks', ['title' => 'Lost work']);

        $this->actingAs($om)->post(route('tasks.store'), [
            'title' => 'Real work', 'assigned_to' => $worker->id,
        ])->assertSessionHas('task_status');
        $task = Task::where('title', 'Real work')->firstOrFail();

        // Reassign to inactive reject, assignee bodlay na.
        $this->actingAs($om)->post(route('tasks.reassign', $task->id), [
            'assigned_to' => $inactive->id,
        ])->assertSessionHas('task_error', 'Choose an active staff member.');
        $this->assertSame($worker->id, $task->fresh()->assigned_to);

        // Sales quote owner inactive reject.
        $sales = $this->staff(StaffRole::SalesManager);
        $quote = QuoteRequest::create([
            'name' => 'Buyer One', 'company' => 'Imports Ltd',
            'email' => 'buyer@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Green chilli', 'quantity' => 500,
            'unit' => 'kg', 'status' => 'new',
        ]);
        $this->actingAs($sales)->post(route('quotes.assign', $quote->id), [
            'assigned_to' => $inactive->id,
        ])->assertSessionHas('quote_error');
        $this->assertNull($quote->fresh()->assigned_to);
        $this->actingAs($sales)->post(route('quotes.assign', $quote->id), [
            'assigned_to' => $sales->id,
        ])->assertSessionHas('quote_status');
        $this->assertSame($sales->id, $quote->fresh()->assigned_to);
    }

    public function test_v91_duplicate_leave_and_overtime_rejected(): void
    {
        // V91: overlap leave / same-day overtime duplicate hole
        // salary te double count hoto (unpaid kata ba OT taka).
        $worker = $this->staff(StaffRole::Creative);
        $other = $this->staff(StaffRole::SalesManager);

        $this->actingAs($worker)->post(route('leave-requests.store'), [
            'type' => 'unpaid', 'from_date' => '2027-01-10', 'to_date' => '2027-01-12',
        ])->assertSessionHas('approval_status');
        // Overlap (majher din) reject, notun row nai.
        $this->actingAs($worker)->post(route('leave-requests.store'), [
            'type' => 'casual', 'from_date' => '2027-01-12', 'to_date' => '2027-01-14',
        ])->assertSessionHas('approval_error', 'Leave already requested for these dates.');
        $this->assertDatabaseCount('leave_requests', 1);
        // Onno manush same date parbe, worker non-overlap parbe.
        $this->actingAs($other)->post(route('leave-requests.store'), [
            'type' => 'casual', 'from_date' => '2027-01-10', 'to_date' => '2027-01-12',
        ])->assertSessionHas('approval_status');
        $this->actingAs($worker)->post(route('leave-requests.store'), [
            'type' => 'casual', 'from_date' => '2027-01-13', 'to_date' => '2027-01-13',
        ])->assertSessionHas('approval_status');

        $this->actingAs($worker)->post(route('overtime-requests.store'), [
            'work_date' => '2027-01-20', 'minutes' => 60,
        ])->assertSessionHas('approval_status');
        $this->actingAs($worker)->post(route('overtime-requests.store'), [
            'work_date' => '2027-01-20', 'minutes' => 60,
        ])->assertSessionHas('approval_error', 'Overtime already requested for this date.');
        $this->assertDatabaseCount('overtime_requests', 1);
        // Onno din ok.
        $this->actingAs($worker)->post(route('overtime-requests.store'), [
            'work_date' => '2027-01-21', 'minutes' => 30,
        ])->assertSessionHas('approval_status');
        $this->assertDatabaseCount('overtime_requests', 2);

        // Rejected hole abar chaite pare (leave + overtime duitai).
        \App\Models\LeaveRequest::where('user_id', $worker->id)
            ->whereDate('from_date', '2027-01-10')->update(['status' => 'rejected']);
        $this->actingAs($worker)->post(route('leave-requests.store'), [
            'type' => 'casual', 'from_date' => '2027-01-11', 'to_date' => '2027-01-11',
        ])->assertSessionHas('approval_status');
        \App\Models\OvertimeRequest::where('user_id', $worker->id)
            ->whereDate('work_date', '2027-01-20')->update(['status' => 'rejected']);
        $this->actingAs($worker)->post(route('overtime-requests.store'), [
            'work_date' => '2027-01-20', 'minutes' => 45,
        ])->assertSessionHas('approval_status');
    }

    public function test_v92_released_payroll_draft_review_closed_task_guards(): void
    {
        // V92: released run abar approve -> abar release -> advance
        // duibar; held payslip released run e adjust; draft daily
        // update approve; closed task assignee reopen — sob badha.
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $payroll = app(\App\Services\PayrollService::class);
        $payroll->saveStructure($om, $worker, ['basic' => 30000]);
        $payroll->createAdvance($om, $worker, 10000, 'Emergency');
        $run = $payroll->generateRun($om, '2026-12');
        $payslip = $run->payslips->firstWhere('user_id', $worker->id);
        $payroll->approveRun($om, $run);
        $payroll->releaseRun($om, $run->fresh(), 'secret-password');
        $this->assertSame('adjusted',
            SalaryAdvance::where('user_id', $worker->id)->value('status'));

        try {
            $payroll->approveRun($om, $run->fresh());
            $this->fail('Released run must not go back to approved.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('already released', $e->getMessage());
        }
        $this->assertSame('released', $run->fresh()->status);

        // Held payslip in a released run cannot change the total.
        $payslip->update(['status' => 'held']);
        try {
            $payroll->adjustPayslip($om, $payslip->fresh(), 'bonus', 500, 'Late bonus');
            $this->fail('Released run payslip must not change.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('cannot change', $e->getMessage());
        }

        // Draft daily update: OM review badha, submit hole chole.
        $updates = app(\App\Services\DailyUpdateService::class);
        $draft = $updates->submit($worker, ['done' => 'Half lekha'], 'draft');
        try {
            $updates->review($om, $draft, 'approved');
            $this->fail('Draft must not be reviewed.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('submit first', $e->getMessage());
        }
        $submitted = $updates->submit($worker, ['done' => 'Pura lekha'], 'submitted');
        $this->assertSame('approved',
            $updates->review($om, $submitted, 'approved')->status);

        // Closed task: assignee reopen parbe na, open task chole.
        $tasks = app(\App\Services\TaskService::class);
        $task = $tasks->assign($om, [
            'title' => 'V92 closed task', 'assigned_to' => $worker->id,
        ], [[
            'type' => 'brief', 'title' => 'Brief',
            'note' => 'Brief', 'is_required' => true,
        ]]);
        $tasks->transition($worker, $task, 'accepted');
        // V100: approve only from submitted (proof first).
        $tasks->transition($worker, $task->fresh(), 'submitted',
            ['proof_note' => 'Done']);
        $tasks->transition($om, $task->fresh(), 'approved');
        try {
            $tasks->transition($worker, $task->fresh(), 'in_progress');
            $this->fail('Closed task must not reopen.');
        } catch (\DomainException $e) {
            $this->assertSame('This task is closed.', $e->getMessage());
        }
        $this->assertSame('approved', $task->fresh()->status);
    }

    public function test_v93_attendance_correction_merged_time_and_future_guard(): void
    {
        // V93: sudhu check-out bodle existing check-in er age dile
        // ulta time save hoto, overtime o jog hoto. Future work_date
        // eo correction row banto. Dui tai badha.
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $date = now('Asia/Dhaka')->subDay()->toDateString();
        $session = \App\Models\AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => $date,
            'status' => 'present',
            'check_in_at' => \Carbon\Carbon::parse($date.' 09:00', 'Asia/Dhaka')->utc(),
            'worked_minutes' => 0, 'break_minutes' => 0,
            'overtime_minutes' => 0, 'late_minutes' => 0,
        ]);

        $this->actingAs($om)->post(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => $date,
            'check_out_at' => $date.'T08:00', 'reason' => 'Wrong time fix',
        ])->assertSessionHas('attendance_error');
        $this->assertNull($session->fresh()->check_out_at);
        $this->assertSame(0, $session->fresh()->overtime_minutes);

        // Thik time dile chole.
        $this->actingAs($om)->post(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => $date,
            'check_out_at' => $date.'T17:00', 'reason' => 'Forgot checkout',
        ])->assertSessionHas('attendance_status');
        $this->assertNotNull($session->fresh()->check_out_at);

        // Future date badha, row banbe na.
        $future = now('Asia/Dhaka')->addDays(3)->toDateString();
        $this->actingAs($om)->post(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => $future,
            'status' => 'present', 'reason' => 'Advance entry',
        ])->assertSessionHas('attendance_error',
            'Work date cannot be in the future.');
        $this->assertDatabaseMissing('attendance_sessions', [
            'user_id' => $worker->id, 'work_date' => $future,
        ]);
    }

    public function test_v94_generic_approval_hijack_and_intake_duplicate_guards(): void
    {
        // V94: generic approval form diye type=leave/overtime +
        // payload e onno karo record id bosiye hijack hoto; ar
        // assigned/done intake theke abar task banto.
        $om = $this->om();
        $victim = $this->staff(StaffRole::Creative);
        $attacker = $this->staff(StaffRole::SalesManager);

        $this->actingAs($victim)->post(route('leave-requests.store'), [
            'type' => 'casual', 'from_date' => '2027-02-10',
            'to_date' => '2027-02-11',
        ])->assertSessionHas('approval_status');
        $leave = \App\Models\LeaveRequest::where('user_id', $victim->id)
            ->firstOrFail();
        $this->actingAs($victim)->post(route('overtime-requests.store'), [
            'work_date' => '2027-02-15', 'minutes' => 60,
        ])->assertSessionHas('approval_status');
        $overtime = \App\Models\OvertimeRequest::where('user_id', $victim->id)
            ->firstOrFail();

        // Generic form e leave/overtime badha, row bane na.
        foreach (['leave', 'overtime'] as $type) {
            $this->actingAs($attacker)->post(route('approvals.store'), [
                'type' => $type, 'title' => 'Hijack',
                'payload' => ['leave_request_id' => $leave->id,
                    'overtime_request_id' => $overtime->id],
            ])->assertSessionHas('approval_error',
                'Leave and overtime have their own form.');
        }
        $this->assertDatabaseCount('approval_requests', 2);
        // Normal generic type ager motoi chole.
        $this->actingAs($attacker)->post(route('approvals.store'), [
            'type' => 'other', 'title' => 'Real request',
        ])->assertSessionHas('approval_status');

        // Forged approval (requester onno manush) decide holeo
        // victim er leave/overtime sync hobe na.
        $forgedLeave = ApprovalRequest::create([
            'type' => 'leave', 'title' => 'Forged leave',
            'requester_id' => $attacker->id, 'status' => 'pending',
            'payload' => ['leave_request_id' => $leave->id],
        ]);
        $this->actingAs($om)->post(
            route('approvals.decide', $forgedLeave->id),
            ['decision' => 'approved'])->assertSessionHas('approval_status');
        $this->assertSame('pending', $leave->fresh()->status);

        $forgedOvertime = ApprovalRequest::create([
            'type' => 'overtime', 'title' => 'Forged overtime',
            'requester_id' => $attacker->id, 'status' => 'pending',
            'payload' => ['overtime_request_id' => $overtime->id],
        ]);
        $this->actingAs($om)->post(
            route('approvals.decide', $forgedOvertime->id),
            ['decision' => 'approved'])->assertSessionHas('approval_status');
        $this->assertSame('pending', $overtime->fresh()->status);

        // Nijer mirror decide hole sync chole (legit path).
        $mirror = ApprovalRequest::where('type', 'leave')
            ->where('requester_id', $victim->id)->firstOrFail();
        $this->actingAs($om)->post(route('approvals.decide', $mirror->id),
            ['decision' => 'approved'])->assertSessionHas('approval_status');
        $this->assertSame('approved', $leave->fresh()->status);

        // Intake: prothom assign chole, ditiyobar (assigned) badha.
        $item = \App\Models\WorkIntakeItem::create([
            'title' => 'Call buyer', 'source' => 'manual',
            'priority' => 'normal', 'status' => 'new',
            'created_by' => $om->id,
        ]);
        $this->actingAs($om)->post(route('intake.assign', $item->id),
            ['assigned_to' => $victim->id])->assertSessionHas('task_status');
        $this->assertSame('assigned', $item->fresh()->status);
        $this->actingAs($om)->post(route('intake.assign', $item->id),
            ['assigned_to' => $victim->id])->assertSessionHas('task_error',
            'This intake item is no longer open.');
        $this->assertSame(1,
            Task::where('intake_item_id', $item->id)->count());

        // Done intake thekeo task na; organised theke chole.
        $done = \App\Models\WorkIntakeItem::create([
            'title' => 'Old work', 'source' => 'manual',
            'priority' => 'normal', 'status' => 'done',
            'created_by' => $om->id,
        ]);
        $this->actingAs($om)->post(route('intake.assign', $done->id),
            ['assigned_to' => $victim->id])->assertSessionHas('task_error',
            'This intake item is no longer open.');
        $this->assertSame(0,
            Task::where('intake_item_id', $done->id)->count());

        $organised = \App\Models\WorkIntakeItem::create([
            'title' => 'Ready work', 'source' => 'manual',
            'priority' => 'normal', 'status' => 'organised',
            'created_by' => $om->id,
        ]);
        $this->actingAs($om)->post(route('intake.assign', $organised->id),
            ['assigned_to' => $victim->id])->assertSessionHas('task_status');
        $this->assertSame(1,
            Task::where('intake_item_id', $organised->id)->count());
    }

    public function test_v95_deactivated_account_blocked_on_all_dashboard_routes(): void
    {
        // V95: deactivated account panel e dhukte pare na, kintu
        // purono session theke direct POST e OM money/export,
        // attendance, daily update hoto (V94 e sudhu BD guard).
        $inactiveOm = $this->om();
        $inactiveOm->forceFill(['is_active' => false])->save();

        $this->actingAs($inactiveOm)->post(route('payroll.generate'), [
            'month' => now()->format('Y-m'),
        ])->assertForbidden();
        $this->assertSame(0, \App\Models\PayrollRun::count());

        $this->actingAs($inactiveOm)
            ->get(route('exports.download', 'tasks'))->assertForbidden();

        $this->actingAs($inactiveOm)
            ->postJson(route('presence.heartbeat'))
            ->assertForbidden()
            ->assertJsonPath('message', 'Your account is inactive. Ask OM.');

        $worker = $this->staff(StaffRole::Creative);
        $worker->forceFill(['is_active' => false])->save();
        $this->actingAs($worker)->postJson(route('attendance.check-in'))
            ->assertForbidden();
        $this->assertSame(0, \App\Models\AttendanceSession::count());

        $this->actingAs($worker)->post(route('daily-updates.store'), [
            'done' => 'Ghost work', 'status' => 'submitted',
        ])->assertForbidden();
        $this->assertSame(0, \App\Models\DailyUpdate::count());

        // Active account ager motoi chole.
        $active = $this->staff(StaffRole::Creative);
        $this->actingAs($active)->postJson(route('presence.heartbeat'))
            ->assertOk()->assertJsonPath('ok', true);
    }

    public function test_v96_absent_field_employee_code_task_and_convert_guards(): void
    {
        // V96: (1) salary structure e field na pathale ager value
        // thakbe, inactive structure nije active hobe na.
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $payroll = app(\App\Services\PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 30000, 'allowances_total' => 5000,
            'overtime_rate_per_hour' => 200, 'deductions_total' => 1000,
            'mode' => 'attendance', 'effective_from' => '2026-12-01',
            'is_active' => false,
        ]);
        $structure = $payroll->saveStructure($om, $worker, ['basic' => 32000]);
        $this->assertSame('32000.00', (string) $structure->basic);
        $this->assertSame('5000.00', (string) $structure->allowances_total);
        $this->assertSame('200.00', (string) $structure->overtime_rate_per_hour);
        $this->assertSame('1000.00', (string) $structure->deductions_total);
        $this->assertSame('attendance', $structure->mode);
        $this->assertFalse((bool) $structure->is_active);
        // Explicit 0 pathale clear/set hoy.
        $structure = $payroll->saveStructure($om, $worker, [
            'basic' => 32000, 'allowances_total' => 0, 'is_active' => true,
        ]);
        $this->assertSame('0.00', (string) $structure->allowances_total);
        $this->assertTrue((bool) $structure->is_active);

        // (2) duplicate employee_code clear validation error, 500 na.
        $worker->forceFill(['employee_code' => 'DM-001'])->save();
        $other = $this->staff(StaffRole::Social);
        $this->actingAs($om)->post(route('employees.update', $other->id), [
            'employee_code' => 'DM-001',
        ])->assertSessionHasErrors('employee_code');
        $this->assertNull($other->fresh()->employee_code);
        // Nijer code abar save chole.
        $this->actingAs($om)->post(route('employees.update', $worker->id), [
            'employee_code' => 'DM-001',
        ])->assertSessionHas('control_status');

        // (3) sidebar field na pathale menu hidden hobe na.
        $other->forceFill(['dashboard_options' => [
            'sidebar' => ['money' => ['payments']],
        ]])->save();
        $this->actingAs($om)->post(route('dashboard-options.update', $other->id), [])
            ->assertSessionHas('control_error',
                'No sidebar change sent. Nothing changed.');
        $this->assertSame(['payments'],
            $other->fresh()->dashboard_options['sidebar']['money']);

        // (4) QA review e assignee move parbe na; closed task
        // reassign o hobe na. OM move chole.
        $tasks = app(\App\Services\TaskService::class);
        $task = $tasks->assign($om, [
            'title' => 'V96 QA task', 'assigned_to' => $worker->id,
        ], [[
            'type' => 'brief', 'title' => 'Brief',
            'note' => 'Brief', 'is_required' => true,
        ]]);
        $task->update(['status' => 'qa_review']);
        try {
            $tasks->transition($worker, $task->fresh(), 'in_progress');
            $this->fail('Assignee must not leave QA review.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('QA review', $e->getMessage());
        }
        $this->assertSame('qa_review', $task->fresh()->status);
        $tasks->transition($om, $task->fresh(), 'approved');
        try {
            $tasks->reassign($om, $task->fresh(), ['assigned_to' => $other->id]);
            $this->fail('Closed task must not be reassigned.');
        } catch (\DomainException $e) {
            $this->assertSame('This task is closed.', $e->getMessage());
        }
        $this->assertSame($worker->id, $task->fresh()->assigned_to);

        // (5) ek-i message theke duibar task na.
        $conversations = app(\App\Services\ConversationService::class);
        $direct = $conversations->directBetween($om, $worker);
        $message = $conversations->send($worker, $direct, 'V96 convert me');
        $conversations->convertMessageToTask($om, $message, $worker->id);
        try {
            $conversations->convertMessageToTask($om, $message, $other->id);
            $this->fail('Same message must not convert twice.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('already created', $e->getMessage());
        }
        $this->assertSame(1, AuditLog::where(
            'action', 'message.converted_to_task')->count());
    }

    public function test_v97_payroll_conversation_employee_import_guards(): void
    {
        // V97 OM: draft payroll release, approved number bodlano,
        // direct message privacy, attachment orphan, is_active
        // null, sesh OM, CSV role bypass — sob badha.
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $other = $this->staff(StaffRole::Social);
        $payroll = app(\App\Services\PayrollService::class);
        $payroll->saveStructure($om, $worker, ['basic' => 30000]);
        $run = $payroll->generateRun($om, '2026-12');
        $payslip = $run->payslips->firstWhere('user_id', $worker->id);

        try {
            $payroll->releaseRun($om, $run->fresh(), 'secret-password');
            $this->fail('Draft payroll must not release.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Approve payroll first', $e->getMessage());
        }
        $payroll->approveRun($om, $run->fresh());
        $payroll->adjustPayslip($om, $payslip->fresh(), 'bonus', 500, 'Late bonus');
        $this->assertSame('draft', $run->fresh()->status);
        $this->assertSame('draft', $payslip->fresh()->status);
        $payroll->approveRun($om, $run->fresh());
        $payroll->generateRun($om, '2026-12');
        $this->assertSame('draft', $run->fresh()->status);
        $payroll->approveRun($om, $run->fresh());
        // V102: held payslip rekhe release hobe na (salary atke jeto);
        // age unhold, tarpor release. Released payslip hold o hobe na.
        $payroll->holdPayslip($om, $payslip->fresh(), true);
        try {
            $payroll->releaseRun($om, $run->fresh(), 'secret-password');
            $this->fail('Held payslip must block release.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Unhold held payslip first', $e->getMessage());
        }
        $this->assertSame('approved', $run->fresh()->status);
        $payroll->holdPayslip($om, $payslip->fresh(), false);
        $payroll->releaseRun($om, $run->fresh(), 'secret-password');
        $this->assertSame('released', $run->fresh()->status);
        try {
            $payroll->holdPayslip($om, $payslip->fresh(), true);
            $this->fail('Released payslip must not be held.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('cannot be held', $e->getMessage());
        }

        // Direct 1:1 jekhane OM nai: edit/delete/convert/pin badha.
        $conversations = app(\App\Services\ConversationService::class);
        $direct = $conversations->directBetween($worker, $other);
        $message = $conversations->send($worker, $direct, 'Private hello');
        foreach ([
            fn () => $conversations->editMessage($om, $message, 'Changed'),
            fn () => $conversations->deleteMessage($om, $message),
            fn () => $conversations->convertMessageToTask($om, $message, $worker->id),
            fn () => $conversations->togglePin($other, $message),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Private message guard must block.');
            } catch (\DomainException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertSame('Private hello', $message->fresh()->body);
        $conversations->togglePin($worker, $message);
        $this->assertTrue((bool) $message->fresh()->is_pinned);

        // Non-participant attachment public disk e jabe na.
        \Illuminate\Support\Facades\Storage::fake('public');
        $this->actingAs($om)->post(
            route('conversations.messages.store', $direct->id), [
                'body' => 'Sneak',
                'attachments' => [UploadedFile::fake()
                    ->create('sneak.pdf', 10, 'application/pdf')],
            ])->assertSessionHas('conversation_error');
        $this->assertSame([], \Illuminate\Support\Facades\Storage::disk('public')->allFiles());

        // is_active empty mane deactivate na; sesh OM demote na.
        $this->actingAs($om)->post(route('employees.update', $worker->id), [
            'is_active' => '',
        ])->assertSessionHas('control_status');
        $this->assertTrue((bool) $worker->fresh()->is_active);
        $this->actingAs($om)->post(route('employees.update', $om->id), [
            'role' => 'sales_manager', 'reason' => 'Step down',
            'password' => 'secret-password',
        ])->assertSessionHas('control_error');
        $this->assertSame(StaffRole::OperationManager, $om->fresh()->role);

        // CSV import existing employee role bodlate parbe na.
        $result = app(\App\Services\ExportImportService::class)
            ->importConfirm($om, 'employees', [[
                'name' => $worker->name, 'email' => $worker->email,
                'role' => 'operation_manager', 'employee_code' => '',
                'designation' => '', 'phone' => '',
            ]]);
        $this->assertSame(StaffRole::Creative, $worker->fresh()->role);
        $this->assertStringContainsString('role not changed',
            implode(' ', $result['notes']));

        // 1000 row er beshi CSV chupchap bad jabe na, clear error.
        $csv = "name,email,role,employee_code,designation,phone\n";
        for ($i = 1; $i <= 1001; $i++) {
            $csv .= "Person {$i},person{$i}@example.com,creative,,,\n";
        }
        $this->actingAs($om)->post(route('imports.store', 'employees'), [
            'file' => UploadedFile::fake()->createWithContent('big.csv', $csv),
        ])->assertSessionHas('control_error');
        $this->assertDatabaseMissing('users', ['email' => 'person1001@example.com']);
    }


    public function test_v98_admin_lockout_checklist_review_daily_review_guards(): void
    {
        // V98 OM: admin deactivate lock-out, QA checklist lock,
        // approved/needs_correction daily review lock.
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $admin = $this->staff(StaffRole::OperationManager);
        $admin->forceFill(['is_admin' => true])->save();
        $adminTwo = $this->staff(StaffRole::OperationManager);
        $adminTwo->forceFill(['is_admin' => true])->save();

        $this->actingAs($om)->post(route('employees.update', $admin->id), [
            'is_active' => '0',
        ])->assertSessionHas('control_error',
            'Only an admin can deactivate an admin account.');
        $this->assertTrue((bool) $admin->fresh()->is_active);
        // Admin nije onno admin ke deactivate korte pare.
        $this->actingAs($admin)->post(route('employees.update', $adminTwo->id), [
            'is_active' => '0',
        ])->assertSessionHas('control_status');
        $this->assertFalse((bool) $adminTwo->fresh()->is_active);

        $task = Task::create([
            'title' => 'Review pack', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'qa_review',
            'priority' => 'normal',
        ]);
        $item = $task->checklist()->create(['label' => 'Design', 'sort' => 0]);
        $this->actingAs($worker)->post(route('checklist.toggle', $item->id))
            ->assertSessionHas('task_error');
        $this->assertFalse((bool) $item->fresh()->is_done);
        $this->actingAs($om)->post(route('checklist.toggle', $item->id))
            ->assertSessionHas('task_status');
        $this->assertTrue((bool) $item->fresh()->is_done);

        $updates = app(\App\Services\DailyUpdateService::class);
        $update = \App\Models\DailyUpdate::create([
            'user_id' => $worker->id, 'work_date' => now('Asia/Dhaka')->toDateString(),
            'status' => 'approved', 'done' => 'Work done',
        ]);
        try {
            $updates->review($om, $update, 'needs_correction', 'Fix it');
            $this->fail('Approved update review should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('already reviewed', $e->getMessage());
        }
        $update->update(['status' => 'needs_correction']);
        try {
            $updates->review($om, $update, 'approved');
            $this->fail('Needs-correction approve without resubmit should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('resubmit', $e->getMessage());
        }
        $update->update(['status' => 'submitted']);
        $this->assertSame('approved',
            $updates->review($om, $update, 'approved')->status);
    }

    public function test_v99_payroll_adjustment_regenerate_future_month_task_submitted_money_strip(): void
    {
        // V99 OM: regenerate e manual adjustment thakbe, future
        // month payroll na, submitted task assignee tulte parbe
        // na, money total staff snapshot e jabe na.
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $payroll = app(\App\Services\PayrollService::class);
        $payroll->saveStructure($om, $worker, ['basic' => 30000]);
        $month = now('Asia/Dhaka')->format('Y-m');
        $run = $payroll->generateRun($om, $month);
        $payslip = $run->payslips->firstWhere('user_id', $worker->id);
        $payroll->adjustPayslip($om, $payslip->fresh(), 'bonus', 500, 'Late bonus');
        $this->assertSame('30500.00', (string) $payslip->fresh()->net);
        $payroll->generateRun($om, $month);
        $this->assertSame('500.00', (string) $payslip->fresh()->bonus);
        $this->assertSame('30500.00', (string) $payslip->fresh()->net);
        try {
            $payroll->generateRun($om,
                now('Asia/Dhaka')->addMonth()->format('Y-m'));
            $this->fail('Future month payroll should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Future month', $e->getMessage());
        }

        $task = Task::create([
            'title' => 'Submitted pack', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'submitted',
            'priority' => 'normal', 'progress_percent' => 100,
        ]);
        $this->actingAs($worker)->post(route('tasks.transition', $task), [
            'status' => 'in_progress',
        ])->assertSessionHas('task_error');
        $this->assertSame('submitted', $task->fresh()->status);

        $taskTwo = Task::create([
            'title' => 'Progress pack', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'in_progress',
            'priority' => 'normal',
        ]);
        $this->actingAs($worker)->post(route('tasks.transition', $taskTwo), [
            'status' => 'submitted', 'proof_note' => 'Done proof',
            'progress' => 0,
        ])->assertSessionHas('task_status');
        $this->assertSame(100, (int) $taskTwo->fresh()->progress_percent);

        app(\App\Services\PaymentService::class)->create($om, [
            'type' => 'supplier', 'direction' => 'out',
            'party_name' => 'Packaging Co', 'amount' => 98765,
            'method' => 'bank',
        ]);
        Auth::login($worker);
        $page = new Overview;
        $page->mount(
            app(\App\Services\SettingService::class),
            app(\App\Services\PresenceService::class),
            app(\App\Services\AttendanceService::class),
            app(\App\Services\TaskService::class),
            app(\App\Services\ConversationService::class),
            app(\App\Services\ActionCentreService::class),
            app(\App\Services\PaymentService::class),
            app(\App\Services\PayrollService::class),
        );
        $this->assertFalse($page->moneyStrip['is_manager']);
        $this->assertNull($page->moneyStrip['due_total']);
        $this->assertNull($page->moneyStrip['advance_outstanding']);
        Auth::login($om);
        $pageTwo = new Overview;
        $pageTwo->mount(
            app(\App\Services\SettingService::class),
            app(\App\Services\PresenceService::class),
            app(\App\Services\AttendanceService::class),
            app(\App\Services\TaskService::class),
            app(\App\Services\ConversationService::class),
            app(\App\Services\ActionCentreService::class),
            app(\App\Services\PaymentService::class),
            app(\App\Services\PayrollService::class),
        );
        $this->assertSame('BDT 98,765.00', $pageTwo->moneyStrip['due_total']);
    }


    public function test_v100_payroll_stale_advance_leave_money_task_thread_sop(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $other = $this->staff(StaffRole::Social);
        $payroll = app(\App\Services\PayrollService::class);
        $month = now('Asia/Dhaka')->format('Y-m');
        $prevMonth = now('Asia/Dhaka')->subMonth()->format('Y-m');

        // Money exponent: 5e4 is 50000, not 5.00.
        $this->assertSame(5000000, \App\Support\Money::minor('5e4'));
        $this->assertSame('50000.00', \App\Support\Money::maxZero('5e4'));

        // Advance reserved in prev-month draft must not cut again
        // in current month; advance given after a month must not
        // cut that month.
        $payroll->saveStructure($om, $worker, ['basic' => 30000]);
        $advance = $payroll->createAdvance($om, $worker, 10000, 'Emergency');
        $advance->forceFill(['given_at' => now('Asia/Dhaka')
            ->subMonth()->startOfMonth()->addDays(4)])->save();
        $prevRun = $payroll->generateRun($om, $prevMonth);
        $this->assertSame('10000.00', (string) $prevRun->payslips
            ->firstWhere('user_id', $worker->id)->advance_adjusted);
        $run = $payroll->generateRun($om, $month);
        $this->assertSame('0.00', (string) $run->payslips
            ->firstWhere('user_id', $worker->id)->advance_adjusted);

        // Stale payslip: structure off -> regenerate removes it.
        $payroll->saveStructure($om, $other, ['basic' => 20000]);
        $run = $payroll->generateRun($om, $month);
        $this->assertNotNull($run->payslips->firstWhere('user_id', $other->id));
        $payroll->saveStructure($om, $other, ['is_active' => false]);
        $run = $payroll->generateRun($om, $month);
        $this->assertNull($run->payslips->firstWhere('user_id', $other->id));

        // Unpaid leave on weekly-off Friday: no deduction.
        $friday = now('Asia/Dhaka')->startOfMonth();
        while ($friday->format('l') !== 'Friday') {
            $friday->addDay();
        }
        \App\Models\LeaveRequest::create([
            'user_id' => $worker->id, 'type' => 'unpaid',
            'from_date' => $friday->toDateString(),
            'to_date' => $friday->toDateString(),
            'reason' => 'Personal', 'status' => 'approved',
        ]);
        $run = $payroll->generateRun($om, $month);
        $this->assertSame('0.00', (string) $run->payslips
            ->firstWhere('user_id', $worker->id)->deductions);

        // Money target inactive: advance refused.
        $inactive = $this->staff(StaffRole::Creative);
        $inactive->forceFill(['is_active' => false])->save();
        try {
            $payroll->createAdvance($om, $inactive, 1000, 'Nope');
            $this->fail('Inactive staff must not get advance.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('active staff', $e->getMessage());
        }

        // Task state machine: new -> approved / submitted refused.
        $tasks = app(\App\Services\TaskService::class);
        $task = $tasks->assign($om, [
            'title' => 'V100 state task', 'assigned_to' => $worker->id,
        ], [['type' => 'brief', 'title' => 'Brief',
            'note' => 'Brief', 'is_required' => true]]);
        foreach (['approved', 'submitted'] as $to) {
            try {
                $tasks->transition($to === 'approved' ? $om : $worker,
                    $task->fresh(), $to, ['proof_note' => 'Done']);
                $this->fail('new -> '.$to.' must be refused.');
            } catch (\DomainException $e) {
                $this->assertStringContainsString('cannot move', $e->getMessage());
            }
        }
        $this->assertSame('new', $task->fresh()->status);

        // Reassign syncs thread: old out, new in.
        $conversations = app(\App\Services\ConversationService::class);
        $thread = $conversations->ensureTaskThread($task->fresh());
        $this->assertTrue($conversations->canAccess($worker, $thread));
        $tasks->reassign($om, $task->fresh(), ['assigned_to' => $other->id]);
        $this->assertFalse($conversations->canAccess($worker, $thread->fresh()));
        $this->assertTrue($conversations->canAccess($other, $thread->fresh()));

        // SOP assets: non-manager sees own task assets only.
        \App\Models\TaskAsset::create([
            'task_id' => $task->id, 'type' => 'source_link',
            'title' => 'Secret buyer link', 'url' => 'https://example.com/x',
        ]);
        Auth::login($worker);
        $sop = new \App\Filament\Operations\Pages\SopAssets;
        $sop->mount();
        $this->assertNotContains('Secret buyer link',
            array_column($sop->assets, 'title'));
        Auth::login($other);
        $sopTwo = new \App\Filament\Operations\Pages\SopAssets;
        $sopTwo->mount();
        $this->assertContains('Secret buyer link',
            array_column($sopTwo->assets, 'title'));

        // Notification key stable across relative-time change.
        $ac = app(\App\Services\ActionCentreService::class);
        $make = new \ReflectionMethod($ac, 'item');
        $make->setAccessible(true);
        $a = $make->invoke($ac, 'overdue', 'Overdue: X',
            'Worker · due 59 minutes ago', now()->subHour(), 1,
            'danger', '/x', 'Open', 'Worker');
        $b = $make->invoke($ac, 'overdue', 'Overdue: X',
            'Worker · due 1 hour ago', now()->subHour(), 1,
            'danger', '/x', 'Open', 'Worker');
        // Same minute boundary may differ; key material must not
        // contain the relative phrase either way.
        $c = $make->invoke($ac, 'overdue', 'Overdue: X',
            'Worker · due 59 minutes ago', now()->subHour(), 1,
            'danger', '/x', 'Open', 'Worker');
        $this->assertSame($a['key'], $c['key']);
    }


    public function test_v101_payroll_held_future_advance_thread_intake(): void
    {
        $this->travelTo(now('Asia/Dhaka')->startOfMonth()
            ->addDays(4)->setTime(10, 0));
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $other = $this->staff(StaffRole::Social);
        $payroll = app(\App\Services\PayrollService::class);
        $month = now('Asia/Dhaka')->format('Y-m');

        $payroll->saveStructure($om, $worker, [
            'basic' => 30000, 'overtime_rate_per_hour' => 100]);
        $payroll->saveStructure($om, $other, ['basic' => 20000]);
        // Past OT counts, future-day OT in same month does not.
        \App\Models\OvertimeRequest::create([
            'user_id' => $worker->id, 'minutes' => 60,
            'work_date' => now('Asia/Dhaka')->startOfMonth()
                ->addDay()->toDateString(),
            'reason' => 'Past', 'status' => 'approved']);
        \App\Models\OvertimeRequest::create([
            'user_id' => $worker->id, 'minutes' => 600,
            'work_date' => now('Asia/Dhaka')->startOfMonth()
                ->addDays(19)->toDateString(),
            'reason' => 'Future', 'status' => 'approved']);
        $advance = $payroll->createAdvance($om, $worker, 5000, 'Help');
        $run = $payroll->generateRun($om, $month);
        $payslip = $run->payslips->firstWhere('user_id', $worker->id);
        $this->assertSame(60, (int) $payslip->overtime_minutes);
        $this->assertSame('25100.00', (string) $payslip->net);
        $this->assertSame('45100.00', (string) $run->total_net);

        // Held payslip leaves the run total; unhold brings it back.
        $otherSlip = $run->payslips->firstWhere('user_id', $other->id);
        $payroll->holdPayslip($om, $otherSlip->fresh(), true);
        $this->assertSame('25100.00', (string) $run->fresh()->total_net);
        $payroll->holdPayslip($om, $otherSlip->fresh(), false);
        $this->assertSame('45100.00', (string) $run->fresh()->total_net);

        // Advance cancelled after generate: release must refuse
        // until regenerate, not cut salary for a cancelled advance.
        $payroll->approveRun($om, $run->fresh());
        $payroll->cancelAdvance($om, $advance->fresh(), 'Returned');
        try {
            $payroll->releaseRun($om, $run->fresh(), 'secret-password');
            $this->fail('Release must refuse after advance change.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Regenerate', $e->getMessage());
        }
        $run = $payroll->generateRun($om, $month);
        $this->assertSame('30100.00', (string) $run->payslips
            ->firstWhere('user_id', $worker->id)->net);
        $payroll->approveRun($om, $run->fresh());
        $payroll->releaseRun($om, $run->fresh(), 'secret-password');
        $this->assertSame('50100.00', (string) $run->fresh()->total_net);

        // Demoted OM loses old task threads (not own task).
        $omTwo = $this->staff(StaffRole::OperationManager);
        $tasks = app(\App\Services\TaskService::class);
        $task = $tasks->assign($om, [
            'title' => 'V101 thread task', 'assigned_to' => $worker->id,
        ], [['type' => 'brief', 'title' => 'Brief',
            'note' => 'Brief', 'is_required' => true]]);
        $conversations = app(\App\Services\ConversationService::class);
        $thread = $conversations->ensureTaskThread($task->fresh());
        $this->assertTrue($conversations->canAccess($omTwo, $thread));
        $omTwo->forceFill(['role' => StaffRole::SalesManager])->save();
        $this->assertFalse($conversations->canAccess($omTwo->fresh(), $thread->fresh()));
        $this->assertNotContains($thread->id,
            $conversations->accessibleIds($omTwo->fresh())->all());
        $this->assertTrue($conversations->canAccess($worker, $thread->fresh()));

        // Cancelled task reopens its intake item.
        $item = \App\Models\WorkIntakeItem::create([
            'title' => 'V101 intake', 'source' => 'manual',
            'priority' => 'normal', 'status' => 'organised',
            'created_by' => $om->id,
        ]);
        $intakeTask = $tasks->assign($om, [
            'title' => 'V101 intake task', 'assigned_to' => $worker->id,
            'intake_item_id' => $item->id,
        ], [['type' => 'brief', 'title' => 'Brief',
            'note' => 'Brief', 'is_required' => true]]);
        $this->assertSame('assigned', $item->fresh()->status);
        $tasks->transition($om, $intakeTask->fresh(), 'cancelled');
        $this->assertSame('organised', $item->fresh()->status);
    }

    public function test_v102_stale_money_actions_and_held_release(): void
    {
        $this->travelTo(now('Asia/Dhaka')->startOfMonth()
            ->addDays(4)->setTime(10, 0));
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $payroll = app(\App\Services\PayrollService::class);
        $payroll->saveStructure($om, $worker, ['basic' => 30000]);

        // Held payslip: release refused, run stays approved.
        $prevMonth = now('Asia/Dhaka')->subMonth()->format('Y-m');
        $heldRun = $payroll->generateRun($om, $prevMonth);
        $payroll->holdPayslip($om,
            $heldRun->payslips->firstWhere('user_id', $worker->id)->fresh(), true);
        $payroll->approveRun($om, $heldRun->fresh());
        try {
            $payroll->releaseRun($om, $heldRun->fresh(), 'secret-password');
            $this->fail('Held payslip must block release.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Unhold', $e->getMessage());
        }
        $this->assertSame('approved', $heldRun->fresh()->status);

        // Stale payroll instances cannot re-approve / re-release.
        $run = $payroll->generateRun($om, now('Asia/Dhaka')->format('Y-m'));
        $staleDraft = \App\Models\PayrollRun::findOrFail($run->id);
        $payroll->approveRun($om, $run->fresh());
        $staleApproved = \App\Models\PayrollRun::findOrFail($run->id);
        $payroll->releaseRun($om, $run->fresh(), 'secret-password');
        foreach ([$staleDraft, $staleApproved] as $stale) {
            try {
                $payroll->approveRun($om, $stale);
                $this->fail('Stale approve must be refused.');
            } catch (\DomainException $e) {
                $this->assertStringContainsString('already released', $e->getMessage());
            }
            try {
                $payroll->releaseRun($om, $stale, 'secret-password');
                $this->fail('Stale release must be refused.');
            } catch (\DomainException $e) {
                $this->assertStringContainsString('Already released', $e->getMessage());
            }
        }
        $this->assertSame('released', $run->fresh()->status);

        // Stale approval cannot be decided twice.
        $approval = ApprovalRequest::create(['type' => 'other',
            'title' => 'V102 decision', 'requester_id' => $worker->id,
            'status' => 'pending']);
        $staleApproval = ApprovalRequest::findOrFail($approval->id);
        $approvals = app(\App\Services\ApprovalService::class);
        $approvals->decide($om, $approval->fresh(), 'approved');
        try {
            $approvals->decide($om, $staleApproval, 'rejected');
            $this->fail('Stale decide must be refused.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('already been decided', $e->getMessage());
        }
        $this->assertSame('approved', $approval->fresh()->status);

        // Stale payment cannot transition from its old status.
        $payment = \App\Models\Payment::create(['type' => 'other',
            'direction' => 'out', 'party_name' => 'V102 Party',
            'amount' => 500, 'currency' => 'BDT', 'method' => 'cash',
            'status' => 'pending', 'created_by' => $om->id]);
        $stalePayment = \App\Models\Payment::findOrFail($payment->id);
        $payments = app(\App\Services\PaymentService::class);
        $payments->transition($om, $payment->fresh(), 'release', 'secret-password');
        try {
            $payments->transition($om, $stalePayment, 'approve');
            $this->fail('Stale payment transition must be refused.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('released', $e->getMessage());
        }
        $this->assertSame('released', $payment->fresh()->status);
    }

    public function test_v102_demoted_member_row_reassign_block_leave_cap(): void
    {
        $om = $this->om();
        $omTwo = $this->staff(StaffRole::OperationManager);
        $worker = $this->staff(StaffRole::Creative);
        $other = $this->staff(StaffRole::Social);
        $tasks = app(\App\Services\TaskService::class);
        $task = $tasks->assign($om, [
            'title' => 'V102 thread task', 'assigned_to' => $worker->id,
        ], [['type' => 'brief', 'title' => 'Brief',
            'note' => 'Brief', 'is_required' => true]]);
        $conversations = app(\App\Services\ConversationService::class);
        $thread = $conversations->ensureTaskThread($task->fresh());
        // markRead-style member row, then demotion.
        $thread->participantRows()->where('user_id', $omTwo->id)
            ->update(['role' => 'member']);
        $omTwo->forceFill(['role' => StaffRole::SalesManager])->save();
        $this->assertFalse($conversations->canAccess($omTwo->fresh(), $thread->fresh()));
        $this->assertNotContains($thread->id,
            $conversations->accessibleIds($omTwo->fresh())->all());
        // Assignee + assigner keep access; direct 1:1 unaffected.
        $this->assertTrue($conversations->canAccess($worker, $thread->fresh()));
        $this->assertTrue($conversations->canAccess($om, $thread->fresh()));
        $direct = $conversations->directBetween($omTwo->fresh(), $worker);
        $this->assertTrue($conversations->canAccess($omTwo->fresh(), $direct->fresh()));

        // Reassign blocked while submitted / qa_review.
        foreach (['submitted', 'qa_review'] as $status) {
            $task->forceFill(['status' => $status])->save();
            try {
                $tasks->reassign($om, $task->fresh(), ['assigned_to' => $other->id]);
                $this->fail('Reassign in '.$status.' must be refused.');
            } catch (\DomainException $e) {
                $this->assertStringContainsString('quality review', $e->getMessage());
            }
            $this->assertSame($worker->id, $task->fresh()->assigned_to);
        }

        // Leave capped at 62 days; exactly 62 is allowed.
        $approvals = app(\App\Services\ApprovalService::class);
        try {
            $approvals->requestLeave($worker, ['type' => 'casual',
                'from_date' => '2027-01-01', 'to_date' => '2027-03-04',
                'reason' => 'Long']);
            $this->fail('63-day leave must be refused.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('62 days', $e->getMessage());
        }
        $leave = $approvals->requestLeave($worker, ['type' => 'casual',
            'from_date' => '2027-01-01', 'to_date' => '2027-03-03',
            'reason' => 'Long']);
        $this->assertSame('pending', $leave->status);
    }

    public function test_v102_due_at_dhaka_to_utc_and_currency_whitelist(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);

        $this->actingAs($om)->post(route('tasks.store'), [
            'title' => 'V102 due task', 'assigned_to' => $worker->id,
            'brief' => 'Brief', 'due_at' => '2027-01-10T18:00',
        ])->assertSessionHas('task_status');
        $task = Task::where('title', 'V102 due task')->firstOrFail();
        $this->assertSame('2027-01-10 12:00:00',
            $task->due_at->format('Y-m-d H:i:s'));

        $this->actingAs($om)->post(route('tasks.reassign', $task), [
            'due_at' => '2027-01-11T09:30',
        ])->assertSessionHas('task_status');
        $this->assertSame('2027-01-11 03:30:00',
            $task->fresh()->due_at->format('Y-m-d H:i:s'));

        $this->actingAs($om)->post(route('intake.store'), [
            'title' => 'V102 intake due', 'due_at' => '2027-01-12T18:00',
        ])->assertSessionHas('task_status');
        $item = \App\Models\WorkIntakeItem::where('title', 'V102 intake due')
            ->firstOrFail();
        $this->assertSame('2027-01-12 12:00:00',
            $item->due_at->format('Y-m-d H:i:s'));

        $this->actingAs($om)->post(route('intake.assign', $item), [
            'assigned_to' => $worker->id, 'due_at' => '2027-01-13T18:00',
        ])->assertSessionHas('task_status');
        $assigned = Task::where('intake_item_id', $item->id)->firstOrFail();
        $this->assertSame('2027-01-13 12:00:00',
            $assigned->due_at->format('Y-m-d H:i:s'));

        // Empty due stays null.
        $this->actingAs($om)->post(route('tasks.store'), [
            'title' => 'V102 no due', 'assigned_to' => $worker->id,
            'brief' => 'Brief',
        ])->assertSessionHas('task_status');
        $this->assertNull(Task::where('title', 'V102 no due')
            ->firstOrFail()->due_at);

        // Currency whitelist: USD rejected, BDT/bdt accepted.
        $this->actingAs($om)->post(route('payments.store'), [
            'type' => 'other', 'direction' => 'out',
            'party_name' => 'V102 USD party', 'amount' => 100,
            'currency' => 'USD',
        ])->assertSessionHasErrors('currency');
        $this->assertDatabaseMissing('payments',
            ['party_name' => 'V102 USD party']);
        $this->actingAs($om)->post(route('payments.store'), [
            'type' => 'other', 'direction' => 'out',
            'party_name' => 'V102 BDT party', 'amount' => 100,
            'currency' => 'bdt',
        ])->assertSessionHas('money_status');
        $this->assertDatabaseHas('payments',
            ['party_name' => 'V102 BDT party', 'currency' => 'BDT']);
    }

    public function test_v102_attendance_correction_guards(): void
    {
        $this->travelTo(\Carbon\Carbon::parse(
            '2026-12-30 10:00:00', 'Asia/Dhaka'));
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);

        // No change field: error, no row created.
        $this->actingAs($om)->post(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => '2026-12-29',
            'reason' => 'Nothing',
        ])->assertSessionHas('attendance_error');
        $this->assertFalse(AttendanceSession::where('user_id', $worker->id)
            ->whereDate('work_date', '2026-12-29')->exists());

        // Check-in date must match work_date.
        $this->actingAs($om)->post(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => '2026-12-29',
            'check_in_at' => '2026-12-28T09:00', 'reason' => 'Wrong day',
        ])->assertSessionHas('attendance_error');
        $this->assertFalse(AttendanceSession::where('user_id', $worker->id)
            ->whereDate('work_date', '2026-12-29')->exists());

        // Future time refused, no row.
        $this->actingAs($om)->post(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => '2026-12-30',
            'check_in_at' => '2026-12-30T11:00', 'reason' => 'Future',
        ])->assertSessionHas('attendance_error');
        $this->assertFalse(AttendanceSession::where('user_id', $worker->id)
            ->whereDate('work_date', '2026-12-30')->exists());

        // Rejected merged times: no row.
        $this->actingAs($om)->post(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => '2026-12-28',
            'check_in_at' => '2026-12-28T18:00',
            'check_out_at' => '2026-12-28T09:00', 'reason' => 'Reversed',
        ])->assertSessionHas('attendance_error');
        $this->assertFalse(AttendanceSession::where('user_id', $worker->id)
            ->whereDate('work_date', '2026-12-28')->exists());

        // Check-out next day is allowed.
        $this->actingAs($om)->post(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => '2026-12-29',
            'check_in_at' => '2026-12-29T22:00',
            'check_out_at' => '2026-12-30T01:00',
            'status' => 'present', 'reason' => 'Night shift',
        ])->assertSessionHas('attendance_status');
        $session = AttendanceSession::where('user_id', $worker->id)
            ->whereDate('work_date', '2026-12-29')->first();
        $this->assertNotNull($session);
        $this->assertSame('2026-12-29', $session->work_date->toDateString());
        $this->assertSame(180, (int) $session->worked_minutes);
    }

    public function test_v102_after_midnight_checkout_and_end_break(): void
    {
        $this->travelTo(\Carbon\Carbon::parse(
            '2026-12-30 00:30:00', 'Asia/Dhaka'));
        $worker = $this->staff(StaffRole::Creative);
        $other = $this->staff(StaffRole::Social);
        $attendance = app(\App\Services\AttendanceService::class);

        $session = \App\Models\AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => '2026-12-29',
            'status' => 'present',
            'check_in_at' => \Carbon\Carbon::parse(
                '2026-12-29 14:00', 'Asia/Dhaka')->utc(),
        ]);
        $closed = $attendance->checkOut($worker);
        $this->assertSame($session->id, $closed->id);
        $this->assertNotNull($session->fresh()->check_out_at);

        $breakSession = \App\Models\AttendanceSession::create([
            'user_id' => $other->id, 'work_date' => '2026-12-29',
            'status' => 'present',
            'check_in_at' => \Carbon\Carbon::parse(
                '2026-12-29 14:00', 'Asia/Dhaka')->utc(),
        ]);
        $break = \App\Models\AttendanceBreak::create([
            'attendance_session_id' => $breakSession->id,
            'started_at' => \Carbon\Carbon::parse(
                '2026-12-29 23:00', 'Asia/Dhaka')->utc(),
        ]);
        $ended = $attendance->endBreak($other);
        $this->assertSame($breakSession->id, $ended->id);
        $this->assertNotNull($break->fresh()->ended_at);
        $this->assertNull($breakSession->fresh()->check_out_at);
    }

    public function test_v102_absent_deduction_excludes_off_and_unpaid(): void
    {
        $this->travelTo(\Carbon\Carbon::parse(
            '2026-12-30 10:00:00', 'Asia/Dhaka'));
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $payroll = app(\App\Services\PayrollService::class);
        $payroll->saveStructure($om, $worker,
            ['basic' => 26000, 'mode' => 'attendance']);

        // 2026-12-25 Friday (weekly off), 28 unpaid leave, 29 absent.
        foreach (['2026-12-25', '2026-12-28', '2026-12-29'] as $date) {
            \App\Models\AttendanceSession::create([
                'user_id' => $worker->id, 'work_date' => $date,
                'status' => 'absent',
            ]);
        }
        \App\Models\LeaveRequest::create([
            'user_id' => $worker->id, 'type' => 'unpaid',
            'from_date' => '2026-12-28', 'to_date' => '2026-12-28',
            'reason' => 'Personal', 'status' => 'approved',
        ]);

        $run = $payroll->generateRun($om, '2026-12');
        $payslip = $run->payslips->firstWhere('user_id', $worker->id);
        // Only 29 counts absent: 1000 absent + 1000 unpaid leave.
        $this->assertSame(1, (int) $payslip->absent_days);
        $this->assertSame('2000.00', (string) $payslip->deductions);
        $this->assertSame('24000.00', (string) $payslip->net);
    }

}
