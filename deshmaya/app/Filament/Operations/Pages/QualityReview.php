<?php

namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

use App\Models\Task;
use App\Services\QualityService;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/**
 * Quality Review (Step 7, Work group): OM queue of submitted proof
 * with checklist/score/defect approve-or-rework, plus person quality
 * stats. Non-OM staff see only their own quality stats.
 */
class QualityReview extends Page
{
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['work', 'quality_review'];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedStar;

    protected static string|\UnitEnum|null $navigationGroup = 'Work';

    protected static ?string $navigationLabel = 'Quality Review';

    protected static ?string $title = 'Quality Review';

    protected static ?int $navigationSort = 5;

    protected static ?string $slug = 'quality-review';

    protected string $view = 'filament.operations.pages.quality-review';

    public bool $available = false;

    public bool $isManager = false;

    /** @var array<int, array<string, mixed>> */
    public array $queue = [];

    /** @var array<int, array<string, mixed>> */
    public array $teamStats = [];

    /** @var array<string, mixed> */
    public array $ownStats = [];

    public function mount(QualityService $quality): void
    {
        $user = Auth::user();
        $this->available = $quality->available();
        $this->isManager = $quality->isManager($user);

        if (! $user) {
            return;
        }

        $this->ownStats = $quality->statsFor($user);

        if (! $this->isManager) {
            return;
        }

        $this->queue = $quality->queue()->map(fn (Task $task) => [
            'id' => $task->id,
            'title' => $task->title,
            'brief' => $task->brief,
            'status' => $task->status,
            'priority' => $task->priority,
            'assignee' => $task->assignee?->name,
            'designation' => $task->assignee?->designationLabel(),
            'submitted_at' => $task->submitted_at?->diffForHumans(),
            'proof_url' => safe_web_url($task->proof_url),
            'proof_note' => $task->proof_note,
            'proof_type' => $task->proof_type,
            'assets' => $task->assets->map(fn ($asset) => [
                'type' => $asset->type, 'title' => $asset->title,
                'url' => safe_web_url($asset->url), 'note' => $asset->note,
            ])->all(),
            'checklist' => $task->checklist->map(fn ($item) => [
                'label' => $item->label, 'is_done' => (bool) $item->is_done,
            ])->all(),
            'past_reviews' => $task->qaReviews->map(fn ($review) => [
                'decision' => $review->decision, 'score' => $review->score,
                'defect_reason' => $review->defect_reason,
                'reviewer' => $review->reviewer?->name,
                'at' => $review->created_at?->diffForHumans(),
            ])->all(),
        ])->all();

        $this->teamStats = $quality->teamStats()->map(fn (array $row) => [
            'name' => $row['user']->name,
            'designation' => $row['user']->designationLabel(),
            'stats' => $row['stats'],
        ])->all();
    }
}
