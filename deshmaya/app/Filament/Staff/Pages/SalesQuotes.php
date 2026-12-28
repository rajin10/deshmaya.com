<?php

namespace App\Filament\Staff\Pages;

use App\Enums\StaffRole;
use App\Models\ContactMessage;
use App\Models\QuoteRequest;
use App\Models\User;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/** Sales: buyer quote requests + contact messages, status in one tap. */
class SalesQuotes extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?string $navigationLabel = 'Quotes';

    protected static ?string $title = 'Quotes';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'quotes';

    protected string $view = 'filament.staff.pages.sales-quotes';

    public array $counts = [];

    public array $quotes = [];

    public array $contacts = [];

    /** Staff who can own a quote (point 58). */
    public array $owners = [];

    /** Follow-ups due in the next 7 days, overdue first (point 85). */
    public array $dueFollowUps = [];

    public string $search = '';

    public string $statusFilter = '';

    public int $page = 1;

    public int $total = 0;

    public int $lastPage = 1;

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return (bool) $user && ($user->is_admin
            || $user->role === StaffRole::SalesManager
            || $user->role === StaffRole::OperationManager);
    }

    public function mount(): void
    {
        if (! Schema::hasTable('quote_requests')) {
            return;
        }

        $this->counts = array_merge(
            ['new' => 0, 'reviewing' => 0, 'quoted' => 0, 'closed' => 0],
            QuoteRequest::query()->where('created_at', '>=', now()->subDays(30))
                ->select('status')->selectRaw('COUNT(*) as total')
                ->groupBy('status')->pluck('total', 'status')
                ->map(fn ($total) => (int) $total)->all()
        );

        $this->search = mb_substr(trim((string) request()->query('q', '')), 0, 120);
        $status = (string) request()->query('status', '');
        $this->statusFilter = in_array($status, ['new', 'reviewing', 'quoted', 'closed'], true) ? $status : '';

        $this->page = max(1, (int) request()->query('page', 1));
        $query = QuoteRequest::query()->latest();
        if ($this->statusFilter !== '') {
            $query->where('status', $this->statusFilter);
        }
        if ($this->search !== '') {
            $like = '%'.$this->search.'%';
            $query->where(fn ($w) => $w->where('company', 'like', $like)
                ->orWhere('name', 'like', $like)
                ->orWhere('product_name', 'like', $like)
                ->orWhere('country', 'like', $like)
                ->orWhere('email', 'like', $like));
        }
        $hasSalesFields = Schema::hasColumn('quote_requests', 'assigned_to');

        if ($hasSalesFields) {
            $this->owners = User::query()->whereNotNull('role')
                ->where(fn ($w) => $w->where('is_active', true)->orWhereNull('is_active'))
                ->orderBy('name')->get()
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])
                ->all();

            $today = now('Asia/Dhaka')->startOfDay();
            $this->dueFollowUps = QuoteRequest::query()
                ->whereNotNull('follow_up_at')
                ->where('follow_up_at', '<=', $today->copy()->addDays(7)->toDateString())
                ->where('status', '!=', 'closed')
                ->with('owner')->orderBy('follow_up_at')->limit(20)->get()
                ->map(fn (QuoteRequest $q) => [
                    'id' => $q->id,
                    'company' => $q->company ?: $q->name,
                    'product' => $q->product_name,
                    'owner' => $q->owner?->name,
                    'due_label' => $q->follow_up_at->lt($today)
                        ? 'Overdue · '.$q->follow_up_at->format('d M')
                        : ($q->follow_up_at->isSameDay($today)
                            ? 'Today' : $q->follow_up_at->format('d M')),
                    'overdue' => $q->follow_up_at->lt($today),
                ])->all();
        }

        $this->total = (clone $query)->count();
        $this->lastPage = max(1, (int) ceil($this->total / 50));
        $this->page = min($this->page, $this->lastPage);
        $this->quotes = $query->with($hasSalesFields ? 'owner' : [])
            ->offset(($this->page - 1) * 50)->limit(50)->get()
            ->map(fn (QuoteRequest $q) => [
                'id' => $q->id,
                'company' => $q->company ?: $q->name,
                'name' => $q->name,
                'country' => $q->country,
                'product' => $q->product_name,
                'quantity' => $q->quantity ? rtrim(rtrim((string) $q->quantity, '0'), '.').' '.($q->unit ?: '') : null,
                'email' => $q->email,
                'phone' => $q->phone,
                'whatsapp' => self::whatsapp($q->phone),
                'message' => $q->message,
                'status' => $q->status,
                'when' => $q->created_at?->diffForHumans(),
                'owner_id' => $hasSalesFields ? $q->assigned_to : null,
                'owner' => $hasSalesFields ? $q->owner?->name : null,
                'note' => $hasSalesFields ? $q->note : null,
                'amount' => $hasSalesFields && $q->amount !== null
                    ? rtrim(rtrim((string) $q->amount, '0'), '.') : null,
                'currency' => $hasSalesFields ? ($q->currency ?: 'BDT') : 'BDT',
                'follow_up_at' => $hasSalesFields
                    ? $q->follow_up_at?->format('Y-m-d') : null,
                'has_sales_fields' => $hasSalesFields,
            ])->all();

        if (Schema::hasTable('contact_messages')) {
            $this->contacts = ContactMessage::query()->latest()->limit(20)->get()
                ->map(fn (ContactMessage $c) => [
                    'id' => $c->id,
                    'company' => $c->company ?: $c->name,
                    'country' => $c->country,
                    'subject' => $c->subject ?: $c->products,
                    'email' => $c->email,
                    'phone' => $c->phone,
                    'whatsapp' => self::whatsapp($c->phone),
                    'message' => $c->message ?? null,
                    'status' => $c->status,
                    'when' => $c->created_at?->diffForHumans(),
                ])->all();
        }
    }

    /** wa.me needs country code: local 01... becomes 8801... */
    protected static function whatsapp(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if (str_starts_with($digits, '0')) {
            $digits = '880'.substr($digits, 1);
        }

        return strlen($digits) >= 10 ? $digits : null;
    }
}
