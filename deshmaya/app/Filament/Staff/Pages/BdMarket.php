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
use App\Support\QueryParam;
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

    /**
     * V97: buyer country/product field e email/phone likhle BD
     * page + CSV te beriye jeto (company/email field hidden
     * thakleo). Contact moto hole "Hidden" dekhabe.
     */
    private function maskContact(?string $value): ?string
    {
        // V100: shared guard with the write side, so display
        // mask and save check can never drift apart again.
        return \App\Support\ContactGuard::mask($value);
    }

    /** Long note text: hide only the contact part. */
    private function maskText(?string $value): ?string
    {
        return \App\Support\ContactGuard::maskText($value);
    }

    public function mount(): void
    {
        $user = Auth::user();
        $days = QueryParam::int(request()->query('days'), 90);
        $this->days = in_array($days, [7, 30, 90], true) ? $days : 90;
        // V97: Dhaka date — UTC te maser prothom 6 ghonta ager
        // month default asto.
        $this->thisMonth = now('Asia/Dhaka')->format('Y-m');

        // Custom date range (92) overrides the day chips when valid.
        $from = QueryParam::string(request()->query('from'));
        $to = QueryParam::string(request()->query('to'));
        // checkdate, not createFromFormat: 2026-02-31 must be
        // rejected, not silently rolled over to 3 March.
        $validDate = fn (string $d) => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
        if ($validDate($from) && $validDate($to) && $from <= $to) {
            $this->from = $from;
            $this->to = $to;
        }
        // V99: custom range Dhaka din hishebe; age UTC din chilo,
        // sokal 6 ghontar enquiry bhul dine porto.
        $since = $this->from !== '' ? Carbon::parse($this->from, 'Asia/Dhaka')->startOfDay()->utc() : now()->subDays($this->days);
        $until = $this->to !== '' ? Carbon::parse($this->to, 'Asia/Dhaka')->endOfDay()->utc() : now();
        // V98: custom range e until endOfDay, tai inclusive din
        // diff+1; age prev window 1 din kom hoto, "vs before"
        // delta boro dekhato. Day chip e diff tai thik.
        $spanDays = max(1, (int) $since->diffInDays($until)
            + ($this->from !== '' ? 1 : 0));
        $prevSince = $since->copy()->subDays($spanDays);

        $source = QueryParam::string(request()->query('source'), 'all');
        $this->source = in_array($source, ['all', 'quote', 'contact'], true) ? $source : 'all';
        $buyerType = QueryParam::string(request()->query('buyer_type'));
        $this->buyerType = in_array($buyerType, BdPartner::TYPES, true) ? $buyerType : '';
        $this->country = mb_substr(trim(QueryParam::string(request()->query('country'))), 0, 80);

        $hasQuotes = Schema::hasTable('quote_requests');
        $hasAssign = $hasQuotes && Schema::hasColumn('quote_requests', 'assigned_to');
        $hasContacts = Schema::hasTable('contact_messages');

        // V100: cards filter follow korto na — UK filter koreo
        // global number dekhato. Graph/latest er motoi filter.
        $quoteStats = $hasQuotes && $this->source !== 'contact'
            ? QuoteRequest::query()
            ->when($this->country !== '', fn ($q) => $q->where('country', $this->country))
            ->when($this->buyerType !== '' && $hasAssign, fn ($q) => $q->where('buyer_type', $this->buyerType))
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
        $contacts = $hasContacts && $this->source !== 'quote'
            && $this->buyerType === ''
            ? ContactMessage::query()
                ->when($this->country !== '', fn ($q) => $q->where('country', $this->country))
                ->whereBetween('created_at', [$since, $until])->count() : 0;
        // V102: website messages filter er baire, fixed last
        // 30 din (visits er moto) — age source/buyer-type/
        // country filter e fake 0 dekhaito.
        $this->socialCount = $hasContacts ? ContactMessage::query()
            ->where('created_at', '>=', now('Asia/Dhaka')->subDays(29)
                ->startOfDay()->utc())->count() : 0;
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
            ->map(fn ($row) => ['label' => $this->maskContact($row->{$column}) ?: 'Unknown', 'value' => (int) $row->total])
            ->all();
        $this->byCountry = $group('country');
        $this->byProduct = $group('product_name');

        // Buyer types actually present on enquiries (90, real field only).
        // V102: purono row te contact-like buyer_type thakle
        // filter option e raw beriye jeto — mask kore dao.
        // V103: option shudhu valid TYPES — 'Hidden'/legacy value
        // select korle filter chupchap reset hoto (dead option).
        $this->buyerTypes = $hasAssign
            ? QuoteRequest::query()->whereIn('buyer_type', BdPartner::TYPES)
                ->distinct()->pluck('buyer_type')->values()->all()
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
                'country' => $this->maskContact($r->country),
                'product' => $this->maskContact($r->product_name),
                'status' => $r->status,
                'when' => $r->created_at?->diffForHumans(),
                'at' => $r->created_at,
                'assigned_to' => $hasAssign ? $r->assigned_to : null,
                'follow_up_at' => $hasAssign ? $r->follow_up_at?->toDateString() : null,
                // V102: latest row teo buyer_type raw chilo.
                'buyer_type' => $hasAssign ? $this->maskContact($r->buyer_type) : null,
                // V99: stale form lock er jonno render time stamp.
                'updated_at' => $r->updated_at?->toDateTimeString(),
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
                'country' => $this->maskContact($r->country),
                'product' => $this->maskContact($r->products ?: $r->subject),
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
            // V100: Dhaka week; age UTC Monday sokal 6ta theke
            // week suru hoto, prothom 6 ghontar quote bhul week e.
            $start = now('Asia/Dhaka')->startOfWeek()->subWeeks(7);
            $dates = QuoteRequest::query()
                ->where('created_at', '>=', $start->copy()->utc())
                ->pluck('created_at');
            for ($i = 0; $i < 8; $i++) {
                $weekStart = $start->copy()->addWeeks($i);
                $weekEnd = $weekStart->copy()->addWeek();
                $utcStart = $weekStart->copy()->utc();
                $utcEnd = $weekEnd->copy()->utc();
                $this->trend[] = [
                    'label' => $weekStart->format('d M'),
                    'value' => $dates->filter(
                        fn ($d) => $d >= $utcStart && $d < $utcEnd)->count(),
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
            ->map(fn ($r) => ['label' => $this->maskContact($r->country), 'value' => (int) $r->total])->all();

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
            // V101: latest 10 e purono in-transit hariye jeto
            // (Sales e V98 active-first hoise, BD te na).
            $this->shipments = Shipment::query()
                ->when(Schema::hasColumn('shipments', 'status'),
                    fn ($q) => $q->orderByRaw(
                        "CASE WHEN status = 'delivered' THEN 1 ELSE 0 END"))
                ->latest()->limit(10)->get($cols ?: ['id'])
                // V102: shipment product/origin/destination raw
                // chilo — contact-like text BD page e beriye jeto.
                ->map(fn (Shipment $s) => [
                    'product' => $this->maskContact($s->product_name ?? $s->product ?? null),
                    'origin' => $this->maskContact($s->origin ?? null),
                    'destination' => $this->maskContact($s->destination ?? $s->country ?? null),
                    'status' => $s->status ?? null,
                    'departure' => isset($s->departure_date) ? Carbon::parse($s->departure_date)->format('d M Y') : null,
                    'arrival' => isset($s->arrival_date) ? Carbon::parse($s->arrival_date)->format('d M Y') : (isset($s->eta) ? Carbon::parse($s->eta)->format('d M Y') : null),
                ])->all();
        }

        // Partners (42/43), notes by type (41/48/49/86/95-100), targets (44/94).
        if (Schema::hasTable('bd_partners')) {
            // V99: closed partner age ele active purono partner
            // 30 er baire hariye jeto, status/delete dead end.
            $this->partners = BdPartner::query()
                ->orderByRaw("CASE WHEN status = 'closed' THEN 1 ELSE 0 END")
                ->latest()->limit(50)->get()
                // V100: partner/note/calendar raw display hoto —
                // purono row te contact thakle sob BD dekhto.
                ->map(fn (BdPartner $p) => [
                    'id' => $p->id, 'name' => $this->maskText($p->name),
                    'country' => $this->maskContact($p->country),
                    'type' => $p->type, 'status' => $p->status,
                    'note' => $this->maskText($p->contact_note),
                    'mine' => $this->mine($p->created_by),
                ])->all();
        }
        if (Schema::hasTable('bd_notes')) {
            // V99: sob type mile latest 200 nile ek type er 200
            // note onno type (fair/sample) pura lukiye dito.
            foreach (BdNote::TYPES as $type => $label) {
                $this->notesByType[$type] = BdNote::query()
                    ->where('type', $type)->latest()->limit(10)->get()
                    ->map(fn (BdNote $n) => [
                        'id' => $n->id, 'title' => $this->maskText($n->title),
                        'body' => $this->maskText($n->body),
                        'country' => $this->maskContact($n->country),
                        'status' => $n->status,
                        'date' => $n->event_date?->format('d M Y'),
                        'mine' => $this->mine($n->created_by),
                    ])->values()->all();
            }
            // Calendar: upcoming dated notes (75).
            $this->calendar = BdNote::query()->whereNotNull('event_date')
                ->where('event_date', '>=', now('Asia/Dhaka')->toDateString())
                ->orderBy('event_date')->limit(10)->get()
                ->map(fn (BdNote $n) => [
                    'date' => $n->event_date->format('d M Y'),
                    'label' => $n->typeLabel().': '.$this->maskText($n->title),
                    'country' => $this->maskContact($n->country),
                ])->all();
        }
        if (Schema::hasTable('bd_targets')) {
            // V99: Dhaka month + cholti month er target age;
            // age ager month er row 20 slot kheye cholti month
            // er target lukiye dito.
            $this->targets = BdTarget::query()
                ->where('month', '>=', now('Asia/Dhaka')->subMonth()->format('Y-m'))
                ->orderByRaw('CASE WHEN month >= ? THEN 0 ELSE 1 END', [$this->thisMonth])
                ->orderBy('month')->orderBy('country')->limit(30)->get()
                ->map(function (BdTarget $t) use ($hasQuotes, $hasContacts) {
                    // V100: buyer free-text country ("united kingdom ",
                    // "UK" bad diye case/space) exact match e actual
                    // 0 dekhato; message enquiry o count hoto na.
                    $from = Carbon::createFromFormat('Y-m', $t->month, 'Asia/Dhaka')->startOfMonth()->utc();
                    $to = Carbon::createFromFormat('Y-m', $t->month, 'Asia/Dhaka')->endOfMonth()->utc();
                    $countryKey = mb_strtolower(preg_replace(
                        '/\s+/', ' ', trim($t->country)));
                    $actual = $hasQuotes ? QuoteRequest::query()
                        ->whereRaw('LOWER(TRIM(country)) = ?', [$countryKey])
                        ->whereBetween('created_at', [$from, $to])->count() : 0;
                    if ($hasContacts) {
                        $actual += ContactMessage::query()
                            ->whereRaw('LOWER(TRIM(country)) = ?', [$countryKey])
                            ->whereBetween('created_at', [$from, $to])->count();
                    }

                    return [
                        // V102: target country raw chilo, mask dao.
                        'id' => $t->id, 'country' => $this->maskContact($t->country), 'month' => $t->month,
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
                ->whereDate('follow_up_at', '<=', now('Asia/Dhaka')->addDays(7)->toDateString())
                ->where('status', '!=', 'closed')
                // V100: onek purono overdue 15 slot kheye kalke
                // due follow-up lukiye dito. Due-soon age,
                // tarpor overdue (notun overdue age).
                ->orderByRaw(
                    'CASE WHEN follow_up_at >= ? THEN 0 ELSE 1 END',
                    [now('Asia/Dhaka')->toDateString()])
                ->orderByRaw(
                    'CASE WHEN follow_up_at >= ? THEN follow_up_at END ASC',
                    [now('Asia/Dhaka')->toDateString()])
                ->orderByDesc('follow_up_at')->limit(15)->get()
                ->map(fn (QuoteRequest $r) => [
                    // V102: row thekei assign/clear kora jabe —
                    // id + stale stamp + current owner/date dao.
                    'id' => $r->id,
                    'updated_at' => $r->updated_at?->toDateTimeString(),
                    'assigned_to' => $r->assigned_to,
                    'follow_up_at' => $r->follow_up_at->toDateString(),
                    'product' => $this->maskContact($r->product_name),
                    'country' => $this->maskContact($r->country),
                    'status' => $r->status,
                    'date' => $r->follow_up_at->format('d M Y'),
                    // V97: due today mane overdue na (date cast
                    // midnight, isPast sokal thekei true hoto).
                    'overdue' => $r->follow_up_at->toDateString()
                        < now('Asia/Dhaka')->toDateString(),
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
        // V99: monthly/scorecard Dhaka month; age maser prothom
        // 6 ghonta ager month dekhaito.
        $monthStart = now('Asia/Dhaka')->startOfMonth()->utc();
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
            'month' => now('Asia/Dhaka')->format('F Y'),
            'quotes' => $countBetween(QuoteRequest::class, $monthStart, now()),
            'messages' => $countBetween(ContactMessage::class, $monthStart, now()),
            'partners' => $countBetween(BdPartner::class, $monthStart, now()),
            'notes' => $countBetween(BdNote::class, $monthStart, now()),
            // Top country/product follow active filters/range, else this month.
            'top_country' => $this->maskContact($topOf('country')),
            'top_product' => $this->maskContact($topOf('product_name')),
        ];

        // Website visits 7/30 days (84).
        if (Schema::hasTable('page_views')) {
            $this->visits = [
                'd7' => (int) PageView::where('viewed_on', '>=', now('Asia/Dhaka')->subDays(6)->toDateString())->sum('views'),
                'd30' => (int) PageView::where('viewed_on', '>=', now('Asia/Dhaka')->subDays(29)->toDateString())->sum('views'),
            ];
            $this->topPaths = PageView::query()
                ->where('viewed_on', '>=', now('Asia/Dhaka')->subDays(29)->toDateString())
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
                    'net' => \App\Support\Money::display($p->net),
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
                        // V101: updated_at diye count hoto — pore row
                        // update hole ager month er done kaj ei
                        // month e count hoto. completed_at asol.
                        ->where(fn ($q) => $q->where('completed_at', '>=', $monthStart)
                            ->orWhere(fn ($q2) => $q2->whereNull('completed_at')
                                ->where('updated_at', '>=', $monthStart)))
                        ->count() : 0],
            ];
        }

        // People for assign/task selects (no contact details).
        // V97: role-less user select e asto, server sobsomoy
        // reject korto. Staff/admin sudhu.
        $people = User::query()
            ->where(fn ($q) => $q->whereNotNull('role')->orWhere('is_admin', true))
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
