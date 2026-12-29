<?php

namespace App\Filament\Staff\Pages;

use App\Enums\StaffRole;
use App\Support\Audit;
use App\Models\Product;
use App\Models\QaReview;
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

    public array $pulse = [];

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

        foreach (Shipment::STATUSES as $status) {
            $this->pipeline[] = [
                'status' => $status,
                'label' => ucwords(str_replace('_', ' ', $status)),
                'total' => (int) ($counts[$status] ?? 0),
            ];
        }

        $this->shipments = Schema::hasTable('shipments')
            // V103: active age — purono held shipment 20 delivered
            // er niche hariye gele release kora jeto na.
            ? Shipment::query()
                ->orderByRaw("CASE WHEN status = 'delivered' THEN 1 ELSE 0 END")
                ->latest()->limit(20)->get()->map(fn (Shipment $s) => [
                'id' => $s->id,
                'product' => $s->product_name ?: $s->product ?: 'Shipment #'.$s->id,
                'route' => trim(($s->origin ?: 'Bangladesh').' → '.($s->destination ?: $s->country ?: '—')),
                'status' => $s->status,
                'status_label' => $s->statusLabel(),
                'eta' => $s->eta?->format('d M Y') ?? $s->arrival_date?->format('d M Y') ?? '—',
                'note' => $s->note,
            ])->all()
            : [];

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
