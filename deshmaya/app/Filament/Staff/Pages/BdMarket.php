<?php

namespace App\Filament\Staff\Pages;

use App\Enums\StaffRole;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\BdTarget;
use App\Models\ContactMessage;
use App\Models\PageView;
use App\Models\Payslip;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/**
 * Business Development market workspace.
 * Real enquiries only. Company name and contact details stay hidden
 * here (safe default) — Sales owns buyer contact and replies.
 */
class BdMarket extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static ?string $navigationLabel = 'Market';

    protected static ?string $title = 'Market';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'market';

    protected string $view = 'filament.staff.pages.bd-market';

    public array $cards = [];

    public array $byCountry = [];

    public array $byProduct = [];

    public array $latest = [];

    public array $csvRows = [];

    public int $days = 90;

    public string $country = '';

    public string $from = '';

    public string $to = '';

    public string $source = 'all';

    public string $buyerType = '';

    public array $buyerTypes = [];

    public array $trend = [];

    public array $newMarkets = [];

    public array $productGap = [];

    public array $season = [];

    public array $certifications = [];

    public array $shipments = [];

    public bool $shipmentsReady = false;

    public array $partners = [];

    public array $notesByType = [];

    public array $targets = [];

    public array $followUps = [];

    public array $weekly = [];

    public array $monthly = [];

    public array $payslips = [];

    public array $scorecard = [];

    public array $calendar = [];

    public array $visits = [];

    public array $topPaths = [];

    public int $socialCount = 0;

    public array $salesUsers = [];

    public array $people = [];

    public array $noteTypes = BdNote::TYPES;

    public array $noteStatuses = BdNote::STATUSES;

    public array $partnerTypes = BdPartner::TYPES;

    public array $partnerStatuses = BdPartner::STATUSES;

    public string $thisMonth = '';

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return (bool) $user && ($user->is_admin
            || $user->role === StaffRole::BusinessDevelopment
            || $user->role === StaffRole::OperationManager);
    }

    private function mine(?int $createdBy): bool
    {
        $user = Auth::user();

        return (bool) $user && ($user->is_admin
            || $user->role === StaffRole::OperationManager
            || $createdBy === $user->id);
    }

    public function mount(): void
    {
        $user = Auth::user();
        $days = (int) request()->query('days', 90);
        $this->days = in_array($days, [7, 30, 90], true) ? $days : 90;
        $this->thisMonth = now()->format('Y-m');

        // Custom date range (92) overrides the day chips when valid.
        $from = (string) request()->query('from', '');
        $to = (string) request()->query('to', '');
        $validDate = fn (string $d) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)
            && Carbon::createFromFormat('Y-m-d', $d) !== false;
        if ($validDate($from) && $validDate($to) && $from <= $to) {
            $this->from = $from;
            $this->to = $to;
        }
        $since = $this->from !== '' ? Carbon::parse($this->from)->startOfDay() : now()->subDays($this->days);
        $until = $this->to !== '' ? Carbon::parse($this->to)->endOfDay() : now();
        $spanDays = max(1, (int) $since->diffInDays($until));
        $prevSince = $since->copy()->subDays($spanDays);

        $this->source = in_array(request()->query('source'), ['all', 'quote', 'contact'], true)
            ? (string) request()->query('source') : 'all';
        $this->buyerType = in_array(request()->query('buyer_type'), BdPartner::TYPES, true)
            ? (string) request()->query('buyer_type') : '';
        $this->country = mb_substr(trim((string) request()->query('country', '')), 0, 80);

        $hasQuotes = Schema::hasTable('quote_requests');
        $hasAssign = $hasQuotes && Schema::hasColumn('quote_requests', 'assigned_to');
        $hasContacts = Schema::hasTable('contact_messages');

        $quoteStats = $hasQuotes ? QuoteRequest::query()
            ->where('created_at', '>=', $prevSince)->where('created_at', '<=', $until)
            ->selectRaw(
                'SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) as current_total, '
                .'SUM(CASE WHEN created_at >= ? AND status = ? THEN 1 ELSE 0 END) as new_total, '
                .'SUM(CASE WHEN created_at >= ? AND status IN (?, ?) THEN 1 ELSE 0 END) as won_total, '
                .'SUM(CASE WHEN created_at < ? THEN 1 ELSE 0 END) as prev_total',
                [$since, $since, 'new', $since, 'quoted', 'closed', $since]
            )->first() : null;
        $quoteCount = (int) ($quoteStats->current_total ?? 0);
        $newCount = (int) ($quoteStats->new_total ?? 0);
        $contacts = $hasContacts
            ? ContactMessage::whereBetween('created_at', [$since, $until])->count() : 0;
        $this->socialCount = $contacts;
        $wonCount = (int) ($quoteStats->won_total ?? 0);
        $conversion = $quoteCount > 0 ? (int) round($wonCount * 100 / $quoteCount) : 0;
        $delta = $quoteCount - (int) ($quoteStats->prev_total ?? 0);

        $rangeLabel = $this->from !== '' ? $this->from.' to '.$this->to : $this->days.'d';
        $this->cards = [
            ['label' => 'Quotes '.$rangeLabel, 'value' => $quoteCount],
            ['label' => 'New', 'value' => $newCount],
            ['label' => 'Messages', 'value' => $contacts],
            ['label' => 'Products', 'value' => Schema::hasTable('products')
                ? Product::where('is_active', true)->count() : 0],
            ['label' => 'Quoted/closed', 'value' => $conversion.'%'],
            ['label' => 'vs before', 'value' => ($delta > 0 ? '+' : '').$delta],
        ];

        // Country/product graphs follow the same filters as latest (90/91).
        $group = fn (string $column) => ! $hasQuotes || $this->source === 'contact' ? [] : QuoteRequest::query()
            ->whereBetween('created_at', [$since, $until])
            ->when($this->country !== '', fn ($q) => $q->where('country', $this->country))
            ->when($this->buyerType !== '' && $hasAssign, fn ($q) => $q->where('buyer_type', $this->buyerType))
            ->select($column)->selectRaw('COUNT(*) as total')
            ->groupBy($column)->orderByDesc('total')->limit(10)->get()
            ->map(fn ($row) => ['label' => $row->{$column} ?: 'Unknown', 'value' => (int) $row->total])
            ->all();
        $this->byCountry = $group('country');
        $this->byProduct = $group('product_name');

        // Buyer types actually present on enquiries (90, real field only).
        $this->buyerTypes = $hasAssign
            ? QuoteRequest::query()->whereNotNull('buyer_type')->where('buyer_type', '!=', '')
                ->distinct()->pluck('buyer_type')->all()
            : [];

        // Latest enquiries merged by source (91). No company/contact (81).
        $rows = collect();
        if ($hasQuotes && $this->source !== 'contact') {
            $q = QuoteRequest::query()->whereBetween('created_at', [$since, $until]);
            if ($this->country !== '') {
                $q->where('country', $this->country);
            }
            if ($this->buyerType !== '' && $hasAssign) {
                $q->where('buyer_type', $this->buyerType);
            }
            $rows = $rows->concat($q->latest()->limit(15)->get()->map(fn (QuoteRequest $r) => [
                'id' => $r->id,
                'source' => 'Quote',
                'country' => $r->country,
                'product' => $r->product_name,
                'status' => $r->status,
                'when' => $r->created_at?->diffForHumans(),
                'at' => $r->created_at,
                'assigned_to' => $hasAssign ? $r->assigned_to : null,
                'follow_up_at' => $hasAssign ? $r->follow_up_at?->toDateString() : null,
                'buyer_type' => $hasAssign ? $r->buyer_type : null,
            ]));
        }
        if ($hasContacts && $this->source !== 'quote' && $this->buyerType === '') {
            $c = ContactMessage::query()->whereBetween('created_at', [$since, $until]);
            if ($this->country !== '') {
                $c->where('country', $this->country);
            }
            $rows = $rows->concat($c->latest()->limit(15)->get()->map(fn (ContactMessage $r) => [
                'id' => null,
                'source' => 'Message',
                'country' => $r->country,
                'product' => $r->products ?: $r->subject,
                'status' => $r->status,
                'when' => $r->created_at?->diffForHumans(),
                'at' => $r->created_at,
                'assigned_to' => null,
                'follow_up_at' => null,
                'buyer_type' => null,
            ]));
        }
        $this->latest = $rows->sortByDesc('at')->take(15)
            ->map(fn ($r) => collect($r)->except('at')->all())->values()->all();
        $this->csvRows = collect($this->latest)
            ->map(fn ($r) => [$r['source'], $r['country'], $r['product'], $r['status']])->all();

        // Demand trend: real quote count per week, last 8 weeks (45).
        $this->trend = [];
        if ($hasQuotes) {
            $start = now()->startOfWeek()->subWeeks(7);
            $dates = QuoteRequest::query()->where('created_at', '>=', $start)
                ->pluck('created_at');
            for ($i = 0; $i < 8; $i++) {
                $weekStart = $start->copy()->addWeeks($i);
                $weekEnd = $weekStart->copy()->addWeek();
                $this->trend[] = [
                    'label' => $weekStart->format('d M'),
                    'value' => $dates->filter(fn ($d) => $d >= $weekStart && $d < $weekEnd)->count(),
                ];
            }
        }

        // New market suggestion: enquiry ache, closed nai (47).
        $this->newMarkets = ! $hasQuotes ? [] : QuoteRequest::query()
            ->whereNotNull('country')->where('country', '!=', '')
            ->select('country')->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN status = 'closed' THEN 1 ELSE 0 END) as closed_total")
            ->groupBy('country')->having('closed_total', '=', 0)
            ->orderByDesc('total')->limit(8)->get()
            ->map(fn ($r) => ['label' => $r->country, 'value' => (int) $r->total])->all();

        // Product gap + season calendar (83, 87).
        if (Schema::hasTable('products')) {
            $asked = $hasQuotes ? QuoteRequest::query()
                ->whereBetween('created_at', [$since, $until])
                ->whereNotNull('product_name')->distinct()->pluck('product_name')
                ->map(fn ($n) => mb_strtolower(trim((string) $n)))->all() : [];
            $products = Product::query()->where('is_active', true)->orderBy('name')
                ->get(['id', 'name', 'season_months']);
            $this->productGap = $products
                ->reject(fn (Product $p) => in_array(mb_strtolower(trim($p->name)), $asked, true))
                ->take(10)->map(fn (Product $p) => $p->name)->values()->all();
            $monthNames = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
            $this->season = $products->map(fn (Product $p) => [
                'name' => $p->name,
                'months' => filled($p->season_months)
                    ? collect($p->season_months)->map(fn ($m) => $monthNames[(int) $m] ?? null)
                        ->filter()->implode(', ')
                    : '',
            ])->all();
        }

        // Certification names only — no claim, verify with OM (88).
        $this->certifications = [
            'Export Registration, EPB',
            'Jute Trade License',
            'Food Grain Trade Licence',
            'BFVAPEA Membership',
            'Horticulture Export Registration',
            'DCCI Membership',
        ];

        // Shipment route view, read-only + guarded (89).
        $this->shipmentsReady = Schema::hasTable('shipments');
        if ($this->shipmentsReady) {
            $cols = collect(['product_name', 'product', 'origin', 'destination', 'country', 'status', 'departure_date', 'arrival_date', 'eta'])
                ->filter(fn ($c) => Schema::hasColumn('shipments', $c))->all();
            $this->shipments = Shipment::query()->latest()->limit(10)->get($cols ?: ['id'])
                ->map(fn (Shipment $s) => [
                    'product' => $s->product_name ?? $s->product ?? null,
                    'origin' => $s->origin ?? null,
                    'destination' => $s->destination ?? $s->country ?? null,
                    'status' => $s->status ?? null,
                    'departure' => isset($s->departure_date) ? Carbon::parse($s->departure_date)->format('d M Y') : null,
                    'arrival' => isset($s->arrival_date) ? Carbon::parse($s->arrival_date)->format('d M Y') : (isset($s->eta) ? Carbon::parse($s->eta)->format('d M Y') : null),
                ])->all();
        }

        // Partners (42/43), notes by type (41/48/49/86/95-100), targets (44/94).
        if (Schema::hasTable('bd_partners')) {
            $this->partners = BdPartner::query()->latest()->limit(30)->get()
                ->map(fn (BdPartner $p) => [
                    'id' => $p->id, 'name' => $p->name, 'country' => $p->country,
                    'type' => $p->type, 'status' => $p->status,
                    'note' => $p->contact_note, 'mine' => $this->mine($p->created_by),
                ])->all();
        }
        if (Schema::hasTable('bd_notes')) {
            $notes = BdNote::query()->latest()->limit(200)->get();
            foreach (BdNote::TYPES as $type => $label) {
                $this->notesByType[$type] = $notes->where('type', $type)->take(10)
                    ->map(fn (BdNote $n) => [
                        'id' => $n->id, 'title' => $n->title, 'body' => $n->body,
                        'country' => $n->country, 'status' => $n->status,
                        'date' => $n->event_date?->format('d M Y'),
                        'mine' => $this->mine($n->created_by),
                    ])->values()->all();
            }
            // Calendar: upcoming dated notes (75).
            $this->calendar = BdNote::query()->whereNotNull('event_date')
                ->where('event_date', '>=', now()->toDateString())
                ->orderBy('event_date')->limit(10)->get()
                ->map(fn (BdNote $n) => [
                    'date' => $n->event_date->format('d M Y'),
                    'label' => $n->typeLabel().': '.$n->title,
                    'country' => $n->country,
                ])->all();
        }
        if (Schema::hasTable('bd_targets')) {
            $this->targets = BdTarget::query()
                ->where('month', '>=', now()->subMonth()->format('Y-m'))
                ->orderBy('month')->orderBy('country')->limit(20)->get()
                ->map(function (BdTarget $t) use ($hasQuotes) {
                    $actual = $hasQuotes ? QuoteRequest::query()
                        ->where('country', $t->country)
                        ->whereBetween('created_at', [
                            Carbon::createFromFormat('Y-m', $t->month)->startOfMonth(),
                            Carbon::createFromFormat('Y-m', $t->month)->endOfMonth(),
                        ])->count() : 0;

                    return [
                        'id' => $t->id, 'country' => $t->country, 'month' => $t->month,
                        'target' => (int) $t->target_enquiries, 'actual' => $actual,
                        'percent' => $t->target_enquiries > 0
                            ? min(100, (int) round($actual * 100 / $t->target_enquiries)) : 0,
                        'mine' => $this->mine($t->created_by),
                    ];
                })->all();
        }

        // Follow-up due list: overdue + next 7 days (52).
        if ($hasAssign) {
            $names = User::query()->pluck('name', 'id');
            $this->followUps = QuoteRequest::query()
                ->whereNotNull('follow_up_at')
                ->where('follow_up_at', '<=', now()->addDays(7)->toDateString())
                ->where('status', '!=', 'closed')
                ->orderBy('follow_up_at')->limit(15)->get()
                ->map(fn (QuoteRequest $r) => [
                    'product' => $r->product_name, 'country' => $r->country,
                    'status' => $r->status,
                    'date' => $r->follow_up_at->format('d M Y'),
                    'overdue' => $r->follow_up_at->isPast(),
                    'assignee' => $r->assigned_to ? ($names[$r->assigned_to] ?? null) : null,
                ])->all();
        }

        // Weekly BD report (53) + monthly summary (54), real counts.
        $week = now()->subDays(7);
        $prevWeek = now()->subDays(14);
        $countBetween = fn ($model, $from, $to) => Schema::hasTable((new $model)->getTable())
            ? $model::whereBetween('created_at', [$from, $to])->count() : 0;
        $this->weekly = [
            ['label' => 'Quotes', 'now' => $countBetween(QuoteRequest::class, $week, now()),
                'before' => $countBetween(QuoteRequest::class, $prevWeek, $week)],
            ['label' => 'Messages', 'now' => $countBetween(ContactMessage::class, $week, now()),
                'before' => $countBetween(ContactMessage::class, $prevWeek, $week)],
            ['label' => 'New partners', 'now' => $countBetween(BdPartner::class, $week, now()),
                'before' => $countBetween(BdPartner::class, $prevWeek, $week)],
            ['label' => 'Notes added', 'now' => $countBetween(BdNote::class, $week, now()),
                'before' => $countBetween(BdNote::class, $prevWeek, $week)],
        ];
        $monthStart = now()->startOfMonth();
        $filterActive = $this->from !== '' || $this->source !== 'all'
            || $this->buyerType !== '' || $this->country !== '';
        $topOf = fn (string $column) => ! $hasQuotes || $this->source === 'contact' ? null
            : QuoteRequest::query()
                ->when($filterActive,
                    fn ($q) => $q->whereBetween('created_at', [$since, $until])
                        ->when($this->country !== '', fn ($q2) => $q2->where('country', $this->country))
                        ->when($this->buyerType !== '' && $hasAssign, fn ($q2) => $q2->where('buyer_type', $this->buyerType)),
                    fn ($q) => $q->where('created_at', '>=', $monthStart))
                ->select($column)->selectRaw('COUNT(*) as total')
                ->groupBy($column)->orderByDesc('total')->first()?->{$column};
        $this->monthly = [
            'month' => now()->format('F Y'),
            'quotes' => $countBetween(QuoteRequest::class, $monthStart, now()),
            'messages' => $countBetween(ContactMessage::class, $monthStart, now()),
            'partners' => $countBetween(BdPartner::class, $monthStart, now()),
            'notes' => $countBetween(BdNote::class, $monthStart, now()),
            // Top country/product follow active filters/range, else this month.
            'top_country' => $topOf('country'),
            'top_product' => $topOf('product_name'),
        ];

        // Website visits 7/30 days (84).
        if (Schema::hasTable('page_views')) {
            $this->visits = [
                'd7' => (int) PageView::where('viewed_on', '>=', now()->subDays(6)->toDateString())->sum('views'),
                'd30' => (int) PageView::where('viewed_on', '>=', now()->subDays(29)->toDateString())->sum('views'),
            ];
            $this->topPaths = PageView::query()
                ->where('viewed_on', '>=', now()->subDays(29)->toDateString())
                ->select('path')->selectRaw('SUM(views) as total')
                ->groupBy('path')->orderByDesc('total')->limit(5)->get()
                ->map(fn ($r) => ['label' => $r->path, 'value' => (int) $r->total])->all();
        }

        // Own payslip, approved/released only (61).
        if ($user && Schema::hasTable('payslips') && Schema::hasTable('payroll_runs')) {
            $this->payslips = Payslip::query()->with('run')
                ->where('user_id', $user->id)
                ->whereIn('status', ['approved', 'released'])
                ->latest()->limit(3)->get()
                ->map(fn (Payslip $p) => [
                    'month' => $p->run?->month,
                    'net' => number_format((float) $p->net, 2),
                    'status' => $p->status,
                ])->all();
        }

        // Own scorecard this month (76).
        if ($user) {
            $this->scorecard = [
                ['label' => 'My notes', 'value' => Schema::hasTable('bd_notes')
                    ? BdNote::where('created_by', $user->id)->where('created_at', '>=', $monthStart)->count() : 0],
                ['label' => 'My partners', 'value' => Schema::hasTable('bd_partners')
                    ? BdPartner::where('created_by', $user->id)->where('created_at', '>=', $monthStart)->count() : 0],
                ['label' => 'My open tasks', 'value' => Schema::hasTable('tasks')
                    ? Task::where('assigned_to', $user->id)->whereIn('status', Task::OPEN_STATUSES)->count() : 0],
                ['label' => 'My done tasks', 'value' => Schema::hasTable('tasks')
                    ? Task::where('assigned_to', $user->id)->where('status', 'approved')
                        ->where('updated_at', '>=', $monthStart)->count() : 0],
            ];
        }

        // People for assign/task selects (no contact details).
        $people = User::query()
            ->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', true))
            ->orderBy('name')->get(['id', 'name', 'role', 'is_admin']);
        $this->people = $people->map(fn (User $p) => [
            'id' => $p->id, 'name' => $p->name,
        ])->all();
        $this->salesUsers = $people
            ->filter(fn (User $p) => $p->is_admin
                || $p->role === StaffRole::SalesManager
                || $p->role === StaffRole::OperationManager)
            ->map(fn (User $p) => ['id' => $p->id, 'name' => $p->name])
            ->values()->all();
    }
}
