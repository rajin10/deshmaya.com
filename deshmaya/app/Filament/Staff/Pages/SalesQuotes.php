<?php

namespace App\Filament\Staff\Pages;

use App\Enums\StaffRole;
use App\Models\ContactMessage;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Support\LikeSearch;
use App\Support\QueryParam;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/** Sales: buyer quote requests + contact messages, status in one tap. */
class SalesQuotes extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?string $navigationLabel = 'Quotes';

    protected static ?string $title = 'Quotes';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'quotes';

    protected string $view = 'filament.staff.pages.sales-quotes';

    public array $counts = [];

    public array $quotes = [];

    public array $contacts = [];

    /** Staff who can own a quote (point 58). */
    public array $owners = [];

    /** Follow-ups due in the next 7 days, due soon first (point 85). */
    public array $dueFollowUps = [];

    // V100: list cap 20 — total na dekhale baki lukiye thakto.
    public int $followUpTotal = 0;

    public int $contactTotal = 0;

    public bool $showAllContacts = false;

    public bool $showAllFollowUps = false;

    public string $search = '';

    public string $statusFilter = '';

    /** V116: exact quote id from a follow-up "Open quote" link. */
    public int $quoteId = 0;

    public int $page = 1;

    public int $total = 0;

    public int $lastPage = 1;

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
        if (! Schema::hasTable('quote_requests')) {
            return;
        }

        $this->counts = array_merge(
            ['new' => 0, 'reviewing' => 0, 'quoted' => 0, 'closed' => 0],
            // V118: future created_at row o count e dhukto.
            QuoteRequest::query()->where('created_at', '>=', now()->subDays(30))
                ->where('created_at', '<=', now())
                // V122: legacy status counts key hisebe snapshot
                // e raw jeto (contact thakle leak).
                ->whereRaw("LOWER(TRIM(status)) IN ('new','reviewing','quoted','closed')")
                // V127: legacy " Closed " key alada hoye count 0 dekhato.
                ->selectRaw('LOWER(TRIM(status)) as status')
                ->selectRaw('COUNT(*) as total')
                ->groupByRaw('LOWER(TRIM(status))')->pluck('total', 'status')
                ->map(fn ($total) => (int) $total)->all()
        );

        $this->search = mb_substr(trim(QueryParam::string(request()->query('q'))), 0, 120);
        $status = QueryParam::string(request()->query('status'));
        $this->statusFilter = in_array($status, ['new', 'reviewing', 'quoted', 'closed'], true) ? $status : '';

        $this->page = max(1, QueryParam::int(request()->query('page'), 1));
        $this->quoteId = max(0, QueryParam::int(request()->query('quote'), 0));
        if ($this->quoteId > 0) {
            // Exact-quote view: filters do not apply, do not show.
            $this->search = '';
            $this->statusFilter = '';
        }
        $this->showAllContacts = QueryParam::string(request()->query('contacts')) === 'all';
        $this->showAllFollowUps = QueryParam::string(request()->query('followups')) === 'all';
        // V118/V121: follow-up, quote list ar search — sob
        // jaygay can_edit hisab ek-i, tai viewer agei nao.
        $viewer = Auth::user();
        $viewerManager = (bool) $viewer && ($viewer->is_admin
            || self::rawRole($viewer)
                === StaffRole::OperationManager->value);
        $viewerId = (int) ($viewer->id ?? 0);
        $hasSalesFields = Schema::hasColumn('quote_requests', 'assigned_to');
        // V115: same-second row page 1/2 te repeat/hariye jeto.
        $query = QuoteRequest::query()->latest()->orderByDesc('id');
        // V119/V120: future created_at quote list er age
        // asto, claim/close o kora jeto. Exact-quote view
        // teo na — follow-up list o future bad dey, tai
        // "Open quote" link future quote e ashe na.
        $query->where(fn ($w) => $w->whereNull('created_at')->orWhere('created_at', '<=', now())); // V126: NULL timestamp row invisible chilo
        // V116: "Open quote" lands on that exact quote; a stale
        // status/search filter must not hide it.
        if ($this->quoteId > 0) {
            $query->whereKey($this->quoteId);
        } elseif ($this->statusFilter !== '') {
            // V127: legacy casing filter e lukiye jeto.
            $query->whereRaw('LOWER(TRIM(status)) = ?', [$this->statusFilter]);
        }
        if ($this->quoteId === 0 && $this->search !== '') {
            // V115: Bangla/fullwidth digit, +880/00880 diye
            // search korle ASCII/017.. stored number milto na;
            // note/owner/id o search hoto na.
            $search = trim(\App\Support\ContactGuard::normalize($this->search));
            $digits = preg_replace('/\D+/', '', $search);
            // V117: "Mango 500" search e phone e 500 thaka
            // sob quote asto. Phone variant sudhu phone-like
            // search e (digit/punct, kompokkhe 4 digit).
            $phoneLike = preg_match('/^[+()\d\s.\/-]+$/', $search) === 1
                && strlen($digits) >= 4;
            $phoneVariants = ! $phoneLike ? [] : array_filter(array_unique([
                $search,
                $digits,
                str_starts_with($digits, '880') ? '0'.substr($digits, 3) : null,
                str_starts_with($digits, '00880') ? '0'.substr($digits, 5) : null,
                str_starts_with($digits, '0') ? '880'.substr($digits, 1) : null,
            ]));
            $hasNote = Schema::hasColumn('quote_requests', 'note');
            // V122: contact-like search (phone/email) company/
            // product/country diyeo locked quote oracle hoto —
            // emon search e oi field o sudhu editable quote e.
            $contactLike = $phoneLike || str_contains($search, '@')
                || \App\Support\ContactGuard::contains($search);
            $query->where(function ($w) use ($search, $phoneVariants, $hasNote, $viewerManager, $viewerId, $hasSalesFields, $contactLike) {
                // V121: company/product/country sobar search e
                // thakbe (kaj vag korte lage), kintu buyer
                // name/email/phone/message/note sudhu nijer
                // editable quote ei — na hole locked quote er
                // gopon text guess kore search oracle hoto.
                if (! $contactLike || $viewerManager) {
                    LikeSearch::apply($w, 'company', $search);
                    foreach (['product_name', 'country'] as $column) {
                        LikeSearch::apply($w, $column, $search, 'or');
                    }
                }
                $w->orWhere(function ($editable) use ($search, $phoneVariants, $hasNote, $viewerManager, $viewerId, $hasSalesFields, $contactLike) {
                    if (! $viewerManager) {
                        // can_edit er ek-i shorto: manager, ba
                        // open + (owner nai ba nijer).
                        $editable->whereRaw("LOWER(TRIM(status)) != 'closed'");
                        if ($hasSalesFields) {
                            $editable->where(fn ($owner) => $owner
                                ->whereNull('assigned_to')
                                ->orWhere('assigned_to', $viewerId));
                        }
                    }
                    $editable->where(function ($secret) use ($search, $phoneVariants, $hasNote, $contactLike) {
                        // V116: buyer message text is searchable too.
                        LikeSearch::apply($secret, 'name', $search);
                        if ($contactLike) {
                            foreach (['company', 'product_name', 'country'] as $column) {
                                LikeSearch::apply($secret, $column, $search, 'or');
                            }
                        }
                        foreach (['email', 'message'] as $column) {
                            LikeSearch::apply($secret, $column, $search, 'or');
                        }
                        if ($hasNote) {
                            LikeSearch::apply($secret, 'note', $search, 'or');
                        }
                        foreach ($phoneVariants as $variant) {
                            LikeSearch::apply($secret, 'phone', $variant, 'or');
                            // V116: stored "+44 (0)7700-900.123" style
                            // separators broke digit search. Strip the
                            // same separators in SQL (MySQL + SQLite).
                            if (ctype_digit($variant)) {
                                // V119: slash/backslash/underscore ar stored
                                // Bangla digit number search e milto na.
                                $expr = "COALESCE(phone, '')";
                                $strip = [' ', '-', '(', ')', '+', '.', '/', '\\', '_'];
                                foreach ($strip as $sep) {
                                    $expr = "REPLACE({$expr}, ?, '')";
                                }
                                foreach (['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'] as $i => $bn) {
                                    $expr = "REPLACE({$expr}, '{$bn}', '{$i}')";
                                }
                                $secret->orWhereRaw(
                                    $expr." like ? escape '!'",
                                    [...$strip, LikeSearch::pattern($variant)]);
                            }
                        }
                    });
                });
                if (ctype_digit($search)) {
                    $w->orWhere('id', (int) $search);
                }
                if (Schema::hasColumn('quote_requests', 'assigned_to')) {
                    $w->orWhereHas('owner', fn ($o) => LikeSearch::apply($o, 'name', $search));
                }
            });
        }

        if ($hasSalesFields) {
            // V97: owner list e sudhu Sales/OM/admin (server rule).
            $this->owners = User::query()
                ->where(fn ($w) => $w->whereIn('role', [
                    StaffRole::SalesManager->value,
                    StaffRole::OperationManager->value,
                ])->orWhere('is_admin', true))
                ->where(fn ($w) => $w->where('is_active', true)->orWhereNull('is_active'))
                ->orderBy('name')->get()
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])
                ->all();
            // V124: ek-i namer dujon owner select e alada
            // bojha jeto na — vul joner kache quote jeto.
            // Duplicate name e id dao (product select er moto).
            $ownerNameCounts = array_count_values(
                array_column($this->owners, 'name'));
            foreach ($this->owners as $i => $owner) {
                if (($ownerNameCounts[$owner['name']] ?? 0) > 1) {
                    $this->owners[$i]['name'] = $owner['name'].' #'.$owner['id'];
                }
            }

            $today = now('Asia/Dhaka')->startOfDay();
            // V120: future created_at follow-up o list/total
            // e asto (quote list e bad chilo).
            $this->followUpTotal = QuoteRequest::query()
                ->where(fn ($w) => $w->whereNull('created_at')->orWhere('created_at', '<=', now()))
                ->whereNotNull('follow_up_at')
                ->whereDate('follow_up_at', '<=', $today->copy()->addDays(7)->toDateString())
                ->whereRaw("LOWER(TRIM(status)) != 'closed'")->count();
            $this->dueFollowUps = QuoteRequest::query()
                ->where(fn ($w) => $w->whereNull('created_at')->orWhere('created_at', '<=', now()))
                ->whereNotNull('follow_up_at')
                ->whereDate('follow_up_at', '<=', $today->copy()->addDays(7)->toDateString())
                ->whereRaw("LOWER(TRIM(status)) != 'closed'")
                // V102: onek purono overdue 20 slot kheye
                // aj/kal due follow-up lukiye dito. BD page
                // er moto due-soon age, tarpor overdue
                // (notun overdue age).
                ->orderByRaw(
                    'CASE WHEN follow_up_at >= ? THEN 0 ELSE 1 END',
                    [$today->toDateString()])
                ->orderByRaw(
                    'CASE WHEN follow_up_at >= ? THEN follow_up_at END ASC',
                    [$today->toDateString()])
                // V136: overdue block e recent date age —
                // old follow-up gulo 20-row cap kheye near-term
                // overdue list theke bad ditto.
                ->orderByRaw(
                    'CASE WHEN follow_up_at < ? THEN follow_up_at END DESC',
                    [$today->toDateString()])
                ->with('owner')->orderBy('id')
                ->limit($this->showAllFollowUps ? 100 : 20)->get()
                ->map(function (QuoteRequest $q) use ($today, $viewerManager, $viewerId) {
                    // V118: onner owned follow-up e WhatsApp
                    // button na (quote list er lock er motoi).
                    // V126: legacy closed follow-up e WhatsApp
                    // number beriye jeto.
                    $canEdit = ! $q->isClosed() && ($viewerManager
                        || $q->assigned_to === null
                        || (int) $q->assigned_to === $viewerId);

                    return [
                    'id' => $q->id,
                    // V121: locked follow-up eo legacy
                    // company/product e contact thakle masked.
                    'company' => $canEdit ? ($q->company ?: $q->name)
                        : \App\Support\ContactGuard::mask($q->company ?: $q->name),
                    'product' => $canEdit ? $q->product_name
                        : \App\Support\ContactGuard::mask($q->product_name),
                    'owner' => $q->owner?->name,
                    // V108: date-only field UTC midnight, $today Dhaka
                    // midnight — instant compare e "Today" asto na.
                    // V115: year chara purono overdue ar shamner
                    // January ek-i dekhaito.
                    'due_label' => $q->follow_up_at->toDateString() < $today->toDateString()
                        ? 'Overdue · '.$q->follow_up_at->format('d M Y')
                        : ($q->follow_up_at->toDateString() === $today->toDateString()
                            ? 'Today' : $q->follow_up_at->format('d M Y')),
                    // V120: legacy status e contact thakle
                    // follow-up list diye beriye jeto.
                    'status' => self::knownStatus($q->status,
                        ['new', 'reviewing', 'quoted', 'closed']),
                    // V119: button lukano chilo, kintu number
                    // Livewire snapshot e chole jeto.
                    'whatsapp' => $canEdit ? self::whatsapp($q->phone) : null,
                    'can_edit' => $canEdit,
                    'overdue' => $q->follow_up_at->toDateString() < $today->toDateString(),
                    ];
                })->all();
        }

        // V117: closed/onnor owned quote e dead edit form
        // dekhato, submit ei error. can_edit diye blade
        // form er bodle short note dekhabe. (Viewer hisab
        // V118 theke upore.)

        $this->total = (clone $query)->count();
        $this->lastPage = max(1, (int) ceil($this->total / 50));
        $this->page = min($this->page, $this->lastPage);
        $this->quotes = $query->with($hasSalesFields ? 'owner' : [])
            ->offset(($this->page - 1) * 50)->limit(50)->get()
            ->map(function (QuoteRequest $q) use ($viewerManager, $viewerId, $hasSalesFields) {
                $canEdit = $viewerManager
                    || (! $q->isClosed()
                        && ($q->assigned_to === null
                            || (int) $q->assigned_to === $viewerId));
                // V123: amount/currency can_edit diye gate
                // chilo na — onner locked quote er dam o
                // snapshot e jeto. Owner closed holeo nijer
                // dam dekhbe; owner chara closed hole na.
                $canSeeAmount = $viewerManager
                    || ($q->assigned_to !== null
                        && (int) $q->assigned_to === $viewerId)
                    || ($q->assigned_to === null
                        && ! $q->isClosed());
                $quantity = $q->quantity
                    ? rtrim(rtrim((string) $q->quantity, '0'), '.').' '.($q->unit ?: '')
                    : null;

                return [
                'can_edit' => $canEdit,
                'lock_label' => $q->isClosed()
                    ? 'Closed — ask OM to change.'
                    : 'Owner: '.($q->owner?->name ?? 'another person').' — ask OM to reassign.',
                'id' => $q->id,
                // V121: legacy short field e contact thakle
                // locked viewer raw peto (note V120 te masked
                // chilo). Owner/OM raw, baki masked.
                'company' => $canEdit ? ($q->company ?: $q->name)
                    : \App\Support\ContactGuard::mask($q->company ?: $q->name),
                'name' => $canEdit ? $q->name
                    : \App\Support\ContactGuard::mask($q->name),
                'country' => $canEdit ? $q->country
                    : \App\Support\ContactGuard::mask($q->country),
                'product' => $canEdit ? $q->product_name
                    : \App\Support\ContactGuard::mask($q->product_name),
                'quantity' => $canEdit ? $quantity
                    : \App\Support\ContactGuard::mask($quantity),
                // V119: locked quote er email/phone button e
                // lukano, snapshot e plain chilo — server ei null.
                'email' => $canEdit ? $q->email : null,
                'phone' => $canEdit ? $q->phone : null,
                'tel' => $canEdit ? self::tel($q->phone) : null,
                'whatsapp' => $canEdit ? self::whatsapp($q->phone) : null,
                // V121: message lomba text — sudhu contact
                // ongsho masked, baki lekha thakbe.
                'message' => $canEdit ? $q->message
                    : \App\Support\ContactGuard::maskText($q->message),
                // V120: legacy status raw beriye jeto.
                // V130: "Closed"/" quoted " chip e selected
                // dekhato na, confirm o bhul jaygay asto.
                'status' => self::knownStatus($q->status,
                    ['new', 'reviewing', 'quoted', 'closed']),
                'when' => $q->created_at?->diffForHumans(),
                'owner_id' => $hasSalesFields ? $q->assigned_to : null,
                'owner' => $hasSalesFields ? $q->owner?->name : null,
                // V107: inactive / onno-role owner owners list e
                // nai — select e na thakle "No owner" selected
                // dekhato ar Set owner dile owner muche jeto.
                // Blade current owner ke selected option hishebe
                // dekhabe (inactive hole label shoho).
                'owner_in_list' => $hasSalesFields
                    && in_array($q->assigned_to,
                        array_column($this->owners, 'id')),
                'owner_inactive' => $hasSalesFields
                    && $q->owner?->is_active === false,
                // V120: legacy note e phone/email thakle
                // locked viewer o raw peto. Owner/OM raw
                // (edit form e lagbe), baki masked.
                'note' => ! $hasSalesFields ? null
                    : ($canEdit ? $q->note
                        : \App\Support\ContactGuard::maskText($q->note)),
                // V122: legacy 0/negative amount form e boshe
                // note-only save o gt:0 te atke jeto.
                'amount' => $canSeeAmount && $hasSalesFields && $q->amount !== null && (float) $q->amount > 0
                    ? rtrim(rtrim((string) $q->amount, '0'), '.') : null,
                'currency' => $canSeeAmount && $hasSalesFields
                    ? ($q->currency ?: 'BDT') : 'BDT',
                // V124: locked quote er follow-up date form e
                // nai, kintu snapshot e chole jeto.
                'follow_up_at' => $hasSalesFields && $canEdit
                    ? $q->follow_up_at?->format('Y-m-d') : null,
                // V102/V120: stale-form guard er stamp
                // (updated_at + field hash, same-second o dhore).
                'updated_at' => \App\Support\StaleStamp::make(
                    $q, \App\Support\StaleStamp::QUOTE),
                'has_sales_fields' => $hasSalesFields,
                ];
            })->all();

        if (Schema::hasTable('contact_messages')) {
            // V120: future created_at message o list/total e asto.
            $this->contactTotal = ContactMessage::query()
                ->where(fn ($w) => $w->whereNull('created_at')->orWhere('created_at', '<=', now()))->count();
            // V99: latest 20 te purono "new" message hariye jeto
            // (20 ta replied ele). Actionable age: new (purono
            // age), tarpor read, tarpor replied.
            // V137: hasColumn + handler naam row proti na —
            // age ekbar check, naam ek query te preload.
            $hasHandledBy = Schema::hasColumn(
                'contact_messages', 'handled_by');
            $contactRows = ContactMessage::query()
                ->where(fn ($w) => $w->whereNull('created_at')->orWhere('created_at', '<=', now()))
                ->orderByRaw("CASE WHEN LOWER(TRIM(status)) = 'new' THEN 0 WHEN LOWER(TRIM(status)) = 'read' THEN 1 ELSE 2 END")
                ->orderByRaw("CASE WHEN LOWER(TRIM(status)) = 'new' THEN created_at END ASC")
                ->latest()->orderByDesc('id')
                ->limit($this->showAllContacts ? 200 : 20)->get();
            $handlers = $hasHandledBy
                ? User::withTrashed()->whereIn('id',
                    $contactRows->pluck('handled_by')
                        ->filter()->unique())
                    ->get()->keyBy('id')
                : collect();
            $this->contacts = $contactRows
                ->map(function (ContactMessage $c) use ($viewerManager, $viewerId, $hasHandledBy, $handlers) {
                    // V117: replied message e New/Read chip
                    // dead chilo (Sales tap ei error).
                    // V136: onno Sales claim korle contact
                    // details masked, owner naam dekhabe.
                    // V139: handler trashed/inactive/role-bodle
                    // gele controller claim khule dey (V138),
                    // kintu page ekhono locked dekhaito — chip
                    // dead, details masked, claim UI theke hoto
                    // na. Page eo ek-i alive hisab.
                    $handledBy = $hasHandledBy ? $c->handled_by : null;
                    $handler = $handledBy
                        ? ($handlers[$handledBy] ?? null) : null;
                    $handlerAlive = $handler && ! $handler->trashed()
                        && $handler->is_active !== false
                        && ($handler->is_admin
                            || in_array(self::rawRole($handler), [
                                StaffRole::SalesManager->value,
                                StaffRole::OperationManager->value], true));
                    $canEdit = $viewerManager
                        || (! $c->isReplied()
                            && (! $handledBy || ! $handlerAlive
                                || (int) $handledBy === $viewerId));

                    return [
                    'id' => $c->id,
                    // V121: replied message er legacy field eo
                    // contact thakle Sales raw peto; OM raw.
                    'company' => $canEdit ? ($c->company ?: $c->name)
                        : \App\Support\ContactGuard::mask($c->company ?: $c->name),
                    'country' => $canEdit ? $c->country
                        : \App\Support\ContactGuard::mask($c->country),
                    'subject' => $canEdit ? ($c->subject ?: $c->products)
                        : \App\Support\ContactGuard::maskText($c->subject ?: $c->products),
                    // V119: replied message eo contact button +
                    // snapshot e number chilo (duplicate reply).
                    'email' => $canEdit ? $c->email : null,
                    'phone' => $canEdit ? $c->phone : null,
                    'tel' => $canEdit ? self::tel($c->phone) : null,
                    'whatsapp' => $canEdit ? self::whatsapp($c->phone) : null,
                    'message' => $canEdit ? ($c->message ?? null)
                        : \App\Support\ContactGuard::maskText($c->message ?? null),
                    // V120: legacy status raw beriye jeto.
                    'status' => self::knownStatus($c->status,
                        ['new', 'read', 'replied']),
                    'can_edit' => $canEdit,
                    'owner' => $handlerAlive ? $handler->name : null,
                    'updated_at' => \App\Support\StaleStamp::make(
                        $c, \App\Support\StaleStamp::CONTACT),
                    'when' => $c->created_at?->diffForHumans(),
                    ];
                })->all();
        }
    }

    /** V130: known legacy status canonical, unknown masked. */
    protected static function knownStatus(?string $status, array $known): ?string
    {
        $norm = strtolower(trim((string) $status));

        return in_array($norm, $known, true)
            ? $norm
            : \App\Support\ContactGuard::mask($status);
    }

    /**
     * wa.me needs country code. V99: age jekono 0 diye suru
     * number BD banano hoto — UK buyer 07700... er price reply
     * BD stranger er kache jete parto. Sudhu strict BD mobile
     * (01[3-9]...) 880 hobe; +... / 00... international jemon
     * ache temon; baki guess na kore button nai.
     */
    protected static function whatsapp(?string $phone): ?string
    {
        // V108: Bangla/fullwidth digit number e button hariye jeto.
        $raw = trim(\App\Support\ContactGuard::normalize((string) $phone));
        // V116: letters or "/" (two numbers, "call office")
        // digit-strip into a stranger's wa.me. No button.
        if (preg_match('/[A-Za-z\/]/', $raw) === 1
            && preg_match('/\b(?:ext|extension)\.?\s*\d/i', $raw) !== 1) {
            return null;
        }
        // V106: extension shoho number ("+44 ... ext 89") digit
        // strip e onno subscriber er wa.me baniye dito — price
        // reply stranger er kache jete parto. Extension/comma/
        // semicolon thakle guess na, button nai (Call/Email ache).
        if (preg_match('/\b(?:ext|extension)\.?\s*\d/i', $raw) === 1
            || preg_match('/\bx\s*\d+\s*$/i', $raw) === 1
            // V107: "#89" extension digit strip e main number
            // er seshe lege onno subscriber er wa.me banato.
            || preg_match('/#\s*\d/', $raw) === 1
            || str_contains($raw, ',') || str_contains($raw, ';')) {
            return null;
        }
        // V102: country code er pore trunk (0) likhle
        // (+44 (0)7700...) wa.me vul number e jeto.
        $raw = preg_replace('/\(\s*0\s*\)/', '', $raw);
        $digits = preg_replace('/\D+/', '', $raw);
        // V112: "(+44) 7700..." lekha number e button hariye
        // jeto — plus bondhoni te thakleo international.
        if (preg_match('/^\(?\s*\+/', $raw) === 1) {
            // V107: "+01712345678" — plus er pore 0 mane
            // country code nai, local number. Guess kore
            // wa.me/017... banale vul manush pabe; button nai.
            if (str_starts_with($digits, '0')) {
                return null;
            }
            // Already international.
        } elseif (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
            // "00017..." o ek-i: 00 er pore trunk 0, desh nai.
            if (str_starts_with($digits, '0')) {
                return null;
            }
        } elseif (preg_match('/^01[3-9]\d{8}$/', $digits) === 1) {
            $digits = '880'.substr($digits, 1);
        } elseif (! str_starts_with($digits, '880')) {
            return null;
        }

        // V102/V107: +880 01712345678 / +44 07700 900123 /
        // +60 012-3456789 / +966 05... — porichito country
        // code er porer trunk 0 bad, na hole wa.me vul
        // number e jay. List er baire guess hobe na.
        // V112: India/Pakistan/Sri Lanka/Nepal/Australia/
        // NZ/France er trunk 0 o bad (na hole vul wa.me).
        // V116: more trunk-0 countries (DE/ID/KR/JP/VN/NL/BE/
        // CH/AT/SE/PL/TR/EG/ZA/NG/KE/IE...). Only listed codes
        // strip; e.g. Italy 39 keeps its significant 0.
        // V120: Israel 972, Cambodia 855, Finland 358,
        // Myanmar 95, Afghanistan 93 trunk 0 o bad. Kono
        // code onno code er prefix na, order e conflict nai.
        // V123: Taiwan 886, Laos 856, Morocco 212, Ghana
        // 233, China 86 trunk 0 o bad. 886/856/212/233 kono
        // purono code er prefix na, 86 o 84/82/81 theke alada.
        // V121: Singapore 65 / Poland 48 e trunk 0 nai —
        // 650.../480... strip korle onno subscriber er
        // wa.me hoto, tai button-i nai.
        // V124: Spain 34 / Greece 30 / Norway 47 / Denmark
        // 45 / Portugal 351 / Czech 420 / Latvia 371 /
        // Estonia 372 teo trunk 0 nai — code er por 0 mane
        // vul number, button nai.
        foreach (['650', '480', '340', '300', '470', '450',
            '3510', '4200', '3710', '3720'] as $noTrunk) {
            if (str_starts_with($digits, $noTrunk)) {
                return null;
            }
        }
        // V124: Croatia 385 / Serbia 381 / Ukraine 380 /
        // Bulgaria 359 / Slovakia 421 / Slovenia 386 /
        // Romania 40 trunk 0 o bad.
        foreach (['886', '880', '977', '972', '966', '971', '856', '855',
            '421', '386', '385', '381', '380', '359',
            '353', '358', '254', '233', '234', '212',
            '95', '94', '93', '92', '91', '90', '86', '84', '82', '81', '66', '63',
            '62', '64', '61', '60', '49', '46', '44',
            '43', '41', '40', '33', '32', '31', '27', '20'] as $code) {
            if (str_starts_with($digits, $code.'0')) {
                $digits = $code.substr($digits, strlen($code) + 1);
                break;
            }
        }

        $length = strlen($digits);
        // V116: BD number must be exactly 880 + 10 digits;
        // longer/shorter is a different subscriber, no button.
        // V131: 13 digit holeo subscriber 1[3-9] na hole BD
        // mobile na — vul number e wa.me button jeto.
        if (str_starts_with($digits, '880')
            && ! preg_match('/^8801[3-9]\d{8}$/', $digits)) {
            return null;
        }
        // V124: fixed-length desh e ek digit kom/beshi mane
        // onno subscriber — UK 44+10, France/Spain +9,
        // Greece +10, Portugal 351+9, Singapore 65+8,
        // Poland 48+9 na hole button nai.
        // V125: India/Pakistan/Sri Lanka/Nepal/Gulf/Russia o
        // fixed length — ek digit vul mane onno subscriber.
        // V127: baki trunk-strip desh o fixed length.
        // V130: Egypt/Japan/Korea/Belgium/Sweden/Italy/
        // Bulgaria/Laos o fixed length — ek digit kom/beshi
        // mane onno subscriber, button nai.
        foreach (['977' => 13, '972' => 12, '966' => 12, '971' => 12,
            '974' => 11, '968' => 11, '965' => 11, '973' => 11,
            '886' => 12, '856' => 13, '421' => 12, '380' => 12,
            '359' => 12, '353' => 12,
            '351' => 12, '254' => 12, '234' => 13, '233' => 12,
            // V137: Turkey +90 mobile mot 12 digit (13 na).
            '212' => 12, '93' => 11, '90' => 12, '86' => 13,
            '84' => 11, '82' => 12, '81' => 12, '66' => 11,
            '63' => 12, '61' => 11,
            '46' => 11, '44' => 12, '41' => 11, '40' => 11,
            '39' => 12, '386' => 11,
            '33' => 11, '34' => 11, '31' => 11, '32' => 11,
            '30' => 12,
            '27' => 11, '20' => 12, '65' => 10, '48' => 11,
            // V131: Norway/Denmark/Czech/Latvia/Hong Kong o
            // fixed length, map e chilo na.
            '420' => 12, '371' => 11, '852' => 11,
            '47' => 10, '45' => 10,
            '94' => 11,
            '92' => 12, '91' => 12, '7' => 11] as $code => $exact) {
            if (str_starts_with($digits, (string) $code)
                && $length !== $exact) {
                return null;
            }
        }
        // V125: +7 8... trunk-8 form, asol number na.
        if (str_starts_with($digits, '78')) {
            return null;
        }
        // V124: NANP (+1) thik 11 digit, area/exchange code
        // 0/1 diye suru hoy na — na hole vul wa.me.
        if (str_starts_with($digits, '1')
            && ($length !== 11
                || $digits[1] === '0' || $digits[1] === '1'
                || $digits[4] === '0' || $digits[4] === '1')) {
            return null;
        }

        return $length >= 10 && $length <= 15 ? $digits : null;
    }

    /**
     * V116: raw phone in tel: href broke on spaces/ext text.
     * Sanitized: leading + and digits, extension as ;ext=,
     * hidden when fewer than 7 digits.
     */
    protected static function tel(?string $phone): ?string
    {
        $raw = trim(\App\Support\ContactGuard::normalize((string) $phone));
        $extension = null;
        if (preg_match('/(?:\bext\.?|\bextension|#|\bx)\s*(\d{1,6})\s*$/i', $raw, $m) === 1) {
            $extension = $m[1];
            $raw = trim(substr($raw, 0, -strlen($m[0])));
        }
        if (preg_match('/[A-Za-z]/', $raw) === 1) {
            return null;
        }
        // V117: "01712-345678, 99" / "1234567/7654321" digit
        // jora lege onno number e dial hoto.
        if (preg_match('/[,;\/]/', $raw) === 1) {
            return null;
        }
        // V125: "+44 (0)7700..." Call e trunk 0 shoho dial
        // hoto; local UK/BD chara bare number BD theke vul
        // jaygay jeto. (0) bad, +0 / choto number e button na.
        $raw = preg_replace('/\(\s*0\s*\)/', '', $raw);
        $digits = preg_replace('/\D+/', '', $raw);
        $plus = preg_match('/^\(?\s*\+/', $raw) === 1 ? '+' : '';
        if ($plus === '+' && str_starts_with($digits, '0')) {
            return null;
        }
        if ($plus === '' && str_starts_with($digits, '00')) {
            $plus = '+';
            $digits = substr($digits, 2);
            if (str_starts_with($digits, '0')) {
                return null;
            }
        }
        if ($plus === '' && preg_match('/^8801[3-9]\d{8}$/', $digits)) {
            $plus = '+';
        }
        if ($plus === '') {
            // Bare local sudhu BD mobile holei dial thik hobe.
            if (! preg_match('/^01[3-9]\d{8}$/', $digits)) {
                return null;
            }
        } elseif (strlen($digits) < 10 || strlen($digits) > 15) {
            return null;
        }

        return $plus.$digits.($extension !== null ? ';ext='.$extension : '');
    }
}
