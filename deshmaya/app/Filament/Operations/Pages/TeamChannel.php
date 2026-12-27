<?php

namespace App\Filament\Operations\Pages;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

use App\Services\ConversationService;
use App\Services\PresenceService;
use Illuminate\Support\Facades\Auth;

/** Team Channel shortcut (Step 6): opens the shared team thread. */
class TeamChannel extends Inbox
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?string $navigationLabel = 'Team Channel';

    protected static ?string $title = 'Team Channel';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'team-channel';

    public function mount(ConversationService $conversations, PresenceService $presence): void
    {
        $user = Auth::user();

        if ($conversations->available() && $user && ! request()->query('conversation')) {
            $team = $conversations->teamChannel($user);
            if ($team) {
                request()->query->set('conversation', (string) $team->id);
                request()->query->set('type', 'team');
            }
        }

        parent::mount($conversations, $presence);
    }
}
