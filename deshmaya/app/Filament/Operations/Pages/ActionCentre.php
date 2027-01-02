<?php

namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

use App\Services\ActionCentreService;
use App\Support\QueryParam;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/**
 * Action Centre (Step 7, Command group): one severity + age sorted
 * queue of everything waiting — approvals, QA, overdue/blocked,
 * missing check-in/update, urgent messages, new intake. OM sees the
 * whole operation; other staff see only their own actions.
 */
class ActionCentre extends Page
{
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['command', 'action_centre'];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBolt;

    protected static string|\UnitEnum|null $navigationGroup = 'Command';

    protected static ?string $navigationLabel = 'Action Centre';

    protected static ?string $title = 'Action Centre';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'action-centre';

    protected string $view = 'filament.operations.pages.action-centre';

    public bool $isManager = false;

    public int $total = 0;

    public string $typeFilter = '';

    /** @var array<string, int> */
    public array $counts = [];

    /** @var array<int, array<string, mixed>> */
    public array $items = [];

    public function mount(ActionCentreService $actions): void
    {
        $user = Auth::user();
        $this->isManager = $actions->isManager($user);

        if (! $user) {
            return;
        }

        $result = $actions->forUser($user);
        // V188: ?type=Approval casing e filter hariye jeto.
        $type = \App\Support\TextGuard::statusKey(QueryParam::string(request()->query('type')));
        $this->typeFilter = in_array($type, ['approval', 'quality', 'overdue', 'blocked', 'not_started', 'missing_check_in', 'missing_daily_update', 'urgent_message', 'intake', 'payment_due', 'payroll_draft'], true) ? $type : '';
        $this->items = $this->typeFilter === ''
            ? $result['items']->all()
            : $result['items']->where('type', $this->typeFilter)->values()->all();
        $this->counts = $result['counts'];
        $this->total = $result['total'];
    }
}
