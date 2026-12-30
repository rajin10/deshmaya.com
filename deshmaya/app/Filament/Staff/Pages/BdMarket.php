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

    public int $byCountryTotal = 0;

    public array $byProduct = [];

    public int $byProductTotal = 0;

    public array $latest = [];

    public int $latestTotal = 0;

    public array $csvRows = [];

    public int $days = 90;

    public string $country = '';

    public string $countryLabel = '';

    public string $rangeNotice = '';

    public bool $rangeApplied = false;

    public string $from = '';

    public string $to = '';

    public string $source = 'all';

    public string $buyerType = '';

    public array $buyerTypes = [];

    public array $trend = [];

    public array $newMarkets = [];

    public int $newMarketsTotal = 0;

    public array $productGap = [];

    public int $productGapTotal = 0;

    public array $season = [];

    public array $certifications = [];

    public array $shipments = [];

    public bool $shipmentsReady = false;

    public int $shipmentsTotal = 0;

    public int $calendarTotal = 0;

    public array $partners = [];

    public int $partnersTotal = 0;

    public array $notesByType = [];

    public array $noteTotals = [];

    public array $targets = [];

    public int $targetsTotal = 0;

    public array $followUps = [];

    public int $followUpsTotal = 0;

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

        // V123: deactivated account purono session diye page
        // khulte parto — canAccessPanel er motoi is_active
        // false hole badha (null = active).
        return (bool) $user && $user->is_active !== false
            && ($user->is_admin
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

    /**
     * V112: "United Kingdom" / "united  kingdom" alada bar hoto,
     * count split, top bhul; closed variant thakleo new market
     * suggestion asto. Normalized key te merge, boro variant er
     * label thakbe.
     */
    private function mergeGrouped(array $rows): array
    {
        $merged = [];
        foreach ($rows as $row) {
            $label = $this->maskContact($row['label'] ?? null) ?: 'Unknown';
            $key = \App\Support\TextGuard::normKey($label);
            $merged[$key] ??= ['label' => $label, 'value' => 0,
                'closed' => 0, 'labelValue' => -1];
            $merged[$key]['value'] += (int) $row['value'];
            $merged[$key]['closed'] += (int) ($row['closed'] ?? 0);
            if ((int) $row['value'] > $merged[$key]['labelValue']) {
                $merged[$key]['label'] = $label;
                $merged[$key]['labelValue'] = (int) $row['value'];
            }
        }
        $merged = array_values($merged);
        usort($merged, fn ($a, $b) => $b['value'] <=> $a['value']
            ?: strcmp($a['label'], $b['label']));

        return array_map(fn ($r) => collect($r)
            ->except('labelValue')->all(), $merged);
    }

    public function mount(): void
    {
        $user = Auth::user();
        $days = QueryParam::int(request()->query('days'), 90);
        $this->days = in_array($days, [7, 30, 90], true) ? $days : 90;
        // V97: Dhaka date — UTC te maser prothom 6 ghonta ager
        // month default asto.
        $this->thisMonth = now('Asia/Dhaka')->format('Y-m');
        // V126: future-created row list/total e asto, actionable
        // o chilo (Quality page e V125 e bad chilo, BD te na).
        $notFuture = fn ($q) => $q->where(fn ($w) => $w
            ->whereNull('created_at')->orWhere('created_at', '<=', now()));

        // Custom date range (92) overrides the day chips when valid.
        $from = QueryParam::string(request()->query('from'));
        $to = QueryParam::string(request()->query('to'));
        // checkdate, not createFromFormat: 2026-02-31 must be
        // rejected, not silently rolled over to 3 March.
        $validDate = fn (string $d) => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
        // V111: range bound chilo na — 0001..9999 span e prev
        // window overflow, future to te future enquiry asto;
        // ek-side/reversed range chupchap 90d hoye jeto.
        if ($from !== '' || $to !== '') {
            $todayDhaka = now('Asia/Dhaka')->toDateString();
            $spanOk = $validDate($from) && $validDate($to) && $from <= $to
                && (int) substr($from, 0, 4) >= 2000
                && $to <= $todayDhaka
                && Carbon::parse($from)->diffInDays(Carbon::parse($to)) <= 366;
            // V115: invalid range e typed date muche jeto —
            // form e rekhe dao, sudhu apply koro na.
            $this->from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : '';
            $this->to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) ? $to : '';
            if ($spanOk) {
                $this->rangeApplied = true;
            } else {
                $this->rangeNotice = 'Date range not applied. Pick both dates, within 1 year, up to today.';
            }
        }
        // V99: custom range Dhaka din hishebe; age UTC din chilo,
        // sokal 6 ghontar enquiry bhul dine porto.
        $since = $this->rangeApplied ? Carbon::parse($this->from, 'Asia/Dhaka')->startOfDay()->utc() : now()->subDays($this->days);
        // V119: custom range aj porjonto holeo endOfDay future
        // timestamp (aj 23:00) dhuke jeto; ekhon now te cap.
        $until = $this->rangeApplied
            ? Carbon::parse($this->to, 'Asia/Dhaka')->endOfDay()->utc()->min(now())
            : now();
        // V98: custom range e until endOfDay, tai inclusive din
        // diff+1; age prev window 1 din kom hoto, "vs before"
        // delta boro dekhato. Day chip e diff tai thik.
        $spanDays = max(1, (int) $since->diffInDays($until)
            + ($this->rangeApplied ? 1 : 0));
        $prevSince = $since->copy()->subDays($spanDays);

        $source = QueryParam::string(request()->query('source'), 'all');
        $this->source = in_array($source, ['all', 'quote', 'contact'], true) ? $source : 'all';
        $buyerType = QueryParam::string(request()->query('buyer_type'));
        $this->buyerType = in_array($buyerType, BdPartner::TYPES, true) ? $buyerType : '';
        // V119: Message only + buyer type dile duita source-i
        // bad hoye puro page 0 dekhaito. Message e buyer type
        // nai — filter ta ignore koro (select eo All dekhabe).
        if ($this->source === 'contact') {
            $this->buyerType = '';
        }
        // V111: 80 te kata country link filter e 0 dekhato
        // (column 100); space collapse kore nao.
        $this->country = mb_substr(trim(preg_replace(
            '/[\s\p{Z}\p{Cf}]+/u', ' ',
            QueryParam::string(request()->query('country')))), 0, 100);
        // V111: URL e contact-like country raw dekhano jeto.
        $this->countryLabel = $this->country === '' ? ''
            : (string) $this->maskContact($this->country);

        $hasQuotes = Schema::hasTable('quote_requests');
        $hasAssign = $hasQuotes && Schema::hasColumn('quote_requests', 'assigned_to');
        $hasContacts = Schema::hasTable('contact_messages');
        // V111: "United  Kingdom" variant exact filter e porto
        // na. Normalized mile emon sob raw variant nao.
        $countryVariants = [$this->country];
        if ($this->country !== '') {
            $key = \App\Support\TextGuard::normKey($this->country);
            $variants = collect();
            if ($hasQuotes) $variants = $variants->concat(QuoteRequest::query()->distinct()->pluck('country'));
            if ($hasContacts) $variants = $variants->concat(ContactMessage::query()->distinct()->pluck('country'));
            $matched = $variants->filter(fn ($c) => \App\Support\TextGuard::normKey($c) === $key)->unique()->values()->all();
            if ($matched !== []) $countryVariants = $matched;
        }

        // V100: cards filter follow korto na — UK filter koreo
        // global number dekhato. Graph/latest er motoi filter.
        $quoteStats = $hasQuotes && $this->source !== 'contact'
            ? QuoteRequest::query()
            ->when($this->country !== '', fn ($q) => $q->whereIn('country', $countryVariants))
            ->when($this->buyerType !== '' && $hasAssign, fn ($q) => $q->where('buyer_type', $this->buyerType))
            ->where('created_at', '>=', $prevSince)->where('created_at', '<=', $until)
            ->selectRaw(
                'SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) as current_total, '
                // V130: legacy "New"/"Closed" card count e porto na.
                .'SUM(CASE WHEN created_at >= ? AND LOWER(TRIM(status)) = ? THEN 1 ELSE 0 END) as new_total, '
                .'SUM(CASE WHEN created_at >= ? AND LOWER(TRIM(status)) IN (?, ?) THEN 1 ELSE 0 END) as won_total, '
                .'SUM(CASE WHEN created_at < ? THEN 1 ELSE 0 END) as prev_total',
                [$since, $since, 'new', $since, 'quoted', 'closed', $since]
            )->first() : null;
        $quoteCount = (int) ($quoteStats->current_total ?? 0);
        $newCount = (int) ($quoteStats->new_total ?? 0);
        $contacts = $hasContacts && $this->source !== 'quote'
            && $this->buyerType === ''
            ? ContactMessage::query()
                ->when($this->country !== '', fn ($q) => $q->whereIn('country', $countryVariants))
                ->whereBetween('created_at', [$since, $until])->count() : 0;
        // V102: website messages filter er baire, fixed last
        // 30 din (visits er moto) — age source/buyer-type/
        // country filter e fake 0 dekhaito.
        // V112: future-dated message o 30d count e asto.
        $this->socialCount = $hasContacts ? ContactMessage::query()
            ->where('created_at', '>=', now('Asia/Dhaka')->subDays(29)
                ->startOfDay()->utc())
            ->where('created_at', '<=', now())->count() : 0;
        $wonCount = (int) ($quoteStats->won_total ?? 0);
        $conversion = $quoteCount > 0 ? (int) round($wonCount * 100 / $quoteCount) : 0;
        // V119: "vs before" sudhu quote chilo — Message only
        // filter e sobsomoy 0. Card er source onujayi message o.
        $prevContacts = $hasContacts && $this->source !== 'quote'
            && $this->buyerType === ''
            ? ContactMessage::query()
                ->when($this->country !== '', fn ($q) => $q->whereIn('country', $countryVariants))
                ->where('created_at', '>=', $prevSince)
                ->where('created_at', '<', $since)->count() : 0;
        $delta = ($quoteCount + $contacts)
            - ((int) ($quoteStats->prev_total ?? 0) + $prevContacts);

        $rangeLabel = $this->rangeApplied ? $this->from.' to '.$this->to : $this->days.'d';
        // V120: filter e bad pora source er card 0 dekhaito —
        // mone hoto sotti-i kichu nai. "Not in filter" + — dao.
        $quotesOut = $this->source === 'contact';
        $messagesOut = $this->source === 'quote' || $this->buyerType !== '';
        $this->cards = [
            ['label' => $quotesOut ? 'Quotes · not in filter' : 'Quotes '.$rangeLabel,
                'value' => $quotesOut ? '—' : $quoteCount],
            ['label' => $quotesOut ? 'New · not in filter' : 'New',
                'value' => $quotesOut ? '—' : $newCount],
            ['label' => $messagesOut ? 'Messages · not in filter' : 'Messages',
                'value' => $messagesOut ? '—' : $contacts],
            ['label' => 'Products', 'value' => Schema::hasTable('products')
                ? Product::where('is_active', true)->count() : 0],
            ['label' => $quotesOut ? 'Quoted/closed · not in filter' : 'Quoted/closed',
                'value' => $quotesOut ? '—' : $conversion.'%'],
            ['label' => 'vs before', 'value' => ($delta > 0 ? '+' : '').$delta],
        ];

        // Country/product graphs follow the same filters as latest (90/91).
        // V115: message enquiry top country/product e chilo na —
        // "Message only" filter e graph faka, UK message beshi
        // holeo top e Malaysia dekhato. Quote+message union.
        $groupRows = function (string $column) use ($hasQuotes, $hasContacts, $hasAssign, $since, $until, $countryVariants) {
            $rows = [];
            if ($hasQuotes && $this->source !== 'contact') {
                $rows = array_merge($rows, QuoteRequest::query()
                    ->whereBetween('created_at', [$since, $until])
                    ->when($this->country !== '', fn ($q) => $q->whereIn('country', $countryVariants))
                    ->when($this->buyerType !== '' && $hasAssign, fn ($q) => $q->where('buyer_type', $this->buyerType))
                    ->select($column)->selectRaw('COUNT(*) as total')
                    ->groupBy($column)->get()
                    ->map(fn ($row) => ['label' => $row->{$column}, 'value' => (int) $row->total])
                    ->all());
            }
            if ($hasContacts && $this->source !== 'quote' && $this->buyerType === '') {
                $contactQuery = ContactMessage::query()
                    ->whereBetween('created_at', [$since, $until])
                    ->when($this->country !== '', fn ($q) => $q->whereIn('country', $countryVariants));
                if ($column === 'product_name') {
                    // V118: subject-only enquiry (products faka)
                    // top product e asto na — subject-i product.
                    $rows = array_merge($rows, $contactQuery
                        ->selectRaw("COALESCE(NULLIF(products, ''), subject) as label_value")
                        ->selectRaw('COUNT(*) as total')
                        ->groupByRaw("COALESCE(NULLIF(products, ''), subject)")
                        ->get()
                        ->map(fn ($row) => ['label' => $row->label_value, 'value' => (int) $row->total])
                        ->all());
                } else {
                    $rows = array_merge($rows, $contactQuery
                        ->select('country')->selectRaw('COUNT(*) as total')
                        ->groupBy('country')->get()
                        ->map(fn ($row) => ['label' => $row->country, 'value' => (int) $row->total])
                        ->all());
                }
            }

            return $rows;
        };
        // V120: top 10 cap silent chilo — total blade e dekhabe.
        $mergedCountries = $this->mergeGrouped($groupRows('country'));
        $this->byCountryTotal = count($mergedCountries);
        $this->byCountry = array_slice($mergedCountries, 0, 10);
        $mergedProducts = $this->mergeGrouped($groupRows('product_name'));
        $this->byProductTotal = count($mergedProducts);
        $this->byProduct = array_slice($mergedProducts, 0, 10);

        // Buyer types actually present on enquiries (90, real field only).
        // V102: purono row te contact-like buyer_type thakle
        // filter option e raw beriye jeto — mask kore dao.
        // V103: option shudhu valid TYPES — 'Hidden'/legacy value
        // select korle filter chupchap reset hoto (dead option).
        $this->buyerTypes = $hasAssign
            ? QuoteRequest::query()->whereIn('buyer_type', BdPartner::TYPES)
                ->distinct()->pluck('buyer_type')->values()->all()
            : [];
        // V110: URL e valid buyer_type thakleo quote na thakle
        // select "All" dekhato, filter lukano thakto.
        if ($this->buyerType !== '' && in_array($this->buyerType, BdPartner::TYPES, true)
            && ! in_array($this->buyerType, $this->buyerTypes, true)) {
            $this->buyerTypes[] = $this->buyerType;
        }

        // Latest enquiries merged by source (91). No company/contact (81).
        $rows = collect();
        if ($hasQuotes && $this->source !== 'contact') {
            $q = QuoteRequest::query()->whereBetween('created_at', [$since, $until]);
            if ($this->country !== '') {
                $q->whereIn('country', $countryVariants);
            }
            if ($this->buyerType !== '' && $hasAssign) {
                $q->where('buyer_type', $this->buyerType);
            }
            $rows = $rows->concat($q->latest()->limit(15)->get()->map(fn (QuoteRequest $r) => [
                'id' => $r->id,
                'source' => 'Quote',
                'country' => $this->maskContact($r->country),
                'product' => $this->maskContact($r->product_name),
                // V118: legacy status e contact thakle raw
                // beriye jeto — display masked, logic raw key te.
                'status' => $this->maskContact($r->status) ?: '—',
                // V119: raw legacy status snapshot e jeto.
                'status_raw' => \App\Support\ContactGuard::statusToken(
                    $r->status, ['new', 'reviewing', 'quoted', 'closed']),
                // V116: closed quote BD edit korte pare na
                // (controller lock) — form dekhiye dead end na.
                // V130: legacy "Closed" e dead edit form dekhaito.
                'can_edit' => ! ($r->isClosed()
                    && ! ($user && ($user->is_admin
                        || $user->role === StaffRole::OperationManager))),
                'when' => $r->created_at?->diffForHumans(),
                'at' => $r->created_at,
                'assigned_to' => $hasAssign ? $r->assigned_to : null,
                'follow_up_at' => $hasAssign ? $r->follow_up_at?->toDateString() : null,
                // V102: latest row teo buyer_type raw chilo.
                'buyer_type' => $hasAssign ? $this->maskContact($r->buyer_type) : null,
                // V111: legacy/contact-like buyer_type select e
                // na thakle save e null hoye jeto.
                'buyer_type_known' => ! $hasAssign || $r->buyer_type === null
                    || $r->buyer_type === ''
                    || in_array($r->buyer_type, BdPartner::TYPES, true),
                // V99: stale form lock er jonno render time stamp.
                'updated_at' => $r->updated_at?->toDateTimeString(),
            ]));
        }
        if ($hasContacts && $this->source !== 'quote' && $this->buyerType === '') {
            $c = ContactMessage::query()->whereBetween('created_at', [$since, $until]);
            if ($this->country !== '') {
                $c->whereIn('country', $countryVariants);
            }
            $rows = $rows->concat($c->latest()->limit(15)->get()->map(fn (ContactMessage $r) => [
                'id' => null,
                'source' => 'Message',
                'country' => $this->maskContact($r->country),
                'product' => $this->maskContact($r->products ?: $r->subject),
                'status' => $this->maskContact($r->status) ?: '—',
                'status_raw' => \App\Support\ContactGuard::statusToken(
                    $r->status, ['new', 'read', 'replied']),
                'when' => $r->created_at?->diffForHumans(),
                'at' => $r->created_at,
                'assigned_to' => null,
                'follow_up_at' => null,
                'buyer_type' => null,
            ]));
        }
        $this->latest = $rows->sortByDesc('at')->take(15)
            ->map(fn ($r) => collect($r)->except('at')->all())->values()->all();
        // V114: 15 cap silent chilo — 16 number enquiry ache
        // kina bojha jeto na. Filtered total blade e dekhabe.
        $this->latestTotal = $quoteCount + $contacts;
        // Current assignee inactive/role-bodle gele salesUsers
        // list e thake na; naam ta row te dao jate form e
        // selected option dekhay, save e owner muche na jay.
        if ($hasAssign) {
            // V134: owner soft-deleted hole naam/inactive
            // lukiye "unassigned" mone hoto, assign dead-end.
            $assigneeRows = User::withTrashed()
                ->whereIn('id', collect($this->latest)
                    ->pluck('assigned_to')->filter()->unique())
                ->get(['id', 'name', 'is_active', 'deleted_at'])->keyBy('id');
            $this->latest = collect($this->latest)->map(fn ($r) => [
                ...$r,
                // V137: assignee naam raw chilo — contact-like
                // naam BD page e beriye jeto, mask dao.
                'assignee_name' => ! empty($r['assigned_to'])
                    ? $this->maskContact($assigneeRows[$r['assigned_to']]->name ?? null) : null,
                'assignee_inactive' => ! empty($r['assigned_to'])
                    && (($assigneeRows[$r['assigned_to']]->is_active ?? true) === false
                        || ! empty($assigneeRows[$r['assigned_to']]->deleted_at)),
            ])->all();
        }
        $this->csvRows = collect($this->latest)
            ->map(fn ($r) => [$r['source'], $r['country'], $r['product'], $r['status']])->all();

        // Demand trend: real quote count per week, last 8 weeks (45).
        $this->trend = [];
        if ($hasQuotes) {
            // V100: Dhaka week; age UTC Monday sokal 6ta theke
            // week suru hoto, prothom 6 ghontar quote bhul week e.
            $start = now('Asia/Dhaka')->startOfWeek()->subWeeks(7);
            // V112: cholti week er future-dated quote o count hoto.
            $dates = QuoteRequest::query()
                ->where('created_at', '>=', $start->copy()->utc())
                ->where('created_at', '<=', now())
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
        // V112: variant merge er por closed check — ek variant e
        // closed thakle puro country suggestion theke bad.
        // V115: message-only country new market suggestion e asto na.
        // V117: future-dated enquiry ajkei suggestion banaito,
        // future closed asol suggestion muche dito.
        $newMarketRows = $hasQuotes ? QuoteRequest::query()
            ->where('created_at', '<=', now())
            ->whereNotNull('country')->where('country', '!=', '')
            ->select('country')->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN LOWER(TRIM(status)) = 'closed' THEN 1 ELSE 0 END) as closed_total")
            ->groupBy('country')->get()
            ->map(fn ($r) => ['label' => $r->country,
                'value' => (int) $r->total,
                'closed' => (int) $r->closed_total])->all() : [];
        if ($hasContacts) {
            $newMarketRows = array_merge($newMarketRows, ContactMessage::query()
                ->where('created_at', '<=', now())
                ->whereNotNull('country')->where('country', '!=', '')
                ->select('country')->selectRaw('COUNT(*) as total')
                ->groupBy('country')->get()
                ->map(fn ($r) => ['label' => $r->country,
                    'value' => (int) $r->total, 'closed' => 0])->all());
        }
        // V117: contact-like country merge hoye "Hidden"
        // market suggestion hoto.
        $openNewMarkets = array_values(array_filter(
            $this->mergeGrouped($newMarketRows),
            fn ($r) => $r['closed'] === 0
                && ! in_array($r['label'], ['Hidden', 'Unknown'], true)));
        // V116: cap 8 silent chilo — total blade e dekhabe.
        $this->newMarketsTotal = count($openNewMarkets);
        $this->newMarkets = array_slice($openNewMarkets, 0, 8);

        // Product gap + season calendar (83, 87).
        if (Schema::hasTable('products')) {
            // V112: double-space product name asked er sathe
            // milto na, gap e bhul kore asto. Cap 10 silent chilo.
            $norm = fn ($n) => \App\Support\TextGuard::normKey($n);
            $asked = [];
            // V119: product gap filter manto na — UK filter eo
            // Malaysia enquiry product gap theke muche dito.
            if ($hasQuotes && $this->source !== 'contact') {
                foreach (QuoteRequest::query()
                    ->whereBetween('created_at', [$since, $until])
                    ->when($this->country !== '', fn ($q) => $q->whereIn('country', $countryVariants))
                    ->when($this->buyerType !== '' && $hasAssign, fn ($q) => $q->where('buyer_type', $this->buyerType))
                    ->whereNotNull('product_name')->distinct()
                    ->pluck('product_name') as $productText) {
                    $asked[] = $norm($productText);
                    // V117: "Green chilli, mango" split hoto na,
                    // duita product-i gap e theke jeto.
                    foreach (preg_split('/[,;\n]+/', (string) $productText) ?: [] as $part) {
                        if (trim($part) !== '') {
                            $asked[] = $norm($part);
                        }
                    }
                }
            }
            // V115: message e chaowa product gap e theke jeto.
            if ($hasContacts && $this->source !== 'quote'
                && $this->buyerType === '') {
                foreach (ContactMessage::query()
                    ->whereBetween('created_at', [$since, $until])
                    ->when($this->country !== '', fn ($q) => $q->whereIn('country', $countryVariants))
                    ->whereNotNull('products')->distinct()->pluck('products') as $productsText) {
                    $asked[] = $norm($productsText);
                    foreach (preg_split('/[,;\n]+/', (string) $productsText) ?: [] as $part) {
                        if (trim($part) !== '') {
                            $asked[] = $norm($part);
                        }
                    }
                }
                // V117: message subject product holeo gap e thakto.
                // V118: subject e "Mango, chilli" thakle split
                // hoto na, duitai gap e theke jeto.
                foreach (ContactMessage::query()
                    ->whereBetween('created_at', [$since, $until])
                    ->when($this->country !== '', fn ($q) => $q->whereIn('country', $countryVariants))
                    ->whereNotNull('subject')->distinct()->pluck('subject') as $subject) {
                    $asked[] = $norm($subject);
                    foreach (preg_split('/[,;\n]+/', (string) $subject) ?: [] as $part) {
                        if (trim($part) !== '') {
                            $asked[] = $norm($part);
                        }
                    }
                }
            }
            $products = Product::query()->where('is_active', true)->orderBy('name')
                ->get(['id', 'name', 'season_months']);
            $gap = $products
                ->reject(fn (Product $p) => in_array($norm($p->name), $asked, true));
            $this->productGapTotal = $gap->count();
            // V119: gap/season e product name raw chilo.
            $this->productGap = $gap->take(10)
                ->map(fn (Product $p) => $this->maskContact($p->name))
                ->values()->all();
            $monthNames = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
            $this->season = $products->map(fn (Product $p) => [
                'name' => $this->maskContact($p->name),
                // V124: legacy season e duplicate/ulta order
                // month thakle "Dec, Jan, Dec" dekhaito.
                'months' => filled($p->season_months)
                    ? collect($p->season_months)->map(fn ($m) => (int) $m)
                        ->unique()->sort()
                        ->map(fn ($m) => $monthNames[$m] ?? null)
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
            // V112: cap 10 silent chilo — total blade e dekhabe.
            $this->shipmentsTotal = Shipment::query()->tap($notFuture)->count();
            $cols = collect(['product_name', 'product', 'origin', 'destination', 'country', 'status', 'departure_date', 'arrival_date', 'eta'])
                ->filter(fn ($c) => Schema::hasColumn('shipments', $c))->all();
            // V101: latest 10 e purono in-transit hariye jeto
            // (Sales e V98 active-first hoise, BD te na).
            // V121: delivered sheshe, tarpor kachher ETA/arrival
            // age (Quality page er moto coalesce, date na thakle
            // sheshe), tarpor latest. Column na thakle skip.
            $hasEta = Schema::hasColumn('shipments', 'eta');
            $hasArrival = Schema::hasColumn('shipments', 'arrival_date');
            $this->shipments = Shipment::query()->tap($notFuture)
                ->when(Schema::hasColumn('shipments', 'status'),
                    fn ($q) => $q->orderByRaw(
                        "CASE WHEN LOWER(TRIM(status)) = 'delivered' THEN 1 ELSE 0 END"))
                ->when($hasEta && $hasArrival,
                    fn ($q) => $q->orderByRaw('COALESCE(eta, arrival_date) is null')
                        ->orderByRaw('COALESCE(eta, arrival_date)'))
                ->when($hasEta && ! $hasArrival,
                    fn ($q) => $q->orderByRaw('eta is null')->orderBy('eta'))
                ->when(! $hasEta && $hasArrival,
                    fn ($q) => $q->orderByRaw('arrival_date is null')
                        ->orderBy('arrival_date'))
                ->latest()->limit(10)->get($cols ?: ['id'])
                // V102: shipment product/origin/destination raw
                // chilo — contact-like text BD page e beriye jeto.
                ->map(fn (Shipment $s) => [
                    'product' => $this->maskContact($s->product_name ?? $s->product ?? null),
                    'origin' => $this->maskContact($s->origin ?? null),
                    'destination' => $this->maskContact($s->destination ?? $s->country ?? null),
                    'status' => $this->maskContact($s->status ?? null),
                    'status_raw' => \App\Support\ContactGuard::statusToken(
                        $s->status ?? null, Shipment::STATUSES),
                    'departure' => isset($s->departure_date) ? Carbon::parse($s->departure_date)->format('d M Y') : null,
                    'arrival' => isset($s->arrival_date) ? Carbon::parse($s->arrival_date)->format('d M Y') : (isset($s->eta) ? Carbon::parse($s->eta)->format('d M Y') : null),
                    // V122: ETA ke arrival ("in") bolto; status
                    // eo raw underscore (In_transit) asto.
                    'arrival_is_eta' => ! isset($s->arrival_date) && isset($s->eta),
                    'status_label' => $this->maskContact(
                        ucwords(str_replace('_', ' ', (string) ($s->status ?? '')))) ?: '—',
                ])->all();
        }

        // Partners (42/43), notes by type (41/48/49/86/95-100), targets (44/94).
        if (Schema::hasTable('bd_partners')) {
            // V109: cap 50 silent chilo — total blade e dekhabe.
            $this->partnersTotal = BdPartner::query()->tap($notFuture)->count();
            // V99: closed partner age ele active purono partner
            // 30 er baire hariye jeto, status/delete dead end.
            $this->partners = BdPartner::query()->tap($notFuture)
                ->orderByRaw("CASE WHEN LOWER(TRIM(status)) = 'closed' THEN 1 ELSE 0 END")
                // V134: purono active partner age (cap-50).
                ->oldest()->limit(50)->get()
                // V100: partner/note/calendar raw display hoto —
                // purono row te contact thakle sob BD dekhto.
                ->map(fn (BdPartner $p) => [
                    'id' => $p->id, 'name' => $this->maskText($p->name),
                    'country' => $this->maskContact($p->country),
                    // V118: legacy type/status contact-like hole
                    // mask; form logic status_raw diye cholbe.
                    'type' => $this->maskContact($p->type),
                    'status' => $this->maskContact($p->status) ?: '—',
                    // V119: form value te raw legacy status na,
                    // token (controller miliye ney).
                    'status_raw' => \App\Support\ContactGuard::statusToken(
                        $p->status, BdPartner::STATUSES),
                    'note' => $this->maskText($p->contact_note),
                    'mine' => $this->mine($p->created_by),
                    'updated_at' => $p->updated_at?->toDateTimeString(),
                ])->all();
        }
        if (Schema::hasTable('bd_notes')) {
            // V99: sob type mile latest 200 nile ek type er 200
            // note onno type (fair/sample) pura lukiye dito.
            foreach (BdNote::TYPES as $type => $label) {
                // V109: per-type cap 10 silent chilo.
                $this->noteTotals[$type] = BdNote::query()->tap($notFuture)
                    ->where('type', $type)->count();
                // V114: open/planned/sent/received age — 10 notun
                // done note purono open note lukiye dito.
                $this->notesByType[$type] = BdNote::query()->tap($notFuture)
                    ->where('type', $type)
                    // V131: received o terminal — cap-10 te open note lukato.
                    ->orderByRaw("CASE WHEN LOWER(TRIM(status)) IN ('done','closed','received') THEN 1 ELSE 0 END")
                    // V134: purono open note age — cap-10 te
                    // oldest open hariye unactionable hoto.
                    ->oldest()->limit(10)->get()
                    ->map(fn (BdNote $n) => [
                        'id' => $n->id, 'title' => $this->maskText($n->title),
                        'body' => $this->maskText($n->body),
                        'country' => $this->maskContact($n->country),
                        'status' => $this->maskContact($n->status) ?: '—',
                        'status_raw' => \App\Support\ContactGuard::statusToken(
                            $n->status, BdNote::STATUSES),
                        'date' => $n->event_date?->format('d M Y'),
                        // V122: past-due open note e overdue
                        // signal chilo na.
                        'overdue' => $n->event_date
                            && $n->event_date->toDateString() < now('Asia/Dhaka')->toDateString()
                            // V130: legacy "Done" note overdue dekhaito.
                            && ! in_array(strtolower(trim((string) $n->status)), ['done', 'closed', 'received'], true),
                        'mine' => $this->mine($n->created_by),
                        'updated_at' => $n->updated_at?->toDateTimeString(),
                    ])->values()->all();
            }
            // V122: unknown/legacy type er note kono section
            // ei asto na — status/delete kora jeto na. Other
            // bucket e dao.
            // V127: Other bucket/calendar e future row asto.
            $otherTotal = BdNote::query()->tap($notFuture)
                ->whereNotIn('type', array_keys(BdNote::TYPES))->count();
            if ($otherTotal > 0) {
                $this->noteTypes['_other'] = 'Other note';
                $this->noteTotals['_other'] = $otherTotal;
                $this->notesByType['_other'] = BdNote::query()->tap($notFuture)
                    ->whereNotIn('type', array_keys(BdNote::TYPES))
                    // V131: received o terminal — cap-10 te open note lukato.
                    ->orderByRaw("CASE WHEN LOWER(TRIM(status)) IN ('done','closed','received') THEN 1 ELSE 0 END")
                    ->latest()->limit(10)->get()
                    ->map(fn (BdNote $n) => [
                        'id' => $n->id, 'title' => $this->maskText($n->title),
                        'body' => $this->maskText($n->body),
                        'country' => $this->maskContact($n->country),
                        'status' => $this->maskContact($n->status) ?: '—',
                        'status_raw' => \App\Support\ContactGuard::statusToken(
                            $n->status, BdNote::STATUSES),
                        'date' => $n->event_date?->format('d M Y'),
                        'overdue' => $n->event_date
                            && $n->event_date->toDateString() < now('Asia/Dhaka')->toDateString()
                            // V130: legacy "Done" note overdue dekhaito.
                            && ! in_array(strtolower(trim((string) $n->status)), ['done', 'closed', 'received'], true),
                        'mine' => $this->mine($n->created_by),
                        'updated_at' => $n->updated_at?->toDateTimeString(),
                    ])->values()->all();
            }
            // Calendar: dated notes (75).
            // V112: cap 10 silent chilo — total blade e dekhabe.
            // V114: done/closed note calendar e na.
            // V122: past-due open note calendar theke hariye
            // jeto — overdue shoho dao, age overdue.
            // V125: received sample complete — calendar/overdue na.
            $calendarBase = fn () => BdNote::query()->tap($notFuture)
                ->whereNotNull('event_date')
                // V129: NULL status SQL NOT IN e porto na — calendar theke hariye jeto.
                ->where(fn ($q) => $q->whereNull('status')
                    ->orWhereRaw("LOWER(TRIM(status)) NOT IN ('done','closed','received')"));
            $this->calendarTotal = $calendarBase()->count();
            // V124: 10+ overdue note thakle kalke fair/visit
            // calendar theke hariye jeto. 5 overdue + 5 upcoming,
            // slot faka thakle baki overdue diye bharo.
            $todayDhaka = now('Asia/Dhaka')->toDateString();
            $overdueNotes = $calendarBase()
                ->whereDate('event_date', '<', $todayDhaka)
                ->orderBy('event_date')->limit(5)->get();
            $upcomingNotes = $calendarBase()
                ->whereDate('event_date', '>=', $todayDhaka)
                ->orderBy('event_date')
                ->limit(10 - $overdueNotes->count())->get();
            $shownNotes = $overdueNotes->count() + $upcomingNotes->count();
            if ($shownNotes < 10) {
                $overdueNotes = $overdueNotes->concat($calendarBase()
                    ->whereDate('event_date', '<', $todayDhaka)
                    ->whereNotIn('id', $overdueNotes->pluck('id'))
                    ->orderBy('event_date')->limit(10 - $shownNotes)->get());
            }
            $this->calendar = $overdueNotes->concat($upcomingNotes)
                ->map(fn (BdNote $n) => [
                    'date' => $n->event_date->format('d M Y'),
                    // V122: legacy type raw label e contact
                    // beriye jeto — known type chara "Note".
                    'label' => (array_key_exists($n->type, BdNote::TYPES)
                        ? $n->typeLabel() : 'Note').': '.$this->maskText($n->title),
                    'country' => $this->maskContact($n->country),
                    'overdue' => $n->event_date->toDateString()
                        < now('Asia/Dhaka')->toDateString(),
                ])->all();
        }
        if (Schema::hasTable('bd_targets')) {
            // V109: cap 30 silent chilo — list er same window
            // (last month theke) total blade e dekhabe.
            // V118: 31 Mar e subMonth overflow kore March ei
            // thakto, February target lukiye jeto.
            $this->targetsTotal = BdTarget::query()->tap($notFuture)
                ->where('month', '>=', now('Asia/Dhaka')->startOfMonth()->subMonth()->format('Y-m'))
                ->count();
            // V99: Dhaka month + cholti month er target age;
            // age ager month er row 20 slot kheye cholti month
            // er target lukiye dito.
            $targetRows = BdTarget::query()->tap($notFuture)
                ->where('month', '>=', now('Asia/Dhaka')->startOfMonth()->subMonth()->format('Y-m'))
                ->orderByRaw('CASE WHEN month >= ? THEN 0 ELSE 1 END', [$this->thisMonth])
                ->orderBy('month')->orderBy('country')->limit(30)->get();
            // V119: protita target er jonno puro month er sob
            // country PHP te asto (30 target = 60 scan). Ekhon
            // month proti ek grouped query, norm-merge ekbar.
            $actualByMonth = [];
            // V122: legacy vul month (garbage/2026-13) puro
            // page crash ba vul month er actual dekhato.
            $validMonth = fn ($m) => is_string($m)
                && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m) === 1;
            foreach ($targetRows->pluck('month')->unique() as $month) {
                if (! $validMonth($month)) {
                    $actualByMonth[$month] = [];
                    continue;
                }
                $from = Carbon::createFromFormat('!Y-m', $month, 'Asia/Dhaka')->startOfMonth()->utc();
                // V112: future month/future-dated enquiry actual
                // e asto, month shurur agei progress dekhato.
                $to = Carbon::createFromFormat('!Y-m', $month, 'Asia/Dhaka')->endOfMonth()->utc()
                    ->min(now());
                $counts = [];
                foreach (array_filter([
                    $hasQuotes ? QuoteRequest::class : null,
                    $hasContacts ? ContactMessage::class : null,
                ]) as $model) {
                    foreach ($model::query()
                        ->whereBetween('created_at', [$from, $to])
                        ->select('country')->selectRaw('COUNT(*) as total')
                        ->groupBy('country')->get() as $row) {
                        $key = \App\Support\TextGuard::normKey($row->country);
                        $counts[$key] = ($counts[$key] ?? 0) + (int) $row->total;
                    }
                }
                $actualByMonth[$month] = $counts;
            }
            $this->targets = $targetRows
                ->map(function (BdTarget $t) use ($actualByMonth, $validMonth) {
                    $actual = $actualByMonth[$t->month]
                        [\App\Support\TextGuard::normKey($t->country)] ?? 0;

                    return [
                        // V102: target country raw chilo, mask dao.
                        'id' => $t->id, 'country' => $this->maskContact($t->country),
                        'month' => $validMonth($t->month) ? $t->month : 'Invalid month',
                        'target' => (int) $t->target_enquiries, 'actual' => $actual,
                        // V115: 25/10 ke 100% bolto; text e asol
                        // percent, bar blade e cap hobe.
                        'percent' => $t->target_enquiries > 0
                            ? (int) round($actual * 100 / $t->target_enquiries)
                            : ($actual > 0 ? 100 : 0),
                        'mine' => $this->mine($t->created_by),
                        'updated_at' => $t->updated_at?->toDateTimeString(),
                    ];
                })->all();
        }

        // Follow-up due list: overdue + next 7 days (52).
        if ($hasAssign) {
            // V134: trashed owner er naam/flag o dekhabe.
            $names = User::withTrashed()->pluck('name', 'id');
            // V122: inactive owner er follow-up normal dekhaito
            // — BD bujhto na OM ke bolte hobe.
            $activeFlags = User::withTrashed()->pluck('is_active', 'id');
            // V136: trashed owner is_active true thakleo inactive.
            $deletedFlags = User::withTrashed()->pluck('deleted_at', 'id');
            // V109: cap 15 silent chilo — due list er total.
            // V115: country filter follow-up e lagto na — UK
            // filter koreo Malaysia row te assign form asto.
            // V116: source/buyer-type filter follow-up eo —
            // message-only filter e quote follow-up asto.
            // V125: future-created quote follow-up e asto kintu
            // Save dead error dito.
            $this->followUpsTotal = QuoteRequest::query()
                ->where(fn ($q) => $q->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()))
                ->whereNotNull('follow_up_at')
                ->when($this->source === 'contact', fn ($q) => $q->whereRaw('1 = 0'))
                ->when($this->buyerType !== '', fn ($q) => $q->where('buyer_type', $this->buyerType))
                ->when($this->country !== '', fn ($q) => $q->whereIn('country', $countryVariants))
                ->whereDate('follow_up_at', '<=', now('Asia/Dhaka')->addDays(7)->toDateString())
                ->where(fn ($q) => $q->whereNull('status')
                    ->orWhereRaw("LOWER(TRIM(status)) != 'closed'"))->count();
            // V110: due-soon age + notun overdue age order e
            // sobcheye purono overdue cap er baire hariye jeto;
            // abar sudhu purono age hole kalke due lukaito (V100).
            // 8 purono overdue + 7 due-soon, duitai dekhabe.
            $followUpBase = fn () => QuoteRequest::query()
                ->where(fn ($q) => $q->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()))
                ->whereNotNull('follow_up_at')
                ->when($this->source === 'contact', fn ($q) => $q->whereRaw('1 = 0'))
                ->when($this->buyerType !== '', fn ($q) => $q->where('buyer_type', $this->buyerType))
                ->when($this->country !== '', fn ($q) => $q->whereIn('country', $countryVariants))
                ->where(fn ($q) => $q->whereNull('status')
                    ->orWhereRaw("LOWER(TRIM(status)) != 'closed'"));
            $overdueRows = $followUpBase()
                ->whereDate('follow_up_at', '<', now('Asia/Dhaka')->toDateString())
                ->orderBy('follow_up_at')->limit(8)->get();
            $dueSoonRows = $followUpBase()
                ->whereDate('follow_up_at', '>=', now('Asia/Dhaka')->toDateString())
                ->whereDate('follow_up_at', '<=', now('Asia/Dhaka')->addDays(7)->toDateString())
                ->orderBy('follow_up_at')->limit(15 - $overdueRows->count())->get();
            // V111: due-soon kom hole baki slot porer overdue
            // diye bharo (20 overdue te matro 8 dekhaito).
            $shown = $overdueRows->count() + $dueSoonRows->count();
            if ($shown < 15) {
                $moreOverdue = $followUpBase()
                    ->whereDate('follow_up_at', '<', now('Asia/Dhaka')->toDateString())
                    ->whereNotIn('id', $overdueRows->pluck('id'))
                    ->orderBy('follow_up_at')->limit(15 - $shown)->get();
                $overdueRows = $overdueRows->concat($moreOverdue);
            }
            $this->followUps = $overdueRows->concat($dueSoonRows)
                ->map(fn (QuoteRequest $r) => [
                    // V102: row thekei assign/clear kora jabe —
                    // id + stale stamp + current owner/date dao.
                    'id' => $r->id,
                    'updated_at' => $r->updated_at?->toDateTimeString(),
                    'assigned_to' => $r->assigned_to,
                    'follow_up_at' => $r->follow_up_at->toDateString(),
                    'product' => $this->maskContact($r->product_name),
                    'country' => $this->maskContact($r->country),
                    'status' => $this->maskContact($r->status) ?: '—',
                    'status_raw' => \App\Support\ContactGuard::statusToken(
                        $r->status, ['new', 'reviewing', 'quoted', 'closed']),
                    'date' => $r->follow_up_at->format('d M Y'),
                    // V97: due today mane overdue na (date cast
                    // midnight, isPast sokal thekei true hoto).
                    'overdue' => $r->follow_up_at->toDateString()
                        < now('Asia/Dhaka')->toDateString(),
                    // V137: follow-up assignee naam o masked.
                    'assignee' => $r->assigned_to
                        ? $this->maskContact($names[$r->assigned_to] ?? null) : null,
                    'assignee_inactive' => $r->assigned_to
                        && (($activeFlags[$r->assigned_to] ?? true) === false
                            || ! empty($deletedFlags[$r->assigned_to] ?? null)),
                ])->all();
        }

        // Weekly BD report (53) + monthly summary (54), real counts.
        // V116: rolling 7 din ke "this/last week" bola hoto —
        // demand trend er moto Dhaka calendar week.
        $week = now('Asia/Dhaka')->startOfWeek()->utc();
        $prevWeek = $week->copy()->subWeek();
        // V112: boundary instant duita window tei count hoto
        // (whereBetween inclusive) — before window end exclusive.
        $countBetween = fn ($model, $from, $to, $exclusiveEnd = false) => Schema::hasTable((new $model)->getTable())
            ? $model::where('created_at', '>=', $from)
                ->where('created_at', $exclusiveEnd ? '<' : '<=', $to)
                ->count() : 0;
        $this->weekly = [
            ['label' => 'Quotes', 'now' => $countBetween(QuoteRequest::class, $week, now()),
                'before' => $countBetween(QuoteRequest::class, $prevWeek, $week, true)],
            ['label' => 'Messages', 'now' => $countBetween(ContactMessage::class, $week, now()),
                'before' => $countBetween(ContactMessage::class, $prevWeek, $week, true)],
            ['label' => 'New partners', 'now' => $countBetween(BdPartner::class, $week, now()),
                'before' => $countBetween(BdPartner::class, $prevWeek, $week, true)],
            ['label' => 'Notes added', 'now' => $countBetween(BdNote::class, $week, now()),
                'before' => $countBetween(BdNote::class, $prevWeek, $week, true)],
        ];
        // V99: monthly/scorecard Dhaka month; age maser prothom
        // 6 ghonta ager month dekhaito.
        $monthStart = now('Asia/Dhaka')->startOfMonth()->utc();
        // V110: heading "Monthly summary" kintu top country/
        // product filter/range onujayi bodle jeto — count gular
        // moto ekhon sobsomoy ei month er.
        // V112: variant split e top bhul hoto — merge kore nao.
        // V115: monthly top eo message enquiry dhoro.
        $topOf = function (string $column) use ($hasQuotes, $hasContacts, $monthStart) {
            $rows = [];
            if ($hasQuotes) {
                $rows = array_merge($rows, QuoteRequest::query()
                    ->where('created_at', '>=', $monthStart)
                    ->where('created_at', '<=', now())
                    ->whereNotNull($column)->where($column, '!=', '')
                    ->select($column)->selectRaw('COUNT(*) as total')
                    ->groupBy($column)->get()
                    ->map(fn ($r) => ['label' => $r->{$column},
                        'value' => (int) $r->total])->all());
            }
            if ($hasContacts) {
                $contactQuery = ContactMessage::query()
                    ->where('created_at', '>=', $monthStart)
                    ->where('created_at', '<=', now());
                if ($column === 'product_name') {
                    // V118: monthly top product eo subject-only
                    // enquiry dhoro (top products er motoi).
                    $rows = array_merge($rows, $contactQuery
                        ->whereRaw("COALESCE(NULLIF(products, ''), subject) IS NOT NULL")
                        ->whereRaw("COALESCE(NULLIF(products, ''), subject) != ''")
                        ->selectRaw("COALESCE(NULLIF(products, ''), subject) as label_value")
                        ->selectRaw('COUNT(*) as total')
                        ->groupByRaw("COALESCE(NULLIF(products, ''), subject)")
                        ->get()
                        ->map(fn ($r) => ['label' => $r->label_value,
                            'value' => (int) $r->total])->all());
                } else {
                    $rows = array_merge($rows, $contactQuery
                        ->whereNotNull('country')->where('country', '!=', '')
                        ->select('country')->selectRaw('COUNT(*) as total')
                        ->groupBy('country')->get()
                        ->map(fn ($r) => ['label' => $r->country,
                            'value' => (int) $r->total])->all());
                }
            }

            // V117: Hidden/Unknown monthly top hote parto.
            $ranked = array_values(array_filter($this->mergeGrouped($rows),
                fn ($r) => ! in_array($r['label'], ['Hidden', 'Unknown'], true)));

            return $ranked[0]['label'] ?? null;
        };
        $this->monthly = [
            'month' => now('Asia/Dhaka')->format('F Y'),
            'quotes' => $countBetween(QuoteRequest::class, $monthStart, now()),
            'messages' => $countBetween(ContactMessage::class, $monthStart, now()),
            'partners' => $countBetween(BdPartner::class, $monthStart, now()),
            'notes' => $countBetween(BdNote::class, $monthStart, now()),
            // Top country/product: ei month er (heading er motoi).
            'top_country' => $this->maskContact($topOf('country')),
            'top_product' => $this->maskContact($topOf('product_name')),
        ];

        // Website visits 7/30 days (84).
        if (Schema::hasTable('page_views')) {
            $this->visits = [
                'd7' => (int) PageView::where('viewed_on', '>=', now('Asia/Dhaka')->subDays(6)->toDateString())->where('viewed_on', '<=', now('Asia/Dhaka')->toDateString())->sum('views'),
                'd30' => (int) PageView::where('viewed_on', '>=', now('Asia/Dhaka')->subDays(29)->toDateString())->where('viewed_on', '<=', now('Asia/Dhaka')->toDateString())->sum('views'),
            ];
            $this->topPaths = PageView::query()
                ->where('viewed_on', '>=', now('Asia/Dhaka')->subDays(29)->toDateString())
                ->where('viewed_on', '<=', now('Asia/Dhaka')->toDateString())
                ->select('path')->selectRaw('SUM(views) as total')
                ->groupBy('path')->orderByDesc('total')->limit(5)->get()
                // V120: path e query te email/phone thakle raw
                // beriye jeto — mask kore dao.
                ->map(fn ($r) => ['label' => $this->maskText($r->path) ?: '—',
                    'value' => (int) $r->total])->all();
        }

        // Own payslip (61). V117: held payslip lukiye thakto
        // ("No approved payslip yet"), ar order creation diye
        // chilo — purono month regenerate hole cholti month
        // 3 tar baire jeto. Run month diye order.
        if ($user && Schema::hasTable('payslips') && Schema::hasTable('payroll_runs')) {
            $this->payslips = Payslip::query()->with('run')
                ->join('payroll_runs', 'payroll_runs.id', '=', 'payslips.payroll_run_id')
                ->where('payslips.user_id', $user->id)
                // V137: legacy 'Held'/'Approved' exact whereIn e
                // porto na — payslip lukiye thakto.
                ->whereRaw("LOWER(TRIM(payslips.status)) IN ('approved','released','held')")
                ->orderByDesc('payroll_runs.month')
                ->orderByDesc('payslips.id')
                ->select('payslips.*')->limit(3)->get()
                ->map(fn (Payslip $p) => [
                    // V124: legacy vul month raw dekhaito (target
                    // er motoi Invalid month, contact leak na).
                    'month' => is_string($p->run?->month)
                        && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $p->run->month) === 1
                        ? $p->run->month : 'Invalid month',
                    'net' => \App\Support\Money::display($p->net),
                    // V137: blade 'held' exact compare kore —
                    // legacy 'Held' canonical kore dao.
                    'status' => strtolower(trim((string) $p->status)),
                ])->all();
        }

        // Own scorecard this month (76).
        if ($user) {
            // V112: future-dated row scorecard e asto (monthly
            // count e asto na) — upper bound now.
            $this->scorecard = [
                ['label' => 'My notes', 'value' => Schema::hasTable('bd_notes')
                    ? BdNote::where('created_by', $user->id)->whereBetween('created_at', [$monthStart, now()])->count() : 0],
                ['label' => 'My partners', 'value' => Schema::hasTable('bd_partners')
                    ? BdPartner::where('created_by', $user->id)->whereBetween('created_at', [$monthStart, now()])->count() : 0],
                ['label' => 'My open tasks', 'value' => Schema::hasTable('tasks')
                    ? Task::query()->tap($notFuture)->where('assigned_to', $user->id)
                        // V133: legacy 'New' scorecard e asto na.
                        ->whereRaw('LOWER(TRIM(status)) IN ('.implode(',', array_fill(0,
                            count(Task::OPEN_STATUSES), '?')).')', Task::OPEN_STATUSES)->count() : 0],
                ['label' => 'My done tasks', 'value' => Schema::hasTable('tasks')
                    ? Task::where('assigned_to', $user->id)
                        ->whereRaw("LOWER(TRIM(status)) = 'approved'")
                        // V101: updated_at diye count hoto — pore row
                        // update hole ager month er done kaj ei
                        // month e count hoto. completed_at asol.
                        ->where(fn ($q) => $q->whereBetween('completed_at', [$monthStart, now()])
                            ->orWhere(fn ($q2) => $q2->whereNull('completed_at')
                                ->whereBetween('updated_at', [$monthStart, now()])))
                        ->count() : 0],
            ];
        }

        // People for assign/task selects (no contact details).
        // V97: role-less user select e asto, server sobsomoy
        // reject korto. Staff/admin sudhu.
        // V137: legacy invalid role string wala user thakle
        // enum cast e puro page crash korto. SQL ei sudhu
        // valid StaffRole (ba admin) nao.
        $people = User::query()
            ->where(fn ($q) => $q->whereIn('role', array_map(
                fn (StaffRole $r) => $r->value, StaffRole::cases()))
                ->orWhere('is_admin', true))
            ->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', true))
            ->orderBy('name')->get(['id', 'name', 'role', 'is_admin']);
        // V137: select e naam raw chilo — contact-like naam mask.
        $this->people = $people->map(fn (User $p) => [
            'id' => $p->id, 'name' => $this->maskContact($p->name),
        ])->all();
        $this->salesUsers = $people
            ->filter(fn (User $p) => $p->is_admin
                || $p->role === StaffRole::SalesManager
                || $p->role === StaffRole::OperationManager)
            ->map(fn (User $p) => ['id' => $p->id,
                'name' => $this->maskContact($p->name)])
            ->values()->all();

        // Filtering is done; a contact-like country must not
        // ride out in the Livewire snapshot as a public property.
        if ($this->countryLabel === 'Hidden') {
            $this->country = 'Hidden';
        }
    }
}
