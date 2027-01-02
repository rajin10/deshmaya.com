<?php

namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

use App\Models\Conversation;
use App\Services\ConversationService;
use App\Services\PresenceService;
use App\Support\QueryParam;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/**
 * Inbox (Step 6, Conversation group): task threads, 1:1, team and
 * broadcast in one list with unread badges; open thread via
 * ?conversation=ID, search via ?q=, filter via ?type=.
 */
class Inbox extends Page
{
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['conversation', 'inbox'];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static string|\UnitEnum|null $navigationGroup = 'Conversation';

    protected static ?string $navigationLabel = 'Inbox';

    protected static ?string $title = 'Inbox';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'inbox';

    protected string $view = 'filament.operations.pages.inbox';

    /** OM87: real unread count in the sidebar, own inbox only. */
    public static function getNavigationBadge(): ?string
    {
        $user = Auth::user();
        if (! $user) {
            return null;
        }
        $count = app(ConversationService::class)->unreadCount($user);

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'danger';
    }

    public bool $available = false;

    public bool $isManager = false;

    public string $search = '';

    public string $typeFilter = '';

    public int $unreadTotal = 0;

    /** Accessible conversation total (list cap 100). */
    public int $conversationsTotal = 0;

    /** @var array<int, array<string, mixed>> */
    public array $conversations = [];

    /** @var array<string, mixed>|null */
    public ?array $open = null;

    /** @var array<int, array<string, mixed>> */
    public array $staff = [];
    public array $assignableStaff = []; // V168

    public function mount(ConversationService $conversations, PresenceService $presence): void
    {
        $user = Auth::user();
        $this->available = $conversations->available();
        $this->isManager = $conversations->isManager($user);
        // Cap matches the search input maxlength (Sales/BD already
        // cap theirs); unknown type values fall back to all.
        $this->search = mb_substr(\App\Support\TextGuard::unicodeTrim(QueryParam::string(request()->query('q'))), 0, 80); // V192 NBSP
        // V184: ?type= Direct (case/space) filter bad hoye
        // sob chat dekhaito — legacy value normalize koro.
        $type = \App\Support\TextGuard::statusKey(QueryParam::string(request()->query('type')));
        $this->typeFilter = in_array($type, Conversation::TYPES, true) ? $type : '';

        if (! $this->available || ! $user) {
            return;
        }

        // Team channel exists from first inbox open.
        $conversations->teamChannel($user);

        $this->staff = $conversations->staffUsers()
            ->reject(fn ($member) => $member->id === $user->id)
            ->map(fn ($member) => [
                'id' => $member->id, 'name' => $member->name,
                'designation' => $member->designationLabel(), 'initials' => $member->initials(), 'role_color' => $member->staffRole()?->color() ?? '#145a32', 'presence' => $presence->statusFor($member), 'photo_url' => $member->photo_path ? \Illuminate\Support\Facades\Storage::disk('public')->url($member->photo_path) : null,
            ])->values()->all();

        // V168: Make-task picker e Viewer chilo (submit ei
        // reject), nijeke assign kora jeto na. Convert er
        // jonno Viewer bad, self shoho alada list.
        $this->assignableStaff = $conversations->staffUsers()
            ->reject(fn ($member) => ! $member->is_admin
                && $member->staffRole()
                    === \App\Enums\StaffRole::Viewer)
            ->map(fn ($member) => [
                'id' => $member->id, 'name' => $member->name,
            ])->values()->all();

        // V110: open chat age load+markRead, tarpor list —
        // na hole khola chat ei "1 unread" dekhaito.
        $openId = QueryParam::int(request()->query('conversation'));
        if ($openId > 0) {
            $this->open = $this->loadThread($conversations, $user, $openId);
        }
        // V112: total filter/search shoho — na hole search e
        // "Showing 3 of 120 chats" bhul dekhaito.
        $filterType = in_array($this->typeFilter, Conversation::TYPES, true)
            ? $this->typeFilter : null;
        $this->conversationsTotal = $conversations->inboxCount(
            $user, $filterType, $this->search ?: null);

        $list = $conversations->inboxFor($user, $filterType, $this->search ?: null);

        // V103: filter/search e badge bodle jeto; total alada count.
        $this->unreadTotal = $conversations->unreadCount($user);
        $this->conversations = $list->map(function (Conversation $c) use ($user, $presence) {
            // V184: legacy type (' Direct '/unknown) label ar
            // title bhange dito — in-memory normalize, DB na.
            $c->type = self::chatType($c->type);

            return [
            'id' => $c->id,
            'type' => $c->type,
            'title' => $c->displayTitle($user),
            'unread' => (int) $c->unread_count,
            'last_body' => $c->latestMessage?->body,
            'last_sender' => $c->latestMessage?->sender?->name ?? 'System',
            'last_at' => $c->last_message_at?->diffForHumans(),
            'urgent' => (bool) $c->latestMessage?->is_urgent,
            // V116: observer (markRead row) participant list e na.
            'participants' => $c->participants
                ->reject(fn ($p) => \App\Support\TextGuard::statusKey((string) ($p->pivot->role ?? '')) === 'observer')
                ->map(fn ($p) => [
                    'name' => $p->name,
                    'presence' => $presence->statusFor($p),
                ])->values()->all(),
            ];
        })->all();
    }

