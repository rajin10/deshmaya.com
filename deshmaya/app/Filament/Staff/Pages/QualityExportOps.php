<?php

namespace App\Filament\Staff\Pages;

use App\Enums\StaffRole;
use App\Support\Audit;
use App\Models\Product;
use App\Models\QaReview;
use App\Models\QualityCheck;
use App\Models\ShipmentCheck;
use App\Models\Shipment;
use App\Models\Task;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Quality & Export Ops home module: shipment pipeline, quality hold,
 * QA decisions, packing queue. Real counts only; empty stays honest.
 * Quality may hold/release a shipment (quality_hold flag); payment,
 * salary and delete stay Operation Manager only.
 */
class QualityExportOps extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static ?string $navigationLabel = 'Quality & Export';

    protected static ?string $title = 'Quality & Export Ops';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'quality-export-ops';

    protected string $view = 'filament.staff.pages.quality-export-ops';

    public array $pipeline = [];

    public array $shipments = [];

    public int $shipmentsTotal = 0;

    public array $qa = [];

    public int $qaTotal = 0;

    public array $qualityChecks = [];

    public int $qualityChecksTotal = 0;

    public array $exportProgress = [];

    public array $pulse = [];

    /** Premium overview charts; demo rows only when real count is 0. */
    public array $charts = [];

    public static function canAccess(): bool
    {
        $user = Auth::user();

        // V123: deactivated account purono session diye page/
        // toggleHold write korte parto — canAccessPanel er
        // motoi is_active false hole badha (null = active).
        return (bool) $user && $user->is_active !== false
            && ($user->is_admin
            || $user->role === StaffRole::QualityExport
            || $user->role === StaffRole::OperationManager);
    }

    /** V118: legacy field e contact thakle display mask. */
    private function maskContact(?string $value): ?string
    {
        return \App\Support\ContactGuard::mask($value);
    }

    private function maskText(?string $value): ?string
    {
        return \App\Support\ContactGuard::maskText($value);
    }

    /** Edit input e raw contact dekhano jabe na; faka thakbe. */
    private function inputValue(?string $value): ?string
    {
        return \App\Support\ContactGuard::contains($value) ? '' : $value;
    }

    public function mount(): void
    {
        $user = Auth::user();
        if (! $user) {
            return;
        }

        // V125: future-created shipment/QC count/list e asto.
        $notFuture = fn ($q) => $q->where(fn ($w) => $w
            ->whereNull('created_at')->orWhere('created_at', '<=', now()));
        // V131: legacy 'Held' pipeline e Other, pulse e held —
        // norm status diyei count.
        $counts = Schema::hasTable('shipments')
            ? Shipment::query()->tap($notFuture)
                ->selectRaw('LOWER(TRIM(status)) as status, count(*) as total')
                ->groupByRaw('LOWER(TRIM(status))')->pluck('total', 'status')
            : collect();

        $this->pipeline = [];
        foreach (Shipment::STATUSES as $status) {
            $this->pipeline[] = [
                'status' => $status,
                'label' => ucwords(str_replace('_', ' ', $status)),
                'total' => (int) ($counts[$status] ?? 0),
            ];
        }

        // V116: legacy status pipeline e chilo na — row jog
        // total er sathe milto na.
        $legacyTotal = (int) collect($counts)
            ->reject(fn ($total, $status) => in_array($status, Shipment::STATUSES, true))
            ->sum();
        if ($legacyTotal > 0) {
            $this->pipeline[] = [
                'status' => 'other', 'label' => 'Other (legacy)',
                'total' => $legacyTotal,
            ];
        }

        $this->shipmentsTotal = (int) collect($counts)->sum();
        $shipmentModels = Schema::hasTable('shipments')
            // V103: active age — purono held shipment 20 delivered
            // er niche hariye gele release kora jeto na.
            // Limit 100; er beshi hole blade e "showing X of Y".
            ? Shipment::query()->tap($notFuture)
                ->orderByRaw("CASE WHEN LOWER(TRIM(status)) = 'delivered' THEN 1 ELSE 0 END")
                // V134: held shipment age — cap-100 te pore
                // release-i kora jeto na.
                ->orderByRaw("CASE WHEN LOWER(TRIM(status)) = 'held' THEN 0 ELSE 1 END")
                // V115: overdue ETA age — age newest first e
                // 10 din overdue in-transit niche lukiye thakto.
                // V119: arrival-only overdue sob ETA row er
                // niche porto (Sales V116 er moto coalesce).
                ->orderByRaw('COALESCE(eta, arrival_date) is null')
                ->orderByRaw('COALESCE(eta, arrival_date)')
                ->latest()->limit(100)->get()
            : collect();

        // Export step + document ticks, one query for all shipments.
        $checks = Schema::hasTable('shipment_checks') && $shipmentModels->isNotEmpty()
            // V124: legacy duplicate tick row thakle first()
            // jeta peto setai dekhaito — sobcheye notun tai asol.
            ? ShipmentCheck::query()->whereIn('shipment_id', $shipmentModels->pluck('id'))
                ->with('doneBy:id,name')
                ->orderByDesc('updated_at')->orderByDesc('id')
                ->get()->groupBy('shipment_id')
            : collect();

        $tickRows = function (array $items, $rows, string $kind) {
            return collect($items)->map(function ($label, $key) use ($rows, $kind) {
                $row = collect($rows)->first(fn ($c) => $c->kind === $kind && $c->item_key === $key);

                return [
                    'key' => $key, 'label' => $label,
                    'done' => (bool) ($row?->is_done),
                    // V137: doneBy naam raw chilo — mask dao.
                    'by' => $row?->is_done ? ($this->maskContact($row->doneBy?->name) ?? '—') : null,
                    'when' => $row?->is_done && $row->done_at
                        ? $row->done_at->timezone('Asia/Dhaka')->format('d M, h:i A') : null,
                    // V118: legacy tick note eo contact thakte pare.
                    'note' => $this->maskText($row?->note),
                    // V119: tick note edit input (masked hole faka).
                    'note_input' => $this->inputValue($row?->note) ?? '',
                    // V122: note form er stale stamp.
                    'note_updated_at' => $row?->updated_at?->toDateTimeString(),
                ];
            })->all();
        };

        $this->shipments = $shipmentModels->map(function (Shipment $s) use ($checks, $tickRows) {
            $rows = $checks[$s->id] ?? collect();
            $steps = $tickRows(Shipment::STEPS, $rows, 'step');
            $docs = $tickRows(Shipment::DOCUMENTS, $rows, 'document');
            $pct = fn (array $list) => (int) round(collect($list)->where('done', true)->count() / max(1, count($list)) * 100);

            // V118: legacy product/destination/origin/note e
            // contact thakle display masked; edit input eo raw
            // dekhano jabe na (faka thakbe, "Hidden" save hobe na).
            $rawProduct = $s->product_name ?: $s->product;
            $rawDestination = $s->destination ?: $s->country;

            return [
                'id' => $s->id,
                'product' => $this->maskContact($rawProduct) ?: 'Shipment #'.$s->id,
                // V115: placeholder label edit input e boshe save
                // hole "Shipment #5" asol product hoye jeto.
                'product_input' => $this->inputValue($rawProduct) ?: '',
                // V130: legacy "Delivered" overdue dekhaito.
                'overdue' => strtolower(trim((string) $s->status)) !== 'delivered'
                    && ($s->eta ?? $s->arrival_date)
                    && ($s->eta ?? $s->arrival_date)->toDateString()
                        < now('Asia/Dhaka')->toDateString(),
                'destination' => $this->maskContact($rawDestination),
                'destination_input' => $this->inputValue($rawDestination),
                'origin' => $this->maskContact($s->origin),
                'origin_input' => $this->inputValue($s->origin),
                'route' => trim(($this->maskContact($s->origin) ?: 'Bangladesh').' → '.($this->maskContact($rawDestination) ?: '—')),
                // V119: legacy status raw snapshot/form e jeto.
                // V131: known variant ('Held') canonical status —
                // na hole tick/hold/edit lock ulta-palta hoto.
                'status' => in_array(strtolower(trim((string) $s->status)),
                    Shipment::STATUSES, true)
                    ? strtolower(trim((string) $s->status))
                    : \App\Support\ContactGuard::statusToken(
                        $s->status, Shipment::STATUSES),
                'status_label' => $this->maskContact($s->statusLabel()) ?: 'No status',
                'eta' => $s->eta?->format('d M Y') ?? $s->arrival_date?->format('d M Y') ?? '—',
                // V124: arrival date ke ETA bola hoto (BD page e
                // V122 fix, Quality te baki chilo).
                'eta_label' => $s->eta ? 'ETA' : ($s->arrival_date ? 'Arrival' : 'ETA'),
                'eta_input' => $s->eta?->format('Y-m-d'),
                'departure_input' => $s->departure_date?->format('Y-m-d'),
                'arrival_input' => $s->arrival_date?->format('Y-m-d'),
                'note' => $this->maskText($s->note),
                'note_input' => $this->inputValue($s->note),
                // V109: edit form er stale guard stamp.
                'updated_at' => $s->updated_at?->toDateTimeString(),
                'steps' => $steps, 'steps_percent' => $pct($steps),
                'documents' => $docs, 'documents_percent' => $pct($docs),
            ];
        })->all();

        // V109: QC list cap 10 silent chilo — total blade e.
        $this->qualityChecksTotal = Schema::hasTable('quality_checks')
            ? QualityCheck::query()->tap($notFuture)->count() : 0;
        $this->qualityChecks = Schema::hasTable('quality_checks')
            ? QualityCheck::query()->tap($notFuture)->with(['checkedBy:id,name',
                    'shipment:id,product_name,product,destination,country,status'])
                ->latest()->orderByDesc('id')->limit(10)->get()
                // V118: legacy QC product/grade/note masked.
                ->map(fn (QualityCheck $c) => [
                    'product' => $this->maskContact($c->product),
                    'grade' => $this->maskContact($c->grade),
                    'note' => $this->maskText($c->note),
                    // V121: unknown/legacy decision raw dekhano
                    // jabe na — known label, na hole Hidden.
                    // V137: legacy 'Pass'/'Hold' Hidden dekhaito.
                    'decision' => in_array(strtolower(trim((string) $c->decision)),
                        QualityCheck::DECISIONS, true)
                        ? ucfirst(strtolower(trim((string) $c->decision))) : 'Hidden',
                    // V122: legacy score 1-5 er baire hole raw na.
                    'score' => $c->score !== null && $c->score >= 1 && $c->score <= 5 ? (int) $c->score : null,
                    'by' => $this->maskContact($c->checkedBy?->name) ?? '—', // V137 naam mask
                    'when' => $c->created_at?->timezone('Asia/Dhaka')->format('d M, h:i A'),
                    // V115: kon shipment e hold, history te bojha jeto na.
                    'shipment_label' => $c->shipment
                        ? '#'.$c->shipment->id.' · '
                            .($this->maskContact($c->shipment->product_name ?: $c->shipment->product) ?: '—')
                            .' → '.($this->maskContact($c->shipment->destination ?: $c->shipment->country) ?: '—')
                            .(filled(trim((string) $c->shipment->status))
                                ? ' ('.$this->maskContact(str_replace('_', ' ', (string) $c->shipment->status)).')'
                                : '')
                        : null,
                ])->all()
            : [];

        // Export progress: SOB active shipment er average
        // step/document %. Age list er limit (20) er moddhe
        // thaka shipment diyei count/average hoto — 20 er
        // beshi active thakle progress vul dekhato.
        $activeIds = Schema::hasTable('shipments')
            ? Shipment::query()->tap($notFuture)
                // V130: legacy "Delivered" active progress e dhukto.
                ->where(fn ($q) => $q->whereRaw("LOWER(TRIM(status)) != 'delivered'")
                    ->orWhereNull('status'))
                ->pluck('id')
            : collect();
        $activeChecks = Schema::hasTable('shipment_checks') && $activeIds->isNotEmpty()
            ? ShipmentCheck::query()->whereIn('shipment_id', $activeIds)
                ->orderByDesc('updated_at')->orderByDesc('id')
                ->get()->groupBy('shipment_id')
            : collect();
        $percentFor = function (array $items, string $kind) use ($activeIds, $activeChecks) {
            return $activeIds->map(function ($id) use ($items, $kind, $activeChecks) {
                // V124: duplicate tick er purono done row percent
                // e count hoto, list e notun not-done dekhaito —
                // jog milto na. Proti key te notun row tai dhoro.
                $done = collect($activeChecks[$id] ?? [])
                    ->unique(fn ($c) => $c->kind.'|'.$c->item_key)
                    ->filter(fn ($c) => $c->kind === $kind && $c->is_done
                        && array_key_exists($c->item_key, $items))
                    ->count();

                return (int) round($done / max(1, count($items)) * 100);
            });
        };
        // V115: sob delivered holeo demo 67/60 dekhato —
        // demo sudhu ekdom shipment na thakle.
        $this->exportProgress = [
            'demo' => $this->shipmentsTotal === 0,
            'steps_percent' => $this->shipmentsTotal === 0 ? 67
                : ($activeIds->isEmpty() ? 0
                    : (int) round($percentFor(Shipment::STEPS, 'step')->avg())),
            'documents_percent' => $this->shipmentsTotal === 0 ? 60
                : ($activeIds->isEmpty() ? 0
                    : (int) round($percentFor(Shipment::DOCUMENTS, 'document')->avg())),
            'active' => $activeIds->count(),
        ];

        // V127: future QA total/list e asto, demo badge muchto.
        $this->qaTotal = Schema::hasTable('qa_reviews')
            ? QaReview::query()->tap($notFuture)->count() : 0;
        $this->qa = Schema::hasTable('qa_reviews')
            ? QaReview::query()->tap($notFuture)->with(['task:id,title', 'reviewer:id,name'])->latest()->orderByDesc('id')->limit(10)->get()
                ->map(fn (QaReview $r) => [
                    // V120: task title e contact thakle raw asto.
                    'task' => $this->maskText($r->task?->title) ?: 'Task #'.$r->task_id,
                    // V121: QC er motoi QA decision known-only.
                    // V137: legacy 'Approved' Hidden dekhaito.
                    'decision' => in_array(strtolower(trim((string) $r->decision)),
                        QaReview::DECISIONS, true)
                        ? ucfirst(strtolower(trim((string) $r->decision))) : 'Hidden',
                    'score' => $r->score !== null && $r->score >= 1 && $r->score <= 5 ? (int) $r->score : null,
                    'reviewer' => $this->maskContact($r->reviewer?->name) ?? '—', // V137 naam mask
                    'when' => $r->created_at?->timezone('Asia/Dhaka')->format('d M, h:i A'),
                ])->all()
            : [];

        // V130: legacy "Held"/"Packing" pulse e porto na.
        $pulseCount = fn (array $names) => (int) collect($counts)
            ->filter(fn ($total, $status) => in_array(
                strtolower(trim((string) $status)), $names, true))->sum();
        $this->pulse = [
            'held' => $pulseCount(['held']),
            'packing' => $pulseCount(['packing']),
            'in_transit' => $pulseCount(['in_transit', 'shipped']),
            // V128: future created_at task pulse/chart e
            // asto (shipment/QC te bad chilo, task e na).
            'qa_waiting' => Schema::hasTable('tasks')
                ? Task::query()->tap($notFuture)
                    // V133: legacy 'Submitted' pulse e asto na.
                    ->whereRaw("LOWER(TRIM(status)) IN ('submitted','qa_review')")->count() : 0,
            'my_open' => Schema::hasTable('tasks')
                ? Task::query()->tap($notFuture)->where('assigned_to', $user->id)
                    ->whereRaw('LOWER(TRIM(status)) IN ('.implode(',', array_fill(0,
                        count(Task::OPEN_STATUSES), '?')).')', Task::OPEN_STATUSES)->count() : 0,
            'products' => Schema::hasTable('products') ? Product::active()->count() : 0,
        ];

        $this->charts = $this->buildCharts($user, $counts);
    }

    /**
     * Chart rows for the premium overview. Real aggregate counts only;
     * a chart with zero real data shows clearly labelled demo rows so
     * the layout is ready, and demo disappears the moment real data
     * arrives. Demo values are never mixed into real counts.
     */
    private function buildCharts($user, $counts): array
    {
        // V127: $notFuture sudhu mount() e chilo — chart e
        // undefined variable, puro Quality page crash korto.
        $notFuture = fn ($q) => $q->where(fn ($w) => $w
            ->whereNull('created_at')->orWhere('created_at', '<=', now()));
        $bar = function (array $rows): array {
            $max = max(1, ...array_map(fn ($r) => (int) $r['total'], $rows ?: [['total' => 0]]));
            foreach ($rows as &$row) {
                $row['percent'] = (int) round(((int) $row['total'] / $max) * 100);
            }

            return $rows;
        };

        $shipmentTotal = (int) collect($counts)->sum();
        $pipelineRows = collect($this->pipeline)->map(fn ($s) => [
            'label' => $s['label'], 'total' => $s['total'],
            'class' => $s['status'] === 'held' ? 'dm-bar-alert'
                : (in_array($s['status'], ['packing', 'other'], true) ? 'dm-bar-warn' : ''),
        ])->all();

        $qaCounts = Schema::hasTable('qa_reviews')
            ? QaReview::query()->whereBetween('created_at', [now()->subDays(30), now()])
                // count(score) null score bad dey; avg(score) o.
                // V122: legacy score average 5 er beshi banato.
                // V137: legacy 'Approved' alada group hoye chart
                // e Other/0 dekhaito — norm decision diye group.
                ->selectRaw('LOWER(TRIM(decision)) as decision, count(*) as total, count(case when score between 1 and 5 then 1 end) as scored_total, avg(case when score between 1 and 5 then score end) as avg_score')
                ->groupByRaw('LOWER(TRIM(decision))')->get()->keyBy('decision')
            : collect();
        $qaTotal = (int) $qaCounts->sum('total');
        // V115: 30 din e QA na thakle demo asto, niche real
        // purono decision thakleo. Demo sudhu all-time 0 hole.
        $qaAllTime = Schema::hasTable('qa_reviews')
            ? QaReview::query()->tap($notFuture)->count() : 0; // V127
        $qaRows = collect(QaReview::DECISIONS)->map(fn ($d) => [
            'label' => ucfirst($d),
            'total' => (int) ($qaCounts[$d]->total ?? 0),
            'class' => $d === 'rework' ? 'dm-bar-warn' : '',
        ])->all();
        // V121: legacy QA decision chart theke hariye jeto —
        // row jog total/average er sathe milto na. Other dao.
        $qaLegacy = (int) $qaCounts
            ->reject(fn ($r, $d) => in_array($d, QaReview::DECISIONS, true))
            ->sum('total');
        if ($qaLegacy > 0) {
            $qaRows[] = ['label' => 'Other', 'total' => $qaLegacy,
                'class' => 'dm-bar-warn'];
        }
        // Average er denominator sudhu score deya review:
        // score chara review count korle average kom dekhato.
        $qaScored = (int) $qaCounts->sum('scored_total');
        $avgScore = $qaScored > 0
            ? round((float) $qaCounts->sum(fn ($r) => (float) ($r->avg_score ?? 0) * (int) ($r->scored_total ?? 0)) / $qaScored, 1)
            : null;

        // V114: destination variant ("United Kingdom" /
        // "united  kingdom" / NBSP) alada bar hoto.
        $destinationRows = Schema::hasTable('shipments')
            ? Shipment::query()->tap($notFuture)->selectRaw('destination, country, count(*) as total') // V126: chart total er sathe milto na
                ->groupBy('destination', 'country')->get()
                ->groupBy(fn ($r) => \App\Support\TextGuard::normKey(
                    $r->destination ?: $r->country) ?: '—')
                ->map(fn ($g) => [
                    // V118: legacy destination contact-like hole mask.
                    'label' => (string) ($this->maskContact($g->sortByDesc('total')->first()->destination
                        ?: $g->sortByDesc('total')->first()->country) ?: '—'),
                    'total' => (int) $g->sum('total'), 'class' => ''])
                // V121: masked destination prottekta alada
                // "Hidden" bar hoto — ek bucket e jog koro.
                ->groupBy('label')
                ->map(fn ($g, $label) => ['label' => (string) $label,
                    'total' => (int) $g->sum('total'), 'class' => ''])
                ->sortByDesc('total')->values()
            : collect();
        // V121: top 5 er baire shipment hariye jeto — baki
        // sob "Other" row te, total er sathe mile jabe.
        $destinations = $destinationRows->take(5)->all();
        $destinationRest = (int) $destinationRows->slice(5)->sum('total');
        if ($destinationRest > 0) {
            $destinations[] = ['label' => 'Other',
                'total' => $destinationRest, 'class' => 'dm-bar-warn'];
        }

        $weekStart = now('Asia/Dhaka')->subDays(6)->startOfDay();
        $byDay = Schema::hasTable('shipments')
            ? Shipment::query()->whereBetween('created_at', [$weekStart->copy()->utc(), now()])
                ->pluck('created_at')
                ->countBy(fn ($at) => $at->copy()->setTimezone('Asia/Dhaka')->format('Y-m-d'))
            : collect();
        $weekRows = collect(range(6, 0))->map(function ($back) use ($byDay) {
            $day = now('Asia/Dhaka')->subDays($back);

            return ['label' => $day->format('D'), 'total' => (int) ($byDay[$day->format('Y-m-d')] ?? 0), 'class' => ''];
        })->all();

        $taskCounts = Schema::hasTable('tasks')
            ? Task::query()->tap($notFuture)->where('assigned_to', $user->id)
                // V139: legacy 'Approved'/'Cancelled' casing chart
                // e Other hoto, cancelled demo hisab eo dhukto.
                ->selectRaw('LOWER(TRIM(status)) as status, count(*) as total')
                ->groupByRaw('LOWER(TRIM(status))')
                ->pluck('total', 'status')
            : collect();
        // V120: sudhu cancelled task thakle chart sob 0 real
        // dekhaito, Demo badge asto na. Cancelled bad diye hisab.
        $taskTotal = (int) collect($taskCounts)->sum()
            - (int) ($taskCounts['cancelled'] ?? 0);
        // V116: blocked/qa_review chart e chilo na — task
        // hariye jeto. Cancelled bad diye sob status.
        $taskRows = collect(Task::STATUSES)
            ->reject(fn ($s) => $s === 'cancelled')
            ->map(fn ($s) => [
                'label' => $s === 'qa_review' ? 'QA review'
                    : ucwords(str_replace('_', ' ', $s)),
                'total' => (int) ($taskCounts[$s] ?? 0),
                'class' => $s === 'blocked' ? 'dm-bar-alert'
                    : (in_array($s, ['rework', 'qa_review'], true) ? 'dm-bar-warn' : ''),
            ])->values()->all();
        // V121: legacy task status chart e chilo na, kintu
        // total e chilo — all-zero real chart, demo o na.
        $taskLegacy = (int) collect($taskCounts)
            ->reject(fn ($t, $s) => in_array($s, Task::STATUSES, true))
            ->sum();
        if ($taskLegacy > 0) {
            $taskRows[] = ['label' => 'Other', 'total' => $taskLegacy,
                'class' => 'dm-bar-warn'];
        }

        $demo = fn (array $rows, array $values) => collect($rows)->values()
            ->map(fn ($r, $i) => [...$r, 'total' => $values[$i] ?? 0])->all();

        return [
            'pipeline' => ['demo' => $shipmentTotal === 0,
                'rows' => $bar($shipmentTotal === 0 ? $demo($pipelineRows, [4, 6, 3, 2, 5, 1]) : $pipelineRows)],
            'qa' => ['demo' => $qaAllTime === 0, 'avg_score' => $avgScore,
                'rows' => $bar($qaAllTime === 0 ? $demo($qaRows, [8, 2]) : $qaRows)],
            // V121: total blade er "showing X of Y" note er jonno.
            'destinations' => ['demo' => $shipmentTotal === 0,
                'total' => $shipmentTotal,
                'rows' => $bar($shipmentTotal === 0
                    ? [['label' => 'United Kingdom', 'total' => 6, 'class' => ''],
                        ['label' => 'Malaysia', 'total' => 4, 'class' => ''],
                        ['label' => 'Saudi Arabia', 'total' => 3, 'class' => '']]
                    : $destinations)],
            'week' => ['demo' => $shipmentTotal === 0,
                'rows' => $bar($shipmentTotal === 0 ? $demo($weekRows, [1, 2, 1, 3, 2, 4, 2]) : $weekRows)],
            'tasks' => ['demo' => $taskTotal === 0,
                'rows' => $bar($taskTotal === 0 ? $demo($taskRows, [2, 1, 3, 0, 1, 1, 5, 1]) : $taskRows)],
        ];
    }

    /** Quality hold / release — the one sensitive flag this role holds. */
    public function toggleHold(int $shipmentId, ?string $expected = null, ?string $expectedUpdatedAt = null): void
    {
        abort_unless(static::canAccess(), 403);

        // V118: lock chara duijon ek sathe hold/release korle
        // stale check purono snapshot e pass kore ulta hoto.
        // Locked row te sob check abar; flash/mount commit er pore.
        [$flashKey, $message] = DB::transaction(function () use ($shipmentId, $expected, $expectedUpdatedAt) {
            $shipment = Shipment::query()->whereKey($shipmentId)
                ->lockForUpdate()->firstOrFail();
            if ($shipment->created_at && $shipment->created_at->gt(now())) {
                return ['quality_error', 'Shipment not found. Refresh the page.'];
            }
            // V108: stale page e hold click ulta hoye release kore
            // dito. Page jeta dekheche seta na mille kichu hobe na.
            // V133: page canonical 'held' pathay, DB te legacy 'Held' thakle
            // exact/token match milto na — hold button atke jeto.
            if ($expected !== null && $shipment->status !== $expected
                && strtolower(trim((string) $shipment->status))
                    !== strtolower(trim((string) $expected))
                && ! \App\Support\ContactGuard::statusMatches(
                    $expected, $shipment->status, Shipment::STATUSES)) {
                return ['quality_error', 'Shipment changed just now — please check the new status.'];
            }
            // V121: status ghure abar ager jaygay ele (hold ->
            // release -> hold) stale page er expected status
            // mile jeto, click e ulta toggle hoto. Stamp check;
            // stamp na pathale purono call ager motoi cholbe.
            // V137: faka stamp (legacy null row) + ekhon stamp
            // ache = stale tab, ulta toggle hobe na. Null stamp
            // (purono call) ager motoi no-check.
            if (is_string($expectedUpdatedAt)
                && (($expectedUpdatedAt !== ''
                        && $expectedUpdatedAt !== $shipment->updated_at?->toDateTimeString())
                    || ($expectedUpdatedAt === ''
                        && $shipment->updated_at !== null))) {
                return ['quality_error', 'Changed in another tab. Refresh the page.'];
            }
            $user = Auth::user();
            $beforeStatus = $shipment->status;

            // V103: hold shudhu planned/packing theke — delivered/shipped
            // shipment hold hoye status noshto hoto. Release packing e.
            // V131: legacy 'Held'/'Packing ' toggle e atke jeto.
            $normStatus = strtolower(trim((string) $shipment->status));
            if ($normStatus === 'held') {
                // V117: planned theke hold hole release e packing
                // hoye jeto, packing shuru-i hoy ni. Hold er ager
                // status audit theke ferot (packing hole packing-i).
                $preHold = null;
                try {
                    if (Schema::hasTable('audit_logs')) {
                        $lastHold = \App\Models\AuditLog::query()
                            ->where('action', 'shipment.quality_hold')
                            ->where('subject_type', Shipment::class)
                            ->where('subject_id', $shipment->id)
                            ->latest('id')->first();
                        $preHold = $lastHold?->before['status'] ?? null;
                    }
                } catch (\Throwable $e) {
                    report($e);
                }
                // V133: audit e legacy 'Planned ' thakle release packing e jeto.
                $preHold = strtolower(trim((string) $preHold));
                $shipment->status = in_array($preHold, ['planned', 'packing'], true)
                    ? $preHold : 'packing';
                $message = 'Hold released — shipment back to '.$shipment->status.'.';
            } elseif (in_array($normStatus, ['planned', 'packing'], true)) {
                $shipment->status = 'held';
                $message = 'Shipment on quality hold.';
            } else {
                return ['quality_status', 'This shipment already left — quality hold is not possible now.'];
            }
            // V116: user note e stamp jog kore 500 char e kata
            // hoto — note er suru hariye jeto. Hold/release ke
            // koreche audit log ei thake, note untouched.
            $shipment->save();
            Audit::log('shipment.quality_hold', $shipment,
                before: ['status' => $beforeStatus],
                after: ['status' => $shipment->status], actor: $user);

            return ['quality_status', $message];
        });

        session()->flash($flashKey, $message);
        $this->mount();
    }
}
