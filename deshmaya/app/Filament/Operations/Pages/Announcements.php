<?php

namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

use App\Services\ConversationService;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/** Announcements (Step 6): pinned broadcast messages, read-only list. */
class Announcements extends Page
{
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['conversation', 'announcements'];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSpeakerWave;

    protected static string|\UnitEnum|null $navigationGroup = 'Conversation';

    protected static ?string $navigationLabel = 'Announcements';

    protected static ?string $title = 'Announcements';

    protected static ?int $navigationSort = 4;

    protected static ?string $slug = 'announcements';

    protected string $view = 'filament.operations.pages.announcements';

    public bool $available = false;

    public bool $isManager = false;

    /** @var array<int, array<string, mixed>> */
    public array $items = [];

    public int $itemsTotal = 0; // V187

    public function mount(ConversationService $conversations): void
    {
        $user = Auth::user();
        $this->available = $conversations->available();
        $this->isManager = $conversations->isManager($user);

        if (! $this->available || ! $user) {
            return;
        }

        $this->itemsTotal = $conversations->announcementsCount($user);
        $this->items = $conversations->announcements($user)->map(fn ($m) => [
            'id' => $m->id,
            'title' => $m->conversation?->title,
            'body' => $m->body,
            'sender' => $m->sender?->name ?? 'System',
            'urgent' => (bool) $m->is_urgent,
            'at' => $m->created_at?->copy()->setTimezone('Asia/Dhaka')->format('d M Y, g:i A'),
            'conversation_id' => $m->conversation_id,
            // V180: attachment-only pinned broadcast faka card
            // asto — inbox er moto file naam/link dekhano.
            'attachments' => $m->attachments->map(fn ($a) => [
                'name' => $a->original_name ?: basename($a->path),
                'url' => $a->url(),
                'is_image' => $a->isImage(),
                'is_audio' => $a->isAudio(),
            ])->all(),
        ])->all();
    }
}
