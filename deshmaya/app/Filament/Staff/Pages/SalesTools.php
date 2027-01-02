<?php

namespace App\Filament\Staff\Pages;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\DailyUpdate;
use App\Models\GreetingReminder;
use App\Models\PriceNote;
use App\Models\Product;
use App\Models\QaReview;
use App\Models\QualityCheck;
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

    /** V189: due-soon main list e jotogulo sotti dekhacche. */
    public int $dueGreetingsInMain = 0;

    public static function canAccess(): bool
    {
        $user = Auth::user();

        // V152: inactive Sales er canAccess o bondho
        // (BD/Quality page er motoi, defence-in-depth).
        return (bool) $user && $user->is_active !== false
            && ($user->is_admin
            || in_array(self::rawRole($user), [
                StaffRole::SalesManager->value,
                StaffRole::OperationManager->value], true));
    }

    /** V139: legacy invalid role string e enum cast 500 dito. */
    protected static function rawRole($user): ?string
    {
        // V188: legacy casing/space known role-i (User e ek jayga).
        return \App\Models\User::normalizeRoleValue(
            $user?->getAttributes()['role'] ?? null);
    }

    /**
     * V143: row er field gulay bhag kora contact — prottek
     * field alada mask pass kore, kintu eksathe dekhale
     * jora lege jay. Puro row + prottek jora (duita order
     * ei) maskSplitRow diye check, Hidden hole tai thakbe.
     * Ei page er price note/shipment sobar jonnoi masked,
     * tai ekhane owner exception nai.
     */
    protected static function maskSplitFields(array $raw, array $masked): array
    {
        // V214: page-level pair loop maskSplitRow er bhetorer
        // pair/triple check-i abar korto (50 row te ~1.9s).
        // Ek call ei sob fragment check hoy.
        return \App\Support\ContactGuard::maskSplitRow($raw, $masked);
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

        // V189: NBSP/ZWSP padding eo param kaj korbe.
        $this->showAllProducts = \App\Support\TextGuard::normKey(\App\Support\QueryParam::string(request()->query('products'))) === 'all';
        // V189: NBSP/ZWSP padding eo param kaj korbe.
        $this->showAllShipments = \App\Support\TextGuard::normKey(\App\Support\QueryParam::string(request()->query('shipments'))) === 'all';
        // V189: NBSP/ZWSP padding eo param kaj korbe.
        $this->showAllNotes = \App\Support\TextGuard::normKey(\App\Support\QueryParam::string(request()->query('notes'))) === 'all';
        // V189: NBSP/ZWSP padding eo param kaj korbe.
        $this->showAllCalendar = \App\Support\TextGuard::normKey(\App\Support\QueryParam::string(request()->query('calendar'))) === 'all';
        // V189: NBSP/ZWSP padding eo param kaj korbe.
        $this->showAllGreetings = \App\Support\TextGuard::normKey(\App\Support\QueryParam::string(request()->query('greetings'))) === 'all';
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
            // V162: creator soft-delete hole naam faka
            // dekhato — withTrashed diye ano.
            $notes = PriceNote::query()->with(['product',
                'creator' => fn ($q) => $q->withTrashed()])
                ->tap($notFutureNote)
                ->orderByRaw('created_at is null')
                ->latest()->orderByDesc('id')
                ->limit($this->showAllNotes ? 200 : 20)->get();
            // V163: ek-i masked naam er product ekadhik hole
            // note list/banner e konta bojha jeto na — select
            // er motoi normKey count, duplicate hole #id.
            // Inactive shoho sob product (note inactive er o
            // hote pare, banner eo twin thakle ambiguity).
            // V194: suffix label asol "Mango #5" namer sathe
            // mile jeto — sob product label ekbare unique
            // koro (options er uniqueLabels er motoi).
            $labelRows = Product::query()->get(['id', 'name'])
                ->map(function (Product $p) {
                    $name = \App\Support\ContactGuard::mask($p->name);

                    return ['id' => $p->id,
                        'name' => trim((string) $name) === ''
                            ? 'Hidden #'.$p->id : (string) $name];
                })->all();
            $labelCounts = array_count_values(array_map(
                fn ($n) => \App\Support\TextGuard::nameKey($n),
                array_column($labelRows, 'name')));
            foreach ($labelRows as $i => $row) {
                if (($labelCounts[\App\Support\TextGuard::nameKey($row['name'])] ?? 0) > 1) {
                    $labelRows[$i]['name'] = $row['name'].' #'.$row['id'];
                }
            }
            $productLabels = array_column(
                self::uniqueLabels($labelRows), 'name', 'id');
            $productLabel = function (?Product $product) use ($productLabels): string {
                if (! $product) {
                    return 'Product';
                }

                return $productLabels[$product->id]
                    ?? (string) \App\Support\ContactGuard::mask($product->name);
            };
            $this->priceNotes = $notes->map(function (PriceNote $note) use ($productLabel) {
                $row = [
                'id' => $note->id,
                'mine' => (int) $note->created_by === (int) Auth::id(),
                // V117: inactive product er note o label chara
                // current price mone hoto.
                // V121: legacy product name e contact thakle masked.
                'product' => $note->product
                    ? $productLabel($note->product)
                        .($note->product->is_active ? '' : ' (inactive)')
                    : 'Product removed',
                // V120: legacy price note e contact thakle
                // sob Sales raw peto.
                'note' => \App\Support\ContactGuard::maskText($note->note),
                // V145: creator naam-i contact hole raw jeto.
                'by' => \App\Support\ContactGuard::mask($note->creator?->name),
                'when' => $note->created_at?->diffForHumans(),
                ];
                // V143: product/note/by te bhag kora contact
                // alada mask pass kore jora lege dekhaito.
                $masked = self::maskSplitFields(
                    ['product' => $note->product?->name,
                        'note' => $note->note,
                        'by' => $note->creator?->name],
                    ['product' => $row['product'],
                        'note' => $row['note'],
                        'by' => $row['by']]);

                return array_merge($row, $masked);
            })->all();
            foreach ($notes as $note) {
                // V107: sudhu text na, id+mine o rakho — product
                // row thekeo delete kora jabe (niche dekho).
                $latestNotes[$note->product_id] ??= [
                    'id' => $note->id,
                    'note' => \App\Support\ContactGuard::maskText($note->note),
                    // V143: product row te split check er jonno
                    // raw note (local, page e jay na).
                    'note_raw' => $note->note,
                    'mine' => (int) $note->created_by === (int) Auth::id(),
                    'when' => $note->created_at?->diffForHumans(),
                    'by' => \App\Support\ContactGuard::mask($note->creator?->name),
                    'by_raw' => $note->creator?->name,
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
                ->with(['creator' => fn ($q) => $q->withTrashed()])
                ->get() as $note) {
                $latestNotes[$note->product_id] = [
                    'id' => $note->id,
                    'note' => \App\Support\ContactGuard::maskText($note->note),
                    'note_raw' => $note->note,
                    'mine' => (int) $note->created_by === (int) Auth::id(),
                    // V115: row te date/author na thakle mash
                    // purono note ajker price mone hoto.
                    'when' => $note->created_at?->diffForHumans(),
                    'by' => \App\Support\ContactGuard::mask($note->creator?->name),
                    'by_raw' => $note->creator?->name,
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
                $banner = [
                    // V121: banner eo legacy product name masked.
                    // V163: duplicate naam hole #id (list er motoi).
                    'product' => $productLabel($newest->product),
                    'note' => \App\Support\ContactGuard::maskText($newest->note),
                    'when' => $newest->created_at->diffForHumans(),
                ];
                // V143: banner eo bhag kora contact jora na.
                $this->newPriceNote = array_merge($banner,
                    self::maskSplitFields(
                        ['product' => $newest->product?->name,
                            'note' => $newest->note],
                        ['product' => $banner['product'],
                            'note' => $banner['note']]));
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
                    // V157: whitespace name faka option hoto.
                    'name' => $name === 'Hidden' || trim((string) $name) === ''
                        ? 'Hidden #'.$product->id : $name,
                ];
            })->all();
        // V124: ek-i namer duita product select e alada
        // bojha jeto na — price note vul product e porto.
        // V145: case/space variant product o ek-i dekhay.
        $optionNameCounts = array_count_values(array_map(
            fn ($n) => \App\Support\TextGuard::nameKey($n),
            array_column($this->productOptions, 'name')));
        foreach ($this->productOptions as $i => $option) {
            if (($optionNameCounts[\App\Support\TextGuard::nameKey($option['name'])] ?? 0) > 1) {
                $this->productOptions[$i]['name'] =
                    $option['name'].' #'.$option['id'];
            }
        }
        // V193: suffix deya label asol "Mango #5" namer sathe
        // mile jeto — jotokhon unique na hoy #id jog hobe.
        $this->productOptions = self::uniqueLabels($this->productOptions);

        // V109: limit(100) chupchap katto — total blade e bole dao.
        $this->productsTotal = Product::query()->active()->count();
        $this->products = Product::query()->active()->ordered()
            ->with('category')->limit($this->showAllProducts ? 300 : 100)->get()
            ->map(function (Product $product) use ($latestNotes, $hasStock) {
                // V157: whitespace stock truthy bole unknown hoto
                // na, blank option + save e validation error dito.
                // V189: NBSP-only stock o unknown-i.
                $stockRaw = $hasStock
                    && trim((string) $product->stock_status) !== ''
                    && ! \App\Support\TextGuard::invisibleOnly(
                        (string) $product->stock_status)
                    ? $product->stock_status : 'unknown';
                // V185: legacy casing raw dekhaito ('OUT OF
                // STOCK', ' Available ') — known hole select
                // er-i label, unknown hole porishkar casing.
                // V188: 'out of stock'/'out-of-stock' known-i.
                // V189: NBSP separator/padding eo known stock
                // (normKey NBSP ke space kore).
                // V197: 'out of stock.' punctuation shoho
                // unknown hoye jeto.
                $stockKey = \App\Support\TextGuard::statusKey(
                    (string) $stockRaw);
                $stockLabel = [
                    'unknown' => 'Unknown',
                    'available' => 'Available',
                    'low' => 'Low',
                    'out_of_stock' => 'Out of stock',
                ][$stockKey] ?? ucwords(\App\Support\TextGuard::normKey(
                    str_replace('_', ' ', (string) $stockRaw)));
                $row = [
                'id' => $product->id,
                // V121: legacy product/category name e
                // contact thakle snapshot e raw jeto.
                // V157: whitespace name faka heading hoto.
                'name' => ($maskedName = \App\Support\ContactGuard::mask($product->name)) === 'Hidden'
                    || trim((string) $maskedName) === ''
                    ? 'Hidden #'.$product->id : $maskedName,
                'category' => \App\Support\ContactGuard::mask(
                    $product->category?->name),
                // No price field exists: honest label, never invented.
                'price_label' => 'Price on request',
                // V120: legacy stock value form value te raw
                // beriye jeto — shipment er moto token pathao,
                // label masked.
                // V189: known hole canonical token-i (NBSP
                // variant e legacy duplicate option na).
                'stock_status' => in_array($stockKey,
                        Product::STOCK_STATUSES, true)
                    ? $stockKey
                    : \App\Support\ContactGuard::statusToken(
                        $stockRaw, Product::STOCK_STATUSES),
                // V144: legacy ' Available ' o known stock-i.
                'stock_known' => ! $hasStock
                    || in_array($stockKey,
                        Product::STOCK_STATUSES, true),
                'stock_label' => \App\Support\ContactGuard::mask(
                    $stockLabel),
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
                ];
                // V143: product row te name/category/stock/
                // price note/by eksathe — bhag kora contact
                // jora lege dekhaito.
                $masked = self::maskSplitFields(
                    ['name' => $product->name,
                        'category' => $product->category?->name,
                        'stock_label' => $stockLabel,
                        'price_note' => $latestNotes[$product->id]['note_raw'] ?? null,
                        'price_note_by' => $latestNotes[$product->id]['by_raw'] ?? null],
                    ['name' => $row['name'],
                        'category' => $row['category'],
                        'stock_label' => $row['stock_label'],
                        'price_note' => $row['price_note'],
                        'price_note_by' => $row['price_note_by']]);
                if (($masked['name'] ?? null) === 'Hidden') {
                    $masked['name'] = 'Hidden #'.$product->id;
                }

                return array_merge($row, $masked);
            })->all();
        // V157: ek-i namer product row alada bojha jeto na —
        // stock/price-note vul product e save hote parto.
        // V180: twin cap-100 er baire thakle row te #id asto
        // na (select e asto) — sob active count reuse.
        $rowNameCounts = $optionNameCounts;
        foreach ($this->products as $i => $productRow) {
            if (($rowNameCounts[\App\Support\TextGuard::nameKey(
                    $productRow['name'])] ?? 0) > 1) {
                $this->products[$i]['name'] =
                    $productRow['name'].' #'.$productRow['id'];
            }
        }
        $this->products = self::uniqueLabels($this->products);
    }

    /** V193: label unique na hole #id jog kore unique koro. */
    protected static function uniqueLabels(array $rows): array
    {
        for ($guard = 0; $guard < 5; $guard++) {
            $counts = array_count_values(array_map(
                fn ($n) => \App\Support\TextGuard::nameKey($n),
                array_column($rows, 'name')));
            $changed = false;
            foreach ($rows as $i => $row) {
                if (($counts[\App\Support\TextGuard::nameKey($row['name'])] ?? 0) > 1) {
                    $rows[$i]['name'] = $row['name'].' #'.$row['id'];
                    $changed = true;
                }
            }
            if (! $changed) {
                break;
            }
        }

        return $rows;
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
        $shipmentRows = Shipment::query()->tap($notFuture)
            ->orderByRaw("CASE WHEN ".\App\Support\TextGuard::sqlStatusKey('status')." = 'delivered' THEN 1 ELSE 0 END")
            ->orderByRaw($dateExpr.' is null')
            // V117: delivered block e purono age chilo —
            // cap e notun delivered lukiye jeto. Delivered
            // notun age, baki ETA age.
            ->orderByRaw("CASE WHEN ".\App\Support\TextGuard::sqlStatusKey('status')." = 'delivered' THEN ".$dateExpr.' END desc')
            ->orderByRaw("CASE WHEN ".\App\Support\TextGuard::sqlStatusKey('status')." <> 'delivered' THEN ".$dateExpr.' END asc')
            ->orderBy('id')
            ->limit($this->showAllShipments ? 200 : 50)->get();
        // V167: held shipment e latest hold QualityCheck
        // note-i hold reason — age card e sudhu "Held"
        // dekhato, keno held Sales janto na.
        $holdNotes = [];
        $heldIds = $shipmentRows
            ->filter(fn (Shipment $s) => \App\Support\TextGuard::statusKey(
                (string) $s->status) === 'held')
            ->pluck('id')->all();
        if ($heldIds !== [] && Schema::hasTable('quality_checks')) {
            $holdChecks = [];
            foreach (QualityCheck::query()
                ->whereIn('shipment_id', $heldIds)
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('decision')." = 'hold'")
                ->where(fn ($w) => $w->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()))
                ->orderByDesc('id')->get() as $check) {
                $holdChecks[$check->shipment_id] ??= $check;
            }
            // V170: ager hold cycle er QC reason notun hold e
            // current bole dekhato. Majhe release audit ba
            // notun non-hold QC decision thakle purono reason
            // na — sudhu cholti cycle er tai.
            $releasedAt = [];
            if (Schema::hasTable('audit_logs')) {
                foreach (\App\Models\AuditLog::query()
                    ->where('action', 'shipment.quality_hold_released')
                    ->where('subject_type', Shipment::class)
                    ->whereIn('subject_id', $heldIds)
                    ->orderByDesc('id')->get() as $log) {
                    $releasedAt[$log->subject_id] ??= $log->created_at;
                }
            }
            $latestDecision = [];
            foreach (QualityCheck::query()
                ->whereIn('shipment_id', $heldIds)
                ->where(fn ($w) => $w->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()))
                ->orderByDesc('id')->get() as $check) {
                $latestDecision[$check->shipment_id] ??= $check;
            }
            foreach ($holdChecks as $shipmentId => $check) {
                $released = $releasedAt[$shipmentId] ?? null;
                if ($released && $check->created_at
                    && $released->gte($check->created_at)) {
                    continue;
                }
                $latest = $latestDecision[$shipmentId] ?? null;
                if ($latest && $latest->id !== $check->id) {
                    continue;
                }
                $holdNotes[$shipmentId] = $check->note;
            }
        }
        $this->shipments = $shipmentRows
            ->map(function (Shipment $shipment) use ($holdNotes) {
                // V157: whitespace twin fallback atkato, asol
                // product_name/destination faka dekhato.
                // V189: NBSP-only twin fallback atkato.
                $rawProduct = trim((string) $shipment->product) !== ''
                    && ! \App\Support\TextGuard::invisibleOnly(
                        (string) $shipment->product)
                    ? $shipment->product : $shipment->product_name;
                $rawCountry = trim((string) $shipment->country) !== ''
                    && ! \App\Support\TextGuard::invisibleOnly(
                        (string) $shipment->country)
                    ? $shipment->country : $shipment->destination;
                $row = [
                'id' => $shipment->id,
                // V103: BD-field shipment (product_name/destination/
                // arrival_date) Sales e faka dekhato.
                // V120: legacy product/country te contact
                // thakle raw beriye jeto.
                // V187: duita twin-i whitespace hole faka.
                'product' => \App\Support\ContactGuard::mask($rawProduct) ?: 'Product?',
                'country' => \App\Support\ContactGuard::mask($rawCountry) ?: 'Country?',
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
                // V167: hold reason o masked (note er motoi).
                'hold_reason' => \App\Support\ContactGuard::maskText(
                    $holdNotes[$shipment->id] ?? null),
                // V107/V120: shipment stale-form guard er stamp.
                'updated_at' => \App\Support\StaleStamp::make(
                    $shipment, \App\Support\StaleStamp::SHIPMENT),
                ];
                // V143: product/country/status/note e bhag
                // kora contact jora lege dekhaito (sob Sales/
                // OM er jonnoi masked chilo, exception nai).
                $masked = self::maskSplitFields(
                    ['product' => $rawProduct,
                        'country' => $rawCountry,
                        'status' => $shipment->status,
                        'note' => $shipment->note,
                        // V167: hold reason eo bhag contact
                        // jora lege dekhte pare.
                        'hold_reason' => $holdNotes[$shipment->id] ?? null],
                    ['product' => $row['product'],
                        'country' => $row['country'],
                        'status' => $row['status'],
                        'note' => $row['note'],
                        'hold_reason' => $row['hold_reason']]);

                return array_merge($row, $masked);
            })->all();
    }

    protected function loadTarget($user, $today): void
    {
        $month = $today->format('Y-m');
        $targetQuotes = 0;
        if (Schema::hasTable('sales_targets')) {
            // V195: padded legacy month o target dekhabe.
            // V207: punctuation month o (sqlMonthKey).
            // V216: tab/Bengali-digit month SQL miss korto,
            // target 0 dekhaito — PHP monthKey filter.
            $targetQuotes = (int) (SalesTarget::query()
                ->where('user_id', $user->id)->orderBy('id')->get()
                ->first(fn ($t) => \App\Support\TextGuard::monthKey(
                    (string) $t->month) === $month)
                ?->target_quotes ?? 0);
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
            $closed = (clone $mine)->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'closed'")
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
            $quoted = (clone $mine)->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'quoted'")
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
            // V148: future created_at task weekly count eo
            // asto (home/calendar e bad chilo).
            $mine = Task::query()->where('assigned_to', $user->id)
                ->where(fn ($q) => $q->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()));
            $weekly['tasks_done'] = (clone $mine)
                // V131: legacy 'Approved' done count e asto na.
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'approved'")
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
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'closed'")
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
                // V189: 'half day'/'half-day' o present-i.
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('present','late','half_day')")
                // V152: duplicate session row e "Days present"
                // 7 din er window te 8+ hoto — din gono.
                ->distinct()->count('work_date');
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
        // V147: future task calendar/scorecard eo na (home er moto).
        // V189: null-status open task NOT IN e hariye jeto.
        $this->calendarTotal = Task::query()->where('assigned_to', $user->id)
            ->where(fn ($q) => $q->whereNull('created_at')
                ->orWhere('created_at', '<=', now()))
            ->where(fn ($w) => $w->whereNull('status')
                ->orWhereRaw(\App\Support\TextGuard::sqlStatusKey('status')." NOT IN ('approved','cancelled')"))
            ->count();
        // V114: actionable age — 100 waiting task cap kheye
        // kal due actionable task lukiye dito.
        $tasks = Task::query()->where('assigned_to', $user->id)
            ->where(fn ($q) => $q->whereNull('created_at')
                ->orWhere('created_at', '<=', now()))
            ->where(fn ($w) => $w->whereNull('status')
                ->orWhereRaw(\App\Support\TextGuard::sqlStatusKey('status')." NOT IN ('approved','cancelled')"))
            // V189: 'qa review'/'qa-review' o waiting-i.
            ->orderByRaw("CASE WHEN ".\App\Support\TextGuard::sqlStatusKey('status')." IN ('submitted','qa_review') THEN 1 ELSE 0 END")
            ->orderByRaw('due_at is null')->orderBy('due_at')
            ->limit($this->showAllCalendar ? 300 : 100)->get();
        $this->calendarShown = $tasks->count();

        $groups = [];
        foreach ($tasks as $task) {
            // V103: due_at UTC stored; grouping/label Dhaka te.
            $dueDhaka = $task->due_at?->copy()->setTimezone('Asia/Dhaka');
            // V115: waiting + no deadline "No deadline" e jeto,
            // review wait bujha jeto na. Waiting age.
            // V197: 'submitted.' waiting na hoye Overdue hoto.
            if (in_array(\App\Support\TextGuard::statusKey(
                    (string) $task->status),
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
            // V147: title/status bhag kora contact o check.
            $maskedCal = \App\Support\ContactGuard::maskSplitRow(
                ['title' => $task->title, 'status' => $task->statusLabel()],
                ['title' => \App\Support\ContactGuard::maskText($task->title),
                    'status' => \App\Support\ContactGuard::mask($task->statusLabel())]);
            $groups[$label][] = [
                'title' => $maskedCal['title'],
                'status' => $maskedCal['status'],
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

        // V148: future created_at task scorecard count eo
        // asto (waiting e guard chilo, done/on-time e na).
        $mine = Task::query()->where('assigned_to', $user->id)
            ->where(fn ($q) => $q->whereNull('created_at')
                ->orWhere('created_at', '<=', now()));
        $approved = (clone $mine)
            ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'approved'");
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
            ->where(fn ($q) => $q->whereNull('created_at')
                ->orWhere('created_at', '<=', now()))
            // V189: separator variant waiting o count e.
            ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('submitted','qa_review')")->count();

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

    /** V187: legacy 'new year'/'new-year'/blank type key. */
    protected static function greetingTypeKey(?string $type): string
    {
        // V190: NBSP type ("new\u{00A0}year") annual hoto na.
        $key = \App\Support\TextGuard::statusKey($type);

        return $key === '' ? 'greeting' : $key;
    }

    protected function loadGreetings($user, $today): void
    {
        if (! Schema::hasTable('greeting_reminders')) {
            return;
        }
        // V98: past reminder 100 ta hole samner due reminder
        // window er baire pore list/Due soon theke hariye jeto.
        // Upcoming age (100), tarpor recent past (20).
        // V157: legacy datetime-stored remind_on string compare
        // e due-soon count theke bad porto — whereDate.
        // V165: future created_at reminder o list/total/
        // due-soon e asto (baki Sales list er motoi bad).
        $notFuture = fn ($q) => $q->where(fn ($w) => $w
            ->whereNull('created_at')
            ->orWhere('created_at', '<=', now()));
        $upcoming = GreetingReminder::query()->where('user_id', $user->id)
            ->tap($notFuture)
            ->whereDate('remind_on', '>=', $today->toDateString())
            ->orderBy('remind_on')->orderBy('id')
            ->limit($this->showAllGreetings ? 300 : 100)->get();
        // V171: birthday/new_year proti bochor — past date
        // hole next occurrence upcoming e asbe, past list e na.
        // V174: annual past er remind_on display er jonno
        // next occurrence e bodle jay — stale stamp stored
        // date diyei age baniye rakho, na hole edit form
        // sobsomoy stale dekhabe.
        $annualStamps = [];
        // V175: legacy annual future year e stored thakle
        // (2028-01-20) list e oi bochor-i dekhato, Due soon
        // eo asto na — past annual er motoi next occurrence
        // dekhabe, stamp stored date diyei.
        foreach ($upcoming as $r) {
            if (in_array(self::greetingTypeKey($r->type),
                    ['birthday', 'new_year'], true)
                && $r->remind_on
                && $r->remind_on->toDateString()
                    > self::nextAnnual($r->remind_on, $today)
                        ->toDateString()) {
                $annualStamps[$r->id] = \App\Support\StaleStamp::make(
                    $r, \App\Support\StaleStamp::GREETING);
                $r->remind_on = self::nextAnnual($r->remind_on, $today);
            }
        }
        // V178: age limit(300) orderBy id — 300 er beshi annual
        // thakle porer gula Due soon count/list theke hariye
        // jeto (undercount). Ekhon chunk scan: list er jonno
        // sobcheye kacher 300, Due soon er jonno full count +
        // kacher 20 — memory halka, count thik.
        $dueLimit = $today->copy()->addDays(30)->toDateString();
        $annualPast = collect();
        $dueAnnual = collect();
        $dueAnnualTotal = 0;
        GreetingReminder::query()
            ->where('user_id', $user->id)->tap($notFuture)
            ->whereRaw(\App\Support\TextGuard::sqlStatusKey('type')
                ." IN ('birthday', 'new_year')")
            ->whereDate('remind_on', '<', $today->toDateString())
            ->chunkById(500, function ($chunk) use (
                &$annualPast, &$dueAnnual, &$dueAnnualTotal,
                &$annualStamps, $today, $dueLimit) {
                foreach ($chunk as $r) {
                    $annualStamps[$r->id] = \App\Support\StaleStamp::make(
                        $r, \App\Support\StaleStamp::GREETING);
                    $r->remind_on = self::nextAnnual($r->remind_on, $today);
                    $annualPast->push($r);
                    if ($r->remind_on->toDateString() <= $dueLimit) {
                        $dueAnnualTotal++;
                        $dueAnnual->push($r);
                    }
                }
                $annualPast = $annualPast
                    ->sortBy(fn ($r) => sprintf('%s-%010d', $r->remind_on->toDateString(), $r->id)) // V192 id numeric order
                    ->take(300)->values();
                $dueAnnual = $dueAnnual
                    ->sortBy(fn ($r) => sprintf('%s-%010d', $r->remind_on->toDateString(), $r->id)) // V192 id numeric order
                    ->take(20)->values();
            });
        // V187: future-year annual stored date diye cap-100
        // er baire porto — next occurrence kal holeo main
        // list e asto na. Past annual er moto chunk scan
        // kore normalize kore merge.
        $futureAnnual = collect();
        GreetingReminder::query()
            ->where('user_id', $user->id)->tap($notFuture)
            ->whereRaw(\App\Support\TextGuard::sqlStatusKey('type')
                ." IN ('birthday', 'new_year')")
            ->whereDate('remind_on', '>=', $today->toDateString())
            ->chunkById(500, function ($chunk) use (
                &$futureAnnual, &$annualStamps, $today) {
                foreach ($chunk as $r) {
                    $annualStamps[$r->id] ??= \App\Support\StaleStamp::make(
                        $r, \App\Support\StaleStamp::GREETING);
                    $r->remind_on = self::nextAnnual($r->remind_on, $today);
                    $futureAnnual->push($r);
                }
                $futureAnnual = $futureAnnual
                    ->sortBy(fn ($r) => sprintf('%s-%010d', $r->remind_on->toDateString(), $r->id)) // V192 id numeric order
                    ->take(300)->values();
            });
        $upcoming = $upcoming->concat($futureAnnual)->unique('id')
            ->concat($annualPast)
            ->sortBy(fn ($r) => sprintf('%s-%010d', $r->remind_on->toDateString(), $r->id)) // V192 id numeric order
            ->take($this->showAllGreetings ? 300 : 100)->values();
        $past = GreetingReminder::query()->where('user_id', $user->id)
            ->tap($notFuture)
            // V179: type faka (null) past reminder list theke
            // hariye jeto, total e thakto — edit/delete hoto na.
            ->where(fn ($w) => $w->whereNull('type')
                ->orWhereRaw(\App\Support\TextGuard::sqlStatusKey('type')
                    ." NOT IN ('birthday', 'new_year')"))
            ->whereDate('remind_on', '<', $today->toDateString())
            ->orderByDesc('remind_on')->orderByDesc('id')
            ->limit($this->showAllGreetings ? 100 : 20)->get();
        $rows = $upcoming->concat($past)
            ->map(function (GreetingReminder $reminder)
                use ($today, $annualStamps) {
                // V186: legacy casing/space shoho type raw
                // dekhato (' BIRTHDAY ', 'NEW_YEAR') — known
                // hole select er-i label, faka hole DB default
                // 'greeting', unknown porishkar casing e.
                $typeKey = self::greetingTypeKey($reminder->type);
                $typeLabel = [
                    '' => 'Greeting',
                    'greeting' => 'Greeting',
                    'birthday' => 'Birthday',
                    'eid' => 'Eid',
                    'new_year' => 'New year',
                    'festival' => 'Festival',
                    'other' => 'Other',
                ][$typeKey] ?? ucwords(\App\Support\TextGuard::normKey(
                    str_replace('_', ' ', (string) $reminder->type)));

                return [
                'id' => $reminder->id,
                'name' => $reminder->name,
                // V188: whitespace name heading/aria faka korto;
                // edit prefill raw-i thakbe, display alada.
                'display_name' => trim((string) $reminder->name) !== ''
                    && ! \App\Support\TextGuard::invisibleOnly((string) $reminder->name)
                    ? $reminder->name : 'Name?',
                // V121: legacy greeting type e contact
                // thakle snapshot e raw jeto.
                'type' => \App\Support\ContactGuard::mask($typeLabel),
                'date' => $reminder->remind_on->format('d M Y'),
                // V168: edit form er raw value.
                'date_value' => $reminder->remind_on->toDateString(),
                // V182: legacy casing/space shoho known type
                // preselect hobe, 'Current:' duplicate na.
                'type_value' => in_array($typeKey,
                    GreetingReminder::TYPES, true)
                    ? $typeKey : '',
                // V174: second-precision updated_at na, field
                // hash shoho stale stamp (stock/shipment er moto).
                'updated_at' => $annualStamps[$reminder->id]
                    ?? \App\Support\StaleStamp::make(
                        $reminder, \App\Support\StaleStamp::GREETING),
                'note' => $reminder->note,
                // V97: past reminder "Due soon" na.
                // V108: date-string compare — thik 30 din porer
                // reminder instant compare e bad porto.
                'due_soon' => $reminder->remind_on->toDateString() >= $today->toDateString()
                    && $reminder->remind_on->toDateString() <= $today->copy()->addDays(30)->toDateString(),
                ];
            })->all();

        // V110: upcoming 100 / past 20 cap silent chilo.
        // V194: null remind_on row list e nai, total eo
        // gonbe na ("Showing X of X+1" hoto).
        $this->greetingsTotal = GreetingReminder::query()
            ->where('user_id', $user->id)->tap($notFuture)
            ->whereNotNull('remind_on')->count();
        $this->greetings = $rows;
        // V189: blade "full list below" sudhu tokhoni bolbe
        // jokhon due total main list ei sotti ache.
        $this->dueGreetingsInMain = collect($rows)
            ->where('due_soon', true)->count();
        // V116: Due soon from its own query — a due reminder
        // beyond the loaded list cap was missed.
        // V119: due-soon list cap chara chilo — shoto reminder
        // page bhore dito. 20 + total.
        $dueQuery = GreetingReminder::query()
            ->where('user_id', $user->id)->tap($notFuture)
            ->whereDate('remind_on', '>=', $today->toDateString())
            ->whereDate('remind_on', '<=',
                $today->copy()->addDays(30)->toDateString());
        // V178: past annual er due count/list uporer chunk
        // scan thekei ashe ($dueAnnualTotal/$dueAnnual).
        // V175: future year e stored annual er next
        // occurrence 30 diner moddhe hole Due soon eo
        // asbe (stored date diye query te porto na).
        // V178: ekhaneo limit(300) bad — chunk scan, full
        // count + kacher 20 list e.
        GreetingReminder::query()
            ->where('user_id', $user->id)->tap($notFuture)
            ->whereRaw(\App\Support\TextGuard::sqlStatusKey('type')
                ." IN ('birthday', 'new_year')")
            ->whereDate('remind_on', '>', $dueLimit)
            ->chunkById(500, function ($chunk) use (
                &$dueAnnual, &$dueAnnualTotal, $today, $dueLimit) {
                foreach ($chunk as $r) {
                    $r->remind_on = self::nextAnnual($r->remind_on, $today);
                    if ($r->remind_on->toDateString() <= $dueLimit) {
                        $dueAnnualTotal++;
                        $dueAnnual->push($r);
                    }
                }
                $dueAnnual = $dueAnnual
                    ->sortBy(fn ($r) => sprintf('%s-%010d', $r->remind_on->toDateString(), $r->id)) // V192 id numeric order
                    ->take(20)->values();
            });
        $this->dueGreetingsTotal = (clone $dueQuery)->count()
            + $dueAnnualTotal;
        $this->dueGreetings = $dueQuery
            ->orderBy('remind_on')->orderBy('id')->limit(20)->get()
            ->concat($dueAnnual)
            ->sortBy(fn ($r) => sprintf('%s-%010d', $r->remind_on->toDateString(), $r->id)) // V192 id numeric order
            ->take(20)->values()
            ->map(fn (GreetingReminder $reminder) => [
                'id' => $reminder->id,
                // V188: Due soon e faka naam na.
                'name' => trim((string) $reminder->name) !== ''
                    && ! \App\Support\TextGuard::invisibleOnly((string) $reminder->name)
                    ? $reminder->name : 'Name?',
                'date' => $reminder->remind_on->format('d M Y'),
            ])->all();
    }

    /** V171: annual date er next occurrence (29 Feb -> 28 Feb). */
    protected static function nextAnnual($date, $today)
    {
        $make = function (int $year) use ($date) {
            $day = min($date->day, \Carbon\Carbon::create($year, $date->month, 1)->daysInMonth);

            return \Carbon\Carbon::create($year, $date->month, $day)->startOfDay();
        };
        $candidate = $make($today->year);

        return $candidate->toDateString() < $today->toDateString()
            ? $make($today->year + 1) : $candidate;
    }
}
