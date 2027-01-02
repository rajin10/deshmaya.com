<?php

namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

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
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['command', 'approvals'];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCheckBadge;

    protected static string|\UnitEnum|null $navigationGroup = 'Command';

    protected static ?string $navigationLabel = 'Approvals';

    protected static ?string $title = 'Approvals';

    protected static ?int $navigationSort = 4;

    protected static ?string $slug = 'approvals';

    protected string $view = 'filament.operations.pages.approvals';

    /** OM87: real pending count in the sidebar (manager only). */
    public static function getNavigationBadge(): ?string
    {
        $user = Auth::user();
        if (! $user || ! ($user->isOperationManager() || $user->is_admin)) {
            return null;
        }
        $count = app(ApprovalService::class)->pendingCount();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'warning';
    }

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

    // V188: cap-50 list gulor total (notice er jonno).
    public int $ownTotal = 0;

    public int $ownLeaveTotal = 0;

    public int $ownOvertimeTotal = 0;

    public function mount(ApprovalService $approvals): void
    {
        $user = Auth::user();
        $this->available = $approvals->available();
        $this->isManager = $approvals->isManager($user);

        if (! $user) {
            return;
        }

        // V103: global pending count staff snapshot e jabe na.
        $this->pendingCount = $this->isManager ? $approvals->pendingCount() : 0;
        // V119: leave/overtime mirror row + domain row dutai
        // asto — ek-i request duibar dekhaito.
        $this->own = $approvals->ownRequests($user)
            ->reject(fn (ApprovalRequest $approval) => in_array(
                \App\Support\TextGuard::statusKey((string) $approval->type),
                ['leave', 'overtime'], true))
            ->map(fn (ApprovalRequest $approval) => $this->row($approval))->values()->all();
        $this->ownLeave = $approvals->ownLeave($user)
            ->map(fn (LeaveRequest $leave) => [
                // V183: legacy ' CASUAL '/' Pending ' pill
                // class + label bhangto — normalize kore dao.
                'id' => $leave->id,
                'type' => ucfirst(\App\Support\TextGuard::statusKey((string) $leave->type)),
                'from' => $leave->from_date?->format('d M Y'),
                'to' => $leave->to_date?->format('d M Y'),
                'days' => $leave->days(),
                'status' => \App\Support\TextGuard::statusKey((string) $leave->status),
                'reason' => $leave->reason,
                'decision_note' => $leave->decision_note,
            ])->all();
        $this->ownOvertime = $approvals->ownOvertime($user)
            ->map(fn (OvertimeRequest $overtime) => [
                'id' => $overtime->id,
                'date' => $overtime->work_date?->format('d M Y'),
                'minutes' => (int) $overtime->minutes,
                'status' => \App\Support\TextGuard::statusKey((string) $overtime->status),
                'reason' => $overtime->reason,
                'decision_note' => $overtime->decision_note,
            ])->all();

        $this->ownTotal = $approvals->ownRequestsTotal($user);
        $this->ownLeaveTotal = $approvals->ownLeaveTotal($user);
        $this->ownOvertimeTotal = $approvals->ownOvertimeTotal($user);

        if ($this->isManager) {
            $this->pending = $approvals->pending()
                ->map(fn (ApprovalRequest $approval) => $this->row($approval))->all();
        }
    }

    protected function row(ApprovalRequest $approval): array
    {
        // V137: legacy payload string/array na hole
        // $payload['details'] crash korto.
        $payload = is_array($approval->payload) ? $approval->payload : [];
        $details = $payload['details'] ?? $payload['reason'] ?? null;

        return [
            'id' => $approval->id,
            'type' => \App\Support\TextGuard::statusKey((string) $approval->type),
            // V183: typeLabel raw type theke — legacy
            // ' Price ' label eo space/case thakto.
            'type_label' => ucwords(str_replace('_', ' ',
                \App\Support\TextGuard::statusKey((string) $approval->type))),
            'title' => $approval->title,
            'status' => \App\Support\TextGuard::statusKey((string) $approval->status),
            'requester' => $approval->requester?->name,
            'designation' => $approval->requester?->designationLabel(),
            'age' => $approval->created_at?->diffForHumans(),
            'details' => is_scalar($details) ? $details : null,
            // V124: legacy payload amount non-numeric hole blade
            // BDT 0.00 baniye dekhato — na thakle amount nai.
            'amount' => isset($payload['amount']) && is_numeric($payload['amount'])
                ? $payload['amount'] : null,
            'decision_note' => $approval->decision_note,
            'decider' => $approval->decider?->name,
        ];
    }
}
