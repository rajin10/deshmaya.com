<?php

namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

use App\Models\Conversation;
use App\Services\ConversationService;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/**
 * Broadcast (Step 6, Conversation group, OM only): send to all staff,
 * one role, or selected people; read receipts per broadcast.
 */
class Broadcast extends Page
{
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['conversation', 'broadcast'];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static string|\UnitEnum|null $navigationGroup = 'Conversation';

    protected static ?string $navigationLabel = 'Broadcast';

    protected static ?string $title = 'Broadcast';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'broadcast';

    protected string $view = 'filament.operations.pages.broadcast';

    public bool $available = false;

    /** @var array<string, string> */
    public array $roleOptions = [];

    /** @var array<int, array<string, mixed>> */
    public array $staff = [];

    /** @var array<int, array<string, mixed>> */
    public array $recent = [];

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return (bool) $user && ($user->isOperationManager() || $user->is_admin);
    }

    public function mount(ConversationService $conversations): void
    {
        $this->available = $conversations->available();
        $this->roleOptions = $conversations->roleOptions();

        if (! $this->available) {
            return;
        }

        $this->staff = $conversations->staffUsers()->map(fn ($member) => [
            'id' => $member->id, 'name' => $member->name,
            'designation' => $member->designationLabel(),
        ])->all();

        $this->recent = Conversation::query()->where('type', 'broadcast')
            ->with('firstMessage')->orderByDesc('last_message_at')->limit(10)->get()
            ->map(function (Conversation $c) use ($conversations) {
                $receipts = $conversations->readReceipts($c);

                return [
                    'id' => $c->id,
                    'title' => $c->title,
                    // V117: reply ele ghoshona bodle jeto.
                    'body' => $c->firstMessage?->body,
                    'at' => $c->last_message_at?->diffForHumans(),
                    'read_count' => $receipts->where('has_read', true)->count(),
                    'total' => $receipts->count(),
                    'unread_names' => $receipts->where('has_read', false)
                        ->map(fn ($r) => $r['user']?->name)->filter()->values()->all(),
                ];
            })->all();
    }
}
