<?php

namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

use App\Models\User;
use App\Models\WorkIntakeItem;
use App\Services\TaskService;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/**
 * Work Intake (Step 5, Command group): where work is needed, grouped
 * by source, one-click assign with the full source-asset bundle.
 * Website quote/contact submissions sync in idempotently on load.
 */
class WorkIntake extends Page
{
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['command', 'work_intake'];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static string|\UnitEnum|null $navigationGroup = 'Command';

    protected static ?string $navigationLabel = 'Work Intake';

    protected static ?string $title = 'Work Intake';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'work-intake';

    protected string $view = 'filament.operations.pages.work-intake';

    public bool $isManager = false;

    public bool $available = false;

    /** @var array<int, array<string, mixed>> */
    public array $groups = [];

    /** @var array<int, array<string, mixed>> */
    public array $people = [];

    public int $peopleTotal = 0; // V187

    public function mount(TaskService $tasks): void
    {
        $user = Auth::user();
        $this->isManager = $tasks->isManager($user);
        $this->available = $tasks->available();

        if (! $this->available) {
            return;
        }

        // V119: Overview manager-gate kore, ekhane chilo na —
        // staff page khullei write path cholto.
        if ($this->isManager) {
            $tasks->syncWebsiteIntake();
        }
        $load = $tasks->openLoadByUser();

        $this->groups = ! $this->isManager ? [] : $tasks->intakeBySource()->map(fn (array $group) => [
            'label' => $group['label'],
            'count' => $group['count'],
            'shown' => $group['shown'] ?? $group['items']->count(),
            'oldest_label' => $group['oldest']?->diffForHumans() ?? '',
            'items' => $group['items']->map(fn (WorkIntakeItem $item) => [
                'id' => $item->id,
                'title' => $item->title,
                'description' => $item->description,
                // V186: legacy ' Urgent '/'HIGH' raw pill/class e
                // jeto, assign select eo match na kore prothom
                // option Normal auto-select hoye downgrade hoto.
                'priority' => \App\Support\TextGuard::statusKey((string) $item->priority),
                'age' => $item->created_at?->diffForHumans(),
                'due_label' => $item->due_at?->copy()->setTimezone('Asia/Dhaka')->format('d M, g:i A'),
                'due_value' => $item->due_at?->copy()->setTimezone('Asia/Dhaka')->format('Y-m-d\TH:i'),
            ])->all(),
        ])->all();

        // V103: people/open-load manager-only snapshot.
        if (! $this->isManager) {
            return;
        }

        try {
            // V146: picker assertAssignable er moto — Viewer/
            // invalid role dekhiye submit e reject hoto, ar
            // role-null admin assignable holeo list e chilo na.
            // V187: cap-200 silent chilo — 201st manush
            // assign select e asto na, OM bujhto na.
            // V190: legacy-role manush o assign picker e.
            $peopleQuery = User::query()
                ->where(fn ($q) => $q->where('is_admin', true)
                    ->orWhere(fn ($staff) => $staff->withNormalizedRoles(
                        collect(\App\Enums\StaffRole::cases())
                            ->reject(fn ($r) => $r === \App\Enums\StaffRole::Viewer)
                            ->all())))
                ->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'));
            $this->peopleTotal = (clone $peopleQuery)->count();
            $this->people = $peopleQuery->orderBy('name')->limit(200) // V115: 51st staff assign hoto na; V122: null active o
                ->get(['id', 'name', 'role', 'designation'])
                ->map(fn (User $person) => [
                    'id' => $person->id,
                    'label' => $person->name.' — '.$person->designationLabel()
                        .' ('.($load->get($person->id) ?? 0).' open)',
                ])->all();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