    /** V184: known chat type, na hole short 'chat' label. */
    protected static function chatType(mixed $type): string
    {
        $type = \App\Support\TextGuard::statusKey((string) $type);

        return in_array($type, Conversation::TYPES, true) ? $type : 'chat';
    }

    protected function loadThread(ConversationService $conversations, $user, int $id): ?array
    {
        $conversation = Conversation::with(['participants', 'task'])->find($id);

        if (! $conversation || ! $conversations->canAccess($user, $conversation)) {
            return null;
        }
        // V184: open thread eo legacy type normalize.
        $conversation->type = self::chatType($conversation->type);

        // Latest 200, shown oldest-first. (Ascending + limit hid
        // every message after the first 200.)
        $loadedAt = now();
        $messages = $conversation->messages()
            ->with(['sender', 'attachments', 'mentions'])
            ->reorder('created_at', 'desc')->reorder('id', 'desc')
            ->limit(200)->get()->reverse()->values();

        // V112: load er pore asa message na dekhei read hobe na —
        // dekhano sesh message porjontoi mark.
        // V192: dekhano sesh message id porjonto read —
        // same-second porer message unread thakbe.
        $conversations->markRead($user, $conversation,
            $messages->max('created_at') ?? $loadedAt,
            $messages->max('id') !== null
                ? (int) $messages->max('id') : null);

        // V109: 200 cap chupchap chilo — total thakle note dekhabe.
        $messagesTotal = $conversation->messages()->count();

        return [
            'messages_total' => $messagesTotal,
            'messages_capped' => $messagesTotal > $messages->count(),
            'id' => $conversation->id,
            'type' => $conversation->type,
            'title' => $conversation->displayTitle($user),
            'task_title' => $conversation->task?->title,
            'participants' => $conversation->participants
                ->reject(fn ($p) => \App\Support\TextGuard::statusKey((string) ($p->pivot->role ?? '')) === 'observer')
                ->pluck('name')->values()->all(),
            'messages' => $messages->map(fn ($m) => [
                'id' => $m->id,
                'sender' => $m->sender?->name ?? 'System',
                'initials' => $m->sender?->initials() ?? 'DM',
                'role_color' => $m->sender?->staffRole()?->color() ?? '#145a32',
                'body' => $m->body,
                // V184: legacy ' System ' e edit/delete
                // button dekhaito — normalize kore dao.
                'type' => \App\Support\TextGuard::statusKey((string) $m->type),
                'urgent' => (bool) $m->is_urgent,
                'pinned' => (bool) $m->is_pinned,
                'edited' => (bool) $m->edited_at,
                'own' => $m->sender_id === $user->id,
                // V110: pin button sobai dekhto, service sudhu
                // sender/OM ke dito — click e error asto.
                'can_pin' => $m->sender_id === $user->id || $this->isManager,
                'at' => $m->created_at?->copy()->setTimezone('Asia/Dhaka')->format('d M, g:i A'),
                'mentions' => $m->mentions->pluck('name')->all(),
                'attachments' => $m->attachments->map(fn ($a) => [
                    'name' => $a->original_name ?: basename($a->path),
                    'url' => $a->url(),
                    'is_image' => $a->isImage(),
                    'is_audio' => $a->isAudio(),
                ])->all(),
            ])->all(),
        ];
    }
}
