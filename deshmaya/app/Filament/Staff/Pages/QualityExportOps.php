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

    public array $qa = [];

    public array $qualityChecks = [];

    public array $exportProgress = [];

    public array $pulse = [];

    /** Premium overview charts; demo rows only when real count is 0. */
    public array $charts = [];

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return (bool) $user && ($user->is_admin
            || $user->role === StaffRole::QualityExport
            || $user->role === StaffRole::OperationManager);
    }

    public function mount(): void
    {
        $user = Auth::user();
        if (! $user) {
            return;
        }

        $counts = Schema::hasTable('shipments')
            ? Shipment::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')
            : collect();

        $this->pipeline = [];
        foreach (Shipment::STATUSES as $status) {
            $this->pipeline[] = [
                'status' => $status,
                'label' => ucwords(str_replace('_', ' ', $status)),
                'total' => (int) ($counts[$status] ?? 0),
            ];
        }

        $shipmentModels = Schema::hasTable('shipments')
            // V103: active age — purono held shipment 20 delivered
            // er niche hariye gele release kora jeto na.
            ? Shipment::query()
                ->orderByRaw("CASE WHEN status = 'delivered' THEN 1 ELSE 0 END")
                ->latest()->limit(20)->get()
            : collect();

        // Export step + document ticks, one query for all shipments.
        $checks = Schema::hasTable('shipment_checks') && $shipmentModels->isNotEmpty()
            ? ShipmentCheck::query()->whereIn('shipment_id', $shipmentModels->pluck('id'))
                ->with('doneBy:id,name')->get()->groupBy('shipment_id')
            : collect();

        $tickRows = function (array $items, $rows, string $kind) {
            return collect($items)->map(function ($label, $key) use ($rows, $kind) {
                $row = collect($rows)->first(fn ($c) => $c->kind === $kind && $c->item_key === $key);

                return [
                    'key' => $key, 'label' => $label,
                    'done' => (bool) ($row?->is_done),
                    'by' => $row?->is_done ? ($row->doneBy?->name ?? '—') : null,
                    'when' => $row?->is_done && $row->done_at
                        ? $row->done_at->timezone('Asia/Dhaka')->format('d M, h:i A') : null,
                    'note' => $row?->note,
                ];
            })->all();
        };

        $this->shipments = $shipmentModels->map(function (Shipment $s) use ($checks, $tickRows) {
            $rows = $checks[$s->id] ?? collect();
            $steps = $tickRows(Shipment::STEPS, $rows, 'step');
            $docs = $tickRows(Shipment::DOCUMENTS, $rows, 'document');
            $pct = fn (array $list) => (int) round(collect($list)->where('done', true)->count() / max(1, count($list)) * 100);

            return [
                'id' => $s->id,
                'product' => $s->product_name ?: $s->product ?: 'Shipment #'.$s->id,
                'destination' => $s->destination ?: $s->country,
                'origin' => $s->origin,
                'route' => trim(($s->origin ?: 'Bangladesh').' → '.($s->destination ?: $s->country ?: '—')),
                'status' => $s->status,
                'status_label' => $s->statusLabel(),
                'eta' => $s->eta?->format('d M Y') ?? $s->arrival_date?->format('d M Y') ?? '—',
                'eta_input' => $s->eta?->format('Y-m-d'),
                'departure_input' => $s->departure_date?->format('Y-m-d'),
                'arrival_input' => $s->arrival_date?->format('Y-m-d'),
                'note' => $s->note,
                'steps' => $steps, 'steps_percent' => $pct($steps),
                'documents' => $docs, 'documents_percent' => $pct($docs),
            ];
        })->all();

        $this->qualityChecks = Schema::hasTable('quality_checks')
            ? QualityCheck::query()->with('checkedBy:id,name')->latest()->limit(10)->get()
                ->map(fn (QualityCheck $c) => [
                    'product' => $c->product,
                    'grade' => $c->grade,
                    'note' => $c->note,
                    'decision' => ucfirst($c->decision),
                    'score' => $c->score,
                    'by' => $c->checkedBy?->name ?? '—',
                    'when' => $c->created_at?->timezone('Asia/Dhaka')->format('d M, h:i A'),
                ])->all()
            : [];

        // Export progress: active shipment gulor average step/document %.
        $active = collect($this->shipments)->where('status', '!=', 'delivered');
        $this->exportProgress = [
            'demo' => $active->isEmpty(),
            'steps_percent' => $active->isEmpty() ? 67 : (int) round($active->avg('steps_percent')),
            'documents_percent' => $active->isEmpty() ? 60 : (int) round($active->avg('documents_percent')),
            'active' => $active->count(),
        ];

        $this->qa = Schema::hasTable('qa_reviews')
            ? QaReview::query()->with(['task:id,title', 'reviewer:id,name'])->latest()->limit(10)->get()
                ->map(fn (QaReview $r) => [
                    'task' => $r->task?->title ?? 'Task #'.$r->task_id,
                    'decision' => ucfirst((string) $r->decision),
                    'score' => $r->score,
                    'reviewer' => $r->reviewer?->name ?? '—',
                    'when' => $r->created_at?->timezone('Asia/Dhaka')->format('d M, h:i A'),
                ])->all()
            : [];

        $this->pulse = [
            'held' => (int) ($counts['held'] ?? 0),
            'packing' => (int) ($counts['packing'] ?? 0),
            'in_transit' => (int) ($counts['in_transit'] ?? 0) + (int) ($counts['shipped'] ?? 0),
            'qa_waiting' => Schema::hasTable('tasks')
                ? Task::whereIn('status', ['submitted', 'qa_review'])->count() : 0,
            'my_open' => Schema::hasTable('tasks')
                ? Task::where('assigned_to', $user->id)->whereIn('status', Task::OPEN_STATUSES)->count() : 0,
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
            'class' => $s['status'] === 'held' ? 'dm-bar-alert' : ($s['status'] === 'packing' ? 'dm-bar-warn' : ''),
        ])->all();

        $qaCounts = Schema::hasTable('qa_reviews')
            ? QaReview::query()->where('created_at', '>=', now()->subDays(30))
                ->selectRaw('decision, count(*) as total, avg(score) as avg_score')
                ->groupBy('decision')->get()->keyBy('decision')
            : collect();
        $qaTotal = (int) $qaCounts->sum('total');
        $qaRows = collect(QaReview::DECISIONS)->map(fn ($d) => [
            'label' => ucfirst($d),
            'total' => (int) ($qaCounts[$d]->total ?? 0),
            'class' => $d === 'rework' ? 'dm-bar-warn' : '',
        ])->all();
        $avgScore = $qaTotal > 0
            ? round((float) $qaCounts->sum(fn ($r) => (float) ($r->avg_score ?? 0) * (int) $r->total) / $qaTotal, 1)
            : null;

        $destinations = Schema::hasTable('shipments')
            ? Shipment::query()->selectRaw('destination, country, count(*) as total')
                ->groupBy('destination', 'country')->get()
                ->groupBy(fn ($r) => $r->destination ?: $r->country ?: '—')
                ->map(fn ($g, $name) => ['label' => (string) $name, 'total' => (int) $g->sum('total'), 'class' => ''])
                ->sortByDesc('total')->take(5)->values()->all()
            : [];

        $weekStart = now('Asia/Dhaka')->subDays(6)->startOfDay();
        $byDay = Schema::hasTable('shipments')
            ? Shipment::query()->where('created_at', '>=', $weekStart->copy()->utc())
                ->pluck('created_at')
                ->countBy(fn ($at) => $at->copy()->setTimezone('Asia/Dhaka')->format('Y-m-d'))
            : collect();
        $weekRows = collect(range(6, 0))->map(function ($back) use ($byDay) {
            $day = now('Asia/Dhaka')->subDays($back);

            return ['label' => $day->format('D'), 'total' => (int) ($byDay[$day->format('Y-m-d')] ?? 0), 'class' => ''];
        })->all();

        $taskCounts = Schema::hasTable('tasks')
            ? Task::where('assigned_to', $user->id)
                ->selectRaw('status, count(*) as total')->groupBy('status')
                ->pluck('total', 'status')
            : collect();
        $taskTotal = (int) collect($taskCounts)->sum();
        $taskRows = collect(['new', 'accepted', 'in_progress', 'submitted', 'rework', 'approved'])
            ->map(fn ($s) => [
                'label' => ucwords(str_replace('_', ' ', $s)),
                'total' => (int) ($taskCounts[$s] ?? 0),
                'class' => $s === 'rework' ? 'dm-bar-warn' : '',
            ])->all();

        $demo = fn (array $rows, array $values) => collect($rows)->values()
            ->map(fn ($r, $i) => [...$r, 'total' => $values[$i] ?? 0])->all();

        return [
            'pipeline' => ['demo' => $shipmentTotal === 0,
                'rows' => $bar($shipmentTotal === 0 ? $demo($pipelineRows, [4, 6, 3, 2, 5, 1]) : $pipelineRows)],
            'qa' => ['demo' => $qaTotal === 0, 'avg_score' => $avgScore,
                'rows' => $bar($qaTotal === 0 ? $demo($qaRows, [8, 2]) : $qaRows)],
            'destinations' => ['demo' => $shipmentTotal === 0,
                'rows' => $bar($shipmentTotal === 0
                    ? [['label' => 'United Kingdom', 'total' => 6, 'class' => ''],
                        ['label' => 'Malaysia', 'total' => 4, 'class' => ''],
                        ['label' => 'Saudi Arabia', 'total' => 3, 'class' => '']]
                    : $destinations)],
            'week' => ['demo' => $shipmentTotal === 0,
                'rows' => $bar($shipmentTotal === 0 ? $demo($weekRows, [1, 2, 1, 3, 2, 4, 2]) : $weekRows)],
            'tasks' => ['demo' => $taskTotal === 0,
                'rows' => $bar($taskTotal === 0 ? $demo($taskRows, [2, 1, 3, 1, 1, 5]) : $taskRows)],
        ];
    }

    /** Quality hold / release — the one sensitive flag this role holds. */
    public function toggleHold(int $shipmentId): void
    {
        abort_unless(static::canAccess(), 403);

        $shipment = Shipment::findOrFail($shipmentId);
        $user = Auth::user();
        $stamp = now('Asia/Dhaka')->format('d M Y, h:i A');

        // V103: hold shudhu planned/packing theke — delivered/shipped
        // shipment hold hoye status noshto hoto. Release packing e.
        if ($shipment->status === 'held') {
            $shipment->status = 'packing';
            $note = "Quality hold released by {$user->name} ({$stamp})";
            $message = 'Hold released — shipment back to packing.';
        } elseif (in_array($shipment->status, ['planned', 'packing'], true)) {
            $shipment->status = 'held';
            $note = "Quality hold by {$user->name} ({$stamp})";
            $message = 'Shipment on quality hold.';
        } else {
            session()->flash('quality_status', 'This shipment already left — quality hold is not possible now.');
            $this->mount();

            return;
        }
        // V103: note column 500 char — stamp jog hote hote overflow
        // crash hoto. Shesh ongsho rekhe cap; history audit log e.
        $full = trim(($shipment->note ? $shipment->note.' | ' : '').$note);
        $shipment->note = mb_strlen($full) > 500 ? mb_substr($full, -500) : $full;
        $shipment->save();
        Audit::log('shipment.quality_hold', $shipment,
            after: ['status' => $shipment->status], actor: $user);

        session()->flash('quality_status', $message);
        $this->mount();
    }
}
