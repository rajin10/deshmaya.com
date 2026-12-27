<?php

namespace App\Filament\Operations\Pages;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

use App\Services\ActionCentreService;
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
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBolt;

    protected static string|\UnitEnum|null $navigationGroup = 'Command';

    protected static ?string $navigationLabel = 'Action Centre';

    protected static ?string $title = 'Action Centre';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'action-centre';

    protected string $view = 'filament.operations.pages.action-centre';

    public bool $isManager = false;

    public int $total = 0;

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
        $this->items = $result['items']->all();
        $this->counts = $result['counts'];
        $this->total = $result['total'];
    }
}
