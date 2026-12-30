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

    /** Price-note select er jonno sob active product (id+name). */
    public array $productOptions = [];

    /** Cap er baire shoho mot count — blade "Showing X of Y" bole. */
    public int $productsTotal = 0;

    public array $priceNotes = [];

    public int $priceNotesTotal = 0;

    public ?array $newPriceNote = null;

    public array $shipments = [];

    public int $shipmentsTotal = 0;

    public bool $isManager = false;

    public bool $showAllProducts = false;

    public bool $showAllShipments = false;

    // V116: show-more for notes / calendar / greetings lists.
    public bool $showAllNotes = false;

    public bool $showAllCalendar = false;

    public bool $showAllGreetings = false;

    public int $calendarShown = 0;

    public array $target = [];

    public array $weekly = [];

    public array $calendar = [];

    public array $scorecard = [];

    public array $greetings = [];

    /** Cap er baire shoho total — blade note bole. */
    public int $calendarTotal = 0;

    public int $greetingsTotal = 0;

    public array $dueGreetings = [];

    public int $dueGreetingsTotal = 0;

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return (bool) $user && ($user->is_admin
            || in_array(self::rawRole($user), [
                StaffRole::SalesManager->value,
                StaffRole::OperationManager->value], true));
    }

    /** V139: legacy invalid role string e enum cast 500 dito. */
    protected static function rawRole($user): ?string
    {
        $raw = $user?->getAttributes()['role'] ?? null;

        return $raw instanceof StaffRole ? $raw->value
            : (is_string($raw) ? $raw : null);
    }

    public function mount(): void
    {
        $user = Auth::user();
        if (! $user) {
            return;
        }
        $today = now('Asia/Dhaka')->startOfDay();
        $this->isManager = (bool) $user->is_admin
            || self::rawRole($user)
                === StaffRole::OperationManager->value;

        $this->showAllProducts = \App\Support\QueryParam::string(request()->query('products')) === 'all';
        $this->showAllShipments = \App\Support\QueryParam::string(request()->query('shipments')) === 'all';
        $this->showAllNotes = \App\Support\QueryParam::string(request()->query('notes')) === 'all';
        $this->showAllCalendar = \App\Support\QueryParam::string(request()->query('calendar')) === 'all';
        $this->showAllGreetings = \App\Support\QueryParam::string(request()->query('greetings')) === 'all';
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
            // V119: future price note list/latest e current
            // price hoye asto (banner e bad chilo).
            // V128: created_at null legacy note list/total/
            // latest theke hariye jeto, delete o kora jeto na.
            // Null mane purono — seshe dekhabe, future bad.
            $notFutureNote = fn ($q) => $q->where(fn ($w) => $w
                ->whereNull('created_at')
                ->orWhere('created_at', '<=', now()));
            $this->priceNotesTotal = PriceNote::query()
                ->tap($notFutureNote)->count();
            $notes = PriceNote::query()->with(['product', 'creator'])
                ->tap($notFutureNote)
                ->orderByRaw('created_at is null')
                ->latest()->orderByDesc('id')
                ->limit($this->showAllNotes ? 200 : 20)->get();
            $this->priceNotes = $notes->map(fn (PriceNote $note) => [
                'id' => $note->id,
                'mine' => (int) $note->created_by === (int) Auth::id(),
                // V117: inactive product er note o label chara
                // current price mone hoto.
                // V121: legacy product name e contact thakle masked.
                'product' => $note->product
                    ? \App\Support\ContactGuard::mask($note->product->name)
                        .($note->product->is_active ? '' : ' (inactive)')
                    : 'Product removed',
                // V120: legacy price note e contact thakle
                // sob Sales raw peto.
                'note' => \App\Support\ContactGuard::maskText($note->note),
                'by' => $note->creator?->name,
                'when' => $note->created_at?->diffForHumans(),
            ])->all();
            foreach ($notes as $note) {
                // V107: sudhu text na, id+mine o rakho — product
                // row thekeo delete kora jabe (niche dekho).
                $latestNotes[$note->product_id] ??= [
                    'id' => $note->id,
                    'note' => \App\Support\ContactGuard::maskText($note->note),
                    'mine' => (int) $note->created_by === (int) Auth::id(),
                    'when' => $note->created_at?->diffForHumans(),
                    'by' => $note->creator?->name,
                ];
            }
            // V99: product row er price note global latest 20
            // theke asto — onno product e 20 note ele ei
            // product er note hariye jeto. Protita product er
            // nijer latest note alada kore nao.
            // V121: MAX(id) backdated/import kora note ke
            // latest banato. Asol latest: created_at desc,
            // tie hole id desc; future note ekhaneo bad.
            foreach (PriceNote::query()
                ->tap($notFutureNote)
                ->whereNotExists(function ($newer) {
                    $newer->selectRaw('1')
                        ->from('price_notes as newer_notes')
                        ->whereColumn('newer_notes.product_id',
                            'price_notes.product_id')
                        // V128: null created_at sobcheye purono;
                        // dated note tar cheye notun, duita null
                        // hole id boro tai latest. Future bad.
                        ->where(fn ($w) => $w
                            ->whereNull('newer_notes.created_at')
                            ->orWhere('newer_notes.created_at',
                                '<=', now()))
                        ->where(function ($w) {
                            $w->where(fn ($dated) => $dated
                                    ->whereNotNull(
                                        'newer_notes.created_at')
                                    ->whereNull(
                                        'price_notes.created_at'))
                                ->orWhereColumn(
                                    'newer_notes.created_at', '>',
                                    'price_notes.created_at')
                                ->orWhere(function ($same) {
                                    $same->where(fn ($eq) => $eq
                                            ->where(fn ($both) => $both
                                                ->whereNull(
                                                    'newer_notes.created_at')
                                                ->whereNull(
                                                    'price_notes.created_at'))
                                            ->orWhereColumn(
                                                'newer_notes.created_at',
                                                '=',
                                                'price_notes.created_at'))
                                        ->whereColumn('newer_notes.id',
                                            '>', 'price_notes.id');
                                });
                        });
                })
                ->with('creator')->get() as $note) {
                $latestNotes[$note->product_id] = [
                    'id' => $note->id,
                    'note' => \App\Support\ContactGuard::maskText($note->note),
                    'mine' => (int) $note->created_by === (int) Auth::id(),
                    // V115: row te date/author na thakle mash
                    // purono note ajker price mone hoto.
                    'when' => $note->created_at?->diffForHumans(),
                    'by' => $note->creator?->name,
                ];
            }
            // V117: banner inactive/removed product er note eo
            // "New price note" hoye 7 din thakto.
            // V118: banner latest-20 list theke asto — 20 ta
            // inactive/future note ele active notun note
            // banner theke hariye jeto. Alada query: active
            // product, sesh 7 din, future na.
            $newest = PriceNote::query()
                ->whereHas('product', fn ($p) => $p->where('is_active', true))
                ->where('created_at', '>=', now()->subDays(7))
                ->where('created_at', '<=', now())
                ->with('product')
                ->latest()->orderByDesc('id')->first();
            if ($newest) {
                $this->newPriceNote = [
                    // V121: banner eo legacy product name masked.
                    'product' => \App\Support\ContactGuard::mask(
                        $newest->product?->name ?? 'Product'),
                    'note' => \App\Support\ContactGuard::maskText($newest->note),
                    'when' => $newest->created_at->diffForHumans(),
                ];
            }
        }

        // V112: price-note select list er 100 cap theke asto —
        // 101 number product e note deyai jeto na. Select e
        // sob active product (sudhu id+name).
        $this->productOptions = Product::query()->active()->ordered()
            ->get(['id', 'name'])
            ->map(function (Product $product) {
                // V121: select eo legacy product name masked.
                // V122: sob masked "Hidden" ek rokom — id dao,
                // na hole vul product e price note porto.
                $name = \App\Support\ContactGuard::mask($product->name);

                return [
                    'id' => $product->id,
                    'name' => $name === 'Hidden' ? 'Hidden #'.$product->id : $name,
                ];
            })->all();
        // V124: ek-i namer duita product select e alada
        // bojha jeto na — price note vul product e porto.
        $optionNameCounts = array_count_values(
            array_column($this->productOptions, 'name'));
        foreach ($this->productOptions as $i => $option) {
            if (($optionNameCounts[$option['name']] ?? 0) > 1) {
                $this->productOptions[$i]['name'] =
                    $option['name'].' #'.$option['id'];
            }
        }

        // V109: limit(100) chupchap katto — total blade e bole dao.
        $this->productsTotal = Product::query()->active()->count();
        $this->products = Product::query()->active()->ordered()
            ->with('category')->limit($this->showAllProducts ? 300 : 100)->get()
            ->map(fn (Product $product) => [
                'id' => $product->id,
                // V121: legacy product/category name e
                // contact thakle snapshot e raw jeto.
                'name' => ($maskedName = \App\Support\ContactGuard::mask($product->name)) === 'Hidden'
                    ? 'Hidden #'.$product->id : $maskedName,
                'category' => \App\Support\ContactGuard::mask(
                    $product->category?->name),
                // No price field exists: honest label, never invented.
                'price_label' => 'Price on request',
                // V120: legacy stock value form value te raw
                // beriye jeto — shipment er moto token pathao,
                // label masked.
                'stock_status' => \App\Support\ContactGuard::statusToken(
                    $hasStock ? ($product->stock_status ?: 'unknown') : 'unknown',
                    Product::STOCK_STATUSES),
                'stock_known' => ! $hasStock
                    || in_array($product->stock_status ?: 'unknown',
                        Product::STOCK_STATUSES, true),
                'stock_label' => \App\Support\ContactGuard::mask(
                    ucwords(str_replace('_', ' ',
                        $hasStock ? ($product->stock_status ?: 'unknown') : 'unknown'))),
                'price_note' => $latestNotes[$product->id]['note'] ?? null,
                'price_note_when' => $latestNotes[$product->id]['when'] ?? null,
                'price_note_by' => $latestNotes[$product->id]['by'] ?? null,
                // V107: 20 ta notun note ele purono bhul note
                // list theke hariye delete unreachable hoto,
                // kintu product row te "latest" hoye thakto.
                // Row thekei delete (list er motoi permission).
                'price_note_id' => $latestNotes[$product->id]['id'] ?? null,
                'price_note_mine' => $latestNotes[$product->id]['mine'] ?? false,
                // V107/V120: stock stale-form guard er stamp.
                'updated_at' => \App\Support\StaleStamp::make(
                    $product, \App\Support\StaleStamp::STOCK),
            ])->all();
    }

    protected function loadShipments(): void
    {
        if (! Schema::hasTable('shipments')) {
            return;
        }
        // V98: purono delivered shipment 50 ta hole notun active
        // shipment list theke hariye jeto. Active age, delivered pore.
        // V109: limit(50) er baire koto ache blade bole dey.
        // V129: future shipment Sales list/total e asto
        // (BD/Quality te guard chilo, Sales e na).
        $notFuture = fn ($q) => $q->where(fn ($w) => $w
            ->whereNull('created_at')->orWhere('created_at', '<=', now()));
        $this->shipmentsTotal = Shipment::query()->tap($notFuture)->count();
        // V116: arrival-only rows sank below every ETA row.
        // Sort by whichever date exists, no-date rows last.
        $dateExpr = Schema::hasColumn('shipments', 'arrival_date')
            ? 'COALESCE(eta, arrival_date)' : 'eta';
        $this->shipments = Shipment::query()->tap($notFuture)
            ->orderByRaw("CASE WHEN LOWER(TRIM(status)) = 'delivered' THEN 1 ELSE 0 END")
            ->orderByRaw($dateExpr.' is null')
            // V117: delivered block e purono age chilo —
            // cap e notun delivered lukiye jeto. Delivered
            // notun age, baki ETA age.
            ->orderByRaw("CASE WHEN LOWER(TRIM(status)) = 'delivered' THEN ".$dateExpr.' END desc')
            ->orderByRaw("CASE WHEN LOWER(TRIM(status)) <> 'delivered' THEN ".$dateExpr.' END asc')
            ->orderBy('id')
            ->limit($this->showAllShipments ? 200 : 50)->get()
            ->map(fn (Shipment $shipment) => [
                'id' => $shipment->id,
                // V103: BD-field shipment (product_name/destination/
                // arrival_date) Sales e faka dekhato.
                // V120: legacy product/country te contact
                // thakle raw beriye jeto.
                'product' => \App\Support\ContactGuard::mask(
                    $shipment->product ?: $shipment->product_name),
                'country' => \App\Support\ContactGuard::mask(
                    $shipment->country ?: $shipment->destination),
                // V119: legacy status label/value raw beriye jeto.
                'status' => \App\Support\ContactGuard::mask($shipment->statusLabel()),
                'status_raw' => \App\Support\ContactGuard::statusToken(
                    $shipment->status, Shipment::STATUSES),
                // V106: eta_raw e arrival_date boshto — ETA clear
                // kora jeto na, status-only save e arrival chupchap
                // eta te copy hoye stale thakto. Arrival alada label.
                'eta' => $shipment->eta?->format('d M Y'),
                'eta_raw' => $shipment->eta?->format('Y-m-d'),
                'arrival' => $shipment->arrival_date?->format('d M Y'),
                'note' => \App\Support\ContactGuard::maskText($shipment->note),
                // V107/V120: shipment stale-form guard er stamp.
                'updated_at' => \App\Support\StaleStamp::make(
                    $shipment, \App\Support\StaleStamp::SHIPMENT),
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
            $closed = (clone $mine)->whereRaw("LOWER(TRIM(status)) = 'closed'")
                ->where($closedColumn, '>=',
                    $today->copy()->startOfMonth()->utc())
                // V117: future closed_at ei month er target baraito.
                ->where($closedColumn, '<=', now())
                // V124: future created_at quote list e nai,
                // kintu closed hole target count e asto.
                // V128: created_at null legacy quote close
                // korleo credit count hoto na (NULL <= now false).
                ->where(fn ($w) => $w->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()))
                ->count();
            // V121: future created_at quoted o count e asto.
            $quoted = (clone $mine)->whereRaw("LOWER(TRIM(status)) = 'quoted'")
                ->where(fn ($w) => $w->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()))->count();
        }

        $this->target = [
            // V120: form er month — month bodle gele purono
            // form notun month e target bosiye dito.
            'month' => $month,
            'month_label' => $today->format('F Y'),
            'target_quotes' => $targetQuotes,
            'closed' => $closed,
            'quoted' => $quoted,
            'percent' => $targetQuotes > 0
                ? min(100, (int) round($closed * 100 / $targetQuotes)) : 0,
            // V117: 15/10 closed eo text e 100% — over-target
            // lukiye thakto. Text uncapped, bar capped.
            'percent_text' => $targetQuotes > 0
                ? (int) round($closed * 100 / $targetQuotes) : 0,
        ];
    }

    protected function loadWeekly($user): void
    {
        // V117: rolling 7x24h te 8th din er ongsho + future
        // row o "last 7 days" e dhukto. Dhaka calendar
        // window [aj-6 din, ekhon] sob metric e.
        $since = now('Asia/Dhaka')->subDays(6)->startOfDay()->utc();
        $until = now();
        $weekly = [
            'tasks_done' => 0, 'tasks_submitted' => 0,
            'quotes_new' => 0, 'quotes_closed' => 0,
            'attendance_days' => 0, 'updates' => 0,
        ];

        if (Schema::hasTable('tasks')) {
            $mine = Task::query()->where('assigned_to', $user->id);
            $weekly['tasks_done'] = (clone $mine)
                // V131: legacy 'Approved' done count e asto na.
                ->whereRaw("LOWER(TRIM(status)) = 'approved'")
                ->whereBetween('completed_at', [$since, $until])->count();
            $weekly['tasks_submitted'] = (clone $mine)
                ->whereBetween('submitted_at', [$since, $until])->count();
        }
        if (Schema::hasTable('quote_requests')
            && Schema::hasColumn('quote_requests', 'assigned_to')) {
            $mine = QuoteRequest::query()->where('assigned_to', $user->id);
            $weekly['quotes_new'] = (clone $mine)
                ->whereBetween('created_at', [$since, $until])->count();
            $weekly['quotes_closed'] = (clone $mine)
                ->whereRaw("LOWER(TRIM(status)) = 'closed'")
                // V124: future created_at closed quote o
                // weekly count e asto (target er motoi).
                // V128: null created_at close credit o thakbe.
                ->where(fn ($w) => $w->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()))
                ->whereBetween(Schema::hasColumn('quote_requests', 'closed_at')
                    ? 'closed_at' : 'updated_at', [$since, $until])->count();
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
                // V129: status-blind count — absent/leave
                // correction check-in thakleo present hoto,
                // check-in chara present count hoto na.
                ->whereRaw("LOWER(TRIM(status)) IN ('present','late','half_day')")
                ->count();
        }
        if (Schema::hasTable('daily_updates')) {
            $weekly['updates'] = DailyUpdate::query()
                ->where('user_id', $user->id)
                ->whereBetween('submitted_at', [$since, $until])->count();
        }

        $this->weekly = $weekly;
    }

    protected function loadCalendar($user, $today): void
    {
        if (! Schema::hasTable('tasks')) {
            return;
        }
        // V110: 100 cap silent chilo.
        $this->calendarTotal = Task::query()->where('assigned_to', $user->id)
            ->whereRaw("LOWER(TRIM(status)) NOT IN ('approved','cancelled')")->count();
        // V114: actionable age — 100 waiting task cap kheye
        // kal due actionable task lukiye dito.
        $tasks = Task::query()->where('assigned_to', $user->id)
            ->whereRaw("LOWER(TRIM(status)) NOT IN ('approved','cancelled')")
            ->orderByRaw("CASE WHEN LOWER(TRIM(status)) IN ('submitted','qa_review') THEN 1 ELSE 0 END")
            ->orderByRaw('due_at is null')->orderBy('due_at')
            ->limit($this->showAllCalendar ? 300 : 100)->get();
        $this->calendarShown = $tasks->count();

        $groups = [];
        foreach ($tasks as $task) {
            // V103: due_at UTC stored; grouping/label Dhaka te.
            $dueDhaka = $task->due_at?->copy()->setTimezone('Asia/Dhaka');
            // V115: waiting + no deadline "No deadline" e jeto,
            // review wait bujha jeto na. Waiting age.
            if (in_array(strtolower(trim((string) $task->status)),
                ['submitted', 'qa_review'], true)) {
                // V111: waiting task Overdue dekhaito, kintu
                // user er kichu korar nai; Home count er sathe
                // milto na.
                $label = 'Waiting for review';
            } elseif (! $dueDhaka) {
                $label = 'No deadline';
            } elseif ($dueDhaka->lt(now('Asia/Dhaka'))) {
                // V116: due earlier today is already late (Home
                // says Late); "Today" only for later today.
                $label = 'Overdue';
            } elseif ($dueDhaka->isSameDay($today)) {
                $label = 'Today';
            } elseif ($dueDhaka->isSameDay($today->copy()->addDay())) {
                $label = 'Tomorrow';
            } else {
                $label = $dueDhaka->format('D d M Y'); // V115 year shoho
            }
            $groups[$label][] = [
                'title' => $task->title,
                // V121: legacy task status label e contact
                // thakle snapshot e raw jeto.
                'status' => \App\Support\ContactGuard::mask(
                    $task->statusLabel()),
                'due' => $dueDhaka?->format('d M Y, h:i A'),
            ];
        }
        // V112: due order e group banto — purono waiting task
        // "Waiting" group ke Overdue er upore bosiye dito,
        // late kaj niche lukiye thakto. Actionable age.
        $ordered = [];
        $tail = [];
        foreach (['Overdue', 'Today', 'Tomorrow'] as $label) {
            if (isset($groups[$label])) {
                $ordered[$label] = $groups[$label];
                unset($groups[$label]);
            }
        }
        foreach (['Waiting for review', 'No deadline'] as $label) {
            if (isset($groups[$label])) {
                $tail[$label] = $groups[$label];
                unset($groups[$label]);
            }
        }
        $this->calendar = $ordered + $groups + $tail;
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
        $approved = (clone $mine)
            ->whereRaw("LOWER(TRIM(status)) = 'approved'");
        // V118: future completed_at done count baraito.
        // Total e completed_at faka legacy row thakbe.
        $score['done_total'] = (clone $approved)
            ->where(fn ($q) => $q->whereNull('completed_at')
                ->orWhere('completed_at', '<=', now()))
            ->count();
        $score['done_month'] = (clone $approved)
            ->where('completed_at', '>=',
                $today->copy()->startOfMonth()->utc())
            ->where('completed_at', '<=', now())
            ->count();
        $score['waiting'] = (clone $mine)
            ->whereRaw("LOWER(TRIM(status)) IN ('submitted','qa_review')")->count();

        // V119: future completed_at on-time hisabeo dhukto.
        $withDue = (clone $approved)->whereNotNull('due_at')
            ->whereNotNull('completed_at')
            ->where('completed_at', '<=', now());
        $dueTotal = (clone $withDue)->count();
        if ($dueTotal > 0) {
            $onTime = (clone $withDue)
                ->whereColumn('completed_at', '<=', 'due_at')->count();
            $score['on_time_label'] = $onTime.'/'.$dueTotal
                .' ('.(int) round($onTime * 100 / $dueTotal).'%)';
        }

        if (Schema::hasTable('qa_reviews')) {
            // V110: V109 assignee snapshot OM stats e chilo,
            // Sales scorecard e chilo na — rework reassign hole
            // score onno joner scorecard e chole jeto.
            $average = QaReview::query()
                ->when(Schema::hasColumn('qa_reviews', 'assignee_id'),
                    fn ($q) => $q->where(fn ($w) => $w
                        ->where('assignee_id', $user->id)
                        ->orWhere(fn ($legacy) => $legacy
                            ->whereNull('assignee_id')
                            ->whereHas('task', fn ($t) => $t->where('assigned_to', $user->id)))),
                    fn ($q) => $q->whereHas('task', fn ($t) => $t->where('assigned_to', $user->id)))
                // V121: future review ar legacy 0/9 score
                // average ulta-palta korto. Sudhu ekhon porjonto,
                // score 1..5.
                // V130: created_at null legacy review average
                // theke hariye jeto (NULL <= now false).
                ->where(fn ($w) => $w->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()))
                ->whereBetween('score', [1, 5])->avg('score');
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
            ->orderBy('remind_on')->orderBy('id')
            ->limit($this->showAllGreetings ? 300 : 100)->get();
        $past = GreetingReminder::query()->where('user_id', $user->id)
            ->where('remind_on', '<', $today->toDateString())
            ->orderByDesc('remind_on')->orderByDesc('id')
            ->limit($this->showAllGreetings ? 100 : 20)->get();
        $rows = $upcoming->concat($past)
            ->map(fn (GreetingReminder $reminder) => [
                'id' => $reminder->id,
                'name' => $reminder->name,
                // V121: legacy greeting type e contact
                // thakle snapshot e raw jeto.
                'type' => \App\Support\ContactGuard::mask(
                    ucwords(str_replace('_', ' ', (string) $reminder->type))),
                'date' => $reminder->remind_on->format('d M Y'),
                'note' => $reminder->note,
                // V97: past reminder "Due soon" na.
                // V108: date-string compare — thik 30 din porer
                // reminder instant compare e bad porto.
                'due_soon' => $reminder->remind_on->toDateString() >= $today->toDateString()
                    && $reminder->remind_on->toDateString() <= $today->copy()->addDays(30)->toDateString(),
            ])->all();

        // V110: upcoming 100 / past 20 cap silent chilo.
        $this->greetingsTotal = GreetingReminder::query()
            ->where('user_id', $user->id)->count();
        $this->greetings = $rows;
        // V116: Due soon from its own query — a due reminder
        // beyond the loaded list cap was missed.
        // V119: due-soon list cap chara chilo — shoto reminder
        // page bhore dito. 20 + total.
        $dueQuery = GreetingReminder::query()
            ->where('user_id', $user->id)
            ->where('remind_on', '>=', $today->toDateString())
            ->where('remind_on', '<=',
                $today->copy()->addDays(30)->toDateString());
        $this->dueGreetingsTotal = (clone $dueQuery)->count();
        $this->dueGreetings = $dueQuery
            ->orderBy('remind_on')->orderBy('id')->limit(20)->get()
            ->map(fn (GreetingReminder $reminder) => [
                'id' => $reminder->id,
                'name' => $reminder->name,
                'date' => $reminder->remind_on->format('d M Y'),
            ])->all();
    }
}
