<?php

namespace App\Filament\Operations\Pages;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

use App\Models\ApprovalRequest;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Services\ApprovalService;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/**
 * Approvals (Step 7, Command group): OM pending decision queue;
 * everyone can raise a request and track their own, including
 * leave and overtime forms feeding Step 8 salary.
 */
class Approvals extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCheckBadge;

    protected static string|\UnitEnum|null $navigationGroup = 'Command';

    protected static ?string $navigationLabel = 'Approvals';

    protected static ?string $title = 'Approvals';

    protected static ?int $navigationSort = 4;

    protected static ?string $slug = 'approvals';

    protected string $view = 'filament.operations.pages.approvals';

    public bool $available = false;

    public bool $isManager = false;

    public int $pendingCount = 0;

    /** @var array<int, array<string, mixed>> */
    public array $pending = [];

    /** @var array<int, array<string, mixed>> */
    public array $own = [];

    /** @var array<int, array<string, mixed>> */
    public array $ownLeave = [];

    /** @var array<int, array<string, mixed>> */
    public array $ownOvertime = [];

    public function mount(ApprovalService $approvals): void
    {
        $user = Auth::user();
        $this->available = $approvals->available();
        $this->isManager = $approvals->isManager($user);

        if (! $user) {
            return;
        }

        $this->pendingCount = $approvals->pendingCount();
        $this->own = $approvals->ownRequests($user)
            ->map(fn (ApprovalRequest $approval) => $this->row($approval))->all();
        $this->ownLeave = $approvals->ownLeave($user)
            ->map(fn (LeaveRequest $leave) => [
                'id' => $leave->id, 'type' => ucfirst($leave->type),
                'from' => $leave->from_date?->format('d M Y'),
                'to' => $leave->to_date?->format('d M Y'),
                'days' => $leave->days(), 'status' => $leave->status,
                'reason' => $leave->reason,
                'decision_note' => $leave->decision_note,
            ])->all();
        $this->ownOvertime = $approvals->ownOvertime($user)
            ->map(fn (OvertimeRequest $overtime) => [
                'id' => $overtime->id,
                'date' => $overtime->work_date?->format('d M Y'),
                'minutes' => (int) $overtime->minutes,
                'status' => $overtime->status,
                'reason' => $overtime->reason,
                'decision_note' => $overtime->decision_note,
            ])->all();

        if ($this->isManager) {
            $this->pending = $approvals->pending()
                ->map(fn (ApprovalRequest $approval) => $this->row($approval))->all();
        }
    }

    protected function row(ApprovalRequest $approval): array
    {
        $payload = $approval->payload ?? [];

        return [
            'id' => $approval->id,
            'type' => $approval->type,
            'type_label' => $approval->typeLabel(),
            'title' => $approval->title,
            'status' => $approval->status,
            'requester' => $approval->requester?->name,
            'designation' => $approval->requester?->designationLabel(),
            'age' => $approval->created_at?->diffForHumans(),
            'details' => $payload['details'] ?? $payload['reason'] ?? null,
            'amount' => $payload['amount'] ?? null,
            'decision_note' => $approval->decision_note,
            'decider' => $approval->decider?->name,
        ];
    }
}
