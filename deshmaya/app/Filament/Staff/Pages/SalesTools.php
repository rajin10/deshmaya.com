<?php

namespace App\Filament\Staff\Pages;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\DailyUpdate;
use App\Models\GreetingReminder;
use App\Models\PriceNote;
use App\Models\Product;
use App\Models\QaReview;
use App\Models\QuoteRequest;
use App\Models\SalesTarget;
use App\Models\Shipment;
use App\Models\Task;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/**
 * Sales tools (points 86-89, 96-100): price list, stock, shipments,
 * target, weekly report, deadline calendar, scorecard, greetings.
 * Real counts only; unknown stays unknown.
 */
class SalesTools extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBriefcase;

    protected static ?string $navigationLabel = 'Sales tools';

    protected static ?string $title = 'Sales tools';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'sales-tools';

    protected string $view = 'filament.staff.pages.sales-tools';

    public array $products = [];

    public array $priceNotes = [];

    public ?array $newPriceNote = null;

    public array $shipments = [];

    public bool $isManager = false;

    public array $target = [];

    public array $weekly = [];

    public array $calendar = [];

    public array $scorecard = [];

    public array $greetings = [];

    public array $dueGreetings = [];

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return (bool) $user && ($user->is_admin
            || $user->role === StaffRole::SalesManager
            || $user->role === StaffRole::OperationManager);
    }

    public function mount(): void
    {
        $user = Auth::user();
        if (! $user) {
            return;
        }
        $today = now('Asia/Dhaka')->startOfDay();
        $this->isManager = (bool) $user->is_admin
            || $user->role === StaffRole::OperationManager;

        $this->loadProducts();
        $this->loadShipments();
        $this->loadTarget($user, $today);
        $this->loadWeekly($user);
        $this->loadCalendar($user, $today);
        $this->loadScorecard($user, $today);
        $this->loadGreetings($user, $today);
    }

    protected function loadProducts(): void
    {
        if (! Schema::hasTable('products')) {
            return;
        }
        $hasStock = Schema::hasColumn('products', 'stock_status');

        $latestNotes = [];
        if (Schema::hasTable('price_notes')) {
            $notes = PriceNote::query()->with(['product', 'creator'])
                ->latest()->limit(20)->get();
            $this->priceNotes = $notes->map(fn (PriceNote $note) => [
                'product' => $note->product?->name ?? 'Product removed',
                'note' => $note->note,
                'by' => $note->creator?->name,
                'when' => $note->created_at?->diffForHumans(),
            ])->all();
            foreach ($notes as $note) {
                $latestNotes[$note->product_id] ??= $note->note;
            }
            // V99: product row er price note global latest 20
            // theke asto — onno product e 20 note ele ei
            // product er note hariye jeto. Protita product er
            // nijer latest note alada kore nao.
            foreach (PriceNote::query()
                ->whereIn('id', PriceNote::query()
                    ->selectRaw('MAX(id)')->groupBy('product_id'))
                ->get() as $note) {
                $latestNotes[$note->product_id] = $note->note;
            }
            $newest = $notes->first();
            if ($newest && $newest->created_at?->gte(now()->subDays(7))) {
                $this->newPriceNote = [
                    'product' => $newest->product?->name ?? 'Product',
                    'note' => $newest->note,
                    'when' => $newest->created_at->diffForHumans(),
                ];
            }
        }

        $this->products = Product::query()->active()->ordered()
            ->with('category')->limit(100)->get()
            ->map(fn (Product $product) => [
                'id' => $product->id,
                'name' => $product->name,
                'category' => $product->category?->name,
                // No price field exists: honest label, never invented.
                'price_label' => 'Price on request',
                'stock_status' => $hasStock
                    ? ($product->stock_status ?: 'unknown') : 'unknown',
                'stock_label' => ucwords(str_replace('_', ' ',
                    $hasStock ? ($product->stock_status ?: 'unknown') : 'unknown')),
                'price_note' => $latestNotes[$product->id] ?? null,
            ])->all();
    }

    protected function loadShipments(): void
    {
        if (! Schema::hasTable('shipments')) {
            return;
        }
        // V98: purono delivered shipment 50 ta hole notun active
        // shipment list theke hariye jeto. Active age, delivered pore.
        $this->shipments = Shipment::query()
            ->orderByRaw("CASE WHEN status = 'delivered' THEN 1 ELSE 0 END")
            ->orderByRaw('eta is null')->orderBy('eta')->limit(50)->get()
            ->map(fn (Shipment $shipment) => [
                'id' => $shipment->id,
                // V103: BD-field shipment (product_name/destination/
                // arrival_date) Sales e faka dekhato.
                'product' => $shipment->product ?: $shipment->product_name,
                'country' => $shipment->country ?: $shipment->destination,
                'status' => $shipment->statusLabel(),
                'status_raw' => $shipment->status,
                'eta' => ($shipment->eta ?? $shipment->arrival_date)?->format('d M Y'),
                'eta_raw' => ($shipment->eta ?? $shipment->arrival_date)?->format('Y-m-d'),
                'note' => $shipment->note,
            ])->all();
    }

    protected function loadTarget($user, $today): void
    {
        $month = $today->format('Y-m');
        $targetQuotes = 0;
        if (Schema::hasTable('sales_targets')) {
            $targetQuotes = (int) (SalesTarget::query()
                ->where('user_id', $user->id)->where('month', $month)
                ->value('target_quotes') ?? 0);
        }

        $closed = 0;
        $quoted = 0;
        if (Schema::hasTable('quote_requests')
            && Schema::hasColumn('quote_requests', 'assigned_to')) {
            $mine = QuoteRequest::query()->where('assigned_to', $user->id);
            // V100: closed_at diye count (note edit e purono close
            // abar count hoto), Dhaka month boundary UTC te.
            $closedColumn = Schema::hasColumn('quote_requests', 'closed_at')
                ? 'closed_at' : 'updated_at';
            $closed = (clone $mine)->where('status', 'closed')
                ->where($closedColumn, '>=',
                    $today->copy()->startOfMonth()->utc())
                ->count();
            $quoted = (clone $mine)->where('status', 'quoted')->count();
        }

        $this->target = [
            'month_label' => $today->format('F Y'),
            'target_quotes' => $targetQuotes,
            'closed' => $closed,
            'quoted' => $quoted,
            'percent' => $targetQuotes > 0
                ? min(100, (int) round($closed * 100 / $targetQuotes)) : 0,
        ];
    }

    protected function loadWeekly($user): void
    {
        $since = now()->subDays(7);
        $weekly = [
            'tasks_done' => 0, 'tasks_submitted' => 0,
            'quotes_new' => 0, 'quotes_closed' => 0,
            'attendance_days' => 0, 'updates' => 0,
        ];

        if (Schema::hasTable('tasks')) {
            $mine = Task::query()->where('assigned_to', $user->id);
            $weekly['tasks_done'] = (clone $mine)
                ->where('status', 'approved')
                ->where('completed_at', '>=', $since)->count();
            $weekly['tasks_submitted'] = (clone $mine)
                ->where('submitted_at', '>=', $since)->count();
        }
        if (Schema::hasTable('quote_requests')
            && Schema::hasColumn('quote_requests', 'assigned_to')) {
            $mine = QuoteRequest::query()->where('assigned_to', $user->id);
            $weekly['quotes_new'] = (clone $mine)
                ->where('created_at', '>=', $since)->count();
            $weekly['quotes_closed'] = (clone $mine)
                ->where('status', 'closed')
                ->where(Schema::hasColumn('quote_requests', 'closed_at')
                    ? 'closed_at' : 'updated_at', '>=', $since)->count();
        }
        if (Schema::hasTable('attendance_sessions')) {
            // V102: "last 7 days" age 8 din count korto
            // (subDays(7) theke aj) ar future work_date o
            // dhukto. Dhaka aj shoho sesh 7 din.
            $weekly['attendance_days'] = AttendanceSession::query()
                ->where('user_id', $user->id)
                // whereDate: date cast datetime hishebe store
                // hole plain <= ajker din baad diye dito.
                ->whereDate('work_date', '>=',
                    now('Asia/Dhaka')->subDays(6)->toDateString())
                ->whereDate('work_date', '<=',
                    now('Asia/Dhaka')->toDateString())
                ->whereNotNull('check_in_at')->count();
        }
        if (Schema::hasTable('daily_updates')) {
            $weekly['updates'] = DailyUpdate::query()
                ->where('user_id', $user->id)
                ->where('submitted_at', '>=', $since)->count();
        }

        $this->weekly = $weekly;
    }

    protected function loadCalendar($user, $today): void
    {
        if (! Schema::hasTable('tasks')) {
            return;
        }
        $tasks = Task::query()->where('assigned_to', $user->id)
            ->whereNotIn('status', ['approved', 'cancelled'])
            ->orderByRaw('due_at is null')->orderBy('due_at')
            ->limit(100)->get();

        $groups = [];
        foreach ($tasks as $task) {
            // V103: due_at UTC stored; grouping/label Dhaka te.
            $dueDhaka = $task->due_at?->copy()->setTimezone('Asia/Dhaka');
            if (! $dueDhaka) {
                $label = 'No deadline';
            } elseif ($dueDhaka->lt($today)) {
                $label = 'Overdue';
            } elseif ($dueDhaka->isSameDay($today)) {
                $label = 'Today';
            } elseif ($dueDhaka->isSameDay($today->copy()->addDay())) {
                $label = 'Tomorrow';
            } else {
                $label = $dueDhaka->format('D d M');
            }
            $groups[$label][] = [
                'title' => $task->title,
                'status' => $task->statusLabel(),
                'due' => $dueDhaka?->format('d M, h:i A'),
            ];
        }
        $this->calendar = $groups;
    }

    protected function loadScorecard($user, $today): void
    {
        $score = [
            'done_total' => 0, 'done_month' => 0,
            'on_time_label' => '—', 'quality_label' => '—',
            'waiting' => 0,
        ];
        if (! Schema::hasTable('tasks')) {
            $this->scorecard = $score;

            return;
        }

        $mine = Task::query()->where('assigned_to', $user->id);
        $approved = (clone $mine)->where('status', 'approved');
        $score['done_total'] = (clone $approved)->count();
        $score['done_month'] = (clone $approved)
            ->where('completed_at', '>=',
                $today->copy()->startOfMonth()->utc())
            ->count();
        $score['waiting'] = (clone $mine)
            ->whereIn('status', ['submitted', 'qa_review'])->count();

        $withDue = (clone $approved)->whereNotNull('due_at')
            ->whereNotNull('completed_at');
        $dueTotal = (clone $withDue)->count();
        if ($dueTotal > 0) {
            $onTime = (clone $withDue)
                ->whereColumn('completed_at', '<=', 'due_at')->count();
            $score['on_time_label'] = $onTime.'/'.$dueTotal
                .' ('.(int) round($onTime * 100 / $dueTotal).'%)';
        }

        if (Schema::hasTable('qa_reviews')) {
            $average = QaReview::query()
                ->whereHas('task', fn ($q) => $q->where('assigned_to', $user->id))
                ->whereNotNull('score')->avg('score');
            if ($average !== null) {
                $score['quality_label'] = number_format((float) $average, 1).' / 5';
            }
        }

        $this->scorecard = $score;
    }

    protected function loadGreetings($user, $today): void
    {
        if (! Schema::hasTable('greeting_reminders')) {
            return;
        }
        // V98: past reminder 100 ta hole samner due reminder
        // window er baire pore list/Due soon theke hariye jeto.
        // Upcoming age (100), tarpor recent past (20).
        $upcoming = GreetingReminder::query()->where('user_id', $user->id)
            ->where('remind_on', '>=', $today->toDateString())
            ->orderBy('remind_on')->limit(100)->get();
        $past = GreetingReminder::query()->where('user_id', $user->id)
            ->where('remind_on', '<', $today->toDateString())
            ->orderByDesc('remind_on')->limit(20)->get();
        $rows = $upcoming->concat($past)
            ->map(fn (GreetingReminder $reminder) => [
                'id' => $reminder->id,
                'name' => $reminder->name,
                'type' => ucwords(str_replace('_', ' ', $reminder->type)),
                'date' => $reminder->remind_on->format('d M Y'),
                'note' => $reminder->note,
                // V97: past reminder "Due soon" na.
                'due_soon' => $reminder->remind_on->gte($today)
                    && $reminder->remind_on->lte($today->copy()->addDays(30)),
            ])->all();

        $this->greetings = $rows;
        $this->dueGreetings = array_values(array_filter(
            $rows, fn ($row) => $row['due_soon']));
    }
}
