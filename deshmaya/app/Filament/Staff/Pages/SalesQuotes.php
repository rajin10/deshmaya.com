<?php

namespace App\Filament\Staff\Pages;

use App\Enums\StaffRole;
use App\Models\ContactMessage;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Support\LikeSearch;
use App\Support\QueryParam;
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

    /** Follow-ups due in the next 7 days, due soon first (point 85). */
    public array $dueFollowUps = [];

    // V100: list cap 20 — total na dekhale baki lukiye thakto.
    public int $followUpTotal = 0;

    public int $contactTotal = 0;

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

        $this->search = mb_substr(trim(QueryParam::string(request()->query('q'))), 0, 120);
        $status = QueryParam::string(request()->query('status'));
        $this->statusFilter = in_array($status, ['new', 'reviewing', 'quoted', 'closed'], true) ? $status : '';

        $this->page = max(1, QueryParam::int(request()->query('page'), 1));
        $query = QuoteRequest::query()->latest();
        if ($this->statusFilter !== '') {
            $query->where('status', $this->statusFilter);
        }
        if ($this->search !== '') {
            $search = $this->search;
            $query->where(function ($w) use ($search) {
                LikeSearch::apply($w, 'company', $search);
                foreach (['name', 'product_name', 'country', 'email'] as $column) {
                    LikeSearch::apply($w, $column, $search, 'or');
                }
            });
        }
        $hasSalesFields = Schema::hasColumn('quote_requests', 'assigned_to');

        if ($hasSalesFields) {
            // V97: owner list e sudhu Sales/OM/admin (server rule).
            $this->owners = User::query()
                ->where(fn ($w) => $w->whereIn('role', [
                    StaffRole::SalesManager->value,
                    StaffRole::OperationManager->value,
                ])->orWhere('is_admin', true))
                ->where(fn ($w) => $w->where('is_active', true)->orWhereNull('is_active'))
                ->orderBy('name')->get()
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])
                ->all();

            $today = now('Asia/Dhaka')->startOfDay();
            $this->followUpTotal = QuoteRequest::query()
                ->whereNotNull('follow_up_at')
                ->whereDate('follow_up_at', '<=', $today->copy()->addDays(7)->toDateString())
                ->where('status', '!=', 'closed')->count();
            $this->dueFollowUps = QuoteRequest::query()
                ->whereNotNull('follow_up_at')
                ->whereDate('follow_up_at', '<=', $today->copy()->addDays(7)->toDateString())
                ->where('status', '!=', 'closed')
                // V102: onek purono overdue 20 slot kheye
                // aj/kal due follow-up lukiye dito. BD page
                // er moto due-soon age, tarpor overdue
                // (notun overdue age).
                ->orderByRaw(
                    'CASE WHEN follow_up_at >= ? THEN 0 ELSE 1 END',
                    [$today->toDateString()])
                ->orderByRaw(
                    'CASE WHEN follow_up_at >= ? THEN follow_up_at END ASC',
                    [$today->toDateString()])
                ->orderByDesc('follow_up_at')
                ->with('owner')->limit(20)->get()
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
                // V102: stale-form guard er jonno form render
                // er somoy er updated_at.
                'updated_at' => $q->updated_at?->toDateTimeString(),
                'has_sales_fields' => $hasSalesFields,
            ])->all();

        if (Schema::hasTable('contact_messages')) {
            $this->contactTotal = ContactMessage::query()->count();
            // V99: latest 20 te purono "new" message hariye jeto
            // (20 ta replied ele). Actionable age: new (purono
            // age), tarpor read, tarpor replied.
            $this->contacts = ContactMessage::query()
                ->orderByRaw("CASE WHEN status = 'new' THEN 0 WHEN status = 'read' THEN 1 ELSE 2 END")
                ->orderByRaw("CASE WHEN status = 'new' THEN created_at END ASC")
                ->latest()->limit(20)->get()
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

    /**
     * wa.me needs country code. V99: age jekono 0 diye suru
     * number BD banano hoto — UK buyer 07700... er price reply
     * BD stranger er kache jete parto. Sudhu strict BD mobile
     * (01[3-9]...) 880 hobe; +... / 00... international jemon
     * ache temon; baki guess na kore button nai.
     */
    protected static function whatsapp(?string $phone): ?string
    {
        $raw = trim((string) $phone);
        // V102: country code er pore trunk (0) likhle
        // (+44 (0)7700...) wa.me vul number e jeto.
        $raw = preg_replace('/\(\s*0\s*\)/', '', $raw);
        $digits = preg_replace('/\D+/', '', $raw);
        if (str_starts_with($raw, '+')) {
            // Already international.
        } elseif (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (preg_match('/^01[3-9]\d{8}$/', $digits) === 1) {
            $digits = '880'.substr($digits, 1);
        } elseif (! str_starts_with($digits, '880')) {
            return null;
        }

        // V102: +880 01712345678 / +44 07700 900123 —
        // country code er porer trunk 0 bad. Onno format
        // V99 er motoi thakbe, guess hobe na.
        if (preg_match('/^88001[3-9]\d{8}$/', $digits) === 1) {
            $digits = '880'.substr($digits, 4);
        } elseif (preg_match('/^4407\d{9}$/', $digits) === 1) {
            $digits = '44'.substr($digits, 3);
        }

        $length = strlen($digits);

        return $length >= 10 && $length <= 15 ? $digits : null;
    }
}
