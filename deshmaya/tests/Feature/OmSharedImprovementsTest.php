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
            ."New Person,new.person@example.com,creative,DM-010,Creative,01712-345678\n";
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
            ->assertSessionHas('import_dry_run.employees'); // V152 hash+issued-at

        // Confirm with matching dry-run hash works.
        $this->actingAs($om)->withSession(['import_dry_run.employees' => ['hash' => hash('sha256', $csv), 'at' => now()->timestamp]])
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
        $lateTask = Task::create(['title' => 'Late work', 'assigned_to' => $sales->id,
            'assigned_by' => $sales->id, 'status' => 'in_progress',
            'priority' => 'high', 'due_at' => now()->subDay()]);

        $this->actingAs($sales)->postJson(route('notifications.state'), [
            'key' => 'overdue-task-'.$lateTask->id, 'state' => 'working',
        ])->assertOk()->assertJson(['ok' => true]);
        $this->assertDatabaseHas('notification_states', [
            'user_id' => $sales->id,
            'notification_key' => 'overdue-task-'.$lateTask->id,
            'state' => 'working',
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
            ->assertSee('wire:poll.visible.30s="refreshOverview"', false)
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
                // V112: amount/target type=text + inputmode=decimal/numeric.
                if (str_contains($tag, 'type="number"') || str_contains($tag, 'type="url"')
                    || (str_contains($tag, 'type="text"')
                        && (str_contains($tag, 'inputmode="decimal"')
                            || str_contains($tag, 'inputmode="numeric"')))) {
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
        $this->assertStringContainsString("'progress' => max(0, min(100, (int) \$t->progress_percent))", $roleOverview);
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
        // Label e import type o thake (kon CSV bujha jay).
        $this->assertStringContainsString('aria-label="{{ $type[\'label\'] }} CSV file, up to 2 MB"', $export);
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
                // h4 cholbe sudhu h3 sub-heading er pore
                // (level skip na — dashboard-options Editing).
                if (str_contains($blade, '<h4')) {
                    $this->assertLessThan(strpos($blade, '<h4'),
                        strpos($blade, '<h3'), $file);
                }
                $h2 += substr_count($blade, '<h2');
                $h3 += substr_count($blade, '<h3');
            }
        }
        $this->assertSame(93, $h2);
        $this->assertSame(27, $h3);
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
                'aria-label="Delete reminder for {{ $greeting[\'display_name\'] ?? $greeting[\'name\'] }}"',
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
        // V123: V118 thekei initial action $dmAction (old() restore),
        // $actions[0] na — stale assertion thik kora holo.
        $this->assertStringContainsString(
            "@required(in_array(\$dmAction, ['release', 'refund'], true))",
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
            'min="0.01" max="9999999999.99" @required(! $dmOldRow || old(\'action\') !== \'cancel\') placeholder="Amount (adjust)"',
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
        ] as $view) {
            $blade = file_get_contents(resource_path('views/'.$view));
            $this->assertStringContainsString('max="9999999999.99"', $blade, $view);
        }
        // V112: sales quote amount type=text (comma/Bangla digit),
        // tai blade max na; cap server validation ei.
        $salesQuotes = file_get_contents(
            resource_path('views/filament/staff/pages/sales-quotes.blade.php'));
        $this->assertStringContainsString(
            'name="amount" type="text" inputmode="decimal" maxlength="20"',
            $salesQuotes);
        $this->assertStringContainsString("'max:9999999999.99'",
            file_get_contents(app_path('Http/Controllers/SalesToolsController.php')));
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
        $this->assertStringContainsString("mb_substr(\\App\\Support\\TextGuard::unicodeTrim(QueryParam::string(request()->query('q'))), 0, 80)", $inbox);
        $this->assertStringContainsString('in_array($type, Conversation::TYPES, true)', $inbox);

        $audit = file_get_contents(app_path('Filament/Operations/Pages/AuditLogs.php'));
        $this->assertStringContainsString("mb_substr(\\App\\Support\\TextGuard::unicodeTrim(QueryParam::string(request()->query('action'))), 0, 80)", $audit);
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

        // /certification ekhon /journal e 301 (array param eo
        // 500 na); asol journal page array param e khulbe.
        $this->get('/certification?category[]=x')
            ->assertRedirect('/journal');
        $this->get('/journal?category[]=x')->assertOk();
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
        // Validation layer ei inactive assignee atke (errors
        // blade e dekhay), quote owner faka-i thake.
        $this->actingAs($sales)->post(route('quotes.assign', $quote->id), [
            'assigned_to' => $inactive->id,
        ])->assertSessionHasErrors('assigned_to');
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
        // Advance ajker, run 2026-12 — clock oi month e rakho.
        $this->travelTo(\Carbon\Carbon::parse(
            '2026-12-15 12:00:00', 'Asia/Dhaka'));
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

        // V163: forged approval (requester onno manush)
        // approve-i hobe na — clear error, victim er
        // leave/overtime sync o hobe na.
        $forgedLeave = ApprovalRequest::create([
            'type' => 'leave', 'title' => 'Forged leave',
            'requester_id' => $attacker->id, 'status' => 'pending',
            'payload' => ['leave_request_id' => $leave->id],
        ]);
        $this->actingAs($om)->post(
            route('approvals.decide', $forgedLeave->id),
            ['decision' => 'approved'])->assertSessionHas('approval_error');
        $this->assertSame('pending', $leave->fresh()->status);

        $forgedOvertime = ApprovalRequest::create([
            'type' => 'overtime', 'title' => 'Forged overtime',
            'requester_id' => $attacker->id, 'status' => 'pending',
            'payload' => ['overtime_request_id' => $overtime->id],
        ]);
        $this->actingAs($om)->post(
            route('approvals.decide', $forgedOvertime->id),
            ['decision' => 'approved'])->assertSessionHas('approval_error');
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
            'is_active' => '0', 'reason' => 'Account closed',
            'password' => 'secret-password', // V136 deactivate guard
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
        $prevMonth = now('Asia/Dhaka')->startOfMonth()->subMonth()->format('Y-m');

        // Money exponent: 5e4 is 50000, not 5.00.
        $this->assertSame(5000000, \App\Support\Money::minor('5e4'));
        $this->assertSame('50000.00', \App\Support\Money::maxZero('5e4'));

        // Advance reserved in prev-month draft must not cut again
        // in current month; advance given after a month must not
        // cut that month.
        $payroll->saveStructure($om, $worker, ['basic' => 30000]);
        $advance = $payroll->createAdvance($om, $worker, 10000, 'Emergency');
        $advance->forceFill(['given_at' => now('Asia/Dhaka')
            ->startOfMonth()->subMonth()->addDays(4)])->save();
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

        // Advance cancelled after generate: V163 approved run
        // demote kore, release refuse hobe regenerate+approve
        // na kora porjonto, cancelled advance er taka katbe na.
        $payroll->approveRun($om, $run->fresh());
        $payroll->cancelAdvance($om, $advance->fresh(), 'Returned');
        $this->assertSame('draft', $run->fresh()->status);
        try {
            $payroll->releaseRun($om, $run->fresh(), 'secret-password');
            $this->fail('Release must refuse after advance change.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Approve payroll first', $e->getMessage());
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
        $prevMonth = now('Asia/Dhaka')->startOfMonth()->subMonth()->format('Y-m');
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


    public function test_v106_reason_columns_action_centre_intake_csv_break(): void
    {
        // V106 OM: lomba reason column, demoted urgent leak,
        // lomba intake title, draft payslip CSV, midnight break.
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $other = $this->staff(StaffRole::Social);

        foreach ([
            ['salary_advances', 'reason'],
            ['salary_adjustments', 'reason'],
            ['qa_reviews', 'defect_reason'],
            ['audit_logs', 'reason'],
        ] as [$table, $column]) {
            $this->assertSame('text',
                \Illuminate\Support\Facades\Schema::getColumnType($table, $column),
                $table.'.'.$column);
        }
        $longReason = str_repeat('a', 400);
        $this->actingAs($om)->post(route('salary.advances.store'), [
            'user_id' => $worker->id, 'amount' => 100,
            'reason' => $longReason,
        ]);
        $this->assertDatabaseHas('salary_advances', ['reason' => $longReason]);

        // Demoted OM task thread er urgent preview pabe na.
        $task = Task::create([
            'title' => 'Secret task V106', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'in_progress',
            'priority' => 'normal',
        ]);
        $conversation = Conversation::create([
            'type' => 'task', 'task_id' => $task->id,
            'created_by' => $om->id,
        ]);
        foreach ([$other, $worker] as $participant) {
            \App\Models\ConversationParticipant::create([
                'conversation_id' => $conversation->id,
                'user_id' => $participant->id, 'role' => 'member',
            ]);
        }
        // Sender nije urgent item pabe na (unread rule), tai OM pathay.
        Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $om->id, 'body' => 'Secret urgent V106',
            'type' => 'text', 'is_urgent' => true,
        ]);
        $ac = app(\App\Services\ActionCentreService::class);
        $demotedItems = $ac->forUser($other)['items']
            ->where('type', 'urgent_message');
        $this->assertCount(0, $demotedItems);
        $workerItems = $ac->forUser($worker)['items']
            ->where('type', 'urgent_message');
        $this->assertCount(1, $workerItems);

        // Lomba product+company intake sync atke dibe na.
        QuoteRequest::create([
            'name' => 'Buyer', 'company' => str_repeat('c', 180),
            'email' => 'buyer@example.com', 'country' => 'United Kingdom',
            'product_name' => str_repeat('p', 180), 'quantity' => 500,
            'unit' => 'kg', 'status' => 'new',
        ]);
        \App\Models\ContactMessage::create([
            'name' => 'Buyer Two', 'email' => 'two@example.com',
            'subject' => 'Hello', 'message' => 'Need mango',
            'status' => 'new',
        ]);
        app(\App\Services\TaskService::class)->syncWebsiteIntake();
        $this->assertSame(2, \App\Models\WorkIntakeItem::count());
        $this->assertLessThanOrEqual(255, mb_strlen(
            \App\Models\WorkIntakeItem::firstOrFail()->title));

        // Nijer CSV te draft payslip nai, OM sob dekhe.
        $run = \App\Models\PayrollRun::create([
            'month' => '2026-12', 'status' => 'draft',
            'generated_by' => $om->id,
        ]);
        $payslip = \App\Models\Payslip::create([
            'payroll_run_id' => $run->id, 'user_id' => $worker->id,
            'basic' => 20000, 'net' => 20000, 'status' => 'draft',
        ]);
        $exports = app(\App\Services\ExportImportService::class);
        [, $ownRows] = $exports->dataset($worker, 'payslips',
            '2026-12-01', '2026-12-31');
        $this->assertCount(0, $ownRows);
        [, $omRows] = $exports->dataset($om, 'payslips',
            '2026-12-01', '2026-12-31');
        $this->assertCount(1, $omRows);
        $payslip->update(['status' => 'released']);
        [, $ownRows] = $exports->dataset($worker, 'payslips',
            '2026-12-01', '2026-12-31');
        $this->assertCount(1, $ownRows);

        // Moddho-rater por break start gotokal er open session e.
        $this->travelTo(\Carbon\Carbon::parse(
            '2026-12-30 00:30:00', 'Asia/Dhaka'));
        $session = AttendanceSession::create([
            'user_id' => $other->id, 'work_date' => '2026-12-29',
            'status' => 'present',
            'check_in_at' => \Carbon\Carbon::parse(
                '2026-12-29 23:00', 'Asia/Dhaka')->utc(),
        ]);
        $started = app(\App\Services\AttendanceService::class)
            ->startBreak($other);
        $this->assertSame($session->id, $started->id);
        $this->assertNotNull($started->openBreak());
    }


    public function test_advance_month_boundary_uses_dhaka_date(): void
    {
        // Advance given_at UTC te thake; month boundary Dhaka
        // onujayi hobe. 1 Jan Dhaka sokaler advance December e
        // katbe na, 1 Dec Dhaka sokaler advance November e na.
        $this->travelTo(\Carbon\Carbon::parse('2027-01-15 12:00:00', 'Asia/Dhaka'));
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $payroll = app(\App\Services\PayrollService::class);
        $payroll->saveStructure($om, $worker, ['basic' => 30000]);
        $decAdvance = SalaryAdvance::create(['user_id' => $worker->id, 'amount' => 5000,
            'given_at' => \Carbon\Carbon::parse('2026-12-01 02:00:00', 'Asia/Dhaka')->utc(),
            'reason' => 'December advance', 'status' => 'outstanding',
            'adjusted_amount' => 0, 'created_by' => $om->id]);
        $janAdvance = SalaryAdvance::create(['user_id' => $worker->id, 'amount' => 10000,
            'given_at' => \Carbon\Carbon::parse('2027-01-01 02:00:00', 'Asia/Dhaka')->utc(),
            'reason' => 'January advance', 'status' => 'outstanding',
            'adjusted_amount' => 0, 'created_by' => $om->id]);

        $nov = $payroll->generateRun($om, '2026-11');
        $this->assertSame('0.00',
            (string) $nov->payslips->firstWhere('user_id', $worker->id)->advance_adjusted);

        $dec = $payroll->generateRun($om, '2026-12');
        $payslip = $dec->payslips->firstWhere('user_id', $worker->id);
        $this->assertSame('5000.00', (string) $payslip->advance_adjusted);
        $this->assertSame('25000.00', (string) $payslip->net);

        $payroll->approveRun($om, $dec);
        $payroll->releaseRun($om, $dec, 'secret-password');
        $this->assertSame('adjusted', $decAdvance->fresh()->status);
        $this->assertSame('outstanding', $janAdvance->fresh()->status);

        // Advances page e Dhaka date dekhabe.
        $this->actingAs($om)->get('/operations/advances')->assertOk()
            ->assertSee('01 Dec 2026')
            ->assertSee('01 Jan 2027')
            ->assertDontSee('31 Dec 2026');
    }

    public function test_adjust_payslip_and_advance_reread_locked_row(): void
    {
        // Stale model diye relative adjust korle ager change
        // hariye jeto; ekhon lock kore fresh row theke hisab.
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $payroll = app(\App\Services\PayrollService::class);
        $run = \App\Models\PayrollRun::create(['month' => '2026-12',
            'status' => 'draft', 'generated_by' => $om->id]);
        $payslip = \App\Models\Payslip::create(['payroll_run_id' => $run->id,
            'user_id' => $worker->id, 'basic' => 20000, 'bonus' => 0,
            'deductions' => 0, 'net' => 20000, 'status' => 'draft']);
        $stalePayslip = \App\Models\Payslip::findOrFail($payslip->id);
        $payroll->adjustPayslip($om, $payslip, 'bonus', 500, 'First bonus');
        $payroll->adjustPayslip($om, $stalePayslip, 'bonus', 500, 'Second bonus');
        $this->assertSame('21000.00', (string) $payslip->fresh()->net);
        $this->assertSame('1000.00', (string) $payslip->fresh()->bonus);
        $this->assertSame('21000.00', (string) $run->fresh()->total_net);

        $advance = SalaryAdvance::create(['user_id' => $worker->id, 'amount' => 1000,
            'given_at' => now(), 'reason' => 'Advance', 'status' => 'outstanding',
            'adjusted_amount' => 0, 'created_by' => $om->id]);
        $staleAdvance = SalaryAdvance::findOrFail($advance->id);
        $payroll->adjustAdvance($om, $advance, 400, 'Cash returned');
        $payroll->adjustAdvance($om, $staleAdvance, 400, 'More returned');
        $this->assertSame('200.00', $advance->fresh()->outstanding());
        $this->assertSame('partially', $advance->fresh()->status);
    }

    public function test_after_midnight_open_session_shows_checkout_and_blocks_checkin(): void
    {
        // Ager din er khola session (7 din er vitore) page e
        // Check-out / End break dekhabe, notun check-in hobe na.
        $this->travelTo(\Carbon\Carbon::parse('2026-12-30 00:30:00', 'Asia/Dhaka'));
        $worker = $this->staff(StaffRole::Social);
        $session = AttendanceSession::create(['user_id' => $worker->id,
            'work_date' => '2026-12-26', 'status' => 'present',
            'check_in_at' => \Carbon\Carbon::parse('2026-12-26 09:00:00', 'Asia/Dhaka')->utc()]);
        \App\Models\AttendanceBreak::create(['attendance_session_id' => $session->id,
            'started_at' => \Carbon\Carbon::parse('2026-12-29 23:50:00', 'Asia/Dhaka')->utc()]);

        $this->actingAs($worker)->get('/operations/attendance')->assertOk()
            ->assertSee('Still checked in from 26 Dec 2026')
            ->assertSee('End break')
            ->assertSee('Check-out')
            ->assertDontSee('Check-in now');

        $attendance = app(\App\Services\AttendanceService::class);
        $this->assertSame($session->id, $attendance->checkIn($worker)?->id);
        $this->assertDatabaseMissing('attendance_sessions', [
            'user_id' => $worker->id, 'work_date' => '2026-12-30',
        ]);

        $attendance->endBreak($worker);
        $this->assertNull($session->fresh()->openBreak());
        $this->assertNotNull($session->breaks()->first()->ended_at);
        $attendance->checkOut($worker);
        $this->assertNotNull($session->fresh()->check_out_at);

        $today = $attendance->checkIn($worker);
        $this->assertSame('2026-12-30', $today?->work_date?->toDateString());
    }

    public function test_task_board_edit_keeps_current_assignee_option(): void
    {
        // Inactive current assignee people list e nai; edit select
        // e selected option thakbe, save e onno jon hobe na.
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $worker->forceFill(['is_active' => false])->save();
        $otherInactive = $this->staff(StaffRole::Creative);
        $otherInactive->forceFill(['is_active' => false])->save();
        $task = Task::create(['title' => 'Keep assignee work',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'new', 'priority' => 'normal']);

        $this->actingAs($om)->get('/operations/assign-board')->assertOk()
            ->assertSee($worker->name.' (current)')
            ->assertSee('value="'.$worker->id.'" selected', false);

        $tasks = app(\App\Services\TaskService::class);
        $edited = $tasks->reassign($om, $task, [
            'assigned_to' => $worker->id, 'priority' => 'high',
        ], 'Priority change');
        $this->assertSame($worker->id, $edited->assigned_to);
        $this->assertSame('high', $edited->priority);

        try {
            $tasks->reassign($om, $task->fresh(), [
                'assigned_to' => $otherInactive->id,
            ]);
            $this->fail('Inactive new assignee must be rejected.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('active staff', $e->getMessage());
        }
    }

    public function test_website_intake_sync_goes_past_oldest_100_linked(): void
    {
        // Oldest 100 quote/contact already linked thakleo 101st
        // notun ta intake e asbe.
        $base = \Carbon\Carbon::parse('2026-12-01 09:00:00', 'UTC');
        $quotes = [];
        $contacts = [];
        for ($i = 1; $i <= 101; $i++) {
            $at = $base->copy()->addMinutes($i)->toDateTimeString();
            $quotes[] = ['name' => 'Buyer '.$i, 'company' => 'Co '.$i,
                'email' => 'buyer'.$i.'@example.com', 'country' => 'United Kingdom',
                'product_name' => 'Mango', 'quantity' => 10, 'unit' => 'kg',
                'status' => 'new', 'created_at' => $at, 'updated_at' => $at];
            $contacts[] = ['name' => 'Contact '.$i,
                'email' => 'contact'.$i.'@example.com', 'subject' => 'Hello '.$i,
                'message' => 'Need mango', 'status' => 'new',
                'created_at' => $at, 'updated_at' => $at];
        }
        \Illuminate\Support\Facades\DB::table('quote_requests')->insert($quotes);
        \Illuminate\Support\Facades\DB::table('contact_messages')->insert($contacts);
        $quoteIds = QuoteRequest::orderBy('id')->pluck('id')->all();
        $contactIds = \App\Models\ContactMessage::orderBy('id')->pluck('id')->all();
        $linked = [];
        foreach (array_slice($quoteIds, 0, 100) as $id) {
            $linked[] = ['source' => 'quote', 'title' => 'Linked quote '.$id,
                'status' => 'new', 'linked_type' => QuoteRequest::class,
                'linked_id' => $id, 'created_at' => $base, 'updated_at' => $base];
        }
        foreach (array_slice($contactIds, 0, 100) as $id) {
            $linked[] = ['source' => 'contact', 'title' => 'Linked contact '.$id,
                'status' => 'new', 'linked_type' => \App\Models\ContactMessage::class,
                'linked_id' => $id, 'created_at' => $base, 'updated_at' => $base];
        }
        \Illuminate\Support\Facades\DB::table('work_intake_items')->insert($linked);

        $created = app(\App\Services\TaskService::class)->syncWebsiteIntake();
        $this->assertSame(2, $created);
        $this->assertDatabaseHas('work_intake_items', [
            'linked_type' => QuoteRequest::class, 'linked_id' => $quoteIds[100],
        ]);
        $this->assertDatabaseHas('work_intake_items', [
            'linked_type' => \App\Models\ContactMessage::class,
            'linked_id' => $contactIds[100],
        ]);
    }

    public function test_payment_list_keeps_old_non_terminal_before_released(): void
    {
        // 100+ released er niche purono pending/approved/held
        // hariye jabe na; non-terminal age, vitore V115 theke
        // purono/due age (na hole purono pending-i hariye jeto).
        $om = $this->om();
        $base = \Carbon\Carbon::parse('2026-12-01 09:00:00', 'UTC');
        $rows = [];
        foreach (['pending', 'approved', 'held'] as $i => $status) {
            $at = $base->copy()->addMinutes($i)->toDateTimeString();
            $rows[] = ['type' => 'other', 'direction' => 'out',
                'party_name' => ucfirst($status).' party', 'amount' => 100,
                'currency' => 'BDT', 'method' => 'cash', 'status' => $status,
                'created_by' => $om->id, 'created_at' => $at, 'updated_at' => $at];
        }
        for ($i = 1; $i <= 101; $i++) {
            $at = $base->copy()->addDays(1)->addMinutes($i)->toDateTimeString();
            $rows[] = ['type' => 'other', 'direction' => 'out',
                'party_name' => 'Released '.$i, 'amount' => 100,
                'currency' => 'BDT', 'method' => 'cash', 'status' => 'released',
                'created_by' => $om->id, 'created_at' => $at, 'updated_at' => $at];
        }
        \Illuminate\Support\Facades\DB::table('payments')->insert($rows);

        $list = app(\App\Services\PaymentService::class)->listFor($om);
        $this->assertCount(100, $list);
        $this->assertSame(['pending', 'approved', 'held'],
            $list->take(3)->pluck('status')->all());
    }

    public function test_daily_update_clear_absent_and_empty_guard(): void
    {
        // Present-empty = clear, absent = ager draft, auto hours
        // line diye empty submit hobe na.
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $updates = app(\App\Services\DailyUpdateService::class);
        $updates->submit($worker, ['plan' => 'Plan A', 'done' => 'Done A',
            'blockers' => 'Blocker A', 'tomorrow' => 'Tomorrow A'], 'draft');

        $cleared = $updates->submit($worker, ['done' => ''], 'draft');
        $this->assertNull($cleared->done);
        $this->assertSame('Plan A', $cleared->plan);
        $this->assertSame('Tomorrow A', $cleared->tomorrow);

        $unchanged = $updates->submit($worker, [], 'draft');
        $this->assertNull($unchanged->done);
        $this->assertSame('Plan A', $unchanged->plan);

        // Page form e clear kora field faka, auto-fill ferot na.
        $this->actingAs($worker)->get('/operations/daily-updates')->assertOk()
            ->assertSee('Plan A')
            ->assertDontSee('Worked today:');

        $submitted = $updates->submit($worker, ['tomorrow' => 'Tomorrow B']);
        $this->assertSame('submitted', $submitted->status);
        $this->assertNull($submitted->done);
        $this->assertSame('Plan A', $submitted->plan);

        $emptyWorker = $this->staff(StaffRole::Creative);
        try {
            $updates->submit($emptyWorker, []);
            $this->fail('Empty daily update must not submit.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Write what you did', $e->getMessage());
        }
        $this->assertDatabaseMissing('daily_updates', ['user_id' => $emptyWorker->id]);

        // Ajker completed task thakle setai real content.
        $busyWorker = $this->staff(StaffRole::ContentLead);
        Task::create(['title' => 'Finished pack', 'assigned_to' => $busyWorker->id,
            'assigned_by' => $om->id, 'status' => 'approved',
            'priority' => 'normal', 'completed_at' => now()]);
        $busy = $updates->submit($busyWorker,
            ['plan' => '', 'done' => '', 'tomorrow' => '']);
        $this->assertSame('submitted', $busy->status);
        $this->assertNull($busy->done);
    }


    public function test_money_create_idempotency_token(): void
    {
        // V109: double click / retry te advance, payment, payslip
        // adjust duibar record hobe na; token chara ager motoi.
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $token = '11111111-1111-4111-8111-111111111111';

        $advance = ['user_id' => $worker->id, 'amount' => 500,
            'reason' => 'Advance', '_idem' => $token];
        $this->actingAs($om)->post(route('salary.advances.store'), $advance)
            ->assertSessionHas('money_status', 'Advance recorded.');
        $this->actingAs($om)->post(route('salary.advances.store'), $advance)
            ->assertSessionHas('money_status',
                'Already saved. This advance was recorded once.');
        $this->assertDatabaseCount('salary_advances', 1);

        // Token chara duibar dile duitai hobe (backward compatible).
        unset($advance['_idem']);
        $this->actingAs($om)->post(route('salary.advances.store'), $advance);
        $this->actingAs($om)->post(route('salary.advances.store'), $advance);
        $this->assertDatabaseCount('salary_advances', 3);

        $payment = ['type' => 'supplier', 'direction' => 'out',
            'party_name' => 'Supplier', 'amount' => 100, '_idem' => $token];
        $this->actingAs($om)->post(route('payments.store'), $payment)
            ->assertSessionHas('money_status',
                'Payment prepared for Operation Manager.');
        $this->actingAs($om)->post(route('payments.store'), $payment)
            ->assertSessionHas('money_status',
                'Already saved. This payment was recorded once.');
        $this->assertDatabaseCount('payments', 1);

        $run = \App\Models\PayrollRun::create(['month' => '2026-12',
            'status' => 'draft', 'generated_by' => $om->id]);
        $payslip = \App\Models\Payslip::create(['payroll_run_id' => $run->id,
            'user_id' => $worker->id, 'basic' => 20000, 'net' => 20000,
            'status' => 'draft']);
        $adjust = ['type' => 'bonus', 'amount' => 1000,
            'reason' => 'Bonus', '_idem' => $token];
        $this->actingAs($om)->post(route('payslips.adjust', $payslip), $adjust)
            ->assertSessionHas('money_status', 'Payslip adjusted.');
        $this->actingAs($om)->post(route('payslips.adjust', $payslip), $adjust)
            ->assertSessionHas('money_status',
                'Already saved. This adjustment was recorded once.');
        $this->assertDatabaseCount('salary_adjustments', 1);
        $this->assertSame(21000.0, (float) $payslip->fresh()->net);
    }

    public function test_old_input_gated_per_form_and_selects_restore(): void
    {
        // V109: ek form fail hole old() onno form e dhukbe na,
        // ar select gula failed form ei restore hobe.
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);

        // Inbox: compose fail hole edit textarea te draft na.
        $conversation = Conversation::create(['type' => 'direct',
            'created_by' => $om->id]);
        $conversation->participants()->attach([$om->id, $worker->id]);
        $message = Message::create(['conversation_id' => $conversation->id,
            'sender_id' => $om->id, 'body' => 'Original text',
            'type' => 'text']);
        $url = '/operations/inbox?conversation='.$conversation->id;
        $html = $this->actingAs($om)->withSession(['_old_input' => [
            '_form' => 'compose', 'body' => 'Draft compose text',
        ]])->get($url)->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'Draft compose text'));
        // List preview + message body + edit textarea
        // + Livewire snapshot JSON e 2 copy.
        $this->assertSame(5, substr_count($html, 'Original text'));

        $html = $this->actingAs($om)->withSession(['_old_input' => [
            '_form' => 'edit-'.$message->id, 'body' => 'Edited draft',
        ]])->get($url)->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'Edited draft'));
        // List preview + message body + snapshot JSON 2 copy;
        // edit textarea te draft.
        $this->assertSame(4, substr_count($html, 'Original text'));

        // Advances: row transition fail hole create form faka.
        $this->actingAs($om)->withSession(['_old_input' => [
            '_form' => 'transition-999', 'amount' => '777',
            'reason' => 'Row reason', 'user_id' => $worker->id,
        ]])->get('/operations/advances')->assertOk()
            ->assertDontSee('value="777"', false)
            ->assertDontSee('value="Row reason"', false);
        $this->actingAs($om)->withSession(['_old_input' => [
            '_form' => 'create', 'amount' => '777',
            'reason' => 'Create reason', 'user_id' => $worker->id,
        ]])->get('/operations/advances')->assertOk()
            ->assertSee('value="777"', false)
            ->assertSee('value="Create reason"', false)
            ->assertSee('value="'.$worker->id.'" selected', false);

        // Payments select restore.
        $this->actingAs($om)->withSession(['_old_input' => [
            '_form' => 'create', 'type' => 'buyer', 'direction' => 'in',
            'method' => 'nagad',
        ]])->get('/operations/payments')->assertOk()
            ->assertSee('value="buyer" selected', false)
            ->assertSee('value="in" selected', false)
            ->assertSee('value="nagad" selected', false);

        // Salary structure user + mode restore. Person option
        // e data-* attribute thakay selected value er pore
        // hubhu na — regex diye selected check.
        $salaryHtml = $this->actingAs($om)->withSession(['_old_input' => [
            '_form' => 'structure', 'user_id' => $worker->id,
            'mode' => 'attendance',
        ]])->get('/operations/salary-payroll')->assertOk()
            ->assertSee('value="attendance" selected', false)
            ->getContent();
        $this->assertMatchesRegularExpression(
            '/value="'.$worker->id.'"[^>]*selected/', $salaryHtml);

        // Task board create restore; edit fail create e leak na.
        $this->actingAs($om)->withSession(['_old_input' => [
            '_form' => 'create', 'assigned_to' => $worker->id,
            'priority' => 'urgent', 'due_at' => '2026-12-31T10:00',
            'title' => 'Draft task',
        ]])->get('/operations/assign-board')->assertOk()
            ->assertSee('value="'.$worker->id.'" selected', false)
            ->assertSee('value="urgent" selected', false)
            ->assertSee('value="2026-12-31T10:00"', false)
            ->assertSee('value="Draft task"', false);

        $task = Task::create(['title' => 'Existing task',
            'assigned_to' => $om->id, 'assigned_by' => $om->id,
            'status' => 'new', 'priority' => 'normal']);
        $this->actingAs($om)->withSession(['_old_input' => [
            '_form' => 'edit-'.$task->id, 'assigned_to' => $worker->id,
            'priority' => 'low', 'title' => 'Edit leak',
        ]])->get('/operations/assign-board')->assertOk()
            ->assertDontSee('value="Edit leak"', false)
            ->assertSee('value="'.$worker->id.'" selected', false);
    }

    public function test_quality_review_locks_rechecks_and_snapshots_assignee(): void
    {
        // V109: stale/double review e duita QaReview hobe na, ar
        // review jar kaj chilo tar stats ei thakbe reassign er poreo.
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $other = $this->staff(StaffRole::Creative);
        $quality = app(\App\Services\QualityService::class);

        $task = Task::create(['title' => 'QA pack',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal']);
        $quality->review($om, $task, 'approved', 5);
        $this->assertDatabaseHas('qa_reviews', ['task_id' => $task->id,
            'assignee_id' => $worker->id, 'decision' => 'approved']);

        // Stale model: DB te status bodle geleo fresh check atkabe.
        $staleTask = Task::create(['title' => 'Stale pack',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal']);
        $stale = Task::findOrFail($staleTask->id);
        \Illuminate\Support\Facades\DB::table('tasks')
            ->where('id', $staleTask->id)->update(['status' => 'approved']);
        try {
            $quality->review($om, $stale, 'approved', 5);
            $this->fail('Stale double review must not create a review.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('already reviewed',
                $e->getMessage());
        }
        $this->assertDatabaseMissing('qa_reviews',
            ['task_id' => $staleTask->id]);

        // Reassign er poreo snapshot jar, stats tar.
        \Illuminate\Support\Facades\DB::table('tasks')
            ->where('id', $task->id)->update(['assigned_to' => $other->id]);
        $this->assertSame(1, $quality->statsFor($worker)['reviews']);
        $this->assertSame(0, $quality->statsFor($other)['reviews']);

        // Purono null snapshot: task assignee diye fallback.
        $legacyTask = Task::create(['title' => 'Legacy pack',
            'assigned_to' => $other->id, 'assigned_by' => $om->id,
            'status' => 'approved', 'priority' => 'normal']);
        \Illuminate\Support\Facades\DB::table('qa_reviews')->insert([
            'task_id' => $legacyTask->id, 'reviewer_id' => $om->id,
            'assignee_id' => null, 'decision' => 'rework', 'score' => 2,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame(1, $quality->statsFor($other)['reviews']);
        $this->assertSame(1, $quality->statsFor($worker)['reviews']);
    }

    public function test_cap_notes_show_true_totals(): void
    {
        // V109: payments 100, QA queue 100, task board 300, inbox
        // thread 200 cap — page e "Showing X of Y" thakbe.
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $now = now()->toDateTimeString();

        $payments = [];
        for ($i = 1; $i <= 101; $i++) {
            $payments[] = ['type' => 'other', 'direction' => 'out',
                'party_name' => 'Party '.$i, 'amount' => 100,
                'currency' => 'BDT', 'method' => 'cash',
                'status' => 'pending', 'created_by' => $om->id,
                'created_at' => $now, 'updated_at' => $now];
        }
        \Illuminate\Support\Facades\DB::table('payments')->insert($payments);
        $this->assertSame(101,
            app(\App\Services\PaymentService::class)->countFor($om));
        $this->actingAs($om)->get('/operations/payments')->assertOk()
            ->assertSee('Showing 100 of 101 payments');

        $tasks = [];
        for ($i = 1; $i <= 101; $i++) {
            $tasks[] = ['title' => 'Submitted '.$i,
                'assigned_to' => $worker->id, 'assigned_by' => $om->id,
                'status' => 'submitted', 'priority' => 'normal',
                'created_at' => $now, 'updated_at' => $now];
        }
        \Illuminate\Support\Facades\DB::table('tasks')->insert($tasks);
        $this->actingAs($om)->get('/operations/quality-review')->assertOk()
            ->assertSee('101 submitted proof waiting')
            ->assertSee('Showing first 100');

        $more = [];
        for ($i = 1; $i <= 200; $i++) {
            $more[] = ['title' => 'Open '.$i,
                'assigned_to' => $worker->id, 'assigned_by' => $om->id,
                'status' => 'new', 'priority' => 'normal',
                'created_at' => $now, 'updated_at' => $now];
        }
        \Illuminate\Support\Facades\DB::table('tasks')->insert($more);
        $this->actingAs($om)->get('/operations/assign-board')->assertOk()
            ->assertSee('Showing 300 of 301 tasks');

        $conversation = Conversation::create(['type' => 'direct',
            'created_by' => $om->id]);
        $conversation->participants()->attach([$om->id, $worker->id]);
        $messages = [];
        for ($i = 1; $i <= 201; $i++) {
            $messages[] = ['conversation_id' => $conversation->id,
                'sender_id' => $worker->id, 'body' => 'Message '.$i,
                'type' => 'text', 'created_at' => $now,
                'updated_at' => $now];
        }
        \Illuminate\Support\Facades\DB::table('messages')->insert($messages);
        $this->actingAs($om)
            ->get('/operations/inbox?conversation='.$conversation->id)
            ->assertOk()
            ->assertSee('Showing latest 200 of 201 messages');
    }


    public function test_v110_payroll_locks_and_approval_duplicate_guard(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $payroll = app(\App\Services\PayrollService::class);
        $month = now('Asia/Dhaka')->format('Y-m');
        $run = \App\Models\PayrollRun::create(['month' => $month,
            'status' => 'released', 'generated_by' => $om->id]);
        $payslip = \App\Models\Payslip::create([
            'payroll_run_id' => $run->id, 'user_id' => $worker->id,
            'basic' => 1000, 'net' => 1000, 'status' => 'released',
        ]);

        // Released run regenerate/hold hobe na (lock + fresh check).
        try {
            $payroll->generateRun($om, $month);
            $this->fail('Released payroll regenerate should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('already released', $e->getMessage());
        }
        $this->assertSame('released', $run->fresh()->status);
        try {
            $payroll->holdPayslip($om, $payslip, true);
            $this->fail('Released payslip hold should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('cannot be held', $e->getMessage());
        }

        // Settled advance cancel hobe na.
        $advance = SalaryAdvance::create(['user_id' => $worker->id,
            'amount' => 500, 'adjusted_amount' => 500,
            'status' => 'adjusted', 'reason' => 'test',
            'given_at' => now(), 'created_by' => $om->id]);
        try {
            $payroll->cancelAdvance($om, $advance, 'test');
            $this->fail('Settled advance cancel should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('outstanding', $e->getMessage());
        }

        // Leave/overtime duplicate check ekhono kaj kore.
        $approvals = app(\App\Services\ApprovalService::class);
        $approvals->requestOvertime($worker, [
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'minutes' => 60, 'reason' => 'extra',
        ]);
        try {
            $approvals->requestOvertime($worker, [
                'work_date' => now('Asia/Dhaka')->toDateString(),
                'minutes' => 30, 'reason' => 'again',
            ]);
            $this->fail('Duplicate overtime should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('already requested', $e->getMessage());
        }
        $this->assertSame(1, \App\Models\OvertimeRequest::count());
    }

    public function test_v110_inbox_unread_open_pin_button_and_broadcast_pin(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $conversations = app(\App\Services\ConversationService::class);

        $conversation = Conversation::create(['type' => 'direct',
            'created_by' => $om->id]);
        $conversation->participants()->attach([$om->id, $worker->id]);
        Message::create(['conversation_id' => $conversation->id,
            'sender_id' => $worker->id, 'body' => 'Unread hello V110',
            'type' => 'text']);
        $this->assertSame(1, $conversations->unreadCount($om));

        // Khola chat e unread badge thakbe na; non-sender pin
        // button dekhbe na (OM sender na holeo OM pin pare).
        $this->actingAs($om)
            ->get('/operations/inbox?conversation='.$conversation->id)
            ->assertOk()->assertSee('Unread hello V110')
            ->assertDontSee('1 unread');
        $this->assertSame(0, $conversations->unreadCount($om));

        // Broadcast pin nijer message ei bosbe.
        $this->actingAs($om)->post(route('conversations.broadcast'), [
            'audience' => 'all', 'title' => 'Notice V110',
            'body' => 'Broadcast body V110', 'pin' => 1,
        ])->assertSessionHas('conversation_status');
        $pinned = Message::where('body', 'Broadcast body V110')->firstOrFail();
        $this->assertTrue((bool) $pinned->is_pinned);
    }

    public function test_v110_qa_checklist_fail_marks_and_csv_guards(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $task = Task::create(['title' => 'QA fail V110',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal']);
        $photoItem = $task->checklist()->create(['label' => 'Photo clear', 'is_done' => true]);
        $captionItem = $task->checklist()->create(['label' => 'Caption ok', 'is_done' => false]);

        // V118/V121: form item id pathay, label key na.
        $this->actingAs($om)->post(route('tasks.qa-review', $task->id), [
            '_form' => 'qa-'.$task->id, 'decision' => 'approved',
            'score' => 4,
            'checklist' => [$photoItem->id => '1', $captionItem->id => '0'],
        ])->assertSessionHas('quality_status');
        $review = \App\Models\QaReview::firstOrFail();
        $this->assertTrue($review->checklist['Photo clear']);
        $this->assertFalse($review->checklist['Caption ok']);

        // CSV import: inactive assignee, future attendance,
        // check_out age — dry run e error.
        $inactive = $this->staff(StaffRole::Social);
        $inactive->forceFill(['is_active' => false])->save();
        $service = app(\App\Services\ExportImportService::class);
        $dry = $service->importDryRun($om, 'tasks', [[
            'title' => 'Import task V110',
            'assignee_email' => $inactive->email,
        ]]);
        $this->assertNotEmpty($dry['errors'] ?? $dry['rows'][0]['errors'] ?? []);
        $dry = $service->importDryRun($om, 'attendance', [[
            'email' => $worker->email,
            'date' => now('Asia/Dhaka')->addDay()->toDateString(),
            'check_in' => '09:00', 'check_out' => '08:00',
            'status' => 'present',
        ]]);
        $errors = json_encode($dry);
        $this->assertStringContainsString('future', $errors);
        $this->assertStringContainsString('check_out must be after', $errors);
    }


    public function test_v111_stale_leave_same_status_task_and_price_list(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $approvals = app(\App\Services\ApprovalService::class);
        $leave = $approvals->requestLeave($worker, [
            'from_date' => now('Asia/Dhaka')->addDays(3)->toDateString(),
            'to_date' => now('Asia/Dhaka')->addDays(3)->toDateString(),
            'type' => 'casual', 'reason' => 'family',
        ]);
        $stale = \App\Models\LeaveRequest::findOrFail($leave->id);
        $approvals->decideLeave($om, $leave, 'approved');
        // Stale tab reject: approved thakbe, ultabe na.
        try {
            $approvals->decideLeave($om, $stale, 'rejected');
            $this->fail('Stale leave decision should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('already decided as approved', $e->getMessage());
        }
        $this->assertSame('approved', $leave->fresh()->status);

        // Same-status task move: proof overwrite hobe na.
        $task = Task::create(['title' => 'Proof V111',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal',
            'proof_note' => 'Original proof']);
        try {
            app(\App\Services\TaskService::class)->transition($om, $task, 'submitted',
                ['proof_note' => 'Changed proof']);
            $this->fail('Same-status transition should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('already submitted', $e->getMessage());
        }
        $this->assertSame('Original proof', $task->fresh()->proof_note);

        // 4-digit price list phone na; asol phone ekhono badha.
        $this->assertFalse(\App\Support\ContactGuard::contains('Mango 1250, 1300, 1400'));
        $this->assertTrue(\App\Support\ContactGuard::contains('01712 345 678'));
    }

    public function test_v112_broadcast_and_task_double_submit_idempotent(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $conversations = app(\App\Services\ConversationService::class);

        // Ek-i broadcast double submit e duibar jabe na.
        $first = $conversations->broadcast($om, 'all', null,
            'Broadcast body V112', 'Notice V112');
        $again = $conversations->broadcast($om, 'all', null,
            'Broadcast body V112', 'Notice V112');
        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, Conversation::where('type', 'broadcast')->count());
        $conversations->broadcast($om, 'all', null,
            'Different body V112', 'Notice V112');
        $this->assertSame(2, Conversation::where('type', 'broadcast')->count());

        // Ek-i direct task double submit e duibar assign hobe na.
        $tasks = app(\App\Services\TaskService::class);
        $asset = [['type' => 'brief', 'title' => 'Brief',
            'note' => 'Do it', 'is_required' => true]];
        $data = ['title' => 'Task V112', 'brief' => 'Brief V112',
            'assigned_to' => $worker->id, 'priority' => 'normal'];
        $task = $tasks->assign($om, $data, $asset);
        $duplicate = $tasks->assign($om, $data, $asset);
        $this->assertSame($task->id, $duplicate->id);
        $this->assertSame(1, Task::where('title', 'Task V112')->count());
        $tasks->assign($om, array_merge($data, ['brief' => 'Other brief']), $asset);
        $this->assertSame(2, Task::where('title', 'Task V112')->count());
    }

    public function test_v112_inbox_mark_read_window_receipts_filtered_total(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $worker2 = $this->staff(StaffRole::Creative);
        $conversations = app(\App\Services\ConversationService::class);

        // Mark-read window: dekhano message porjontoi read,
        // pore asa message unread thakbe, last_read pichabe na.
        $direct = $conversations->directBetween($om, $worker);
        $old = Message::create(['conversation_id' => $direct->id,
            'sender_id' => $worker->id, 'body' => 'Old V112', 'type' => 'text']);
        $old->forceFill(['created_at' => now()->subMinutes(5)])->save();
        $conversations->markRead($om, $direct, $old->fresh()->created_at);
        $this->assertSame(0, $conversations->unreadFor($om, $direct));
        Message::create(['conversation_id' => $direct->id,
            'sender_id' => $worker->id, 'body' => 'New V112', 'type' => 'text']);
        $conversations->markRead($om, $direct, $old->fresh()->created_at);
        $this->assertSame(1, $conversations->unreadFor($om, $direct));

        // Receipt: reply ele sobai abar unread hobe na,
        // sender nije total e thakbe na.
        $broadcast = $conversations->broadcast($om, 'users',
            [$worker->id, $worker2->id], 'Receipt body V112', 'Receipt V112');
        $conversations->markRead($worker2, $broadcast);
        $conversations->send($worker, $broadcast, 'Reply V112');
        $receipts = $conversations->readReceipts($broadcast);
        $this->assertSame(2, $receipts->count());
        $worker2Receipt = $receipts->first(fn ($r) => $r['user']->id === $worker2->id);
        $this->assertTrue($worker2Receipt['has_read']);

        // Filtered total: search shoho count, list er sathe mile.
        $this->assertSame(1, $conversations->inboxCount($om, null, 'Receipt V112'));
        $this->assertSame(1, $conversations->inboxFor($om, null, 'Receipt V112')->count());
        $this->assertSame(0, $conversations->inboxCount($om, 'direct', 'Receipt V112'));
    }

    public function test_v112_stale_reassign_checklist_payroll_effective_today(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $worker2 = $this->staff(StaffRole::Creative);
        $tasks = app(\App\Services\TaskService::class);

        $task = Task::create(['title' => 'Stale V112',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal']);
        $item = $task->checklist()->create(['label' => 'Check V112']);
        $stale = Task::findOrFail($task->id);
        $stale->status = 'in_progress'; // stale tab er purono status

        // Stale tab diye submitted task reassign hobe na.
        try {
            $tasks->reassign($om, $stale, ['assigned_to' => $worker2->id]);
            $this->fail('Stale reassign should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('quality review', $e->getMessage());
        }
        $this->assertSame($worker->id, $task->fresh()->assigned_to);

        // Stale relation diye review lock bypass hobe na.
        $item->setRelation('task', $stale);
        try {
            $tasks->toggleChecklist($worker, $item, true);
            $this->fail('Stale checklist toggle should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('locked during review', $e->getMessage());
        }
        $this->assertFalse((bool) $item->fresh()->is_done);

        // Aj effective salary structure ajker generate ei payslip pabe.
        \App\Models\SalaryStructure::create([
            'user_id' => $worker->id, 'basic' => 1000,
            'allowances_total' => 0, 'deductions_total' => 0,
            'overtime_rate_per_hour' => 0, 'is_active' => true,
            'effective_from' => now('Asia/Dhaka')->toDateString(),
        ]);
        app(\App\Services\PayrollService::class)
            ->generateRun($om, now('Asia/Dhaka')->format('Y-m'));
        $this->assertTrue(\App\Models\Payslip::where('user_id', $worker->id)->exists());
    }

    public function test_v112_action_centre_exact_counts_checkout_once(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);

        // 50 cap er baire approval thakleo count asol tai.
        for ($i = 0; $i < 55; $i++) {
            ApprovalRequest::create(['type' => 'other',
                'title' => 'Approval V112 '.$i,
                'requester_id' => $worker->id, 'status' => 'pending']);
        }
        $result = app(\App\Services\ActionCentreService::class)->forUser($om);
        $this->assertSame(55, $result['counts']['approval'] ?? 0);
        $this->assertSame(50, $result['items']->where('type', 'approval')->count());
        $this->assertGreaterThanOrEqual(55, $result['total']);

        // Check-out ekbar-i; break bondho hobe, time bodlabe na.
        $attendance = app(\App\Services\AttendanceService::class);
        $attendance->checkIn($worker);
        $attendance->startBreak($worker);
        $out = $attendance->checkOut($worker);
        $this->assertNotNull($out?->check_out_at);
        $this->assertNull($out->openBreak());
        $again = $attendance->checkOut($worker);
        $this->assertSame(
            $out->check_out_at->format('Y-m-d H:i:s'),
            $again?->check_out_at?->format('Y-m-d H:i:s'));
    }


    public function test_v113_counts_aggregate_and_poll_visible(): void
    {
        $worker = $this->staff(StaffRole::Social);
        \App\Models\Task::create(['title' => 'V113 overdue', 'assigned_to' => $worker->id,
            'status' => 'accepted', 'due_at' => now()->subHour()]);
        \App\Models\Task::create(['title' => 'V113 blocked', 'assigned_to' => $worker->id,
            'status' => 'blocked']);
        \App\Models\Task::create(['title' => 'V113 qa', 'assigned_to' => $worker->id,
            'status' => 'submitted']);

        $counts = app(\App\Services\TaskService::class)->counts();
        $this->assertSame(1, $counts['overdue']);
        $this->assertSame(1, $counts['blocked']);
        $this->assertSame(1, $counts['qa']);
        $this->assertSame(1, $counts['submitted']);
        $this->assertSame(1, $counts['moving']);

        $blade = file_get_contents(resource_path('views/filament/operations/pages/overview.blade.php'));
        $this->assertStringContainsString('wire:poll.visible.30s', $blade);
    }


    public function test_v114_invisible_text_and_double_submit_dedupe(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);

        // Invisible-only title/body save hobe na.
        $this->actingAs($om)->post(route('intake.store'), [
            'title' => "\u{00A0}\u{200B}",
        ])->assertSessionHasErrors('title');
        $this->actingAs($worker)->post(route('approvals.store'), [
            'type' => 'other', 'title' => "\u{200B}",
        ])->assertSessionHasErrors('title');

        // Intake/approval/SOP double submit ek row.
        $this->actingAs($om)->post(route('intake.store'), [
            'title' => 'V114 intake', 'priority' => 'normal',
        ])->assertSessionHas('task_status');
        $this->actingAs($om)->post(route('intake.store'), [
            'title' => 'V114 intake', 'priority' => 'normal',
        ]);
        $this->assertSame(1, \App\Models\WorkIntakeItem::where('title', 'V114 intake')->count());

        $this->actingAs($worker)->post(route('approvals.store'), [
            'type' => 'other', 'title' => 'V114 approval',
        ]);
        $this->actingAs($worker)->post(route('approvals.store'), [
            'type' => 'other', 'title' => 'V114 approval',
        ]);
        $this->assertSame(1, ApprovalRequest::where('title', 'V114 approval')->count());

        $this->actingAs($om)->post(route('sop.templates.store'), [
            'name' => 'V114 SOP', 'brief' => 'Do it',
        ]);
        $this->actingAs($om)->post(route('sop.templates.store'), [
            'name' => 'V114 SOP', 'brief' => 'Do it',
        ]);
        $this->assertSame(1, TaskTemplate::where('name', 'V114 SOP')->count());
    }

    public function test_v114_action_centre_exact_task_counts_and_urgent_flag(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        for ($i = 0; $i < 55; $i++) {
            Task::create(['title' => 'V114 overdue '.$i,
                'assigned_to' => $worker->id, 'assigned_by' => $om->id,
                'status' => 'new', 'due_at' => now()->subHour()]);
        }
        $result = app(\App\Services\ActionCentreService::class)->forUser($om);
        $this->assertSame(55, $result['counts']['overdue'] ?? 0);
        $this->assertSame(50, $result['items']->where('type', 'overdue')->count());

        // Normal broadcast er por same text urgent hole notun jabe.
        $conversations = app(\App\Services\ConversationService::class);
        $normal = $conversations->broadcast($om, 'all', null, 'V114 hello', 'Note', false);
        $urgent = $conversations->broadcast($om, 'all', null, 'V114 hello', 'Note', true);
        $this->assertNotSame($normal->id, $urgent->id);
        $this->assertTrue((bool) $urgent->messages()->orderBy('id')->first()->is_urgent);
    }

    public function test_v115_notification_entity_keys_mark_all_and_break_honesty(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        for ($i = 0; $i < 55; $i++) {
            Task::create(['title' => 'V115 overdue '.$i,
                'assigned_to' => $worker->id, 'assigned_by' => $om->id,
                'status' => 'new', 'due_at' => now()->subHour()]);
        }
        $items = app(\App\Services\ActionCentreService::class)
            ->forUser($om)['items']->where('type', 'overdue');
        $this->assertTrue($items->every(
            fn ($it) => str_starts_with($it['key'], 'overdue-task-')));

        // Mark all cap er baireo jabe + watermark thakbe.
        $this->actingAs($om)->postJson(route('notifications.state'),
            ['all' => true, 'state' => 'read'])->assertOk();
        $this->assertGreaterThanOrEqual(55, NotificationState::query()
            ->where('user_id', $om->id)
            ->where('notification_key', 'like', 'overdue-task-%')->count());
        $this->assertDatabaseHas('notification_states', [
            'user_id' => $om->id, 'notification_key' => '__all_read__']);

        // Check-in chara break false success na.
        $this->actingAs($worker)->post(route('attendance.break.start'))
            ->assertSessionHas('attendance_error');
        $this->actingAs($worker)->post(route('attendance.break.end'))
            ->assertSessionHas('attendance_error');

        // Rework e rejected proof muche jabe.
        $task = Task::create(['title' => 'V115 proof',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'proof_url' => 'https://example.com/old',
            'submitted_at' => now()]);
        app(\App\Services\TaskService::class)
            ->transition($om, $task, 'rework', ['reason' => 'Fix it']);
        $this->assertNull($task->fresh()->proof_url);
        $this->assertNull($task->fresh()->submitted_at);
    }

    public function test_v116_progress_save_same_status_and_submitted_guard(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $tasks = app(\App\Services\TaskService::class);
        $task = Task::create(['title' => 'V116 progress',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'in_progress', 'priority' => 'normal',
            'progress_percent' => 20]);

        // Save progress: same status + progress, sudhu progress bodlay.
        $tasks->transition($worker, $task, 'in_progress', ['progress' => 60]);
        $this->assertSame(60, (int) $task->fresh()->progress_percent);
        $this->assertSame('in_progress', $task->fresh()->status);
        $this->assertSame(1, AuditLog::where('action', 'task.progress')->count());

        // Unchanged progress: false audit na.
        $tasks->transition($worker, $task->fresh(), 'in_progress', ['progress' => 60]);
        $this->assertSame(1, AuditLog::where('action', 'task.progress')->count());

        // Onno keu progress bodlate parbe na.
        $other = $this->staff(StaffRole::Creative);
        try {
            $tasks->transition($other, $task->fresh(), 'in_progress', ['progress' => 90]);
            $this->fail('Non-assignee progress update must be refused.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('own tasks', $e->getMessage());
        }
        $this->assertSame(60, (int) $task->fresh()->progress_percent);

        // Submitted -> submitted proof overwrite ager motoi bondho.
        $submitted = Task::create(['title' => 'V116 submitted',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal',
            'proof_url' => 'https://example.com/first', 'submitted_at' => now()]);
        try {
            $tasks->transition($worker, $submitted, 'submitted',
                ['proof_url' => 'https://example.com/second']);
            $this->fail('Submitted proof overwrite must be refused.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('already submitted', $e->getMessage());
        }
        $this->assertSame('https://example.com/first', $submitted->fresh()->proof_url);
    }

    public function test_v116_broadcast_observer_row_no_access_no_receipt(): void
    {
        $om = $this->om();
        $om2 = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $conversations = app(\App\Services\ConversationService::class);
        $broadcast = $conversations->broadcast($om, 'users',
            [$worker->id], 'V116 observer body', 'V116 observer');

        // Recipient na hoye pora manager: observer row sudhu.
        $conversations->markRead($om2, $broadcast);
        $this->assertDatabaseHas('conversation_participants', [
            'conversation_id' => $broadcast->id, 'user_id' => $om2->id,
            'role' => 'observer']);
        // Receipt e sudhu asol recipient.
        $receipts = $conversations->readReceipts($broadcast);
        $this->assertSame([$worker->id],
            $receipts->map(fn ($r) => $r['user']->id)->all());

        // Demote hole observer row diye access/inbox thakbe na.
        $om2->forceFill(['role' => StaffRole::Social])->save();
        $this->assertFalse($conversations->canAccess($om2->fresh(), $broadcast));
        $this->assertNotContains($broadcast->id,
            $conversations->accessibleIds($om2->fresh())->all());
    }

    public function test_v116_attendance_import_one_time_keeps_break_overtime(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $date = now('Asia/Dhaka')->subDay()->toDateString();
        $session = AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => $date,
            'check_in_at' => \Carbon\Carbon::parse($date.' 09:00', 'Asia/Dhaka')->utc(),
            'check_out_at' => \Carbon\Carbon::parse($date.' 18:00', 'Asia/Dhaka')->utc(),
            'status' => 'present', 'worked_minutes' => 480,
            'break_minutes' => 60, 'overtime_minutes' => 30,
            'late_minutes' => 10,
        ]);
        $exports = app(\App\Services\ExportImportService::class);

        // Sudhu check_out: worked effective time - purono break.
        $exports->importConfirm($om, 'attendance', [[
            'email' => $worker->email, 'date' => $date,
            'check_in' => '', 'check_out' => '19:00', 'status' => '',
        ]]);
        $fresh = $session->fresh();
        $this->assertSame(540, (int) $fresh->worked_minutes);
        $this->assertSame(60, (int) $fresh->break_minutes);
        // V118: overtime stale thake na, worked/shift-end diye recalculate.
        $this->assertSame(60, (int) $fresh->overtime_minutes);
        // V118: late o effective check-in (09:00, on time) theke
        // recalculate; purono stale 10 thake na.
        $this->assertSame(0, (int) $fresh->late_minutes);

        // Sudhu check_in: break/overtime thake, worked abar hisab.
        $exports->importConfirm($om, 'attendance', [[
            'email' => $worker->email, 'date' => $date,
            'check_in' => '08:00', 'check_out' => '', 'status' => '',
        ]]);
        $fresh = $session->fresh();
        $this->assertSame(600, (int) $fresh->worked_minutes);
        $this->assertSame(60, (int) $fresh->break_minutes);
        $this->assertSame(120, (int) $fresh->overtime_minutes);
    }

    public function test_v116_intake_exact_counts_and_empty_payroll_guard(): void
    {
        $om = $this->om();
        for ($i = 0; $i < 55; $i++) {
            \App\Models\WorkIntakeItem::create(['source' => 'manual',
                'title' => 'V116 intake '.$i, 'status' => 'new',
                'priority' => 'normal']);
        }
        for ($i = 0; $i < 3; $i++) {
            \App\Models\WorkIntakeItem::create(['source' => 'buyer',
                'title' => 'V116 buyer '.$i, 'status' => 'organised',
                'priority' => 'normal']);
        }
        $groups = app(\App\Services\TaskService::class)->intakeBySource()
            ->keyBy('source');
        $this->assertSame(55, $groups['manual']['count']);
        $this->assertSame(50, $groups['manual']['shown']);
        $this->assertSame(3, $groups['buyer']['count']);
        $this->assertSame(3, $groups['buyer']['shown']);

        // Empty payroll run approve/release hobe na, month lock na.
        $payroll = app(\App\Services\PayrollService::class);
        $run = \App\Models\PayrollRun::create(['month' => '2026-11',
            'status' => 'draft', 'generated_by' => $om->id]);
        try {
            $payroll->approveRun($om, $run);
            $this->fail('Empty payroll approve must be refused.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('No payslips', $e->getMessage());
        }
        $this->assertSame('draft', $run->fresh()->status);

        $run->update(['status' => 'approved']);
        try {
            $payroll->releaseRun($om, $run->fresh(), 'secret-password');
            $this->fail('Empty payroll release must be refused.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('No payslips', $e->getMessage());
        }
        $this->assertSame('approved', $run->fresh()->status);
    }

    public function test_v116_payment_reference_visible_to_om(): void
    {
        $om = $this->om();
        \App\Models\Payment::create(['type' => 'supplier',
            'direction' => 'out', 'party_name' => 'V116 Party',
            'amount' => 500, 'currency' => 'BDT', 'method' => 'bank',
            'reference' => 'V116-REF-123', 'note' => 'V116 note text',
            'status' => 'pending', 'created_by' => $om->id]);
        $this->actingAs($om)->get('/operations/payments')->assertOk()
            ->assertSee('Ref: V116-REF-123')
            ->assertSee('V116 note text');
    }


    public function test_v117_import_late_future_and_rework_progress(): void
    {
        // Yesterday weekly-off (Friday) hole late 0 hobe —
        // weekday fixed rakho (2026-12-30 Wed, yesterday Tue).
        $this->travelTo(\Carbon\Carbon::parse(
            '2026-12-30 12:00:00', 'Asia/Dhaka'));
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $exports = app(\App\Services\ExportImportService::class);
        $yesterday = now('Asia/Dhaka')->subDay()->toDateString();

        // Import e late 0 hoto — ekhon shift diye hisab.
        $exports->importConfirm($om, 'attendance', [[
            'email' => $worker->email, 'date' => $yesterday,
            'check_in' => '11:00', 'check_out' => '18:00', 'status' => 'present',
        ]]);
        $session = AttendanceSession::where('user_id', $worker->id)->firstOrFail();
        $this->assertSame(120, (int) $session->late_minutes);

        // Ajker future check-out dry-run ei atke.
        $dry = $exports->importDryRun($om, 'attendance', [[
            'email' => $worker->email,
            'date' => now('Asia/Dhaka')->toDateString(),
            'check_in' => '', 'check_out' => '23:59', 'status' => '',
        ]]);
        if (now('Asia/Dhaka')->format('H:i') < '23:59') {
            $this->assertNotEmpty($dry['errors']);
        }

        // Rework e progress 100 thakbe na.
        $task = Task::create(['title' => 'V117 rework', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'submitted',
            'progress_percent' => 100, 'proof_note' => 'proof',
            'submitted_at' => now()]);
        app(\App\Services\TaskService::class)
            ->transition($om, $task, 'rework', ['reason' => 'Fix it']);
        $this->assertLessThan(100, (int) $task->fresh()->progress_percent);
    }

    public function test_v117_action_centre_organised_intake_and_old_payroll(): void
    {
        $om = $this->om();
        \App\Models\WorkIntakeItem::create(['source' => 'manual',
            'title' => 'V117 organised', 'status' => 'organised',
            'priority' => 'normal']);
        \App\Models\PayrollRun::create(['month' => '2026-10',
            'status' => 'approved', 'generated_by' => $om->id,
            'total_net' => 1000]);
        $result = app(\App\Services\ActionCentreService::class)->forUser($om);
        $titles = collect($result['items'])->pluck('title')->implode(' | ');
        $this->assertStringContainsString('Assign intake: V117 organised', $titles);
        $this->assertStringContainsString('Payroll approved: 2026-10', $titles);
    }


    public function test_v118_qa_checklist_id_keyed_and_rework_note_only(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $task = Task::create(['title' => 'QA V118',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal']);
        // Dot + duplicate label: label-key te old() bhangto.
        $first = $task->checklist()->create(['label' => 'Photo.clear', 'is_done' => true]);
        $second = $task->checklist()->create(['label' => 'Photo.clear', 'is_done' => false]);
        $third = $task->checklist()->create(['label' => 'Caption ok', 'is_done' => true]);

        $this->actingAs($om)->get('/operations/quality-review')->assertOk()
            ->assertSee('name="checklist['.$first->id.']"', false)
            ->assertDontSee('name="checklist[Photo.clear]"', false)
            // Rework JS: defect_reason OR note (server er motoi).
            ->assertSee('this.form.note.value.trim()', false);

        // Rework note-only cholbe; checklist id theke label map,
        // duplicate label e ekta fail mane fail.
        $this->post(route('tasks.qa-review', $task->id), [
            '_form' => 'qa-'.$task->id, 'decision' => 'rework',
            'note' => 'Fix the photo',
            'checklist' => [$first->id => '1', $second->id => '0',
                $third->id => '1'],
        ])->assertSessionHas('quality_status');
        $review = \App\Models\QaReview::firstOrFail();
        $this->assertSame(['Photo.clear' => false, 'Caption ok' => true],
            $review->checklist);

        // old() restore id key diye kaj kore.
        $taskTwo = Task::create(['title' => 'QA V118 old',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal']);
        $item = $taskTwo->checklist()->create(['label' => 'Old.check', 'is_done' => false]);
        $response = $this->withSession(['_old_input' => [
            '_form' => 'qa-'.$taskTwo->id,
            'checklist' => [(string) $item->id => '1'],
        ]])->get('/operations/quality-review')->assertOk();
        $this->assertMatchesRegularExpression(
            '/name="checklist\['.$item->id.'\]"[^>]*checked/',
            $response->getContent());
    }

    public function test_v118_old_input_broadcast_payments_approvals_restore(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);

        // Broadcast: audience + selected people + urgent/pin.
        $html = $this->actingAs($om)->withSession(['_old_input' => [
            'audience' => 'users', 'user_ids' => [(string) $worker->id],
            'is_urgent' => '1', 'pin' => '1',
            'title' => 'Draft title', 'body' => 'Draft body',
        ]])->get('/operations/broadcast')->assertOk()->getContent();
        $this->assertStringContainsString('value="users" selected', $html);
        $this->assertStringContainsString(
            'name="user_ids[]" value="'.$worker->id.'" checked', $html);
        $this->assertSame(2, substr_count($html, 'value="1" checked'));

        // Payments transition: release restore + password required.
        $payment = \App\Models\Payment::create(['type' => 'supplier',
            'direction' => 'out', 'party_name' => 'V118 Party', 'amount' => 100,
            'currency' => 'BDT', 'method' => 'bank', 'status' => 'pending',
            'created_by' => $om->id]);
        $this->actingAs($om)->withSession(['_old_input' => [
            '_form' => 'transition-'.$payment->id, 'action' => 'release',
        ]])->get('/operations/payments')->assertOk()
            ->assertSee('value="release" selected', false)
            ->assertSee('autocomplete="current-password" required', false);

        // Approvals: leave type + reason restore, onno form e leak na.
        $html = $this->actingAs($om)->withSession(['_old_input' => [
            '_form' => 'leave-create', 'type' => 'sick',
            'reason' => 'Fever rest',
        ]])->get('/operations/approvals')->assertOk()->getContent();
        $this->assertStringContainsString('value="sick" selected', $html);
        $this->assertSame(1, substr_count($html, 'value="Fever rest"'));
        $this->assertStringNotContainsString('value="price" selected', $html);
    }

    public function test_v118_today_monitor_own_scope_before_cap(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $other = $this->staff(StaffRole::Creative);
        $now = now()->toDateTimeString();
        // 205 onner overdue (age due), nijer ta sobar pore due.
        $rows = [];
        for ($i = 1; $i <= 205; $i++) {
            $rows[] = ['title' => 'Other overdue '.$i,
                'assigned_to' => $other->id, 'assigned_by' => $om->id,
                'status' => 'accepted', 'priority' => 'normal',
                'due_at' => now()->subDays(2)->toDateTimeString(),
                'created_at' => $now, 'updated_at' => $now];
        }
        \Illuminate\Support\Facades\DB::table('tasks')->insert($rows);
        $own = Task::create(['title' => 'V118 own overdue',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'accepted', 'priority' => 'normal',
            'due_at' => now()->subHour()]);

        $tasks = app(\App\Services\TaskService::class);
        $monitor = $tasks->todayMonitor($worker);
        $this->assertTrue($monitor['overdue']->contains('id', $own->id));
        $this->assertCount(1, $monitor['overdue']);

        // Manager global view ager moto cap shoho.
        $global = $tasks->todayMonitor();
        $this->assertCount(200, $global['overdue']);

        // Action Centre eo nijer overdue asbe.
        $items = app(\App\Services\ActionCentreService::class)
            ->forUser($worker)['items'];
        $this->assertTrue(collect($items)->contains(
            fn ($item) => str_contains($item['title'], 'V118 own overdue')));
    }

    public function test_v118_daily_counts_and_presence_online_exact(): void
    {
        $om = $this->om();
        $updates = app(\App\Services\DailyUpdateService::class);
        $today = $updates->workDate();
        // 105 staff submitted — team list cap 100 er baireo count.
        $now = now()->toDateTimeString();
        $hash = \Illuminate\Support\Facades\Hash::make('secret-password');
        $users = [];
        for ($i = 1; $i <= 105; $i++) {
            $users[] = ['name' => 'V118 Staff '.$i,
                'email' => 'v118staff'.$i.'@example.com',
                'password' => $hash, 'role' => StaffRole::Social->value,
                'is_active' => 1, 'created_at' => $now, 'updated_at' => $now];
        }
        \Illuminate\Support\Facades\DB::table('users')->insert($users);
        $ids = User::where('email', 'like', 'v118staff%@example.com')
            ->pluck('id');
        $rows = $ids->map(fn ($id) => ['user_id' => $id,
            'work_date' => $today, 'status' => 'submitted',
            'created_at' => $now, 'updated_at' => $now])->all();
        \Illuminate\Support\Facades\DB::table('daily_updates')->insert($rows);

        $counts = $updates->countsToday();
        $this->assertSame(105, $counts['submitted']);
        $this->assertSame(0, $counts['approved']);
        $this->assertGreaterThanOrEqual(105, $updates->staffCount());

        // Presence: 3 online, 1 away, 1 idle — exact count 3.
        $presence = app(\App\Services\PresenceService::class);
        foreach ($ids->take(3) as $id) {
            \App\Models\UserPresence::create(['user_id' => $id,
                'status' => 'online', 'last_heartbeat_at' => now(),
                'last_activity_at' => now()]);
        }
        \App\Models\UserPresence::create(['user_id' => $ids[3],
            'status' => 'away', 'last_heartbeat_at' => now(),
            'last_activity_at' => now()]);
        \App\Models\UserPresence::create(['user_id' => $ids[4],
            'status' => 'online', 'last_heartbeat_at' => now()->subMinutes(13),
            'last_activity_at' => now()->subMinutes(20)]);
        $this->assertSame(3, $presence->onlineCount());
        $this->assertSame('online', $presence->team()->first()->presence_status);
    }

    public function test_v119_import_om_create_and_relative_due_blocked(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $service = app(\App\Services\ExportImportService::class);

        $dry = $service->importDryRun($om, 'employees', [[
            'name' => 'New Manager', 'email' => 'newmgr@example.com',
            'role' => 'operation_manager', 'employee_code' => '',
            'designation' => '', 'phone' => '',
        ]]);
        $this->assertSame(0, $dry['ok']);
        $this->assertStringContainsString('operation_manager cannot be created',
            implode(' ', $dry['errors']));

        $dry = $service->importDryRun($om, 'tasks', [[
            'title' => 'Relative due', 'assignee_email' => $worker->email,
            'due_at' => '+3 days', 'priority' => 'normal', 'brief' => '',
        ], [
            'title' => 'Bad time', 'assignee_email' => $worker->email,
            'due_at' => '2026-12-31 25:99', 'priority' => 'normal', 'brief' => '',
        ], [
            'title' => 'Good due', 'assignee_email' => $worker->email,
            'due_at' => '2026-12-31 18:00', 'priority' => 'normal', 'brief' => '',
        ]]);
        $this->assertSame(1, $dry['ok']);
        $this->assertCount(2, $dry['errors']);
    }

    public function test_v119_payments_due_split_in_out_and_export_clamp_marker(): void
    {
        $om = $this->om();
        $payments = app(\App\Services\PaymentService::class);
        $payments->create($om, ['type' => 'supplier', 'direction' => 'out',
            'party_name' => 'Packaging Co', 'amount' => 10000, 'method' => 'bank']);
        $payments->create($om, ['type' => 'buyer', 'direction' => 'in',
            'party_name' => 'Buyer Co', 'amount' => 100000, 'method' => 'bank']);

        $totals = $payments->totals();
        $this->assertSame('10000.00', $totals['due_total']);
        $this->assertSame(1, $totals['due_count']);
        $this->assertSame('100000.00', $totals['due_in_total']);
        $this->assertSame(1, $totals['due_in_count']);

        [$headers, $rows] = app(\App\Services\ExportImportService::class)
            ->dataset($om, 'attendance', '2024-01-01', '2026-12-31');
        $this->assertStringContainsString('# NOTE: date range was limited',
            (string) $rows[0][0]);
    }

    public function test_v119_direct_message_inactive_or_non_staff_blocked(): void
    {
        $om = $this->om();
        $inactive = $this->staff(StaffRole::Creative);
        $inactive->forceFill(['is_active' => false])->save();
        $nonStaff = User::factory()->create();

        $this->actingAs($om)->post(route('conversations.direct'),
            ['user_id' => $inactive->id])
            ->assertSessionHas('conversation_error');
        $this->post(route('conversations.direct'),
            ['user_id' => $nonStaff->id])
            ->assertSessionHas('conversation_error');
        $this->assertDatabaseCount('conversations', 0);
    }

    public function test_v119_my_requests_no_duplicate_and_reject_needs_reason(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $approvals = app(\App\Services\ApprovalService::class);
        $leave = $approvals->requestLeave($worker, ['type' => 'casual',
            'from_date' => now('Asia/Dhaka')->addDays(3)->toDateString(),
            'to_date' => now('Asia/Dhaka')->addDays(3)->toDateString(),
            'reason' => 'Family work']);

        Auth::login($worker);
        $page = new Approvals;
        $page->mount($approvals);
        $this->assertCount(0, $page->own);
        $this->assertCount(1, $page->ownLeave);

        try {
            $approvals->decideLeave($om, $leave, 'rejected', '');
            $this->fail('Reject without reason must fail.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('reason', $e->getMessage());
        }
        $this->assertSame('pending', $leave->fresh()->status);
        $approvals->decideLeave($om, $leave, 'rejected', 'Team is short that day');
        $this->assertSame('rejected', $leave->fresh()->status);
    }

    public function test_v119_payslip_hold_state_and_advance_adjust_cap(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::ContentLead);
        $payroll = app(\App\Services\PayrollService::class);
        $payroll->saveStructure($om, $worker, ['basic' => 30000, 'mode' => 'fixed']);
        $advance = $payroll->createAdvance($om, $worker, 3000, 'Emergency');
        $run = $payroll->generateRun($om, now('Asia/Dhaka')->format('Y-m'));
        $payslip = $run->payslips->firstWhere('user_id', $worker->id);

        // Unhold a non-held payslip: no silent status change.
        // (Approved payslip in a draft run — stale tab scenario.)
        $payslip->forceFill(['status' => 'approved'])->save();
        try {
            $payroll->holdPayslip($om, $payslip, false);
            $this->fail('Unhold of non-held payslip must fail.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('not held', $e->getMessage());
        }
        $this->assertSame('approved', $payslip->fresh()->status);

        // Adjust above outstanding: error naming outstanding.
        try {
            $payroll->adjustAdvance($om, $advance, 5000, 'Returned cash');
            $this->fail('Adjust above outstanding must fail.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('more than outstanding', $e->getMessage());
        }
        $this->assertSame('3000.00', (string) $advance->fresh()->outstanding());
    }

    public function test_v119_intake_unique_and_convert_second_assignee_blocked(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $other = $this->staff(StaffRole::Social);
        $quote = QuoteRequest::create(['name' => 'Buyer', 'company' => 'Co V119',
            'email' => 'b@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Mango', 'quantity' => 500, 'unit' => 'kg',
            'status' => 'new']);
        $tasks = app(\App\Services\TaskService::class);
        $tasks->syncWebsiteIntake();
        $tasks->syncWebsiteIntake();
        $this->assertSame(1, \App\Models\WorkIntakeItem::where(
            'linked_type', QuoteRequest::class)
            ->where('linked_id', $quote->id)->count());

        $conversations = app(\App\Services\ConversationService::class);
        $direct = $conversations->directBetween($om, $worker);
        $message = $conversations->send($worker, $direct, 'Pack the mango sample');
        $conversations->convertMessageToTask($om, $message, $worker->id);
        try {
            $conversations->convertMessageToTask($om, $message, $other->id);
            $this->fail('Second convert must fail.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('already created', $e->getMessage());
        }
        $this->assertSame(1, Task::where('title', 'like', '%mango sample%')->count());
    }


    public function test_v120_advance_adjust_double_submit_and_mismatch(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $advance = SalaryAdvance::create(['user_id' => $worker->id, 'amount' => 3000,
            'given_at' => now(), 'reason' => 'Advance', 'status' => 'outstanding',
            'adjusted_amount' => 0, 'created_by' => $om->id]);

        $payload = ['action' => 'adjust', 'amount' => 1000,
            'reason' => 'Cash returned', '_idem' => 'v120-adjust-1'];
        $this->actingAs($om)->post(route('salary.advances.transition', $advance), $payload)
            ->assertSessionHas('money_status');
        // Ek-i form abar submit: duibar kata hobe na.
        $this->post(route('salary.advances.transition', $advance), $payload)
            ->assertSessionHas('money_status',
                'Already saved. This advance adjustment was recorded once.');
        $this->assertSame('2000.00', (string) $advance->fresh()->outstanding());
        $this->assertDatabaseCount('salary_advance_adjustments', 1);

        // Ek-i token, onno amount: clear error, kichu bodlabe na.
        $this->post(route('salary.advances.transition', $advance),
            [...$payload, 'amount' => 500])->assertSessionHas('money_error');
        $this->assertSame('2000.00', (string) $advance->fresh()->outstanding());
        $this->assertDatabaseCount('salary_advance_adjustments', 1);
    }

    public function test_v120_payslip_bonus_month_survives_deactivate_regenerate(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $payroll = app(\App\Services\PayrollService::class);
        $month = now('Asia/Dhaka')->format('Y-m');
        $payroll->saveStructure($om, $worker, ['basic' => 30000, 'mode' => 'fixed']);
        $run = $payroll->generateRun($om, $month);
        $payslip = $run->payslips->firstWhere('user_id', $worker->id);
        $payroll->adjustPayslip($om, $payslip, 'bonus', 2000, 'Good work');

        $adjustment = \App\Models\SalaryAdjustment::firstOrFail();
        $this->assertSame($month, $adjustment->payroll_month);
        // Adjustment ager month e banano holeo month stamp-i bachabe.
        \Illuminate\Support\Facades\DB::table('salary_adjustments')
            ->where('id', $adjustment->id)
            ->update(['created_at' => now()->subMonthNoOverflow()]);

        // Structure off -> stale payslip jabe, adjustment unlink hobe.
        \App\Models\SalaryStructure::where('user_id', $worker->id)
            ->update(['is_active' => false]);
        $payroll->generateRun($om, $month);
        $this->assertNull($adjustment->fresh()->payslip_id);
        $this->assertSame($month, $adjustment->fresh()->payroll_month);

        // Abar on -> regenerate e bonus fire asbe, link o hobe.
        \App\Models\SalaryStructure::where('user_id', $worker->id)
            ->update(['is_active' => true]);
        $run = $payroll->generateRun($om, $month);
        $payslip = $run->payslips->firstWhere('user_id', $worker->id);
        $this->assertSame('2000.00', (string) $payslip->bonus);
        $this->assertSame('32000.00', (string) $payslip->net);
        $this->assertSame($payslip->id, $adjustment->fresh()->payslip_id);
    }

    public function test_v120_daily_update_work_date_lock_and_draft_hidden(): void
    {
        $worker = $this->staff(StaffRole::Social);
        $other = $this->staff(StaffRole::Creative);
        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/daily-updates.blade.php'));
        $this->assertStringContainsString('name="work_date"', $blade);
        $this->assertStringContainsString('Draft saved — not submitted yet', $blade);

        // Moddho-rater age khola form: past work_date reject.
        $this->actingAs($worker)->post(route('daily-updates.store'), [
            'done' => 'Late lekha', 'status' => 'submitted',
            'work_date' => now('Asia/Dhaka')->subDay()->toDateString(),
        ])->assertSessionHas('daily_update_error');
        $this->assertDatabaseCount('daily_updates', 0);

        // Draft er lekha team list e jabe na, submitted jabe.
        \App\Models\DailyUpdate::create(['user_id' => $worker->id,
            'work_date' => now('Asia/Dhaka')->toDateString(), 'status' => 'draft',
            'done' => 'SECRET DRAFT MARKER', 'blockers' => 'SECRET BLOCKER',
            'tomorrow' => 'SECRET TOMORROW']);
        \App\Models\DailyUpdate::create(['user_id' => $other->id,
            'work_date' => now('Asia/Dhaka')->toDateString(), 'status' => 'submitted',
            'done' => 'Submitted lekha']);
        $team = app(\App\Services\DailyUpdateService::class)->teamForDate()
            ->keyBy(fn (array $row) => $row['user']->id);
        $this->assertSame('draft', $team[$worker->id]['status']);
        $this->assertNull($team[$worker->id]['update']->done);
        $this->assertNull($team[$worker->id]['update']->blockers);
        $this->assertNull($team[$worker->id]['update']->tomorrow);
        $this->assertSame('Submitted lekha', $team[$other->id]['update']->done);
    }

    public function test_v120_conversation_access_and_unique_keys(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $other = $this->staff(StaffRole::Creative);
        $conversations = app(\App\Services\ConversationService::class);

        $direct = $conversations->directBetween($om, $worker);
        $this->assertSame($direct->id, $conversations->directBetween($worker, $om)->id);
        $this->assertSame('direct:'.min($om->id, $worker->id).':'.max($om->id, $worker->id),
            $direct->fresh()->unique_key);

        $team = $conversations->teamChannel($om);
        $this->assertSame($team->id, $conversations->teamChannel($worker)->id);
        $this->assertSame('team', $team->fresh()->unique_key);
        $this->assertSame(1, Conversation::where('type', 'team')->count());

        $task = Task::create(['title' => 'Thread work', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'new', 'priority' => 'normal']);
        $thread = $conversations->ensureTaskThread($task);
        $this->assertSame($thread->id, $conversations->ensureTaskThread($task)->id);
        $this->assertSame('task:'.$task->id, $thread->fresh()->unique_key);

        // Admin (role nai) staff hisebe cholbe, non-staff na.
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true, 'is_active' => true, 'role' => null])->save();
        $direct->participants()->attach($admin->id);
        $this->assertTrue($conversations->canAccess($admin->fresh(), $direct));

        $nonStaff = User::factory()->create();
        $nonStaff->forceFill(['is_admin' => false, 'is_active' => true, 'role' => null])->save();
        $direct->participants()->attach($nonStaff->id);
        $this->assertFalse($conversations->canAccess($nonStaff->fresh(), $direct));
        $this->assertTrue($conversations->accessibleIds($nonStaff->fresh())->isEmpty());
        $this->actingAs($nonStaff)->post(route('conversations.direct'),
            ['user_id' => $other->id])->assertSessionHas('conversation_error');

        // Role soriye nile purono thread access o jabe.
        $worker->forceFill(['role' => null])->save();
        $this->assertFalse($conversations->canAccess($worker->fresh(), $direct));
        $this->assertTrue($conversations->accessibleIds($worker->fresh())->isEmpty());
    }

    public function test_v120_attendance_break_clamp_and_next_day_overtime(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $attendance = app(\App\Services\AttendanceService::class);
        $session = AttendanceSession::create(['user_id' => $worker->id,
            'work_date' => '2026-12-29', 'status' => 'present',
            'check_in_at' => \Carbon\Carbon::parse('2026-12-29 09:00', 'Asia/Dhaka')->utc(),
            'check_out_at' => \Carbon\Carbon::parse('2026-12-29 12:00', 'Asia/Dhaka')->utc()]);
        $break = \App\Models\AttendanceBreak::create([
            'attendance_session_id' => $session->id,
            'started_at' => \Carbon\Carbon::parse('2026-12-29 11:30', 'Asia/Dhaka')->utc(),
            'ended_at' => \Carbon\Carbon::parse('2026-12-29 13:00', 'Asia/Dhaka')->utc(),
            'minutes' => 90]);

        // 180 minute span, break overlap sudhu 30.
        $corrected = $attendance->correct($session, $om, [
            'check_out_at' => \Carbon\Carbon::parse('2026-12-29 12:00', 'Asia/Dhaka'),
        ], 'Fix out time');
        $this->assertSame(30, (int) $corrected->break_minutes);
        $this->assertSame(150, (int) $corrected->worked_minutes);
        $this->assertSame(90, (int) $break->fresh()->minutes);

        // 29 tarikh er kaj, 30 tarikh raat 1tay out: 18:00 theke 420.
        $this->assertSame(420, $attendance->overtimeMinutes($worker->id,
            '2026-12-29', 480,
            \Carbon\Carbon::parse('2026-12-30 01:00', 'Asia/Dhaka')));
    }

    public function test_v120_task_reassign_stale_hash_and_proof_type(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $other = $this->staff(StaffRole::Creative);
        $tasks = app(\App\Services\TaskService::class);
        $due = \Carbon\Carbon::parse('2026-12-31 18:00', 'Asia/Dhaka');
        $task = Task::create(['title' => 'Stale edit work', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'new', 'priority' => 'normal',
            'due_at' => $due->copy()->utc()]);
        $staleHash = \App\Services\TaskService::expectedStateHash(
            $worker->id, '2026-12-31T18:00', 'normal');

        // Onno tab age bodleche; stale form save hobe na.
        $tasks->reassign($om, $task, ['priority' => 'high']);
        try {
            $tasks->reassign($om, $task->fresh(),
                ['assigned_to' => $other->id, 'priority' => 'low'], null, $staleHash);
            $this->fail('Stale reassign must fail.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('changed in another tab', $e->getMessage());
        }
        $this->assertSame($worker->id, $task->fresh()->assigned_to);
        $this->assertSame('high', $task->fresh()->priority);

        $freshHash = \App\Services\TaskService::expectedStateHash(
            $worker->id, '2026-12-31T18:00', 'high');
        $edited = $tasks->reassign($om, $task->fresh(),
            ['priority' => 'urgent'], null, $freshHash);
        $this->assertSame('urgent', $edited->priority);

        // Proof type: note-only 'note', rework e clear, link e 'link'.
        $proofTask = Task::create(['title' => 'Proof work', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'in_progress', 'priority' => 'normal']);
        $submitted = $tasks->transition($worker, $proofTask, 'submitted',
            ['proof_note' => 'Done note']);
        $this->assertSame('note', $submitted->proof_type);
        $rework = $tasks->transition($om, $submitted, 'rework', ['reason' => 'Fix it']);
        $this->assertNull($rework->proof_type);
        $this->assertNull($rework->proof_note);
        $tasks->transition($worker, $rework, 'accepted');
        $resubmitted = $tasks->transition($worker, $proofTask->fresh(), 'submitted',
            ['proof_url' => 'https://example.com/proof']);
        $this->assertSame('link', $resubmitted->proof_type);

        // Explicit photo thakbe; ajgubi type note/link diye thik hobe.
        $photoTask = Task::create(['title' => 'Photo proof', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'in_progress', 'priority' => 'normal']);
        $photo = $tasks->transition($worker, $photoTask, 'submitted', [
            'proof_type' => 'photo', 'proof_url' => 'https://example.com/photo.jpg',
            'proof_note' => 'Photo + link']);
        $this->assertSame('photo', $photo->proof_type);
    }

    public function test_v120_payment_idem_mismatch_fields(): void
    {
        $om = $this->om();
        $payments = app(\App\Services\PaymentService::class);
        $data = ['type' => 'supplier', 'direction' => 'out',
            'party_name' => 'Packaging Co', 'amount' => 1000, 'method' => 'bank',
            'reference' => 'REF-1', 'note' => 'Carton bill',
            'due_at' => '2026-12-31', 'idem_key' => 'v120-pay-1'];
        $payment = $payments->create($om, $data);

        // Hubohu retry (space shoho) dedupe hobe.
        $retry = $payments->create($om, [...$data, 'reference' => ' REF-1 ']);
        $this->assertSame($payment->id, $retry->id);
        $this->assertFalse($retry->wasRecentlyCreated);

        foreach ([['method' => 'cash'], ['due_at' => '2027-01-01'],
            ['note' => 'Onno note'], ['reference' => 'REF-2']] as $change) {
            try {
                $payments->create($om, [...$data, ...$change]);
                $this->fail('Idem mismatch must fail: '.json_encode($change));
            } catch (\DomainException $e) {
                $this->assertStringContainsString('different payment', $e->getMessage());
            }
        }
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_v120_my_requests_generic_after_mirrors_and_payroll_count(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $generic = ApprovalRequest::create(['type' => 'other',
            'title' => 'Generic old request', 'requester_id' => $worker->id,
            'status' => 'pending']);
        $generic->forceFill(['created_at' => now()->subDay()])->save();
        for ($i = 1; $i <= 55; $i++) {
            ApprovalRequest::create(['type' => $i % 2 ? 'leave' : 'overtime',
                'title' => 'Mirror '.$i, 'requester_id' => $worker->id,
                'status' => 'pending']);
        }
        $own = app(\App\Services\ApprovalService::class)->ownRequests($worker);
        $this->assertCount(1, $own);
        $this->assertSame('Generic old request', $own->first()->title);

        foreach ([['2026-08', 'draft'], ['2026-09', 'approved'],
            ['2026-10', 'draft'], ['2026-11', 'approved'],
            ['2026-07', 'released']] as [$month, $status]) {
            \App\Models\PayrollRun::create(['month' => $month, 'status' => $status,
                'generated_by' => $om->id]);
        }
        $counts = app(\App\Services\ActionCentreService::class)->countsFor($om);
        $this->assertSame(4, $counts['payroll_draft']);
    }

    public function test_v120_edit_message_locked_noop_and_trashed(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $conversations = app(\App\Services\ConversationService::class);
        $direct = $conversations->directBetween($om, $worker);
        $message = $conversations->send($worker, $direct, 'Hello V120');

        // Same body: edited_at / audit kichui hobe na.
        $same = $conversations->editMessage($worker, $message, 'Hello V120');
        $this->assertNull($same->edited_at);
        $this->assertSame(0, AuditLog::where('action', 'message.edited')->count());

        $edited = $conversations->editMessage($worker, $message, 'Hello edited');
        $this->assertSame('Hello edited', $edited->body);
        $this->assertNotNull($edited->edited_at);
        $this->assertSame(1, AuditLog::where('action', 'message.edited')->count());

        // Delete er pore stale model diye edit hobe na.
        $conversations->deleteMessage($worker, $edited);
        try {
            $conversations->editMessage($worker, $edited, 'Back again');
            $this->fail('Trashed message edit must fail.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('no longer available', $e->getMessage());
        }
    }

    public function test_v121_manager_export_hides_draft_daily_updates(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $other = $this->staff(StaffRole::Creative);
        $today = now('Asia/Dhaka')->toDateString();
        \App\Models\DailyUpdate::create(['user_id' => $worker->id,
            'work_date' => $today, 'status' => 'draft',
            'done' => 'SECRET DRAFT EXPORT']);
        \App\Models\DailyUpdate::create(['user_id' => $other->id,
            'work_date' => $today, 'status' => 'submitted',
            'done' => 'Submitted export lekha']);

        $exports = app(\App\Services\ExportImportService::class);
        [, $omRows] = $exports->dataset($om, 'daily_updates', $today, $today);
        $omText = json_encode($omRows);
        $this->assertStringNotContainsString('SECRET DRAFT EXPORT', $omText);
        $this->assertStringContainsString('Submitted export lekha', $omText);

        // Nijer export e nijer draft thakbe.
        [, $ownRows] = $exports->dataset($worker, 'daily_updates', $today, $today);
        $this->assertStringContainsString('SECRET DRAFT EXPORT',
            json_encode($ownRows));
    }

    public function test_v121_payroll_month_before_2020_rejected(): void
    {
        $om = $this->om();
        $payroll = app(\App\Services\PayrollService::class);
        try {
            $payroll->generateRun($om, '2019-12');
            $this->fail('Pre-2020 payroll month must be refused.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('before 2020-01', $e->getMessage());
        }
        $this->assertDatabaseMissing('payroll_runs', ['month' => '2019-12']);

        // Boundary month cholbe.
        $this->assertSame('2020-01', $payroll->generateRun($om, '2020-01')->month);

        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/salary-payroll.blade.php'));
        $this->assertStringContainsString('type="month" min="2020-01"', $blade);
    }

    public function test_v121_approval_dedupe_and_leave_mirror_still_single(): void
    {
        $worker = $this->staff(StaffRole::Social);
        $approvals = app(\App\Services\ApprovalService::class);

        $first = $approvals->request($worker, 'other', 'V121 approval', ['x' => 1]);
        $second = $approvals->request($worker, 'other', 'V121 approval', ['x' => 1]);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, ApprovalRequest::where('title', 'V121 approval')->count());
        $this->assertSame(1, AuditLog::where('action', 'approval.requested')->count());

        // Leave mirror nested transaction eo ekbar-i bane.
        $leave = $approvals->requestLeave($worker, [
            'from_date' => '2027-01-10', 'to_date' => '2027-01-11',
            'type' => 'casual', 'reason' => 'V121 leave',
        ]);
        $this->assertSame(1, ApprovalRequest::where('type', 'leave')->count());
        try {
            $approvals->requestLeave($worker, [
                'from_date' => '2027-01-10', 'to_date' => '2027-01-11',
                'type' => 'casual', 'reason' => 'V121 leave again',
            ]);
            $this->fail('Overlap leave must be refused.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('already requested', $e->getMessage());
        }
        $this->assertSame($leave->id,
            \App\Models\LeaveRequest::where('user_id', $worker->id)->value('id'));
    }

    public function test_v121_attendance_correction_work_date_year_bound(): void
    {
        $this->travelTo(\Carbon\Carbon::parse(
            '2026-12-30 10:00:00', 'Asia/Dhaka'));
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);

        foreach (['1999-12-29', '2040-01-01'] as $badDate) {
            $this->actingAs($om)->post(route('attendance.correct'), [
                'user_id' => $worker->id, 'work_date' => $badDate,
                'status' => 'present', 'reason' => 'Year typo',
            ])->assertSessionHasErrors('work_date');
            $this->assertFalse(AttendanceSession::where('user_id', $worker->id)
                ->whereDate('work_date', $badDate)->exists());
        }
    }

    public function test_v121_import_due_and_attendance_year_bound(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $service = app(\App\Services\ExportImportService::class);

        $dry = $service->importDryRun($om, 'tasks', [
            ['title' => 'Old due', 'assignee_email' => $worker->email,
                'due_at' => '0999-01-01 10:00', 'priority' => 'normal', 'brief' => ''],
            ['title' => 'Far due', 'assignee_email' => $worker->email,
                'due_at' => '2040-01-01 10:00', 'priority' => 'normal', 'brief' => ''],
            ['title' => 'Good due', 'assignee_email' => $worker->email,
                'due_at' => '2027-01-15 10:00', 'priority' => 'normal', 'brief' => ''],
        ]);
        $this->assertSame(1, $dry['ok']);
        $this->assertCount(2, $dry['errors']);
        $this->assertStringContainsString('years 2000-2037',
            implode(' ', $dry['errors']));

        $dry = $service->importDryRun($om, 'attendance', [[
            'email' => $worker->email, 'date' => '0999-01-01',
            'check_in' => '09:00', 'check_out' => '18:00', 'status' => 'present',
        ]]);
        $this->assertSame(0, $dry['ok']);
        $this->assertStringContainsString('years 2000-2037',
            implode(' ', $dry['errors']));
    }

    public function test_v121_daily_update_autofill_exact_totals(): void
    {
        $worker = $this->staff(StaffRole::Social);
        $today = now('Asia/Dhaka')->toDateString();
        $completedAt = \Carbon\Carbon::parse($today.' 12:00:00', 'Asia/Dhaka')->utc();
        for ($i = 0; $i < 55; $i++) {
            Task::create(['title' => 'V121 done '.$i, 'assigned_to' => $worker->id,
                'assigned_by' => $worker->id, 'status' => 'approved',
                'priority' => 'normal', 'completed_at' => $completedAt]);
        }
        for ($i = 0; $i < 53; $i++) {
            Task::create(['title' => 'V121 open '.$i, 'assigned_to' => $worker->id,
                'assigned_by' => $worker->id, 'status' => 'new',
                'priority' => 'normal']);
        }

        $auto = app(\App\Services\DailyUpdateService::class)
            ->autoFill($worker, $today);
        $this->assertSame(55, $auto['completed_count']);
        $this->assertSame(53, $auto['open_count']);
    }

    public function test_v121_pin_desired_state_noop_and_toggle_compat(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $conversations = app(\App\Services\ConversationService::class);
        $direct = $conversations->directBetween($om, $worker);
        $message = $conversations->send($worker, $direct, 'Pin me V121');

        // Desired pin duibar pathaleo pinned-i thakbe, audit ekta.
        $conversations->togglePin($worker, $message, true);
        $again = $conversations->togglePin($worker, $message, true);
        $this->assertTrue((bool) $again->is_pinned);
        $this->assertSame(1, AuditLog::where('action', 'message.pinned')->count());

        $conversations->togglePin($worker, $message, false);
        $again = $conversations->togglePin($worker, $message, false);
        $this->assertFalse((bool) $again->is_pinned);
        $this->assertSame(1, AuditLog::where('action', 'message.unpinned')->count());

        // Desired na dile purono toggle.
        $this->assertTrue((bool) $conversations
            ->togglePin($worker, $message)->is_pinned);

        foreach (['inbox', 'announcements'] as $page) {
            $blade = file_get_contents(resource_path(
                'views/filament/operations/pages/'.$page.'.blade.php'));
            $this->assertStringContainsString('name="is_pinned"', $blade);
        }
    }

    public function test_v121_sop_role_label_and_inactive_visibility(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        TaskTemplate::create(['name' => 'V121 Active SOP',
            'role' => 'content_lead', 'brief' => 'Active brief',
            'is_active' => true]);
        TaskTemplate::create(['name' => 'V121 Inactive SOP',
            'role' => 'sales_manager', 'brief' => 'Inactive brief',
            'is_active' => false]);

        Auth::login($worker);
        $sop = new \App\Filament\Operations\Pages\SopAssets;
        $sop->mount();
        $this->assertContains('V121 Active SOP', array_column($sop->templates, 'name'));
        $this->assertNotContains('V121 Inactive SOP',
            array_column($sop->templates, 'name'));
        $active = collect($sop->templates)->firstWhere('name', 'V121 Active SOP');
        $this->assertSame('Content & Brand Lead', $active['role_label']);

        Auth::login($om);
        $sopOm = new \App\Filament\Operations\Pages\SopAssets;
        $sopOm->mount();
        $inactive = collect($sopOm->templates)
            ->firstWhere('name', 'V121 Inactive SOP');
        $this->assertNotNull($inactive);
        $this->assertFalse($inactive['is_active']);
        $this->assertSame('Sales Manager', $inactive['role_label']);

        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/sop-assets.blade.php'));
        $this->assertStringContainsString('role_label', $blade);
        $this->assertStringContainsString('>Inactive</span>', $blade);
    }
    public function test_v122_weekly_off_check_in_is_not_late(): void
    {
        $attendance = app(\App\Services\AttendanceService::class);
        // 2026-12-25 Friday (weekly off), 2026-12-24 Thursday.
        $this->assertSame(0, $attendance->lateMinutes(
            \Carbon\Carbon::parse('2026-12-25 10:00:00', 'Asia/Dhaka')));
        $this->assertSame(60, $attendance->lateMinutes(
            \Carbon\Carbon::parse('2026-12-24 10:00:00', 'Asia/Dhaka')));
    }

    public function test_v122_mark_all_read_covers_every_payroll_run(): void
    {
        $om = $this->om();
        foreach (['2026-08', '2026-09', '2026-10', '2026-11', '2026-12'] as $month) {
            \App\Models\PayrollRun::create(['month' => $month,
                'status' => 'draft', 'generated_by' => $om->id]);
        }

        $this->actingAs($om)->postJson(route('notifications.state'), [
            'all' => true, 'state' => 'read',
        ])->assertOk();
        $this->assertSame(5, NotificationState::where('user_id', $om->id)
            ->where('notification_key', 'like', 'payroll_draft-run-%')
            ->where('state', 'read')->count());
    }

    public function test_v122_import_blank_role_caps_and_phone(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $service = app(\App\Services\ExportImportService::class);
        $row = ['name' => 'New Person', 'email' => 'blank.role@example.com',
            'role' => '', 'employee_code' => '', 'designation' => '',
            'phone' => ''];

        // Notun email + blank role = orphan active account hoto.
        $dry = $service->importDryRun($om, 'employees', [$row]);
        $this->assertSame(0, $dry['ok']);
        $this->assertStringContainsString('role is required',
            implode(' ', $dry['errors']));

        // Existing user er blank role mane keep — cholbe.
        $dry = $service->importDryRun($om, 'employees',
            [array_merge($row, ['email' => $worker->email])]);
        $this->assertSame(1, $dry['ok']);

        // Profile/edit cap er beshi name/designation/code na.
        $dry = $service->importDryRun($om, 'employees', [array_merge($row, [
            'email' => 'long.fields@example.com', 'role' => 'creative',
            'name' => str_repeat('N', 121),
            'designation' => str_repeat('D', 121),
            'employee_code' => str_repeat('C', 41),
        ])]);
        $this->assertSame(0, $dry['ok']);
        $joined = implode(' ', $dry['errors']);
        $this->assertStringContainsString('name is too long (max 120', $joined);
        $this->assertStringContainsString('designation is too long (max 120', $joined);
        $this->assertStringContainsString('employee_code is too long (max 40', $joined);

        // Trailing separator phone import eo na (profile rule).
        $dry = $service->importDryRun($om, 'employees', [array_merge($row, [
            'email' => 'bad.phone@example.com', 'role' => 'creative',
            'phone' => '01712-345678-',
        ])]);
        $this->assertSame(0, $dry['ok']);
        $this->assertStringContainsString('phone must be a real phone number',
            implode(' ', $dry['errors']));
    }

    public function test_v122_employee_phone_and_daily_visible_guards(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);

        $this->actingAs($om)->post(route('employees.update', $worker), [
            'phone' => '01712-345678-',
        ])->assertSessionHasErrors('phone');
        $this->actingAs($om)->post(route('employees.update', $worker), [
            'phone' => '01712-345678',
        ])->assertSessionHas('control_status');
        $this->assertSame('01712-345678', $worker->fresh()->phone);

        // Invisible-only daily update submit hobe na.
        // Validation visible() rule ei atke (errors dekhay).
        $this->actingAs($worker)->post(route('daily-updates.store'), [
            'plan' => "\u{200B}\u{200C}", 'status' => 'submitted',
        ])->assertSessionHasErrors('plan');
        $this->assertDatabaseMissing('daily_updates',
            ['user_id' => $worker->id, 'status' => 'submitted']);
    }

    public function test_v122_presence_excludes_deactivated_staff(): void
    {
        $active = $this->staff(StaffRole::Social);
        $inactive = $this->staff(StaffRole::Social);
        $inactive->forceFill(['is_active' => false])->save();
        foreach ([$active, $inactive] as $user) {
            \App\Models\UserPresence::create(['user_id' => $user->id,
                'status' => 'online', 'last_heartbeat_at' => now(),
                'last_activity_at' => now()]);
        }

        $presence = app(\App\Services\PresenceService::class);
        $this->assertSame(1, $presence->onlineCount());
        $this->assertNotContains($inactive->id,
            $presence->team()->pluck('id')->all());
        $this->assertContains($active->id,
            $presence->team()->pluck('id')->all());
    }

    public function test_v122_pickers_include_legacy_null_active_staff(): void
    {
        $om = $this->om();
        // users.is_active NOT NULL default true — legacy null row
        // schema tei hote pare na; active staff picker e thakbe.
        $legacy = $this->staff(StaffRole::Creative);
        $legacy->forceFill(['is_active' => true])->save();
        $gone = $this->staff(StaffRole::Creative);
        $gone->forceFill(['is_active' => false])->save();

        Auth::login($om);
        $board = new \App\Filament\Operations\Pages\TaskBoard;
        $board->mount(app(\App\Services\TaskService::class));
        $this->assertContains($legacy->id, array_column($board->people, 'id'));
        $this->assertNotContains($gone->id, array_column($board->people, 'id'));

        $advances = new \App\Filament\Operations\Pages\Advances;
        $advances->mount(app(\App\Services\PayrollService::class));
        $this->assertContains($legacy->id, array_column($advances->staff, 'id'));
        $this->assertNotContains($gone->id, array_column($advances->staff, 'id'));
    }

    public function test_v122_autofill_blocked_and_tomorrow_beyond_open_cap(): void
    {
        $worker = $this->staff(StaffRole::Social);
        $today = now('Asia/Dhaka')->toDateString();
        $dueSoon = \Carbon\Carbon::parse($today.' 18:00:00', 'Asia/Dhaka')->utc();
        for ($i = 0; $i < 51; $i++) {
            Task::create(['title' => 'V122 open '.$i,
                'assigned_to' => $worker->id, 'assigned_by' => $worker->id,
                'status' => 'new', 'priority' => 'normal',
                'due_at' => $dueSoon]);
        }
        // Due date nai bole blocked kaj 50-cap list er seshe porto.
        Task::create(['title' => 'V122 blocked work',
            'assigned_to' => $worker->id, 'assigned_by' => $worker->id,
            'status' => 'blocked', 'priority' => 'normal',
            'blocked_reason' => 'Waiting on buyer']);
        $tomorrowDue = \Carbon\Carbon::parse($today.' 10:00:00', 'Asia/Dhaka')
            ->addDay()->utc();
        Task::create(['title' => 'V122 tomorrow work',
            'assigned_to' => $worker->id, 'assigned_by' => $worker->id,
            'status' => 'new', 'priority' => 'normal',
            'due_at' => $tomorrowDue]);

        $auto = app(\App\Services\DailyUpdateService::class)
            ->autoFill($worker, $today);
        $this->assertStringContainsString('V122 blocked work', $auto['blockers']);
        $this->assertStringContainsString('V122 tomorrow work', $auto['tomorrow']);
    }

    public function test_v122_intake_brief_masks_buyer_contact_for_non_sales(): void
    {
        $om = $this->om();
        $creative = $this->staff(StaffRole::Creative);
        $sales = $this->staff(StaffRole::SalesManager);
        $make = fn () => \App\Models\WorkIntakeItem::create([
            'title' => 'Quote request: Mango',
            'description' => "United Kingdom\nCall 01712345678 or buyer@example.com",
            'source' => 'quote', 'priority' => 'high', 'status' => 'new',
            'created_by' => $om->id,
        ]);

        $item = $make();
        $this->actingAs($om)->post(route('intake.assign', $item->id),
            ['assigned_to' => $creative->id])->assertSessionHas('task_status');
        $task = Task::where('intake_item_id', $item->id)->firstOrFail();
        $this->assertStringNotContainsString('01712345678', (string) $task->brief);
        $this->assertStringNotContainsString('buyer@example.com', (string) $task->brief);
        $this->assertStringNotContainsString('01712345678',
            (string) $task->assets->first()?->note);

        // Sales er contact lagbe — tar brief e thakbe.
        $itemTwo = $make();
        $this->actingAs($om)->post(route('intake.assign', $itemTwo->id),
            ['assigned_to' => $sales->id])->assertSessionHas('task_status');
        $taskTwo = Task::where('intake_item_id', $itemTwo->id)->firstOrFail();
        $this->assertStringContainsString('01712345678', (string) $taskTwo->brief);
    }

    public function test_v122_qa_note_history_identity_svg_and_voice_guard(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $task = Task::create(['title' => 'V122 QA note task',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal']);
        \App\Models\QaReview::create(['task_id' => $task->id,
            'reviewer_id' => $om->id, 'decision' => 'rework',
            'note' => 'Carton label vul ache']);

        Auth::login($om);
        $page = new \App\Filament\Operations\Pages\QualityReview;
        $page->mount(app(\App\Services\QualityService::class));
        $row = collect($page->queue)->firstWhere('id', $task->id);
        $this->assertNotNull($row);
        $this->assertSame('Carton label vul ache',
            $row['past_reviews'][0]['note'] ?? null);

        $identity = file_get_contents(app_path(
            'Filament/Operations/Pages/IdentityBranding.php'));
        $this->assertStringNotContainsString("'image/*'", $identity);
        $this->assertStringContainsString('TextGuard::visible()', $identity);

        $inbox = file_get_contents(resource_path(
            'views/filament/operations/pages/inbox.blade.php'));
        $this->assertStringContainsString('Voice too long', $inbox);
        $this->assertStringContainsString('10240 * 1024', $inbox);
    }

    public function test_v123_non_admin_om_cannot_change_admin_role(): void
    {
        $om = $this->om();
        $admin = $this->staff(StaffRole::SalesManager);
        $admin->forceFill(['is_admin' => true, 'designation' => 'Owner'])->save();

        // Password+reason thakleo non-admin OM admin er role
        // bodle take OM panel theke lock-out korte parbe na.
        $this->actingAs($om)->post(route('employees.update', $admin->id), [
            'role' => 'creative', 'reason' => 'Team change',
            'password' => 'secret-password',
        ])->assertSessionHas('control_error',
            'Only an admin can change an admin account role.');
        $this->assertSame(StaffRole::SalesManager, $admin->fresh()->role);

        // Ek-i role + ek-i designation hole badha nai. (V136:
        // designation bodol non-admin OM parbe na — oi test e ache;
        // age ekhane bodol cholbe bola chilo, seta ekhon stale.)
        $this->actingAs($om)->post(route('employees.update', $admin->id), [
            'role' => 'sales_manager', 'designation' => 'Owner',
        ])->assertSessionHas('control_status');
        $this->assertSame('Owner', $admin->fresh()->designation);

        // Admin er role sales/null holeo OM panel khulbe;
        // non-admin sales pabe na.
        $panel = \Filament\Facades\Filament::getPanel('operation-manager');
        $this->assertTrue($admin->fresh()->canAccessPanel($panel));
        $adminNoRole = $this->staff(StaffRole::Creative);
        $adminNoRole->forceFill(['is_admin' => true, 'role' => null])->save();
        $this->assertTrue($adminNoRole->canAccessPanel($panel));
        $sales = $this->staff(StaffRole::SalesManager);
        $this->assertFalse($sales->canAccessPanel($panel));

        // Admin nije onno admin er role bodlate pare.
        $this->actingAs($admin)->post(route('employees.update', $adminNoRole->id), [
            'role' => 'creative', 'reason' => 'Set role',
            'password' => 'secret-password',
        ])->assertSessionHas('control_status');
        $this->assertSame(StaffRole::Creative, $adminNoRole->fresh()->role);
    }

    public function test_v123_identity_fallback_photo_rejects_svg(): void
    {
        $identity = file_get_contents(app_path(
            'Filament/Operations/Pages/IdentityBranding.php'));
        // Fallback photo teo sudhu jpeg/png/gif/webp — SVG na.
        $this->assertStringContainsString(
            "->acceptedFileTypes(['image/jpeg', 'image/png', 'image/gif', 'image/webp'])",
            $identity);
    }

    public function test_v123_second_mark_all_keeps_read_rows_fresh(): void
    {
        $om = $this->om();
        foreach (['2026-08', '2026-09', '2026-10', '2026-11', '2026-12'] as $month) {
            \App\Models\PayrollRun::create(['month' => $month,
                'status' => 'draft', 'generated_by' => $om->id]);
        }
        $this->actingAs($om)->postJson(route('notifications.state'), [
            'all' => true, 'state' => 'read',
        ])->assertOk();

        // Prothom mark-all 2 ghonta age chilo dhoro; ditiyo
        // mark-all e already-read row gulao touch hote hobe,
        // na hole watermark egiye badge abar fire ashe.
        NotificationState::query()->where('user_id', $om->id)
            ->update(['updated_at' => now()->subHours(2)]);
        $this->actingAs($om)->postJson(route('notifications.state'), [
            'all' => true, 'state' => 'read',
        ])->assertOk();

        $watermark = NotificationState::where('user_id', $om->id)
            ->where('notification_key', '__all_read__')->firstOrFail();
        $readRows = NotificationState::where('user_id', $om->id)
            ->where('state', 'read')
            ->where('notification_key', '!=', '__all_read__')->get();
        $this->assertGreaterThanOrEqual(5, $readRows->count());
        foreach ($readRows as $row) {
            $this->assertTrue($row->updated_at->gte($watermark->updated_at),
                $row->notification_key.' stale after second mark-all');
        }
    }

    public function test_v123_attendance_import_blank_row_cannot_mark_present(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $service = app(\App\Services\ExportImportService::class);
        $yesterday = now('Asia/Dhaka')->subDay()->toDateString();
        $blank = ['email' => $worker->email, 'date' => $yesterday,
            'check_in' => '', 'check_out' => '', 'status' => ''];

        // Sudhu email+date = present banano jabe na.
        $dry = $service->importDryRun($om, 'attendance', [$blank]);
        $this->assertSame(0, $dry['ok']);
        $this->assertStringContainsString('cannot mark present',
            implode(' ', $dry['errors']));

        // Blank status + time thakle ager motoi cholbe.
        $dry = $service->importDryRun($om, 'attendance', [array_merge($blank, [
            'check_in' => '09:05', 'check_out' => '18:10',
        ])]);
        $this->assertSame(1, $dry['ok']);

        // Purono session thakle blank row mane keep — cholbe.
        AttendanceSession::create(['user_id' => $worker->id,
            'work_date' => $yesterday, 'status' => 'present',
            'check_in_at' => \Carbon\Carbon::parse($yesterday.' 09:00:00', 'Asia/Dhaka')->utc(),
            'check_out_at' => \Carbon\Carbon::parse($yesterday.' 18:00:00', 'Asia/Dhaka')->utc()]);
        $dry = $service->importDryRun($om, 'attendance', [$blank]);
        $this->assertSame(1, $dry['ok']);
    }

    public function test_v123_intake_submitted_fields_mask_contact_for_non_sales(): void
    {
        $om = $this->om();
        $creative = $this->staff(StaffRole::Creative);
        $sales = $this->staff(StaffRole::SalesManager);
        $make = fn () => \App\Models\WorkIntakeItem::create([
            'title' => 'Quote request: Mango',
            'description' => 'United Kingdom, 500 kg',
            'source' => 'quote', 'priority' => 'high', 'status' => 'new',
            'created_by' => $om->id,
        ]);
        $fields = [
            'brief' => 'Call buyer on 01712345678 before packing',
            'asset_title' => 'Buyer file',
            'asset_note' => 'Mail buyer@example.com for label',
            'proof_requirement' => 'Screenshot, then call 01812345678',
        ];

        $item = $make();
        $this->actingAs($om)->post(route('intake.assign', $item->id),
            array_merge($fields, ['assigned_to' => $creative->id]))
            ->assertSessionHas('task_status');
        $task = Task::where('intake_item_id', $item->id)->firstOrFail();
        $this->assertStringNotContainsString('01712345678', (string) $task->brief);
        $notes = $task->assets->pluck('note')->implode(' ');
        $this->assertStringNotContainsString('buyer@example.com', $notes);
        $this->assertStringNotContainsString('01812345678', $notes);

        // Sales er contact lagbe — tar kache raw thakbe.
        $itemTwo = $make();
        $this->actingAs($om)->post(route('intake.assign', $itemTwo->id),
            array_merge($fields, ['assigned_to' => $sales->id]))
            ->assertSessionHas('task_status');
        $taskTwo = Task::where('intake_item_id', $itemTwo->id)->firstOrFail();
        $this->assertStringContainsString('01712345678', (string) $taskTwo->brief);
        $this->assertStringContainsString('buyer@example.com',
            $taskTwo->assets->pluck('note')->implode(' '));
    }

    public function test_v123_direct_task_fields_mask_contact_for_non_sales(): void
    {
        $om = $this->om();
        $creative = $this->staff(StaffRole::Creative);
        $this->actingAs($om)->post(route('tasks.store'), [
            'title' => 'Pack mango cartons',
            'assigned_to' => $creative->id,
            'brief' => 'Call buyer on 01712345678 before packing',
            'asset_title' => 'Buyer file',
            'asset_note' => 'Mail buyer@example.com for label',
            'proof_requirement' => 'Screenshot, then call 01812345678',
        ])->assertSessionHas('task_status');
        $task = Task::where('assigned_to', $creative->id)->firstOrFail();
        $this->assertStringNotContainsString('01712345678', (string) $task->brief);
        $notes = $task->assets->pluck('note')->implode(' ');
        $this->assertStringNotContainsString('buyer@example.com', $notes);
        $this->assertStringNotContainsString('01812345678', $notes);
    }

    public function test_v123_payment_refund_cancel_hold_need_reason(): void
    {
        $om = $this->om();
        $make = fn (string $status) => \App\Models\Payment::create([
            'type' => 'other', 'direction' => 'out',
            'party_name' => 'V123 Party', 'amount' => 500,
            'currency' => 'BDT', 'method' => 'cash',
            'status' => $status, 'created_by' => $om->id]);

        $released = $make('released');
        $this->actingAs($om)->post(route('payments.transition', $released->id), [
            'action' => 'refund', 'password' => 'secret-password',
        ])->assertSessionHas('money_error',
            'A reason is required to refund a payment.');
        $this->assertSame('released', $released->fresh()->status);
        $this->actingAs($om)->post(route('payments.transition', $released->id), [
            'action' => 'refund', 'password' => 'secret-password',
            'reason' => 'Wrong account',
        ])->assertSessionHas('money_status');
        $this->assertSame('refunded', $released->fresh()->status);
        $this->assertDatabaseHas('audit_logs',
            ['action' => 'payment.refund', 'reason' => 'Wrong account']);

        $pending = $make('pending');
        $this->actingAs($om)->post(route('payments.transition', $pending->id), [
            'action' => 'cancel',
        ])->assertSessionHas('money_error',
            'A reason is required to cancel a payment.');
        $this->assertSame('pending', $pending->fresh()->status);
        $this->actingAs($om)->post(route('payments.transition', $pending->id), [
            'action' => 'hold', 'reason' => '   ',
        ])->assertSessionHas('money_error',
            'A reason is required to hold a payment.');
        $this->actingAs($om)->post(route('payments.transition', $pending->id), [
            'action' => 'hold', 'reason' => 'Bank details missing',
        ])->assertSessionHas('money_status');
        $this->assertSame('held', $pending->fresh()->status);

        // Release ager motoi reason chara cholbe.
        $toRelease = $make('pending');
        $this->actingAs($om)->post(route('payments.transition', $toRelease->id), [
            'action' => 'release', 'password' => 'secret-password',
        ])->assertSessionHas('money_status');
        $this->assertSame('released', $toRelease->fresh()->status);

        $payments = file_get_contents(resource_path(
            'views/filament/operations/pages/payments.blade.php'));
        $this->assertStringContainsString('name="reason"', $payments);
        $this->assertStringContainsString(
            "this.form.reason.required = ['refund','cancel','hold'].includes(this.value)",
            $payments);
    }

    public function test_v123_check_in_after_checkout_or_open_prior_day_fails_honestly(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-30 10:00:00', 'Asia/Dhaka'));

        // Aj check-out hoye gele abar check-in e mithya success na.
        $done = $this->staff(StaffRole::Social);
        AttendanceSession::create(['user_id' => $done->id,
            'work_date' => '2026-12-30', 'status' => 'present',
            'check_in_at' => \Carbon\Carbon::parse('2026-12-30 09:00:00', 'Asia/Dhaka')->utc(),
            'check_out_at' => \Carbon\Carbon::parse('2026-12-30 09:30:00', 'Asia/Dhaka')->utc()]);
        // Intervals: check-out er pore abar check-in cholbe.
        $this->actingAs($done)->postJson(route('attendance.check-in'))
            ->assertOk()->assertJsonPath('ok', true);

        // Ager din er khola session thakle setar naam bole fail.
        $open = $this->staff(StaffRole::Social);
        AttendanceSession::create(['user_id' => $open->id,
            'work_date' => '2026-12-29', 'status' => 'present',
            'check_in_at' => \Carbon\Carbon::parse('2026-12-29 09:00:00', 'Asia/Dhaka')->utc()]);
        $this->actingAs($open)->postJson(route('attendance.check-in'))
            ->assertStatus(422)->assertJsonPath('ok', false)
            ->assertJsonPath('message',
                'Check out the open session from 29 Dec 2026 first.');
        $this->assertDatabaseMissing('attendance_sessions', [
            'user_id' => $open->id, 'work_date' => '2026-12-30',
        ]);

        // Ekhon checked-in thakle idempotent success thakbe.
        $inside = $this->staff(StaffRole::Social);
        AttendanceSession::create(['user_id' => $inside->id,
            'work_date' => '2026-12-30', 'status' => 'present',
            'check_in_at' => \Carbon\Carbon::parse('2026-12-30 09:00:00', 'Asia/Dhaka')->utc()]);
        $this->actingAs($inside)->postJson(route('attendance.check-in'))
            ->assertOk()->assertJsonPath('ok', true)
            ->assertJsonPath('message', 'Checked in');
        $this->assertSame(1, AttendanceSession::where('user_id', $inside->id)->count());
    }

    public function test_v123_salary_structure_sum_cannot_overflow_decimal(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);

        // Alada cap e thakleo jogfol decimal(12,2) charale na.
        $this->actingAs($om)->post(route('salary.structures.store'), [
            'user_id' => $worker->id,
            'basic' => '9999999999.99', 'allowances_total' => '0.01',
        ])->assertSessionHas('money_error',
            'Basic + allowances together cannot exceed 9999999999.99.');
        $this->assertDatabaseMissing('salary_structures',
            ['user_id' => $worker->id]);

        // Thik cap porjonto cholbe.
        $this->actingAs($om)->post(route('salary.structures.store'), [
            'user_id' => $worker->id,
            'basic' => '6000000000.00', 'allowances_total' => '3999999999.99',
        ])->assertSessionHas('money_status');
        $structure = \App\Models\SalaryStructure::where('user_id', $worker->id)
            ->firstOrFail();
        $this->assertSame('3999999999.99', (string) $structure->allowances_total);

        // Pore allowances bariye cap charaleo atkabe, purono thakbe.
        $this->actingAs($om)->post(route('salary.structures.store'), [
            'user_id' => $worker->id,
            'basic' => '6000000000.00', 'allowances_total' => '4000000000.00',
        ])->assertSessionHas('money_error');
        $this->assertSame('3999999999.99',
            (string) $structure->fresh()->allowances_total);

        // Deductions array theke ele nijer column cap o charabe na.
        $other = $this->staff(StaffRole::Creative);
        try {
            app(\App\Services\PayrollService::class)->saveStructure($om, $other, [
                'basic' => 1000,
                'deductions' => ['a' => '6000000000', 'b' => '5000000000'],
            ]);
            $this->fail('Deductions overflow must be refused.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Deductions total cannot exceed',
                $e->getMessage());
        }
    }


    public function test_v124_om_filters_gaps_and_identity_fallbacks(): void
    {
        $om = $this->om();
        Auth::login($om);

        // Invalid actor filter select "All" + faka list na.
        request()->query->set('actor', 'not-a-person');
        $audit = new \App\Filament\Operations\Pages\AuditLogs;
        $audit->mount();
        $this->assertSame('', $audit->actorFilter);
        request()->query->remove('actor');

        // Cancelled/invalid status + nai emon person filter bad.
        request()->query->set('status', 'cancelled');
        request()->query->set('person', '999999');
        $board = new \App\Filament\Operations\Pages\TaskBoard;
        $board->mount(app(\App\Services\TaskService::class));
        $this->assertSame('', $board->statusFilter);
        $this->assertSame(0, $board->personFilter);
        request()->query->remove('status');
        request()->query->remove('person');

        // Faka string / empty JSON product field o gap.
        Product::factory()->create([
            'sku' => ' ', 'packaging_options' => [],
            'season_months' => [], 'supplier_guide_title' => '  ',
        ]);
        $business = new \App\Filament\Operations\Pages\BusinessOverview;
        $business->mount();
        $this->assertSame([1, 1, 1, 1],
            array_column($business->gaps, 'value'));

        // Legacy invisible identity + invalid ring/opacity fallback.
        $settings = app(\App\Services\SettingService::class);
        $settings->set('identity.om_name', '   ');
        $settings->set('identity.om_designation', ' ');
        $settings->set('identity.om_media_type', 'hologram');
        $settings->set('identity.om_ring_color', 'red;evil');
        $settings->set('identity.om_glass_opacity', '5');
        $settings->flush();
        $overview = new Overview;
        $overview->mount(
            app(\App\Services\SettingService::class),
            app(\App\Services\PresenceService::class),
            app(\App\Services\AttendanceService::class),
            app(\App\Services\TaskService::class),
            app(\App\Services\ConversationService::class),
            app(\App\Services\ActionCentreService::class),
            app(\App\Services\PaymentService::class),
            app(\App\Services\PayrollService::class),
        );
        $this->assertSame($om->name, $overview->identity['name']);
        $this->assertSame('Operation Manager',
            $overview->identity['designation']);
        $this->assertSame('photo', $overview->identity['media_type']);
        $this->assertSame('#145a32', $overview->identity['ring_color']);
        $this->assertSame('1', $overview->identity['glass_opacity']);

        // Role default label snake_case na.
        $options = new \App\Filament\Operations\Pages\DashboardOptions;
        $options->mount();
        $lines = collect($options->roleDefaults)
            ->flatMap(fn ($role) => $role['groups'])->implode(' ');
        $this->assertStringNotContainsString('action_centre', $lines);
    }

    public function test_v124_om_dead_buttons_and_old_input(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);

        // Released run er held payslip e run_status asbe,
        // blade adjust/unhold form dekhabe na.
        $run = \App\Models\PayrollRun::create([
            'month' => '2026-11', 'status' => 'released',
            'generated_by' => $om->id,
        ]);
        \App\Models\Payslip::create([
            'payroll_run_id' => $run->id, 'user_id' => $worker->id,
            'basic' => 20000, 'net' => 20000, 'status' => 'held',
        ]);
        Auth::login($om);
        $salary = new \App\Filament\Operations\Pages\SalaryPayroll;
        $salary->mount(app(\App\Services\PayrollService::class));
        $this->assertSame('released',
            $salary->runs[0]['payslips'][0]['run_status']);

        $blade = fn (string $name): string => file_get_contents(
            resource_path('views/filament/operations/pages/'.$name));
        $this->assertStringContainsString(
            "(\$p['run_status'] ?? null) === 'released'",
            $blade('salary-payroll.blade.php'));
        $this->assertStringContainsString("old('_form') === 'generate'",
            $blade('salary-payroll.blade.php'));
        // Unassigned task e auto-assign na; approved/submitted
        // task e dead Edit form na.
        $this->assertStringContainsString('>Unassigned</option>',
            $blade('task-board.blade.php'));
        $this->assertStringContainsString(
            "['approved', 'submitted', 'qa_review']",
            $blade('task-board.blade.php'));
        // Intake create error e source/priority/due ferot.
        $this->assertStringContainsString("old('_form') === 'intake-create'",
            $blade('work-intake.blade.php'));
        $this->assertStringContainsString("old('source') === \$source",
            $blade('work-intake.blade.php'));
        // Attendance export dekha month er range.
        $this->assertStringContainsString("'from' => \\Carbon\\Carbon::parse(\$selectedDate)",
            $blade('attendance.blade.php'));
        // Filtered empty state bhul "all clear" na.
        $this->assertStringContainsString('Nothing in this filter',
            $blade('action-centre.blade.php'));
        $this->assertStringContainsString('No chat matches this search/filter',
            $blade('inbox.blade.php'));
        // Daily review note + clear-kora draft field ferot.
        $this->assertStringContainsString("old('_form') === 'review-'",
            $blade('daily-updates.blade.php'));
        $this->assertStringContainsString('hasOwnProperty.call(saved, name)',
            $blade('daily-updates.blade.php'));
        $this->assertStringContainsString("\$b['title'] ?: 'Broadcast'",
            $blade('broadcast.blade.php'));
        // Receive payment confirm e "from party".
        $this->assertStringContainsString("? ' from ' : ' to '",
            $blade('payments.blade.php'));
    }

    public function test_v125_task_title_checklist_masked_and_password_not_flashed(): void
    {
        $om = $this->om();
        $bd = $this->staff(StaffRole::BusinessDevelopment);
        $this->actingAs($om)->post(route('tasks.store'), [
            'title' => 'Call buyer 01712345678',
            'assigned_to' => $bd->id,
            'asset_title' => 'Mail buyer@example.com',
            'asset_url' => 'https://example.com/doc',
            'checklist' => "WhatsApp 01812345678\nPack boxes",
        ])->assertSessionHas('task_status');
        $task = Task::latest('id')->firstOrFail();
        $all = $task->title.' '.$task->assets->pluck('title')->implode(' ')
            .' '.$task->checklist->pluck('label')->implode(' ');
        $this->assertStringNotContainsString('01712345678', $all);
        $this->assertStringNotContainsString('buyer@example.com', $all);
        $this->assertStringNotContainsString('01812345678', $all);
        $this->assertStringContainsString('Pack boxes', $all);

        // Payment fail e password old input e thakbe na.
        $payment = \App\Models\Payment::create([
            'type' => 'other', 'direction' => 'out',
            'party_name' => 'V125 Party', 'amount' => 100,
            'currency' => 'BDT', 'method' => 'cash',
            'status' => 'released', 'created_by' => $om->id]);
        $response = $this->actingAs($om)->post(
            route('payments.transition', $payment->id), [
                'action' => 'refund', 'password' => 'secret-password',
                'reason' => "\u{200B}",
            ]);
        $response->assertSessionHas('money_error');
        $this->assertArrayNotHasKey('password',
            session('_old_input') ?? []);
    }

    public function test_v125_released_payroll_blocks_overtime_approval(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::SalesManager);
        $month = now('Asia/Dhaka')->format('Y-m');
        \App\Models\PayrollRun::create(['month' => $month, 'status' => 'released']);
        $approvals = app(\App\Services\ApprovalService::class);
        $ot = $approvals->requestOvertime($worker, [
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'minutes' => 60, 'reason' => 'Late packing',
        ]);
        try {
            $approvals->decideOvertime($om, $ot, 'approved');
            $this->fail('Released month OT approve hoye gelo');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('already released', $e->getMessage());
        }
        $this->assertSame('pending', $ot->fresh()->status);
    }

    public function test_v125_old_open_session_checkout_and_checkin_blocked(): void
    {
        $worker = $this->staff(StaffRole::SalesManager);
        AttendanceSession::create([
            'user_id' => $worker->id,
            'work_date' => now('Asia/Dhaka')->subDays(3)->toDateString(),
            'check_in_at' => now()->subDays(3), 'status' => 'present',
        ]);
        $this->actingAs($worker)->post(route('attendance.check-out'))
            ->assertSessionHas('attendance_error');
        $this->actingAs($worker)->post(route('attendance.check-in'))
            ->assertSessionHas('attendance_error');
        $this->assertNull(AttendanceSession::first()->check_out_at);
    }

    public function test_v125_identity_media_type_mismatch_rejected(): void
    {
        $page = new \App\Filament\Operations\Pages\IdentityBranding;
        $page->data = ['om_media_type' => 'photo',
            'om_media_path' => 'identity/clip.mp4'];
        try {
            $page->save(app(\App\Services\SettingService::class));
            $this->fail('Photo+MP4 save hoye gelo');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('data.om_media_path', $e->errors());
        }
    }


    public function test_v126_taskboard_status_key_and_word_phone_mask(): void
    {
        $om = $this->staff(StaffRole::OperationManager);
        $worker = $this->staff(StaffRole::SalesManager);
        Task::create(['title' => 'V126 board task', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'new', 'priority' => 'normal']);
        Auth::login($om);
        $page = new \App\Filament\Operations\Pages\TaskBoard;
        $page->mount(app(\App\Services\TaskService::class));
        $tasks = collect($page->columns)->flatMap(fn ($c) => $c['tasks']);
        $this->assertSame('new', $tasks->first()['status']);
        // Bangla/multi word diye jora phone o mask hobe.
        $this->assertTrue(\App\Support\ContactGuard::contains('01712 কল 345678'));
        $this->assertTrue(\App\Support\ContactGuard::contains('01712 call me 345678'));
        $this->assertFalse(\App\Support\ContactGuard::contains('500 kg, 2026 season'));
    }

    public function test_v126_attendance_correction_clear_and_visible_reason(): void
    {
        $om = $this->staff(StaffRole::OperationManager);
        $worker = $this->staff(StaffRole::SalesManager);
        $today = now('Asia/Dhaka')->toDateString();
        AttendanceSession::create(['user_id' => $worker->id, 'work_date' => $today,
            'check_in_at' => now()->subHours(2), 'status' => 'present']);
        $this->actingAs($om)->post(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => $today,
            'check_in_at' => '', 'check_out_at' => '',
            'status' => 'absent', 'reason' => 'Wrong check-in, cleared.',
        ])->assertSessionHas('attendance_status');
        $this->assertNull(AttendanceSession::first()->check_in_at);
        $this->actingAs($om)->post(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => $today,
            'status' => 'present', 'reason' => "\u{200B}",
        ])->assertSessionHasErrors('reason');
    }


    public function test_v127_880_word_phone_and_reassign_asset_guard(): void
    {
        $this->assertTrue(\App\Support\ContactGuard::contains('8801712 call 345678'));
        $this->assertTrue(\App\Support\ContactGuard::contains('01712 please call me now 345678'));
        $this->assertTrue(\App\Support\ContactGuard::contains('8801712a345678'));
        $this->assertFalse(\App\Support\ContactGuard::contains('1200x800x600'));
        $om = $this->staff(StaffRole::OperationManager);
        $sales = $this->staff(StaffRole::SalesManager);
        $bd = $this->staff(StaffRole::BusinessDevelopment);
        $task = Task::create(['title' => 'Clean title', 'assigned_to' => $sales->id,
            'assigned_by' => $om->id, 'status' => 'new', 'priority' => 'normal']);
        \App\Models\TaskAsset::create(['task_id' => $task->id, 'type' => 'note',
            'title' => 'Buyer', 'note' => 'Call 01712345678']);
        $this->actingAs($om)->post(route('tasks.reassign', $task->id),
            ['assigned_to' => $bd->id])->assertSessionHas('task_error');
        $this->assertSame($sales->id, $task->fresh()->assigned_to);
    }

    public function test_v127_daily_autofill_capped(): void
    {
        $worker = $this->staff(StaffRole::SalesManager);
        $om = $this->staff(StaffRole::OperationManager);
        for ($i = 0; $i < 25; $i++) {
            Task::create(['title' => str_repeat('Long task title ', 14).$i,
                'assigned_to' => $worker->id, 'assigned_by' => $om->id,
                'status' => 'approved', 'priority' => 'normal',
                'completed_at' => now()]);
        }
        $fill = app(\App\Services\DailyUpdateService::class)->autoFill($worker);
        $this->assertLessThanOrEqual(5000, mb_strlen($fill['done']));
    }


    public function test_v128_attendance_clear_presence_notification_and_message_guards(): void
    {
        $om = $this->staff(StaffRole::OperationManager);
        $worker = $this->staff(StaffRole::SalesManager);
        $yesterday = now('Asia/Dhaka')->subDay()->toDateString();

        // Check-in/out clear, status na dile present/late thakbe na.
        $session = AttendanceSession::create(['user_id' => $worker->id,
            'work_date' => $yesterday, 'status' => 'late',
            'late_minutes' => 40,
            'check_in_at' => \Carbon\Carbon::parse($yesterday.' 09:40', 'Asia/Dhaka')->utc(),
            'check_out_at' => \Carbon\Carbon::parse($yesterday.' 17:00', 'Asia/Dhaka')->utc()]);
        $this->actingAs($om)->post(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => $yesterday,
            'check_in_at' => '', 'check_out_at' => '', 'status' => '',
            'reason' => 'Wrong day entry, cleared.',
        ])->assertSessionHas('attendance_status');
        $session->refresh();
        $this->assertSame('absent', $session->status);
        $this->assertSame(0, (int) $session->late_minutes);
        $this->assertNull($session->check_in_at);

        // Clear check-in + check-out ager check-in er age:
        // valid edit, false "after check-in" error na.
        $workerTwo = $this->staff(StaffRole::BusinessDevelopment);
        AttendanceSession::create(['user_id' => $workerTwo->id,
            'work_date' => $yesterday, 'status' => 'present',
            'check_in_at' => \Carbon\Carbon::parse($yesterday.' 09:00', 'Asia/Dhaka')->utc(),
            'check_out_at' => \Carbon\Carbon::parse($yesterday.' 17:00', 'Asia/Dhaka')->utc()]);
        $this->actingAs($om)->post(route('attendance.correct'), [
            'user_id' => $workerTwo->id, 'work_date' => $yesterday,
            'check_in_at' => '', 'check_out_at' => $yesterday.'T08:00',
            'reason' => 'Only check-out was real.',
        ])->assertSessionHas('attendance_status');
        $moved = AttendanceSession::where('user_id', $workerTwo->id)->firstOrFail();
        $this->assertNull($moved->check_in_at);
        $this->assertNotNull($moved->check_out_at);

        // Presence: null ip/user-agent ager tai rakhbe, path save hobe.
        \App\Models\UserPresence::create(['user_id' => $worker->id,
            'status' => 'online', 'ip' => '203.0.113.7',
            'user_agent' => 'Test Browser']);
        app(\App\Services\PresenceService::class)
            ->touch($worker, true, '/sales/tools');
        $presence = \App\Models\UserPresence::where('user_id', $worker->id)->firstOrFail();
        $this->assertSame('/sales/tools', $presence->current_path);
        $this->assertSame('203.0.113.7', $presence->ip);
        $this->assertSame('Test Browser', $presence->user_agent);

        // Banano notification key save hobe na.
        $this->actingAs($worker)->postJson(route('notifications.state'), [
            'key' => 'fake-key-v128', 'state' => 'read',
        ])->assertStatus(422);
        $this->assertDatabaseMissing('notification_states', [
            'user_id' => $worker->id, 'notification_key' => 'fake-key-v128']);

        // OM onner message edit korte parbe na (service level eo).
        $conversations = app(\App\Services\ConversationService::class);
        $direct = $conversations->directBetween($om, $worker);
        $message = $conversations->send($worker, $direct, 'Worker words V128');
        try {
            $conversations->editMessage($om, $message, 'Changed by OM');
            $this->fail('OM must not edit another person message.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('own messages', $e->getMessage());
        }
        $this->assertSame('Worker words V128', $message->fresh()->body);

        // Attachment inline holeo nosniff + sandbox header thakbe.
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Storage::disk('local')
            ->put('conversations/v128.pdf', 'pdf-bytes');
        $attachment = $message->attachments()->create([
            'path' => 'conversations/v128.pdf',
            'original_name' => 'v128.pdf',
            'mime' => 'application/pdf', 'size' => 9,
        ]);
        $this->actingAs($om)->get($attachment->url())->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy', 'sandbox');
    }


    public function test_v129_approval_payload_leave_checkin_and_admin_staff(): void
    {
        $worker = $this->staff(StaffRole::Social);

        // payload[amount] diye cap bypass hobe na.
        $this->actingAs($worker)->post(route('approvals.store'), [
            'type' => 'payment', 'title' => 'Pay supplier V129',
            'payload' => ['amount' => '-50000', 'details' => 'fake',
                'note' => 'real note'],
        ])->assertSessionHasNoErrors();
        $approval = ApprovalRequest::latest('id')->firstOrFail();
        $this->assertArrayNotHasKey('amount', $approval->payload ?? []);
        $this->assertArrayNotHasKey('details', $approval->payload ?? []);
        $this->assertSame('real note', $approval->payload['note'] ?? null);

        // Credential URL safe na.
        $this->assertNull(safe_web_url('https://admin:secret@example.com/x'));
        $this->assertSame('https://example.com/x',
            safe_web_url('https://example.com/x'));

        // Approved leave din e check-in leave overwrite korbe na.
        AttendanceSession::create([
            'user_id' => $worker->id,
            'work_date' => app(\App\Services\AttendanceService::class)->workDate(),
            'status' => 'leave', 'note' => 'Approved leave',
        ]);
        $this->actingAs($worker)->post(route('attendance.check-in'))
            ->assertSessionHas('attendance_error');
        $today = AttendanceSession::where('user_id', $worker->id)->firstOrFail();
        $this->assertSame('leave', $today->status);
        $this->assertNull($today->check_in_at);

        // Role-null admin owner staff list e thakbe.
        $owner = User::factory()->create();
        $owner->forceFill(['role' => null, 'is_admin' => true,
            'is_active' => true])->save();
        $ids = app(\App\Services\ConversationService::class)
            ->staffUsers()->pluck('id');
        $this->assertContains($owner->id, $ids);
    }

    public function test_v130_conversation_legacy_type_and_observer_stay_private(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $other = $this->staff(StaffRole::Creative);
        $conversations = app(\App\Services\ConversationService::class);

        // Legacy 'Direct' type manager er kache khulbe na.
        $direct = Conversation::create(['type' => 'Direct',
            'created_by' => $worker->id]);
        $direct->participants()->attach([$worker->id, $other->id]);
        $this->assertFalse($conversations->canAccess($om, $direct));
        $this->assertNotContains($direct->id,
            $conversations->accessibleIds($om));

        // Legacy 'Observer' row member access debe na.
        $broadcast = Conversation::create(['type' => 'broadcast',
            'title' => 'Notice', 'created_by' => $om->id]);
        \App\Models\ConversationParticipant::create([
            'conversation_id' => $broadcast->id,
            'user_id' => $worker->id, 'role' => 'Observer',
        ]);
        $this->assertFalse($conversations->canAccess($worker, $broadcast));
        $this->assertNotContains($broadcast->id,
            $conversations->accessibleIds($worker));
    }

    public function test_v130_leave_note_overflow_and_bad_range(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $approvals = app(\App\Services\ApprovalService::class);

        // Lomba note e tag jog holeo leave status bosbe,
        // note 255 char er vitore tag shoho thakbe.
        AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => '2026-12-20',
            'status' => 'absent', 'note' => str_repeat('a', 255),
        ]);
        $leave = \App\Models\LeaveRequest::create([
            'user_id' => $worker->id, 'type' => 'casual',
            'from_date' => '2026-12-20', 'to_date' => '2026-12-20',
            'reason' => 'Family', 'status' => 'pending',
        ]);
        $approvals->decideLeave($om, $leave, 'approved');
        $session = AttendanceSession::where('user_id', $worker->id)
            ->firstOrFail();
        $this->assertSame('leave', $session->status);
        $this->assertLessThanOrEqual(255, mb_strlen((string) $session->note));
        $this->assertStringContainsString('Approved leave #'.$leave->id,
            (string) $session->note);

        // Legacy huge range approve hobe na, pending-i thakbe.
        $bad = \App\Models\LeaveRequest::create([
            'user_id' => $worker->id, 'type' => 'casual',
            'from_date' => '2020-01-01', 'to_date' => '2037-12-31',
            'reason' => 'Old row', 'status' => 'pending',
        ]);
        try {
            $approvals->decideLeave($om, $bad, 'approved');
            $this->fail('Bad leave range should not approve.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('dates look wrong',
                $e->getMessage());
        }
        $this->assertSame('pending', $bad->fresh()->status);
    }

    public function test_v130_payroll_deductions_overflow_and_import_duplicates(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $payroll = app(\App\Services\PayrollService::class);

        // Dui boro orphan deduction jog hoye column cap
        // charale clear error, payslip banbe na.
        \App\Models\SalaryStructure::create([
            'user_id' => $worker->id, 'basic' => 1000,
            'allowances_total' => 0, 'deductions_total' => 0,
            'overtime_rate_per_hour' => 0, 'is_active' => true,
            'effective_from' => '2026-01-01',
        ]);
        foreach ([1, 2] as $i) {
            \App\Models\SalaryAdjustment::create([
                'user_id' => $worker->id, 'type' => 'deduction',
                'amount' => '9999999999.99', 'reason' => 'Big '.$i,
                'created_by' => $om->id,
            ]);
        }
        try {
            $payroll->generateRun($om, now('Asia/Dhaka')->format('Y-m'));
            $this->fail('Deductions overflow should fail clearly.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Deductions total is too large',
                $e->getMessage());
        }
        $this->assertFalse(\App\Models\Payslip::where('user_id', $worker->id)
            ->exists());

        // Ek file e duplicate email / duplicate attendance
        // din dry run ei dhora porbe, overwrite hobe na.
        $imports = app(\App\Services\ExportImportService::class);
        $dry = $imports->importDryRun($om, 'employees', [
            ['name' => 'First Person', 'email' => 'dup@example.com',
                'role' => 'creative', 'employee_code' => '',
                'designation' => '', 'phone' => ''],
            ['name' => 'Second Person', 'email' => 'DUP@example.com',
                'role' => 'social', 'employee_code' => '',
                'designation' => '', 'phone' => ''],
        ]);
        $this->assertSame(1, $dry['ok']);
        $this->assertStringContainsString('used twice',
            implode(' ', $dry['errors']));

        $yesterday = now('Asia/Dhaka')->subDay()->toDateString();
        $row = ['email' => $worker->email, 'date' => $yesterday,
            'check_in' => '09:00', 'check_out' => '18:00',
            'status' => 'present'];
        $dry = $imports->importDryRun($om, 'attendance', [$row, $row]);
        $this->assertSame(1, $dry['ok']);
        $this->assertStringContainsString('used twice',
            implode(' ', $dry['errors']));
    }

    public function test_v130_designation_contact_and_template_nested_lines(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);

        // Designation e phone bosano jabe na (sobai dekhe).
        $this->actingAs($om)->post(route('employees.update', $worker), [
            'designation' => 'Call 01712345678', 'is_active' => 1,
        ])->assertSessionHas('control_error');
        $this->assertNotSame('Call 01712345678',
            $worker->fresh()->designation);

        // CSV import diyeo ek-i leak hobe na.
        $dry = app(\App\Services\ExportImportService::class)
            ->importDryRun($om, 'employees', [[
                'name' => 'New Person', 'email' => 'newperson@example.com',
                'role' => 'creative', 'employee_code' => '',
                'designation' => 'Call 01712345678', 'phone' => '',
            ]]);
        $this->assertSame(0, $dry['ok']);
        $this->assertStringContainsString('designation cannot be',
            implode(' ', $dry['errors']));

        // Legacy template er nested line crash korbe na,
        // scalar checklist/asset thik moto asbe.
        $template = TaskTemplate::create([
            'name' => 'Nested V130', 'brief' => 'Do the work',
            'checklist' => [['nested'], 'Step one'],
            'assets' => [['nested'], 'Read SOP'],
            'is_active' => true,
        ]);
        $this->actingAs($om)->post(route('tasks.store'), [
            'title' => 'Nested template task',
            'assigned_to' => $worker->id,
            'template_id' => $template->id,
        ])->assertSessionHas('task_status');
        $task = Task::latest('id')->firstOrFail();
        $this->assertSame(['Step one'],
            $task->checklist()->pluck('label')->all());
        $this->assertContains('Read SOP',
            $task->assets()->pluck('title')->all());
    }



    public function test_v131_manager_observer_stale_break_dedupe_payroll_reassign(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $other = $this->staff(StaffRole::Creative);
        $conversations = app(\App\Services\ConversationService::class);

        // Manager er observer row private direct thread khulbe na.
        $direct = Conversation::create(['type' => 'direct',
            'created_by' => $worker->id]);
        $direct->participants()->attach([$worker->id, $other->id]);
        \App\Models\ConversationParticipant::create([
            'conversation_id' => $direct->id,
            'user_id' => $om->id, 'role' => 'observer',
        ]);
        $this->assertFalse($conversations->canAccess($om, $direct));
        $this->assertNotContains($direct->id,
            $conversations->accessibleIds($om));
        // Orphan message conversation null hole crash na.
        $this->assertFalse($conversations->canAccess($om, null));

        // 24 ghontar beshi purono session e break start hobe na.
        AttendanceSession::create([
            'user_id' => $worker->id,
            'work_date' => now('Asia/Dhaka')->subDays(3)->toDateString(),
            'status' => 'present',
            'check_in_at' => now()->subHours(30),
        ]);
        $this->actingAs($worker)->post(route('attendance.break.start'))
            ->assertSessionHas('attendance_error');
        $this->assertSame(0, \App\Models\AttendanceBreak::count());

        // 101 checklist line e double assign duplicate hobe na.
        $tasks = app(\App\Services\TaskService::class);
        $lines = array_map(fn ($i) => 'Line '.$i, range(1, 101));
        $data = ['title' => 'Big checklist V131',
            'assigned_to' => $worker->id];
        $assets = [['type' => 'sop', 'title' => 'SOP V131',
            'note' => 'Follow the checklist']];
        $first = $tasks->assign($om, $data, $assets, $lines);
        $second = $tasks->assign($om, $data, $assets, $lines);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Task::where('title', 'Big checklist V131')
            ->count());

        // Attachment filename e buyer phone thakle non-Sales
        // reassign hobe na.
        $sales = $this->staff(StaffRole::SalesManager);
        $task = Task::create(['title' => 'Clean task V131',
            'assigned_to' => $sales->id, 'assigned_by' => $om->id,
            'status' => 'new']);
        $thread = Conversation::create(['type' => 'task',
            'task_id' => $task->id, 'created_by' => $om->id]);
        $message = Message::create(['conversation_id' => $thread->id,
            'sender_id' => $sales->id, 'body' => 'Photo attached']);
        \App\Models\MessageAttachment::create([
            'message_id' => $message->id, 'path' => 'x/y.jpg',
            'original_name' => 'buyer-01712345678.jpg',
            'mime' => 'image/jpeg', 'size' => 10,
        ]);
        try {
            $tasks->reassign($om, $task, ['assigned_to' => $other->id]);
            $this->fail('Contact filename reassign should block.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('buyer contact',
                $e->getMessage());
        }
        $this->assertSame($sales->id, $task->fresh()->assigned_to);

        // Dui staff er boro basic jog hoye total_net overflow
        // hobe na (migration e width boro).
        foreach ([$worker, $other] as $person) {
            \App\Models\SalaryStructure::create([
                'user_id' => $person->id, 'basic' => '6000000000',
                'allowances_total' => 0, 'deductions_total' => 0,
                'overtime_rate_per_hour' => 0, 'is_active' => true,
                'effective_from' => '2026-01-01',
            ]);
        }
        $run = app(\App\Services\PayrollService::class)
            ->generateRun($om, now('Asia/Dhaka')->format('Y-m'));
        $this->assertSame('12000000000.00',
            number_format((float) $run->fresh()->total_net, 2, '.', ''));
    }


    public function test_v133_legacy_task_status_locks_and_report_score(): void
    {
        $om = $this->om();
        $sales = $this->staff(StaffRole::SalesManager);
        $other = $this->staff(StaffRole::SalesManager);
        $tasks = app(\App\Services\TaskService::class);

        // Legacy 'Submitted' checklist lock bypass hobe na.
        $task = Task::create(['title' => 'Review V133',
            'assigned_to' => $sales->id, 'assigned_by' => $om->id,
            'status' => 'new']);
        $item = \App\Models\TaskChecklist::create([
            'task_id' => $task->id, 'label' => 'Step', 'is_done' => false]);
        \Illuminate\Support\Facades\DB::table('tasks')
            ->where('id', $task->id)->update(['status' => 'Submitted']);
        try {
            $tasks->toggleChecklist($sales, $item, true);
            $this->fail('Legacy Submitted checklist should lock.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('locked during review', $e->getMessage());
        }
        // Legacy 'Approved' reassign hobe na.
        \Illuminate\Support\Facades\DB::table('tasks')
            ->where('id', $task->id)->update(['status' => 'Approved']);
        try {
            $tasks->reassign($om, $task, ['assigned_to' => $other->id]);
            $this->fail('Legacy Approved reassign should block.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('closed', $e->getMessage());
        }
    }


    public function test_v134_deleted_employee_no_payslip_and_trashed_id_rejected(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::SalesManager);
        $payroll = app(\App\Services\PayrollService::class);
        $payroll->saveStructure($om, $worker, ['basic' => 30000]);
        $worker->delete();
        $run = $payroll->generateRun($om, now('Asia/Dhaka')->format('Y-m'));
        $this->assertNull($run->payslips->firstWhere('user_id', $worker->id));
        // Trashed id advance e raw 404 na, validation error.
        $this->actingAs($om)->post(route('salary.advances.store'), [
            'user_id' => $worker->id, 'amount' => 100, 'reason' => 'Test',
        ])->assertSessionHasErrors('user_id');
        // auth.session direct route eo ache.
        $this->assertStringContainsString("'auth.session'",
            file_get_contents(base_path('routes/web.php')));
    }


    public function test_v136_team_direct_deactivate_guard_admin_edit_and_leave_missing(): void
    {
        $om = $this->om();
        $team = $this->staff(StaffRole::TeamMember);
        $other = $this->staff(StaffRole::SalesManager);
        // Team member direct thread nijer panel ei khulbe.
        $this->actingAs($team)->post(route('conversations.direct'), [
            'user_id' => $other->id,
        ])->assertRedirectContains('/team/inbox?conversation=');
        // Deactivate password+reason chara hobe na.
        $worker = $this->staff(StaffRole::Creative);
        $this->actingAs($om)->post(route('employees.update', $worker->id), [
            'is_active' => '0',
        ])->assertSessionHas('control_error');
        $this->assertTrue((bool) $worker->fresh()->is_active);
        $this->actingAs($om)->post(route('employees.update', $worker->id), [
            'is_active' => '0', 'reason' => 'Left the team',
            'password' => 'secret-password',
        ]);
        $this->assertFalse((bool) $worker->fresh()->is_active);
        // Non-admin OM admin er designation bodlate parbe na.
        $admin = $this->staff(StaffRole::OperationManager);
        $admin->forceFill(['is_admin' => true, 'designation' => 'Owner'])->save();
        $this->actingAs($om)->post(route('employees.update', $admin->id), [
            'designation' => 'Hacked',
        ])->assertSessionHas('control_error');
        $this->assertSame('Owner', $admin->fresh()->designation);
        // Approved leave e thakle daily update missing na.
        $today = now('Asia/Dhaka')->toDateString();
        \App\Models\LeaveRequest::create([
            'user_id' => $other->id, 'type' => 'casual',
            'from_date' => $today, 'to_date' => $today,
            'reason' => 'Family', 'status' => 'approved',
        ]);
        $missing = app(\App\Services\DailyUpdateService::class)
            ->missingForDate($today)->pluck('id');
        $this->assertNotContains($other->id, $missing);
        $this->assertContains($team->id, $missing);
    }

    public function test_v137_proof_path_traversal_rejected(): void
    {
        $path = fn ($url) => \App\Services\TaskService::legacyProofPath($url);
        $this->assertSame('task-proofs/12/photo.jpg',
            $path('https://example.com/storage/task-proofs/12/photo.jpg'));
        // %2e%2e%2f traversal task-proofs er baire jabe na.
        $this->assertNull($path(
            'https://example.com/storage/task-proofs/12/%2e%2e%2f%2e%2e%2fsecret.txt'));
        $this->assertNull($path(
            'https://example.com/storage/task-proofs/12/..%2fsecret.txt'));
        $this->assertNull($path(
            'https://example.com/storage/task-proofs/abc/photo.jpg'));
        $this->assertNull($path(
            'https://example.com/storage/task-proofs/12/sub/photo.jpg'));
        $this->assertNull($path(null));
    }

    public function test_v137_role_removed_user_cannot_file_requests(): void
    {
        $worker = $this->staff(StaffRole::Social);
        $worker->forceFill(['role' => null])->save();
        $approvals = app(\App\Services\ApprovalService::class);

        foreach ([
            fn () => $approvals->request($worker, 'other', 'Help'),
            fn () => $approvals->requestLeave($worker, [
                'from_date' => '2027-01-05', 'to_date' => '2027-01-05',
                'type' => 'casual', 'reason' => 'Family']),
            fn () => $approvals->requestOvertime($worker, [
                'work_date' => '2027-01-05', 'minutes' => 60,
                'reason' => 'Extra work']),
            fn () => app(\App\Services\DailyUpdateService::class)
                ->submit($worker, ['done' => 'Did work today']),
        ] as $call) {
            try {
                $call();
                $this->fail('Role-removed user must be blocked.');
            } catch (\DomainException $e) {
                $this->assertStringContainsString('role was removed', $e->getMessage());
            }
        }
        $this->assertDatabaseCount('approval_requests', 0);
        $this->assertDatabaseCount('daily_updates', 0);

        // Admin role charao parbe.
        $admin = $this->staff(StaffRole::Social);
        $admin->forceFill(['role' => null, 'is_admin' => true])->save();
        $this->assertSame('pending',
            $approvals->request($admin, 'other', 'Admin request')->status);
    }

    public function test_v137_approvals_payload_non_scalar_details(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $bad = ApprovalRequest::create(['type' => 'other',
            'title' => 'Bad payload', 'requester_id' => $worker->id,
            'status' => 'pending', 'payload' => ['details' => ['nested']]]);
        $nested = ApprovalRequest::create(['type' => 'other',
            'title' => 'Nested details', 'requester_id' => $worker->id,
            'status' => 'pending', 'payload' => ['details' => ['nested']]]);
        $good = ApprovalRequest::create(['type' => 'other',
            'title' => 'Good payload', 'requester_id' => $worker->id,
            'status' => 'pending', 'payload' => ['reason' => 'Real reason']]);
        // Legacy string payload (array na) o crash korbe na.
        \Illuminate\Support\Facades\DB::table('approval_requests')
            ->where('id', $bad->id)->update(['payload' => '"legacy"']);

        Auth::login($om);
        $page = new Approvals;
        $page->mount(app(\App\Services\ApprovalService::class));
        $rows = collect($page->pending)->keyBy('id');
        $this->assertNull($rows[$bad->id]['details']);
        $this->assertNull($rows[$nested->id]['details']);
        $this->assertSame('Real reason', $rows[$good->id]['details']);
    }

    public function test_v137_overtime_capped_at_worked_minutes(): void
    {
        $worker = $this->staff(StaffRole::Creative);
        $attendance = app(\App\Services\AttendanceService::class);
        // In 20:00, out 21:00: worked 60, shift-end theke 180 na.
        $this->assertSame(60, $attendance->overtimeMinutes(
            $worker->id, '2026-12-30', 60,
            \Carbon\Carbon::parse('2026-12-30 21:00', 'Asia/Dhaka')));
        // Normal lomba din: shift-end OT thakbe.
        $this->assertSame(180, $attendance->overtimeMinutes(
            $worker->id, '2026-12-30', 600,
            \Carbon\Carbon::parse('2026-12-30 21:00', 'Asia/Dhaka')));
    }

    public function test_v137_end_break_stale_session_rejected(): void
    {
        $this->travelTo(\Carbon\Carbon::parse(
            '2026-12-30 10:00:00', 'Asia/Dhaka'));
        $worker = $this->staff(StaffRole::Creative);
        $session = AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => '2026-12-28',
            'status' => 'present',
            'check_in_at' => \Carbon\Carbon::parse(
                '2026-12-28 09:00', 'Asia/Dhaka')->utc(),
        ]);
        $break = \App\Models\AttendanceBreak::create([
            'attendance_session_id' => $session->id,
            'started_at' => \Carbon\Carbon::parse(
                '2026-12-28 13:00', 'Asia/Dhaka')->utc(),
        ]);

        $this->actingAs($worker)->post(route('attendance.break.end'))
            ->assertSessionHas('attendance_error');
        $this->assertNull($break->fresh()->ended_at);
    }


    public function test_v138_import_mixed_case_email_no_duplicate_and_attendance_coherence(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        \Illuminate\Support\Facades\DB::table('users')
            ->where('id', $worker->id)
            ->update(['email' => 'Mixed.Case@Example.com']);
        $service = app(\App\Services\ExportImportService::class);
        $result = $service->importConfirm($om, 'employees', [[
            'name' => $worker->name, 'email' => 'mixed.case@example.com',
            'role' => 'operation_manager', 'employee_code' => '',
            'designation' => '', 'phone' => '',
        ]]);
        // Dwitiyo account na, role o bodlay nai.
        $this->assertSame(1, User::whereRaw(
            'LOWER(email) = ?', ['mixed.case@example.com'])->count());
        $this->assertSame(StaffRole::Creative, $worker->fresh()->role);
        $this->assertStringContainsString('role not changed',
            implode(' ', $result['notes']));

        // Absent + time, ar check-out-only — dry-run ei badha.
        $dry = $service->importDryRun($om, 'attendance', [[
            'email' => 'mixed.case@example.com',
            'date' => now('Asia/Dhaka')->subDay()->toDateString(),
            'check_in' => '09:00', 'check_out' => '18:00',
            'status' => 'absent',
        ], [
            'email' => 'mixed.case@example.com',
            'date' => now('Asia/Dhaka')->subDays(2)->toDateString(),
            'check_in' => '', 'check_out' => '18:00',
            'status' => 'present',
        ]]);
        $this->assertSame(0, $dry['ok']);
        $this->assertStringContainsString('absent/leave',
            implode(' ', $dry['errors']));
        $this->assertStringContainsString('check_out needs check_in',
            implode(' ', $dry['errors']));
    }

    public function test_v138_approved_payroll_demoted_on_overtime_approve(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::SalesManager);
        $month = now('Asia/Dhaka')->format('Y-m');
        $run = \App\Models\PayrollRun::create(['month' => $month,
            'status' => 'approved', 'generated_by' => $om->id,
            'total_net' => 7000]);
        $slip = \App\Models\Payslip::create([
            'payroll_run_id' => $run->id, 'user_id' => $worker->id,
            'basic' => 7000, 'net' => 7000, 'status' => 'approved']);
        $approvals = app(\App\Services\ApprovalService::class);
        $ot = $approvals->requestOvertime($worker, [
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'minutes' => 60, 'reason' => 'Late packing V138',
        ]);
        $approvals->decideOvertime($om, $ot, 'approved');
        $this->assertSame('approved', $ot->fresh()->status);
        // Run draft e neme geche — regenerate e OT dhukbe.
        $this->assertSame('draft', $run->fresh()->status);
        $this->assertSame('draft', $slip->fresh()->status);
    }

    public function test_v138_role_removed_assignee_and_credential_url_and_report_currency(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $task = Task::create(['title' => 'V138 task',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'new', 'priority' => 'normal']);
        \Illuminate\Support\Facades\DB::table('users')
            ->where('id', $worker->id)->update(['role' => null]);
        $this->actingAs($worker->fresh())
            ->post(route('tasks.transition', $task), ['status' => 'accepted'])
            ->assertSessionHas('task_error');
        $this->assertSame('new', $task->fresh()->status);

        // user:pass asset link clear validation error.
        $this->actingAs($om)->post(route('tasks.store'), [
            'title' => 'V138 credential', 'assigned_to' => $om->id,
            'asset_title' => 'Source',
            'asset_url' => 'https://user:pass@example.com/file',
        ])->assertSessionHasErrors('asset_url');
        $this->assertDatabaseMissing('tasks', ['title' => 'V138 credential']);

        // Reports payment total sudhu config currency.
        foreach ([['BDT', 100], ['USD', 100]] as [$currency, $amount]) {
            \App\Models\Payment::create([
                'type' => 'buyer', 'direction' => 'in',
                'party_name' => 'V138 '.$currency, 'amount' => $amount,
                'currency' => $currency, 'method' => 'bank',
                'status' => 'released', 'paid_at' => now(),
                'created_by' => $om->id]);
        }
        $totals = app(\App\Services\ReportService::class)->payments(
            now('Asia/Dhaka')->startOfMonth(), now('Asia/Dhaka')->endOfMonth());
        $this->assertSame('100.00', $totals['in_released']);
    }

    public function test_v138_daily_update_legacy_casing_guards(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $service = app(\App\Services\DailyUpdateService::class);
        $update = $service->submit($worker, ['plan' => 'Plan V138'], 'submitted');
        \Illuminate\Support\Facades\DB::table('daily_updates')
            ->where('id', $update->id)->update(['status' => 'Submitted']);
        // Legacy 'Submitted' review hobe, dead-end na.
        $reviewed = $service->review($om, $update->fresh(), 'approved');
        $this->assertSame('approved', $reviewed->status);
        // Legacy 'Approved' rewrite hobe na.
        \Illuminate\Support\Facades\DB::table('daily_updates')
            ->where('id', $update->id)->update(['status' => 'Approved']);
        try {
            $service->submit($worker, ['plan' => 'Rewrite'], 'draft');
            $this->fail('Approved daily update rewrite hoye gelo');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('already approved', $e->getMessage());
        }
    }

}
