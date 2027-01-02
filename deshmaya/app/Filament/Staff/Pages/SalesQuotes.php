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

    public bool $showAllContacts = false;

    public bool $showAllFollowUps = false;

    public string $search = '';

    public string $statusFilter = '';

    /** V116: exact quote id from a follow-up "Open quote" link. */
    public int $quoteId = 0;

    public int $page = 1;

    public int $total = 0;

    public int $lastPage = 1;

    public static function canAccess(): bool
    {
        $user = Auth::user();

        // V152: inactive Sales er canAccess o bondho
        // (BD/Quality page er motoi, defence-in-depth).
        return (bool) $user && $user->is_active !== false
            && ($user->is_admin
            || in_array(self::rawRole($user), [
                StaffRole::SalesManager->value,
                StaffRole::OperationManager->value], true));
    }

    /** V139: legacy invalid role string e enum cast 500 dito. */
    protected static function rawRole($user): ?string
    {
        // V188: legacy casing/space known role-i (User e ek jayga).
        return \App\Models\User::normalizeRoleValue(
            $user?->getAttributes()['role'] ?? null);
    }

    /**
     * V143: locked row er field gulay bhag kora contact —
     * prottek field alada mask pass kore, kintu eksathe
     * dekhale jora lege jay (company 017123 + country
     * 45678). Puro row + prottek jora (duita order ei)
     * maskSplitRow diye check, Hidden hole tai thakbe.
     * Owner/OM (can_edit) row te eta chole na.
     */
    protected static function maskSplitFields(array $raw, array $masked): array
    {
        // V214: page-level pair loop maskSplitRow er bhetorer
        // pair/triple check-i abar korto (50 row te ~1.9s).
        // Ek call ei sob fragment check hoy.
        return \App\Support\ContactGuard::maskSplitRow($raw, $masked);
    }

    /** V189: NBSP/ZWSP-only lekha faka-i (twin fallback e). */
    protected static function hasVisibleText($value): bool
    {
        return trim((string) $value) !== ''
            && ! \App\Support\TextGuard::invisibleOnly(
                (string) $value);
    }

    public function mount(): void
    {
        if (! Schema::hasTable('quote_requests')) {
            return;
        }

        // V219: bracket/fullwidth status ('(closed)',
        // 'ｃｌｏｓｅｄ') PHP statusKey te closed, SQL chain e
        // fold hoy na (depth) — count new hoto, search oracle
        // khulto. Distinct raw status PHP diye bucket kore
        // count + filter/search variant list ek-i hisab.
        $statusVariants = ['reviewing' => [], 'quoted' => [],
            'closed' => []];
        foreach (QuoteRequest::query()->distinct()
            ->pluck('status') as $rawStatus) {
            $key = \App\Support\TextGuard::statusKey(
                (string) $rawStatus);
            if (isset($statusVariants[$key])) {
                $statusVariants[$key][] = $rawStatus;
            }
        }
        $this->counts = ['new' => 0, 'reviewing' => 0,
            'quoted' => 0, 'closed' => 0];
        // V118: future created_at row o count e dhukto.
        // V213: unknown/blank status new hisebe count.
        foreach (QuoteRequest::query()
            ->where('created_at', '>=', now()->subDays(30))
            ->where('created_at', '<=', now())
            ->pluck('status') as $rawStatus) {
            $key = \App\Support\TextGuard::statusKey(
                (string) $rawStatus);
            $this->counts[isset($statusVariants[$key])
                ? $key : 'new']++;
        }

        // V190: NBSP/ZWSP-only q phantom filter banato.
        $rawSearch = QueryParam::string(request()->query('q'));
        $this->search = \App\Support\TextGuard::invisibleOnly($rawSearch)
            ? '' : mb_substr(trim($rawSearch), 0, 120);
        // V188: ?status=New casing e filter hariye jeto (BD V187).
        // V189: NBSP/ZWSP padding eo status filter kaj korbe.
        // V197: ?status=closed. punctuation shoho filter
        // hariye jeto.
        $status = \App\Support\TextGuard::statusKey(
            QueryParam::string(request()->query('status')));
        $this->statusFilter = in_array($status, ['new', 'reviewing', 'quoted', 'closed'], true) ? $status : '';

        $this->page = max(1, QueryParam::int(request()->query('page'), 1));
        $this->quoteId = max(0, QueryParam::int(request()->query('quote'), 0));
        if ($this->quoteId > 0) {
            // Exact-quote view: filters do not apply, do not show.
            $this->search = '';
            $this->statusFilter = '';
        }
        $this->showAllContacts = \App\Support\TextGuard::normKey(QueryParam::string(request()->query('contacts'))) === 'all';
        $this->showAllFollowUps = \App\Support\TextGuard::normKey(QueryParam::string(request()->query('followups'))) === 'all';
        // V118/V121: follow-up, quote list ar search — sob
        // jaygay can_edit hisab ek-i, tai viewer agei nao.
        $viewer = Auth::user();
        $viewerManager = (bool) $viewer && ($viewer->is_admin
            || self::rawRole($viewer)
                === StaffRole::OperationManager->value);
        $viewerId = (int) ($viewer->id ?? 0);
        $hasSalesFields = Schema::hasColumn('quote_requests', 'assigned_to');
        // V140: owner trashed/inactive/role-bodle gele quote
        // claimable (contact handler V139 er motoi) — search,
        // follow-up ar list, sob jaygay ek-i dead-owner hisab.
        $deadOwnerIds = [];
        if ($hasSalesFields) {
            $ownerIds = QuoteRequest::query()
                ->whereNotNull('assigned_to')
                ->distinct()->pluck('assigned_to')
                ->map(fn ($id) => (int) $id)->all();
            $aliveOwnerIds = User::withTrashed()
                ->whereIn('id', $ownerIds)->get()
                ->filter(fn (User $u) => ! $u->trashed()
                    && $u->is_active !== false
                    && ($u->is_admin
                        || in_array(self::rawRole($u), [
                            StaffRole::SalesManager->value,
                            StaffRole::OperationManager->value], true)))
                ->pluck('id')->map(fn ($id) => (int) $id)->all();
            $deadOwnerIds = array_values(
                array_diff($ownerIds, $aliveOwnerIds));
        }
        // V115: same-second row page 1/2 te repeat/hariye jeto.
        $query = QuoteRequest::query()->latest()->orderByDesc('id');
        // V119/V120: future created_at quote list er age
        // asto, claim/close o kora jeto. Exact-quote view
        // teo na — follow-up list o future bad dey, tai
        // "Open quote" link future quote e ashe na.
        $query->where(fn ($w) => $w->whereNull('created_at')->orWhere('created_at', '<=', now())); // V126: NULL timestamp row invisible chilo
        // V116: "Open quote" lands on that exact quote; a stale
        // status/search filter must not hide it.
        if ($this->quoteId > 0) {
            $query->whereKey($this->quoteId);
        } elseif ($this->statusFilter !== '') {
            // V127: legacy casing filter e lukiye jeto.
            // V181: blank status new filter eo asbe.
            if ($this->statusFilter === 'new') {
                // V213: unknown status o new filter e (count moto).
                // V219: bracket/fullwidth variant o bad.
                $known = array_merge(...array_values($statusVariants));
                $query->where(fn ($w) => $w->whereNull('status')
                    ->orWhere(fn ($open) => $open
                        ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." NOT IN ('reviewing','quoted','closed')")
                        ->when($known !== [],
                            fn ($q) => $q->whereNotIn('status', $known))));
            } else {
                // V219: raw variant shoho filter e asbe.
                $variants = $statusVariants[$this->statusFilter];
                $query->where(fn ($w) => $w
                    ->whereRaw(
                        \App\Support\TextGuard::sqlStatusKey('status')." = ?", [$this->statusFilter])
                    ->when($variants !== [],
                        fn ($q) => $q->orWhereIn('status', $variants)));
            }
        }
        if ($this->quoteId === 0 && $this->search !== '') {
            // V115: Bangla/fullwidth digit, +880/00880 diye
            // search korle ASCII/017.. stored number milto na;
            // note/owner/id o search hoto na.
            $search = trim(\App\Support\ContactGuard::normalize($this->search));
            $digits = preg_replace('/\D+/', '', $search);
            // V164: "+44 (0)7700..", "+44 07700..", "0044.."
            // ba ext shoho search e stored "+447700.." milto
            // na (dedupe/whatsapp e trunk-0 cholleo search e
            // chilo na) — buyer quote khuje pawa jeto na.
            // Ext bad diye phone-like check, variant e
            // trunk-0 jog/biyog duitai (stored jekono form).
            $phoneSearch = trim(preg_replace(
                '/(?:\bext\.?|\bextension|#|\bx)\s*\d{1,6}\s*$/i',
                '', $search));
            $phoneDigits = preg_replace('/\D+/', '', $phoneSearch);
            // V117: "Mango 500" search e phone e 500 thaka
            // sob quote asto. Phone variant sudhu phone-like
            // search e (digit/punct, kompokkhe 4 digit).
            $phoneLike = preg_match('/^[+()\d\s.\/-]+$/', $phoneSearch) === 1
                && strlen($phoneDigits) >= 4;
            $digitVariants = ! $phoneLike ? [] : array_filter([
                $phoneDigits,
                str_starts_with($phoneDigits, '00')
                    ? substr($phoneDigits, 2) : null,
                str_starts_with($phoneDigits, '880')
                    ? '0'.substr($phoneDigits, 3) : null,
                str_starts_with($phoneDigits, '00880')
                    ? '0'.substr($phoneDigits, 5) : null,
                str_starts_with($phoneDigits, '0')
                    ? '880'.substr($phoneDigits, 1) : null,
                // Local form (07700..) intl stored er sesh
                // ongsho — lomba holei, fragment e na.
                strlen($phoneDigits) >= 10
                    && str_starts_with($phoneDigits, '0')
                    ? substr($phoneDigits, 1) : null,
            ]);
            foreach ([...$digitVariants] as $variant) {
                foreach (['886', '880', '977', '972', '966', '971',
                    '856', '855', '421', '386', '385', '381', '380',
                    '359', '353', '358', '254', '233', '234', '212',
                    '95', '94', '93', '92', '91', '90', '86', '84',
                    '82', '81', '66', '63', '62', '64', '61', '60',
                    '49', '46', '44', '43', '41', '40', '33', '32',
                    '31', '27', '20'] as $code) {
                    if (str_starts_with($variant, $code.'0')) {
                        $digitVariants[] = $code
                            .substr($variant, strlen($code) + 1);
                        break;
                    }
                    if (str_starts_with($variant, $code)) {
                        $digitVariants[] = $code.'0'
                            .substr($variant, strlen($code));
                        // V165: intl search e bare local stored
                        // (07700..) milto na — code chara
                        // national ongsho o variant, stored
                        // local er substring hishebe milbe.
                        $national = substr($variant, strlen($code));
                        if (strlen($national) >= 9) {
                            $digitVariants[] = $national;
                        }
                        break;
                    }
                }
            }
            // V175: Hungary (+36) / Lithuania (+370) intl
            // search e trunk shoho local stored (06 20.. /
            // 8 6..) milto na.
            foreach ([...$digitVariants] as $variant) {
                if (preg_match('/^36(?:20|30|50|70)\d{7}$/', $variant) === 1) {
                    $digitVariants[] = '06'.substr($variant, 2);
                }
                if (preg_match('/^3706\d{7}$/', $variant) === 1) {
                    $digitVariants[] = '8'.substr($variant, 3);
                }
                // V175: Estonia 7-digit mobile o.
                if (preg_match('/^3725\d{6}$/', $variant) === 1) {
                    $digitVariants[] = substr($variant, 3);
                }
            }
            // V168: no-trunk desh (Spain/Singapore/Italy/Gulf)
            // intl search e bare local stored milto na — code
            // chara exact-length national variant. Length
            // exact na hole guess na, fragment oracle hobe na.
            foreach ([...$digitVariants] as $variant) {
                foreach (['351' => 9, '420' => 9, '974' => 8,
                    '965' => 8, '968' => 8, '973' => 8,
                    '852' => 8, '34' => 9, '39' => 10,
                    '48' => 9, '30' => 10, '47' => 8,
                    // V170: Latvia (+371) o no-trunk chilo,
                    // list e chilo na — bare local milto na.
                    '45' => 8, '65' => 8, '371' => 8,
                    // V176: Norway (+47) o no-trunk chilo,
                    // list e chilo na — bare local milto na.
                    '47' => 8,
                    // V173: Estonia (+372) o no-trunk (WhatsApp
                    // guard list e ache) — bare local milto na.
                    '372' => 8,
                    // V175: Malta/Cyprus/Luxembourg o no-trunk.
                    '356' => 8, '357' => 8, '352' => 9,
                    // V177: Slovenia national 8 digit — generic
                    // 9+ variant e bare local (031..) milto na.
                    '386' => 8]
                        as $code => $nationalLen) {
                    $code = (string) $code;
                    if (strlen($variant) === strlen($code) + $nationalLen
                        && str_starts_with($variant, $code)) {
                        $digitVariants[] = substr($variant, strlen($code));
                        break;
                    }
                }
            }
            // V197: UAE landline intl (+971 4...) search e
            // bare local stored (04...) milto na — trunk-0
            // shoho exact-length variant. Italy landline
            // (+39 06..., national 9) o bare local (06...)
            // milto na. Mobile (971+9 / 39+10) ager motoi.
            foreach ([...$digitVariants] as $variant) {
                foreach ([['971', 8], ['39', 9]]
                        as [$code, $nationalLen]) {
                    if (strlen($variant)
                            === strlen($code) + $nationalLen
                        && str_starts_with($variant, $code)) {
                        $national = substr($variant, strlen($code));
                        $digitVariants[] = $code === '971'
                            ? '0'.$national : $national;
                        break;
                    }
                }
            }
            // V165: +1 search e bare NANP stored ((212)
            // 555-0123) milto na — 1 chara 10 digit o variant.
            foreach ([...$digitVariants] as $variant) {
                if (preg_match('/^1[2-9]\d{9}$/', $variant) === 1) {
                    $digitVariants[] = substr($variant, 1);
                }
            }
            // V170: +7 search eo bare local / trunk-8 stored
            // milto na — exact-length holei variant.
            foreach ([...$digitVariants] as $variant) {
                if (preg_match('/^7[3-9]\d{9}$/', $variant) === 1) {
                    $digitVariants[] = substr($variant, 1);
                    $digitVariants[] = '8'.substr($variant, 1);
                }
            }
            $phoneVariants = ! $phoneLike ? [] : array_filter(
                array_unique([$search, $phoneSearch,
                    ...$digitVariants]));
            $hasNote = Schema::hasColumn('quote_requests', 'note');
            // V122: contact-like search (phone/email) company/
            // product/country diyeo locked quote oracle hoto —
            // emon search e oi field o sudhu editable quote e.
            // V144: choto digit fragment (q=456) o ek-i oracle
            // — digit/punct term e 2+ digit holei contact-like
            // (phone variant ager motoi 4+ digit ei).
            // V145: '_'/'*'/':' separator ba domain fragment
            // (gmail.com) diyeo locked company oracle hoto —
            // letter-chara digit term + domain-shape o contact-like.
            // V162: ek digit ba sudhu punctuation (q=5, q=.)
            // diyeo locked company/product oracle hoto —
            // letter-chara jekono term-i contact-like.
            $digitFragment = preg_match('/\p{L}/u', $search) !== 1;
            // V147: "john at gmail" / "john_at_gmail" /
            // "gmail dot com" fragment eo locked company
            // oracle hoto.
            // V148: space chara hyphen/slash/bracket form
            // (john-at-gmail, john/at/gmail, john[at]gmail,
            // gmail/dot/com), bare provider token (gmail),
            // ar letter+digit fragment (a01712, 01712a345)
            // diyeo oracle hoto. "Mango 500" spaced product
            // search contact-like na — token e 4+ digit +
            // letter duitai lagbe.
            $contactLike = $phoneLike || $digitFragment
                || str_contains($search, '@')
                || preg_match('/\b[a-z0-9-]+\.[a-z]{2,}\b/i', $search) === 1
                || preg_match('/\b\w+\s+(?:at|_at_|-at-|\[at\]|\(at\))\s+\w+/i', $search) === 1
                || preg_match('/\b\w+_at_\w+/i', $search) === 1
                || preg_match('/\b\w+\s+dot\s+\w+/i', $search) === 1
                || preg_match('/\b\w+\s*(?:-at-|\/at\/|\[at\]|\(at\)|\{at\})\s*\w+/i', $search) === 1
                || preg_match('/\b\w+\s*(?:-dot-|\/dot\/|\[dot\]|\(dot\)|\{dot\})\s*\w+/i', $search) === 1
                || preg_match('/\b(?:gmail|yahoo|hotmail|outlook|icloud|protonmail|aol|msn|yandex|zoho|gmx)\b/i', $search) === 1
                // V149: separator domain fragment (gmail_com,
                // gmail_dot_com, example-com, example;com)
                // diyeo oracle hoto. TLD/provider word lagbe,
                // tai pointed-gourd type product search cholbe.
                // V150: slash/pipe/tilde/hash separator
                // (gmail/com, gmail|com) ar provider + space
                // + TLD (gmail com) diyeo oracle hoto.
                || preg_match('/\b[a-z0-9]+[_\-;:\/|~#](?:com|net|org|bd|io|co|info|biz|me|uk|us)\b/i', $search) === 1
                || preg_match('/\b(?:gmail|yahoo|hotmail|outlook|icloud|protonmail)[_\-;:\/|~#][a-z]{2,}\b/i', $search) === 1
                // V152: baki separator (= , + & % * ^ $ bullet
                // em-dash), bracket TLD (example[com],
                // example[.]com), <at>/<dot> ar digit-group +
                // word fragment ("017-12 boxes") diyeo locked
                // company oracle hoto.
                || preg_match('/\b[a-z0-9]+\s*[=,+&%*^$•·—–]\s*(?:com|net|org|bd|io|co|info|biz|me|uk|us)\b/i', $search) === 1
                || preg_match('/\b[a-z0-9]+\s*(?:[\[({<]\s*(?:com|net|org|bd|io|co|info|biz|me|uk|us)\s*[\])}>]|[\[({<]\s*\.\s*[\])}>]\s*(?:com|net|org|bd|io|co|info|biz|me|uk|us)\b)/i', $search) === 1
                || preg_match('/\b\w+\s*(?:<at>|<dot>)\s*\w+/i', $search) === 1
                || (preg_match('/\b\d{2,5}[-.\/]\d{2,5}\b/', $search) === 1
                    && strlen($digits) >= 5)
                || preg_match('/\b(?:gmail|yahoo|hotmail|outlook|icloud|protonmail)\s+(?:com|net|org|bd|io|co|info|biz|me|uk|us)\b/i', $search) === 1
                || preg_match('/\b\w+_(?:dot|at)_\w+/i', $search) === 1
                || preg_match('/\b(?=[a-z0-9]*[a-z])(?=(?:[a-z0-9]*\d){4})[a-z0-9]+\b/i', $search) === 1
                // V151: word+digit fragment ("01712 boxes",
                // "boxes 345678", "call 345") diye locked
                // company oracle hoto — 0 diye suru 4+ digit,
                // 6+ digit, ba call/phone word + digit hole
                // contact-like. "Mango 500" ekhono cholbe.
                || preg_match('/\b0\d{3,}\b/', $search) === 1
                || preg_match('/\b\d{6,}\b/', $search) === 1
                || (preg_match('/\b(?:call|phone|mobile|whatsapp|number)\b/i', $search) === 1
                    && strlen($digits) >= 2)
                || \App\Support\ContactGuard::contains($search);
            $closedVariants = $statusVariants['closed'];
            $query->where(function ($w) use ($search, $phoneVariants, $hasNote, $viewerManager, $viewerId, $hasSalesFields, $contactLike, $deadOwnerIds, $closedVariants) {
                // V121: company/product/country sobar search e
                // thakbe (kaj vag korte lage), kintu buyer
                // name/email/phone/message/note sudhu nijer
                // editable quote ei — na hole locked quote er
                // gopon text guess kore search oracle hoto.
                if (! $contactLike || $viewerManager) {
                    LikeSearch::apply($w, 'company', $search);
                    LikeSearch::apply($w, 'product_name', $search, 'or');
                    self::countrySearch($w, $search);
                    // V195: separator variant — "Fresh Foods"
                    // search e "Fresh-Foods" stored milbe.
                    self::separatorSearch($w, 'company', $search);
                    self::separatorSearch($w, 'product_name', $search);
                    self::separatorSearch($w, 'country', $search);
                    // V167: "UK" search e England/United
                    // Kingdom country quote milto na.
                    self::countryAliasSearch($w, $search);
                    self::productAliasSearch($w, $search);
                    // V214: company blank hole heading e buyer
                    // naam-i dekha jay, kintu naam search e
                    // locked quote milto na. Sudhu sei khetrei
                    // naam match — company thakle oracle na.
                    $w->orWhere(function ($blankCompany) use ($search) {
                        $blankCompany->whereRaw(
                            \App\Support\TextGuard::sqlNormKey("COALESCE(company, '')")." = ''");
                        // V219: naam ei email/phone thakle heading
                        // Hidden, kintu naam search oracle diye
                        // hidden lekha guess kora jeto. Contact-
                        // like naam (@ ba 4+ digit) ei branch e na;
                        // plain naam ager motoi milbe.
                        $digitCount = implode(' + ', array_map(
                            fn ($d) => "(LENGTH(COALESCE(name, ''))"
                                ." - LENGTH(REPLACE(COALESCE(name, ''), '{$d}', '')))",
                            range(0, 9)));
                        $blankCompany->whereRaw(
                            "COALESCE(name, '') NOT LIKE '%@%'"
                            ." AND COALESCE(name, '') NOT LIKE '%＠%'"
                            ." AND ({$digitCount}) < 4");
                        LikeSearch::apply($blankCompany, 'name', $search);
                    });
                }
                $w->orWhere(function ($editable) use ($search, $phoneVariants, $hasNote, $viewerManager, $viewerId, $hasSalesFields, $contactLike, $deadOwnerIds, $closedVariants) {
                    if (! $viewerManager) {
                        // can_edit er ek-i shorto: manager, ba
                        // open + (owner nai, nijer, ba dead owner).
                        // V187: status NULL hole SQL != false,
                        // nijer quote-o secret search e asto na.
                        // V219: bracket/fullwidth closed variant o
                        // locked — raw list diye bad.
                        $editable->where(fn ($open) => $open
                            ->whereNull('status')
                            ->orWhere(fn ($notClosed) => $notClosed
                                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." != 'closed'")
                                ->when($closedVariants !== [],
                                    fn ($q) => $q->whereNotIn('status', $closedVariants))));
                        if ($hasSalesFields) {
                            $editable->where(fn ($owner) => $owner
                                ->whereNull('assigned_to')
                                ->orWhere('assigned_to', $viewerId)
                                ->orWhereIn('assigned_to', $deadOwnerIds));
                        }
                    }
                    $editable->where(function ($secret) use ($search, $phoneVariants, $hasNote, $contactLike) {
                        // V116: buyer message text is searchable too.
                        LikeSearch::apply($secret, 'name', $search);
                        // V197: buyer naam separator variant o —
                        // secret branch ei, locked oracle khulbe na.
                        self::separatorSearch($secret, 'name', $search);
                        if ($contactLike) {
                            foreach (['company', 'product_name'] as $column) {
                                LikeSearch::apply($secret, $column, $search, 'or');
                                self::separatorSearch($secret, $column, $search);
                            }
                            self::countrySearch($secret, $search);
                            self::separatorSearch($secret, 'country', $search);
                            self::countryAliasSearch($secret, $search);
                            self::productAliasSearch($secret, $search);
                        }
                        foreach (['email', 'message'] as $column) {
                            LikeSearch::apply($secret, $column, $search, 'or');
                        }
                        if ($hasNote) {
                            LikeSearch::apply($secret, 'note', $search, 'or');
                        }
                        foreach ($phoneVariants as $variant) {
                            LikeSearch::apply($secret, 'phone', $variant, 'or');
                            // V116: stored "+44 (0)7700-900.123" style
                            // separators broke digit search. Strip the
                            // same separators in SQL (MySQL + SQLite).
                            if (ctype_digit($variant)) {
                                // V119: slash/backslash/underscore ar stored
                                // Bangla digit number search e milto na.
                                $expr = "COALESCE(phone, '')";
                                $strip = [' ', '-', '(', ')', '+', '.', '/', '\\', '_'];
                                foreach ($strip as $sep) {
                                    $expr = "REPLACE({$expr}, ?, '')";
                                }
                                foreach (['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'] as $i => $bn) {
                                    $expr = "REPLACE({$expr}, '{$bn}', '{$i}')";
                                }
                                $secret->orWhereRaw(
                                    $expr." like ? escape '!'",
                                    [...$strip, LikeSearch::pattern($variant)]);
                            }
                        }
                    });
                });
                if (ctype_digit($search)) {
                    $w->orWhere('id', (int) $search);
                }
                // V146: owner naam-i phone/email hole fragment
                // search e locked quote oracle hoto — contact-
                // like search e ei branch o bad (manager chara).
                if (Schema::hasColumn('quote_requests', 'assigned_to')
                    && (! $contactLike || $viewerManager)) {
                    // V153: trashed owner naam diye khujle milto na
                    // (soft-delete scope) — withTrashed diye khujo.
                    $w->orWhereHas('owner', fn ($o) => LikeSearch::apply(
                        $o->withTrashed(), 'name', $search));
                }
            });
        }

        if ($hasSalesFields) {
            // V97: owner list e sudhu Sales/OM/admin (server rule).
            $this->owners = User::query()
                // V188: legacy role casing/space owner list theke
                // bad dito — normalized match.
                // V210: 'sales_manager;' punctuation role
                // owner list theke hariye jeto — sqlStatusKey.
                ->where(fn ($w) => $w->whereRaw(
                    \App\Support\TextGuard::sqlStatusKey('role').' IN (?, ?)',
                    [StaffRole::SalesManager->value,
                        StaffRole::OperationManager->value])
                    ->orWhere('is_admin', true))
                ->where(fn ($w) => $w->where('is_active', true)->orWhereNull('is_active'))
                ->orderBy('name')->get()
                // V145: legacy staff name-i phone/email hole
                // sob Sales owner select e seta peto.
                ->map(fn (User $u) => ['id' => $u->id,
                    'name' => \App\Support\ContactGuard::mask($u->name) ?: 'Hidden'])
                ->all();
            // V124: ek-i namer dujon owner select e alada
            // bojha jeto na — vul joner kache quote jeto.
            // Duplicate name e id dao (product select er moto).
            // V145: case/space variant o ek-i dekhay.
            // V204: punctuation twin ('Md.'/'Md') o nameKey.
            $ownerNameCounts = array_count_values(array_map(
                fn ($n) => \App\Support\TextGuard::nameKey($n),
                array_column($this->owners, 'name')));
            foreach ($this->owners as $i => $owner) {
                if (($ownerNameCounts[\App\Support\TextGuard::nameKey($owner['name'])] ?? 0) > 1) {
                    $this->owners[$i]['name'] = $owner['name'].' #'.$owner['id'];
                }
            }
            // V193: suffix label asol namer sathe mile gele
            // abar #id — owner vul hobe na.
            for ($guard = 0; $guard < 5; $guard++) {
                $counts = array_count_values(array_map(
                    fn ($n) => \App\Support\TextGuard::nameKey($n),
                    array_column($this->owners, 'name')));
                $changed = false;
                foreach ($this->owners as $i => $owner) {
                    if (($counts[\App\Support\TextGuard::nameKey($owner['name'])] ?? 0) > 1) {
                        $this->owners[$i]['name'] =
                            $owner['name'].' #'.$owner['id'];
                        $changed = true;
                    }
                }
                if (! $changed) {
                    break;
                }
            }

            $today = now('Asia/Dhaka')->startOfDay();
            // V179: status null hole open. V219: bracket/
            // fullwidth closed variant o follow-up e na.
            $notClosed = fn ($w) => $w->whereNull('status')
                ->orWhere(fn ($open) => $open
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." != 'closed'")
                    ->when($statusVariants['closed'] !== [],
                        fn ($q) => $q->whereNotIn(
                            'status', $statusVariants['closed'])));
            // V120: future created_at follow-up o list/total
            // e asto (quote list e bad chilo).
            $this->followUpTotal = QuoteRequest::query()
                ->where(fn ($w) => $w->whereNull('created_at')->orWhere('created_at', '<=', now()))
                ->whereNotNull('follow_up_at')
                ->whereDate('follow_up_at', '<=', $today->copy()->addDays(7)->toDateString())
                ->where($notClosed)->count();
            // V102: onek purono overdue 20 slot kheye aj/kal
            // due follow-up lukiye dito — due-soon age.
            // V136: sudhu notun overdue age hole mas purono
            // gula cap er baire hariye jeto; abar sudhu
            // purono age hole gotokal er overdue-i cap er
            // baire chole jeto. Tai overdue slot vag: ordhek
            // notun overdue (desc), ordhek sobcheye purono
            // (asc). Sob overdue slot e atle desc order-i.
            $followUpLimit = $this->showAllFollowUps ? 100 : 20;
            $followUpBase = fn () => QuoteRequest::query()
                ->where(fn ($w) => $w->whereNull('created_at')->orWhere('created_at', '<=', now()))
                ->whereNotNull('follow_up_at')
                ->where($notClosed)
                ->with('owner');
            // V146: due-soon sob slot nile overdue ektao
            // dekha jeto na — overdue er jonno ordhek slot
            // reserve (overdue kom hole due-soon beshi pabe).
            $overdueCount = $followUpBase()
                ->whereDate('follow_up_at', '<', $today->toDateString())
                ->count();
            $dueSoonLimit = $overdueCount > 0
                ? $followUpLimit - min((int) ceil($followUpLimit / 2), $overdueCount)
                : $followUpLimit;
            $dueSoonRows = $followUpBase()
                ->whereDate('follow_up_at', '>=', $today->toDateString())
                ->whereDate('follow_up_at', '<=', $today->copy()->addDays(7)->toDateString())
                ->orderBy('follow_up_at')->orderBy('id')
                ->limit($dueSoonLimit)->get();
            $overdueSlots = $followUpLimit - $dueSoonRows->count();
            $overdueRows = collect();
            if ($overdueSlots > 0) {
                $overdueBase = fn () => $followUpBase()
                    ->whereDate('follow_up_at', '<', $today->toDateString());
                if ($overdueBase()->count() <= $overdueSlots) {
                    $overdueRows = $overdueBase()
                        ->orderByDesc('follow_up_at')->orderBy('id')
                        ->limit($overdueSlots)->get();
                } else {
                    $recentSlots = (int) ceil($overdueSlots / 2);
                    $overdueRows = $overdueBase()
                        ->orderByDesc('follow_up_at')->orderBy('id')
                        ->limit($recentSlots)->get()
                        ->concat($overdueBase()
                            ->orderBy('follow_up_at')->orderBy('id')
                            ->limit($overdueSlots - $recentSlots)->get())
                        ->unique('id')->values();
                }
            }
            $this->dueFollowUps = $dueSoonRows->concat($overdueRows)
                ->map(function (QuoteRequest $q) use ($today, $viewerManager, $viewerId, $deadOwnerIds) {
                    // V118: onner owned follow-up e WhatsApp
                    // button na (quote list er lock er motoi).
                    // V126: legacy closed follow-up e WhatsApp
                    // number beriye jeto.
                    // V140: dead-owner follow-up claimable.
                    $canEdit = ! $q->isClosed() && ($viewerManager
                        || $q->assigned_to === null
                        || (int) $q->assigned_to === $viewerId
                        || in_array((int) $q->assigned_to,
                            $deadOwnerIds, true));

                    // V189: NBSP company/name twin fallback atkato.
                    $rawCompany = self::hasVisibleText($q->company)
                        ? $q->company : $q->name;
                    $row = [
                    'id' => $q->id,
                    // V121: locked follow-up eo legacy
                    // company/product e contact thakle masked.
                    'company' => $canEdit
                        ? (self::hasVisibleText($rawCompany)
                            ? $rawCompany : 'Company?')
                        : (\App\Support\ContactGuard::mask($rawCompany) ?: 'Company?'),
                    'product' => $canEdit
                        ? (self::hasVisibleText($q->product_name)
                            ? $q->product_name : 'Product?')
                        : (\App\Support\ContactGuard::mask($q->product_name) ?: 'Product?'),
                    'owner' => \App\Support\ContactGuard::mask($q->owner?->name),
                    // V108: date-only field UTC midnight, $today Dhaka
                    // midnight — instant compare e "Today" asto na.
                    // V115: year chara purono overdue ar shamner
                    // January ek-i dekhaito.
                    'due_label' => $q->follow_up_at->toDateString() < $today->toDateString()
                        ? 'Overdue · '.$q->follow_up_at->format('d M Y')
                        : ($q->follow_up_at->toDateString() === $today->toDateString()
                            ? 'Today' : $q->follow_up_at->format('d M Y')),
                    // V120: legacy status e contact thakle
                    // follow-up list diye beriye jeto.
                    'status' => self::knownStatus($q->status,
                        ['new', 'reviewing', 'quoted', 'closed']),
                    // V119: button lukano chilo, kintu number
                    // Livewire snapshot e chole jeto.
                    'whatsapp' => $canEdit ? self::whatsapp($q->phone, $q->country) : null,
                    'can_edit' => $canEdit,
                    'overdue' => $q->follow_up_at->toDateString() < $today->toDateString(),
                    ];
                    if (! $canEdit) {
                        // V143: company/product/status e bhag
                        // kora contact jora lege dekhaito.
                        // V145: owner naam fragment holeo split check.
                        $masked = self::maskSplitFields(
                            ['company' => $rawCompany,
                                'product' => $q->product_name,
                                'owner' => $q->owner?->name,
                                'status' => $q->status],
                            ['company' => $row['company'],
                                'product' => $row['product'],
                                'owner' => $row['owner'],
                                'status' => $row['status']]);
                        $row = array_merge($row, $masked);
                    }

                    return $row;
                })->all();
        }

        // V117: closed/onnor owned quote e dead edit form
        // dekhato, submit ei error. can_edit diye blade
        // form er bodle short note dekhabe. (Viewer hisab
        // V118 theke upore.)

        $this->total = (clone $query)->count();
        $this->lastPage = max(1, (int) ceil($this->total / 50));
        $this->page = min($this->page, $this->lastPage);
        $this->quotes = $query->with($hasSalesFields ? 'owner' : [])
            ->offset(($this->page - 1) * 50)->limit(50)->get()
            ->map(function (QuoteRequest $q) use ($viewerManager, $viewerId, $hasSalesFields, $deadOwnerIds) {
                // V140: dead-owner quote claimable — details
                // masked na, can_edit true (closed hole lock-i).
                $deadOwner = $q->assigned_to !== null
                    && in_array((int) $q->assigned_to,
                        $deadOwnerIds, true);
                $canEdit = $viewerManager
                    || (! $q->isClosed()
                        && ($q->assigned_to === null
                            || (int) $q->assigned_to === $viewerId
                            || $deadOwner));
                // V123: amount/currency can_edit diye gate
                // chilo na — onner locked quote er dam o
                // snapshot e jeto. Owner closed holeo nijer
                // dam dekhbe; owner chara closed hole na.
                // V140: open dead-owner quote er dam o claim
                // kora Sales dekhbe (unowned open er motoi).
                $canSeeAmount = $viewerManager
                    || ($q->assigned_to !== null
                        && (int) $q->assigned_to === $viewerId)
                    || (($q->assigned_to === null || $deadOwner)
                        && ! $q->isClosed());
                // V186: legacy unit casing/space raw dekhato
                // ('5  KG ') — known unit canonical chhoto
                // hater, unknown trim kore jemon ache.
                // V189: NBSP-padded unit known-i, unknown
                // holeo edge NBSP/ZWSP muche dekhabe.
                // V204: 'kg.' o known unit-i.
                $unitKey = \App\Support\TextGuard::statusKey(
                    (string) $q->unit);
                $unitLabel = in_array($unitKey,
                    ['kg', 'tonnes', 'cartons', 'containers'], true)
                    ? $unitKey
                    : (preg_replace('/^[\s\p{Z}\p{Cf}]+|[\s\p{Z}\p{Cf}]+$/u',
                        '', (string) $q->unit) ?? '');
                $quantity = $q->quantity
                    ? rtrim(rtrim((string) $q->quantity, '0'), '.')
                        .($unitLabel !== '' ? ' '.$unitLabel : '')
                    : null;

                $row = [
                'can_edit' => $canEdit,
                // V157: closed quote e assign form dead-end chilo.
                'is_closed' => $q->isClosed(),
                'lock_label' => $q->isClosed()
                    ? 'Closed — ask OM to change.'
                    : 'Owner: '.(\App\Support\ContactGuard::mask($q->owner?->name) ?: 'another person').' — ask OM to reassign.',
                'id' => $q->id,
                // V121: legacy short field e contact thakle
                // locked viewer raw peto (note V120 te masked
                // chilo). Owner/OM raw, baki masked.
                // V187: company+name duitai whitespace hole
                // heading/aria faka thakto.
                // V188: NBSP/ZWSP-only-o faka (trim e dhora porto
                // na); name faka hole reply template e 'Hello  ,'
                // jeto — 'there' fallback server thekei dao.
                'company' => $canEdit
                    ? ((! \App\Support\TextGuard::invisibleOnly((string) $q->company) && trim((string) $q->company) !== '' ? $q->company
                        : (! \App\Support\TextGuard::invisibleOnly((string) $q->name) && trim((string) $q->name) !== '' ? $q->name : 'Company?')))
                    : (\App\Support\ContactGuard::mask((self::hasVisibleText($q->company) ? $q->company : $q->name)) ?: 'Company?'),
                'name' => $canEdit
                    ? (trim((string) $q->name) !== ''
                        && ! \App\Support\TextGuard::invisibleOnly((string) $q->name)
                        ? $q->name : 'there')
                    : (\App\Support\ContactGuard::mask($q->name) ?: 'there'),
                'country' => $canEdit
                    ? (trim((string) $q->country) !== ''
                        && ! \App\Support\TextGuard::invisibleOnly((string) $q->country)
                        ? $q->country : 'Country?')
                    : (\App\Support\ContactGuard::mask($q->country) ?: 'Country?'),
                'product' => $canEdit
                    ? (trim((string) $q->product_name) !== ''
                        && ! \App\Support\TextGuard::invisibleOnly((string) $q->product_name)
                        ? $q->product_name : 'Product?')
                    : (\App\Support\ContactGuard::mask($q->product_name) ?: 'Product?'),
                'quantity' => $canEdit ? $quantity
                    : \App\Support\ContactGuard::mask($quantity),
                // V119: locked quote er email/phone button e
                // lukano, snapshot e plain chilo — server ei null.
                'email' => $canEdit ? $q->email : null,
                'phone' => $canEdit ? $q->phone : null,
                'tel' => $canEdit ? self::tel($q->phone, $q->country) : null,
                'whatsapp' => $canEdit ? self::whatsapp($q->phone, $q->country) : null,
                // V121: message lomba text — sudhu contact
                // ongsho masked, baki lekha thakbe.
                'message' => $canEdit ? $q->message
                    : \App\Support\ContactGuard::maskText($q->message),
                // V120: legacy status raw beriye jeto.
                // V130: "Closed"/" quoted " chip e selected
                // dekhato na, confirm o bhul jaygay asto.
                'status' => self::knownStatus($q->status,
                    ['new', 'reviewing', 'quoted', 'closed']),
                'when' => $q->created_at?->diffForHumans(),
                'owner_id' => $hasSalesFields ? $q->assigned_to : null,
                // V146: trashed owner e label faka chilo —
                // select e blank option, bujha jeto na.
                // V157: alive owner er whitespace name e "Former
                // owner (deleted)" vul label asto.
                'owner' => $hasSalesFields
                    ? (\App\Support\ContactGuard::mask($q->owner?->name)
                        ?: ($q->assigned_to
                            ? ($q->owner && ! $q->owner->trashed()
                                ? 'Hidden #'.$q->assigned_to
                                : 'Former owner #'.$q->assigned_to.' (deleted)')
                            : null)) : null,
                // V107: inactive / onno-role owner owners list e
                // nai — select e na thakle "No owner" selected
                // dekhato ar Set owner dile owner muche jeto.
                // Blade current owner ke selected option hishebe
                // dekhabe (inactive hole label shoho).
                'owner_in_list' => $hasSalesFields
                    && in_array($q->assigned_to,
                        array_column($this->owners, 'id')),
                'owner_inactive' => $hasSalesFields
                    && $q->owner?->is_active === false,
                // V120: legacy note e phone/email thakle
                // locked viewer o raw peto. Owner/OM raw
                // (edit form e lagbe), baki masked.
                'note' => ! $hasSalesFields ? null
                    : ($canEdit ? $q->note
                        : \App\Support\ContactGuard::maskText($q->note)),
                // V122: legacy 0/negative amount form e boshe
                // note-only save o gt:0 te atke jeto.
                'amount' => $canSeeAmount && $hasSalesFields && $q->amount !== null && (float) $q->amount > 0
                    ? rtrim(rtrim((string) $q->amount, '0'), '.') : null,
                // V159: whitespace currency ?: te pass
                // kore blank dekhato, kokhono heal hoto na.
                // V184: legacy 'usd'/' Usd ' select e alada
                // option + price reply te choto hater asto —
                // known currency canonical boro hater.
                // V189: NBSP-padded/only currency canonical
                // display (only hole BDT-i).
                'currency' => $canSeeAmount && $hasSalesFields
                    ? (self::hasVisibleText($q->currency)
                        ? (in_array(mb_strtoupper(
                                \App\Support\TextGuard::normKey(
                                    (string) $q->currency)),
                            ['BDT', 'USD'], true)
                            ? mb_strtoupper(
                                \App\Support\TextGuard::normKey(
                                    (string) $q->currency))
                            : (preg_replace(
                                '/^[\s\p{Z}\p{Cf}]+|[\s\p{Z}\p{Cf}]+$/u',
                                '', (string) $q->currency) ?? 'BDT'))
                        : 'BDT')
                    : 'BDT',
                // V124: locked quote er follow-up date form e
                // nai, kintu snapshot e chole jeto.
                'follow_up_at' => $hasSalesFields && $canEdit
                    ? $q->follow_up_at?->format('Y-m-d') : null,
                // V102/V120: stale-form guard er stamp
                // (updated_at + field hash, same-second o dhore).
                'updated_at' => \App\Support\StaleStamp::make(
                    $q, \App\Support\StaleStamp::QUOTE),
                'has_sales_fields' => $hasSalesFields,
                ];
                if (! $canEdit) {
                    // V143: locked quote er field gulay bhag
                    // kora contact (company 017123 + country
                    // 45678) alada mask pass kore jora lege
                    // dekhaito. Owner/OM can_edit row raw-i.
                    $masked = self::maskSplitFields(
                        ['company' => (self::hasVisibleText($q->company) ? $q->company : $q->name),
                            'name' => $q->name,
                            'country' => $q->country,
                            'product' => $q->product_name,
                            'quantity' => $quantity,
                            'message' => $q->message,
                            'note' => $hasSalesFields ? $q->note : null,
                            'status' => $q->status,
                            // Amount/currency split-mask e na —
                            // canSeeAmount gate ei jothesto,
                            // "1111.11"+"500 kg" false phone
                            // hoye nijer amount lukato.
                            'owner' => $hasSalesFields ? $q->owner?->name : null],
                        ['company' => $row['company'],
                            'name' => $row['name'],
                            'country' => $row['country'],
                            'product' => $row['product'],
                            'quantity' => $row['quantity'],
                            'message' => $row['message'],
                            'note' => $row['note'],
                            'status' => $row['status'],
                            'owner' => $row['owner']]);
                    // V147: lock_label split-mask er age bana —
                    // owner fragment sekhane raw theke jeto.
                    // Masked owner diye abar banao.
                    if (! $q->isClosed()) {
                        $row['lock_label'] = 'Owner: '
                            .(($masked['owner'] ?? null) ?: 'another person')
                            .' — ask OM to reassign.';
                    }
                    $row = array_merge($row, $masked);
                }

                return $row;
            })->all();

        if (Schema::hasTable('contact_messages')) {
            // V120: future created_at message o list/total e asto.
            $this->contactTotal = ContactMessage::query()
                ->where(fn ($w) => $w->whereNull('created_at')->orWhere('created_at', '<=', now()))->count();
            // V99: latest 20 te purono "new" message hariye jeto
            // (20 ta replied ele). Actionable age: new (purono
            // age), tarpor read, tarpor replied.
            // V137: hasColumn + handler naam row proti na —
            // age ekbar check, naam ek query te preload.
            $hasHandledBy = Schema::hasColumn(
                'contact_messages', 'handled_by');
            $contactRows = ContactMessage::query()
                ->where(fn ($w) => $w->whereNull('created_at')->orWhere('created_at', '<=', now()))
                // V180: blank/unknown status replied bucket e
                // pore cap er niche lukato — actionable age.
                // V190: NBSP status ordering eo.
                // V197: 'replied.' ordering e replied bucket
                // e porto na (sqlStatusKey punctuation bad dey).
                // Ek-i key CASE e ekbar-i — bar bar likhle
                // SQLite parser stack overflow hoto.
                ->orderByRaw("CASE ".\App\Support\TextGuard::sqlStatusKey('status')." WHEN '' THEN 0 WHEN 'new' THEN 0 WHEN 'replied' THEN 2 ELSE 1 END")
                ->orderByRaw("CASE WHEN ".\App\Support\TextGuard::sqlStatusKey('status')." IN ('', 'new') THEN created_at END ASC")
                ->latest()->orderByDesc('id')
                ->limit($this->showAllContacts ? 200 : 20)->get();
            $handlers = $hasHandledBy
                ? User::withTrashed()->whereIn('id',
                    $contactRows->pluck('handled_by')
                        ->filter()->unique())
                    ->get()->keyBy('id')
                : collect();
            $this->contacts = $contactRows
                ->map(function (ContactMessage $c) use ($viewerManager, $viewerId, $hasHandledBy, $handlers) {
                    // V117: replied message e New/Read chip
                    // dead chilo (Sales tap ei error).
                    // V136: onno Sales claim korle contact
                    // details masked, owner naam dekhabe.
                    // V139: handler trashed/inactive/role-bodle
                    // gele controller claim khule dey (V138),
                    // kintu page ekhono locked dekhaito — chip
                    // dead, details masked, claim UI theke hoto
                    // na. Page eo ek-i alive hisab.
                    $handledBy = $hasHandledBy ? $c->handled_by : null;
                    $handler = $handledBy
                        ? ($handlers[$handledBy] ?? null) : null;
                    $handlerAlive = $handler && ! $handler->trashed()
                        && $handler->is_active !== false
                        && ($handler->is_admin
                            || in_array(self::rawRole($handler), [
                                StaffRole::SalesManager->value,
                                StaffRole::OperationManager->value], true));
                    $canEdit = $viewerManager
                        || (! $c->isReplied()
                            && (! $handledBy || ! $handlerAlive
                                || (int) $handledBy === $viewerId));

                    // V189: NBSP twin fallback atkato.
                    $rawCompany = self::hasVisibleText($c->company)
                        ? $c->company : $c->name;
                    $rawSubject = self::hasVisibleText($c->subject)
                        ? $c->subject : $c->products;
                    $row = [
                    'id' => $c->id,
                    // V121: replied message er legacy field eo
                    // contact thakle Sales raw peto; OM raw.
                    'company' => $canEdit
                        ? (self::hasVisibleText($rawCompany)
                            ? $rawCompany : 'Company?')
                        : (\App\Support\ContactGuard::mask($rawCompany) ?: 'Company?'),
                    'country' => $canEdit
                        ? (self::hasVisibleText($c->country)
                            ? $c->country : 'Country?')
                        : (\App\Support\ContactGuard::mask($c->country) ?: 'Country?'),
                    // V187: subject+products whitespace hole faka.
                    'subject' => $canEdit
                        ? (self::hasVisibleText($rawSubject)
                            ? $rawSubject : 'Message')
                        : (\App\Support\ContactGuard::maskText($rawSubject) ?: 'Message'),
                    // V119: replied message eo contact button +
                    // snapshot e number chilo (duplicate reply).
                    'email' => $canEdit ? $c->email : null,
                    'phone' => $canEdit ? $c->phone : null,
                    'tel' => $canEdit ? self::tel($c->phone, $c->country) : null,
                    'whatsapp' => $canEdit ? self::whatsapp($c->phone, $c->country) : null,
                    'message' => $canEdit ? ($c->message ?? null)
                        : \App\Support\ContactGuard::maskText($c->message ?? null),
                    // V120: legacy status raw beriye jeto.
                    'status' => self::knownStatus($c->status,
                        ['new', 'read', 'replied']),
                    'can_edit' => $canEdit,
                    'owner' => $handlerAlive
                        ? \App\Support\ContactGuard::mask($handler->name) : null,
                    'updated_at' => \App\Support\StaleStamp::make(
                        $c, \App\Support\StaleStamp::CONTACT),
                    'when' => $c->created_at?->diffForHumans(),
                    ];
                    if (! $canEdit) {
                        // V143: locked contact row teo bhag
                        // kora contact jora lege dekhaito.
                        $masked = self::maskSplitFields(
                            ['company' => $rawCompany,
                                'country' => $c->country,
                                'subject' => $rawSubject,
                                'message' => $c->message ?? null,
                                'owner' => $handlerAlive ? $handler->name : null,
                                'status' => $c->status],
                            ['company' => $row['company'],
                                'country' => $row['country'],
                                'subject' => $row['subject'],
                                'message' => $row['message'],
                                'owner' => $row['owner'],
                                'status' => $row['status']]);
                        $row = array_merge($row, $masked);
                    }

                    return $row;
                })->all();
        }
    }

    /**
     * V167: search term desh er alias/canonical hole
     * ek-i desher baki lekha diyeo country OR search.
     * Choto alias (uk/us/bd) substring LIKE e Ukraine/
     * Australia milto — exact match-i.
     */
    /** V174: main country search substring LIKE chilo —
     *  "UK" e Ukraine, "US" e Australia/Austria/Russia
     *  milto. Choto country alias (uk/us/bd) hole country
     *  column e exact match-i; baki alias (United Kingdom
     *  shoho) countryAliasSearch thekei asbe. Lomba search
     *  (United/Ukraine) ager substring-i. */
    /** V195: column er separator space kore nameKey search. */
    protected static function separatorSearch($query, string $column, string $search): void
    {
        $key = \App\Support\TextGuard::nameKey($search);
        if ($key === '' || ! str_contains($key, ' ')) {
            return;
        }
        $expr = "COALESCE({$column}, '')";
        foreach (['-', '_', '/', '.', ',', ';', ':', "'", "\u{2019}", "\u{00A0}", "\t"] as $sep) {
            $literal = str_replace("'", "''", $sep);
            $expr = "REPLACE({$expr}, '{$literal}', ' ')";
        }
        $expr = "REPLACE(REPLACE({$expr}, '  ', ' '), '  ', ' ')";
        $query->orWhereRaw("LOWER({$expr}) like ? escape '!'",
            [LikeSearch::pattern($key)]);
    }

    protected static function countrySearch($query, string $search): void
    {
        $key = \App\Support\TextGuard::normKey($search);
        if (mb_strlen($key) <= 2
            && \App\Support\TextGuard::countryAliases($search) !== []) {
            $query->orWhereRaw(\App\Support\TextGuard::sqlNormKey('country').' = ?', [$key]);
        } else {
            LikeSearch::apply($query, 'country', $search, 'or');
        }
    }

    protected static function countryAliasSearch($query, string $search): void
    {
        foreach (\App\Support\TextGuard::countryAliases($search)
            as $alias) {
            if (\App\Support\TextGuard::normKey($alias)
                === \App\Support\TextGuard::normKey($search)) {
                continue;
            }
            if (mb_strlen($alias) <= 2) {
                $query->orWhereRaw(
                    \App\Support\TextGuard::sqlNormKey('country').' = ?', [$alias]);
            } else {
                LikeSearch::apply($query, 'country', $alias, 'or');
            }
        }
    }

    /** V171: brinjal/aubergine/chilli/ladies finger/potol
     *  search e Eggplant/Green Chili/Okra quote milto na.
     *  V172: plural (mangoes/chillies/eggplants) o milto na —
     *  irregular plural map e, baki trailing-s khule.
     *  V174: export item er baki synonym dui dik ei —
     *  bhindi/lady's finger, karela/bitter melon, borboti/
     *  yardlong/snake bean, kochu/eddo, lauki/calabash.
     *  normKey apostrophe rakhe, soja ar curly (’) alada —
     *  dui form-i map e. */
    protected static function productAliasSearch($query, string $search): void
    {
        $aliases = [
            // V182: begun/aam/morich + group symmetric —
            // ulta dik e stored naam milto na.
            'brinjal' => ['eggplant', 'aubergine', 'begun'],
            'aubergine' => ['eggplant', 'brinjal', 'begun'],
            'eggplant' => ['brinjal', 'aubergine', 'begun'],
            'begun' => ['brinjal', 'eggplant', 'aubergine'],
            // V183: "green chilli" search e stored sudhu
            // "Chilli" milto na — nijer naam o target.
            'chilli' => ['chilli', 'chili', 'morich'],
            'chili' => ['chili', 'chilli', 'morich'],
            'morich' => ['chilli', 'chili'],
            'aam' => 'mango', 'mango' => 'aam',
            // V177: lady/ladies er protita lekha baki sob
            // lekha keo target korbe — curly search e
            // straight stored (ba ulta) milto na.
            'ladies finger' => ['okra', 'bhindi', 'lady\'s finger',
                'lady’s finger', 'lady finger'],
            'lady finger' => ['okra', 'bhindi', 'ladies finger',
                'lady\'s finger', 'lady’s finger'],
            'lady\'s finger' => ['okra', 'bhindi', 'ladies finger',
                'lady’s finger', 'lady finger'],
            'lady’s finger' => ['okra', 'bhindi', 'ladies finger',
                'lady\'s finger', 'lady finger'],
            'bhindi' => ['okra', 'ladies finger', 'lady\'s finger',
                'lady’s finger', 'lady finger', 'dherosh'],
            'potol' => 'pointed gourd',
            'korola' => ['bitter gourd', 'karela', 'bitter melon'],
            'karela' => ['bitter gourd', 'korola', 'bitter melon'],
            'bitter melon' => ['bitter gourd', 'korola', 'karela'],
            'borboti' => ['long bean', 'yardlong bean', 'snake bean'],
            'yardlong bean' => ['long bean', 'borboti', 'snake bean'],
            'snake bean' => ['long bean', 'borboti', 'yardlong bean'],
            'long bean' => ['borboti', 'yardlong bean', 'snake bean'],
            'kochu' => ['taro', 'eddo'],
            'eddo' => ['taro', 'kochu'],
            'taro' => ['kochu', 'eddo'],
            'lau' => ['bottle gourd', 'calabash', 'lauki'],
            'lauki' => ['bottle gourd', 'lau', 'calabash'],
            'calabash' => ['bottle gourd', 'lau', 'lauki'],
            'shosha' => 'cucumber',
            // V184: alu/peyaj/rosun/ada search e English
            // stored milto na, ulta-o — dui dik ei.
            'alu' => 'potato', 'potato' => 'alu',
            'peyaj' => 'onion', 'onion' => 'peyaj',
            'rosun' => 'garlic', 'garlic' => 'rosun',
            'ada' => 'ginger', 'ginger' => 'ada',
            'dherosh' => ['okra', 'bhindi', 'ladies finger',
                'lady\'s finger', 'lady’s finger', 'lady finger'],
            'mangoes' => ['mango', 'aam'], 'potatoes' => 'potato',
            // V173: ulta dik o — okra search e Ladies
            // finger/Dherosh, pointed gourd e Potol milto na.
            'okra' => ['ladies finger', 'dherosh', 'bhindi',
                'lady\'s finger', 'lady’s finger', 'lady finger'],
            'pointed gourd' => 'potol',
            'bitter gourd' => ['korola', 'karela', 'bitter melon'],
            'bottle gourd' => ['lau', 'lauki', 'calabash'],
            'cucumber' => 'shosha',
            'tomatoes' => 'tomato',
            'chillies' => ['chili', 'chilli', 'morich'],
            'chilis' => ['chili', 'chilli', 'morich'],
        ];
        // V177: pointed-gourd / lady's_finger lekha search
        // alias e milto na — '-'/'_' space kore key nao.
        $key = str_replace(['-', '_'], ' ',
            \App\Support\TextGuard::normKey($search));
        foreach ($aliases as $from => $to) {
            // V176: substring match e "laundry" te lau ->
            // bottle gourd, "tarot" te taro quote asto.
            // Shobdo hishebei alias (plural s shoho).
            if ($key === $from
                || preg_match('/(?<![a-z])'.preg_quote($from, '/')
                    .'s?(?![a-z])/u', $key) === 1) {
                foreach ((array) $to as $target) {
                    LikeSearch::apply($query, 'product_name', $target, 'or');
                }
            }
        }
        // V172: sadharon plural — eggplants/brinjals/okras.
        // 'ss' diye sesh (glass) ba choto shobdo (bus) na.
        if (mb_strlen($key) > 3 && str_ends_with($key, 's')
            && ! str_ends_with($key, 'ss')) {
            LikeSearch::apply($query, 'product_name',
                mb_substr($key, 0, -1), 'or');
        }
    }

    /** V130: known legacy status canonical, unknown masked. */
    protected static function knownStatus(?string $status, array $known): ?string
    {
        // V190: NBSP-only status o blank/new, NBSP-padded
        // known status o canonical.
        $norm = \App\Support\TextGuard::statusKey($status);

        // V181: blank status mane ekhono new — pill/chip
        // faka dekhato, count/filter eo hariye jeto.
        if ($norm === '' && in_array('new', $known, true)) {
            return 'new';
        }

        return in_array($norm, $known, true)
            ? $norm
            : \App\Support\ContactGuard::mask($status);
    }

    /**
     * wa.me needs country code. V99: age jekono 0 diye suru
     * number BD banano hoto — UK buyer 07700... er price reply
     * BD stranger er kache jete parto. Sudhu strict BD mobile
     * (01[3-9]...) 880 hobe; +... / 00... international jemon
     * ache temon; baki guess na kore button nai.
     */
    protected static function whatsapp(?string $phone, ?string $country = null): ?string
    {
        // V108: Bangla/fullwidth digit number e button hariye jeto.
        $raw = trim(\App\Support\ContactGuard::normalize((string) $phone));
        // V116: letters or "/" (two numbers, "call office")
        // digit-strip into a stranger's wa.me. No button.
        if (preg_match('/[A-Za-z\/]/', $raw) === 1
            && preg_match('/\b(?:ext|extension)\.?\s*\d/i', $raw) !== 1) {
            return null;
        }
        // V106: extension shoho number ("+44 ... ext 89") digit
        // strip e onno subscriber er wa.me baniye dito — price
        // reply stranger er kache jete parto. Extension/comma/
        // semicolon thakle guess na, button nai (Call/Email ache).
        if (preg_match('/\b(?:ext|extension)\.?\s*\d/i', $raw) === 1
            || preg_match('/\bx\s*\d+\s*$/i', $raw) === 1
            // V107: "#89" extension digit strip e main number
            // er seshe lege onno subscriber er wa.me banato.
            || preg_match('/#\s*\d/', $raw) === 1
            || str_contains($raw, ',') || str_contains($raw, ';')) {
            return null;
        }
        // V102: country code er pore trunk (0) likhle
        // (+44 (0)7700...) wa.me vul number e jeto.
        $raw = preg_replace('/\(\s*0\s*\)/', '', $raw);
        $digits = preg_replace('/\D+/', '', $raw);
        // V112: "(+44) 7700..." lekha number e button hariye
        // jeto — plus bondhoni te thakleo international.
        if (preg_match('/^\(?\s*\+/', $raw) === 1) {
            // V107: "+01712345678" — plus er pore 0 mane
            // country code nai, local number. Guess kore
            // wa.me/017... banale vul manush pabe; button nai.
            if (str_starts_with($digits, '0')) {
                return null;
            }
            // Already international.
        } elseif (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
            // "00017..." o ek-i: 00 er pore trunk 0, desh nai.
            if (str_starts_with($digits, '0')) {
                return null;
            }
        } elseif (preg_match('/^01[3-9]\d{8}$/', $digits) === 1
            && \App\Support\TextGuard::countryKey($country)
                !== 'malaysia') {
            // BD mobile shape UK local shape er sathe mile
            // (017... 11 digit) — destination UK holeo BD
            // number-i (ager behaviour). MY hole niche.
            $digits = '880'.substr($digits, 1);
        } elseif (($local = \App\Support\PhoneKey::localToIntl(
            $digits, $country)) !== null) {
            // V166: country jana thakle local number sei
            // desher-i (SA 050.. -> 966..., UK 07700.. ->
            // 44...). Age BD landline bhebe 880 hoye price
            // reply BD stranger er kache jete parto.
            $digits = $local;
        } elseif (preg_match('/^0([2-9]\d{6,8})$/', $digits, $m) === 1
            && (in_array(\App\Support\TextGuard::countryKey($country),
                    ['', 'bangladesh'], true)
                // Dhaka 02 landline destination onno desh
                // holeo BD-i (V162).
                || preg_match('/^02\d{8}$/', $digits) === 1)) {
            // V162: bare BD landline (02..) o 880 diye.
            // V163: 11-digit UK 07700... BD landline na —
            // max 10 digit (0 + 9), na hole vul wa.me.
            // V166: country onno desh hole BD guess na.
            $digits = '880'.$m[1];
        } elseif (str_starts_with($digits, '880')) {
            // Bare BD international, jemon ache.
        } elseif ((strlen($digits) >= 11
                // V167: Singapore/Norway/Denmark bare
                // international mot 10 digit — country
                // jana thaklei button, onno deshe guess na.
                || (strlen($digits) === 10
                    && in_array(\App\Support\TextGuard::countryKey($country),
                        ['singapore', 'norway', 'denmark', 'estonia', 'ee'], true)))
            && ! str_starts_with($digits, '0')
            && self::validIntlDigits($digits)) {
            // V166: plus chara bare international
            // (447700900123) eo button thakbe.
        } else {
            return null;
        }

        // V102/V107: +880 01712345678 / +44 07700 900123 /
        // +60 012-3456789 / +966 05... — porichito country
        // code er porer trunk 0 bad, na hole wa.me vul
        // number e jay. List er baire guess hobe na.
        // V112: India/Pakistan/Sri Lanka/Nepal/Australia/
        // NZ/France er trunk 0 o bad (na hole vul wa.me).
        // V116: more trunk-0 countries (DE/ID/KR/JP/VN/NL/BE/
        // CH/AT/SE/PL/TR/EG/ZA/NG/KE/IE...). Only listed codes
        // strip; e.g. Italy 39 keeps its significant 0.
        // V120: Israel 972, Cambodia 855, Finland 358,
        // Myanmar 95, Afghanistan 93 trunk 0 o bad. Kono
        // code onno code er prefix na, order e conflict nai.
        // V123: Taiwan 886, Laos 856, Morocco 212, Ghana
        // 233, China 86 trunk 0 o bad. 886/856/212/233 kono
        // purono code er prefix na, 86 o 84/82/81 theke alada.
        // V121: Singapore 65 / Poland 48 e trunk 0 nai —
        // 650.../480... strip korle onno subscriber er
        // wa.me hoto, tai button-i nai.
        // V124: Spain 34 / Greece 30 / Norway 47 / Denmark
        // 45 / Portugal 351 / Czech 420 / Latvia 371 /
        // Estonia 372 teo trunk 0 nai — code er por 0 mane
        // vul number, button nai.
        // V175: Malta/Cyprus/Luxembourg eo trunk 0 nai.
        foreach (['650', '480', '340', '300', '470', '450',
            '3510', '4200', '3710', '3720',
            '3560', '3570', '3520'] as $noTrunk) {
            if (str_starts_with($digits, $noTrunk)) {
                return null;
            }
        }
        // V175: Hungary trunk 06 / Lithuania trunk 8 —
        // code er pore thakle bad, na hole vul wa.me.
        if (str_starts_with($digits, '3606')) {
            $digits = '36'.substr($digits, 4);
        } elseif (str_starts_with($digits, '3708')) {
            $digits = '370'.substr($digits, 4);
        }
        // V124: Croatia 385 / Serbia 381 / Ukraine 380 /
        // Bulgaria 359 / Slovakia 421 / Slovenia 386 /
        // Romania 40 trunk 0 o bad.
        foreach (['886', '880', '977', '972', '966', '971', '856', '855',
            '421', '386', '385', '381', '380', '359',
            '353', '358', '254', '233', '234', '212',
            '95', '94', '93', '92', '91', '90', '86', '84', '82', '81', '66', '63',
            '62', '64', '61', '60', '49', '46', '44',
            '43', '41', '40', '33', '32', '31', '27', '20'] as $code) {
            if (str_starts_with($digits, $code.'0')) {
                $digits = $code.substr($digits, strlen($code) + 1);
                break;
            }
        }

        // V158: length/BD/NANP guard tel() er sathe
        // shared — age Call button vul number eo jeto.
        return self::validIntlDigits($digits) ? $digits : null;
    }

    /**
     * V158: international digit guard (WhatsApp + Call
     * dui jaygay ek-i): BD mobile, fixed-length desh,
     * +7 trunk-8, NANP area/exchange, mot 10-15 digit.
     * Trunk-0 strip er pore call hobe.
     */
    protected static function validIntlDigits(string $digits): bool
    {
        $length = strlen($digits);
        // V116: BD number must be exactly 880 + 10 digits;
        // longer/shorter is a different subscriber, no button.
        // V131: 13 digit holeo subscriber 1[3-9] na hole BD
        // mobile na — vul number e wa.me button jeto.
        // V162: BD landline (8802..) o cholbe, mobile er
        // pashe — vul length/prefix ekhono badha.
        if (str_starts_with($digits, '880')
            && ! preg_match('/^880(?:1[3-9]\d{8}|[2-9]\d{6,9})$/', $digits)) {
            return false;
        }
        // V124: fixed-length desh e ek digit kom/beshi mane
        // onno subscriber — UK 44+10, France/Spain +9,
        // Greece +10, Portugal 351+9, Singapore 65+8,
        // Poland 48+9 na hole button nai.
        // V125: India/Pakistan/Sri Lanka/Nepal/Gulf/Russia o
        // fixed length — ek digit vul mane onno subscriber.
        // V127: baki trunk-strip desh o fixed length.
        // V130: Egypt/Japan/Korea/Belgium/Sweden/Italy/
        // Bulgaria/Laos o fixed length — ek digit kom/beshi
        // mane onno subscriber, button nai.
        foreach (['977' => 13, '972' => 12, '966' => 12,
            '974' => 11, '968' => 11, '965' => 11, '973' => 11,
            '886' => 12, '856' => 13, '421' => 12, '380' => 12,
            '359' => 12, '353' => 12,
            // V175: HU/LT/MT/CY o fixed length (356/357
            // 36 er age, na hole prefix mile jeto).
            '370' => 11, '356' => 11, '357' => 11, '36' => 11,
            // V176: Luxembourg 352+9 / Finland 358+9 o
            // fixed — map e chilo na, ek digit kom eo
            // onno subscriber er button asto.
            '352' => 12, '358' => 12,
            '351' => 12, '254' => 12, '234' => 13, '233' => 12,
            // V137: Turkey +90 mobile mot 12 digit (13 na).
            '212' => 12, '93' => 11, '90' => 12, '86' => 13,
            '84' => 11, '82' => 12, '81' => 12, '66' => 11,
            '63' => 12, '61' => 11,
            '46' => 11, '44' => 12, '41' => 11, '40' => 11,
            '386' => 11,
            '33' => 11, '34' => 11, '31' => 11, '32' => 11,
            '30' => 12,
            '27' => 11, '20' => 12, '65' => 10, '48' => 11,
            // V131: Norway/Denmark/Czech/Latvia/Hong Kong o
            // fixed length, map e chilo na.
            '420' => 12, '371' => 11, '852' => 11,
            '47' => 10, '45' => 10,
            '94' => 11,
            '92' => 12, '91' => 12, '7' => 11] as $code => $exact) {
            if (str_starts_with($digits, (string) $code)
                && $length !== $exact) {
                return false;
            }
        }
        // V175: Estonia subscriber 7-8 digit — mot 10-11,
        // beshi hole onno subscriber, button nai.
        if (str_starts_with($digits, '372')
            && $length !== 10 && $length !== 11) {
            return false;
        }
        // V176: Malaysia subscriber 9-10 digit — mot
        // 11-12. Map e chilo na, +60 er pore 8 digit eo
        // vul subscriber er button asto.
        if (str_starts_with($digits, '60')
            && $length !== 10 && $length !== 11 && $length !== 12) {
            return false;
        }
        // V194: UAE landline 971+8=11, mobile 971+9=12;
        // Italy landline 39+9=11, mobile 39+10=12 — fixed
        // map landline button-i mere dito.
        if (str_starts_with($digits, '971')
            && $length !== 11 && $length !== 12) {
            return false;
        }
        if (str_starts_with($digits, '39')
            && $length !== 11 && $length !== 12) {
            return false;
        }
        // V181: Austria subscriber 9-10 digit — mot
        // 11-12. Map e chilo na, vul length eo button asto.
        if (str_starts_with($digits, '43')
            && $length !== 11 && $length !== 12) {
            return false;
        }
        // V181: Croatia subscriber 9-10 digit — mot 12-13.
        if (str_starts_with($digits, '385')
            && $length !== 12 && $length !== 13) {
            return false;
        }
        // V182: Serbia/Cambodia subscriber 8-9 digit —
        // mot 11-12, beshi hole vul manush er button.
        if (str_starts_with($digits, '381')
            && $length !== 11 && $length !== 12) {
            return false;
        }
        if (str_starts_with($digits, '855')
            && $length !== 11 && $length !== 12) {
            return false;
        }
        // V183: Germany subscriber 8-11 digit — mot
        // 10-13; NZ subscriber 8-10 — mot 10-12. Map e
        // chilo na, beshi digit eo vul manush er button asto.
        if (str_starts_with($digits, '49') && $length > 13) {
            return false;
        }
        if (str_starts_with($digits, '64') && $length > 12) {
            return false;
        }
        // V184: Indonesia subscriber 8-12 digit — mot
        // 10-14; Myanmar subscriber 7-10 — mot 9-12.
        // Map e chilo na, beshi digit eo vul button asto.
        if (str_starts_with($digits, '62') && $length > 14) {
            return false;
        }
        if (str_starts_with($digits, '95') && $length > 12) {
            return false;
        }
        // V125: +7 8... trunk-8 form, asol number na.
        if (str_starts_with($digits, '78')) {
            return false;
        }
        // V124: NANP (+1) thik 11 digit, area/exchange code
        // 0/1 diye suru hoy na — na hole vul wa.me.
        if (str_starts_with($digits, '1')
            && ($length !== 11
                || $digits[1] === '0' || $digits[1] === '1'
                || $digits[4] === '0' || $digits[4] === '1')) {
            return false;
        }

        return $length >= 10 && $length <= 15;
    }

    /**
     * V116: raw phone in tel: href broke on spaces/ext text.
     * Sanitized: leading + and digits, extension as ;ext=,
     * hidden when fewer than 7 digits.
     */
    protected static function tel(?string $phone, ?string $country = null): ?string
    {
        $raw = trim(\App\Support\ContactGuard::normalize((string) $phone));
        $extension = null;
        if (preg_match('/(?:\bext\.?|\bextension|#|\bx)\s*(\d{1,6})\s*$/i', $raw, $m) === 1) {
            $extension = $m[1];
            $raw = trim(substr($raw, 0, -strlen($m[0])));
        }
        if (preg_match('/[A-Za-z]/', $raw) === 1) {
            return null;
        }
        // V117: "01712-345678, 99" / "1234567/7654321" digit
        // jora lege onno number e dial hoto.
        if (preg_match('/[,;\/]/', $raw) === 1) {
            return null;
        }
        // V125: "+44 (0)7700..." Call e trunk 0 shoho dial
        // hoto; local UK/BD chara bare number BD theke vul
        // jaygay jeto. (0) bad, +0 / choto number e button na.
        $raw = preg_replace('/\(\s*0\s*\)/', '', $raw);
        $digits = preg_replace('/\D+/', '', $raw);
        $plus = preg_match('/^\(?\s*\+/', $raw) === 1 ? '+' : '';
        if ($plus === '+' && str_starts_with($digits, '0')) {
            return null;
        }
        if ($plus === '' && str_starts_with($digits, '00')) {
            $plus = '+';
            $digits = substr($digits, 2);
            if (str_starts_with($digits, '0')) {
                return null;
            }
        }
        if ($plus === ''
            && preg_match('/^880(?:1[3-9]\d{8}|[2-9]\d{6,9})$/', $digits)) {
            $plus = '+';
        }
        // V145: WhatsApp trunk-0 bad dito, Call button dito na —
        // +880 017... / +44 07700... vul number e dial hoto.
        // No-trunk desh e code+0 mane vul number, button nai.
        if ($plus === '+') {
            // V175: Malta/Cyprus/Luxembourg eo trunk 0 nai.
            foreach (['650', '480', '340', '300', '470', '450',
                '3510', '4200', '3710', '3720',
                '3560', '3570', '3520'] as $noTrunk) {
                if (str_starts_with($digits, $noTrunk)) {
                    return null;
                }
            }
            // V175: WhatsApp er motoi HU 06 / LT 8 trunk bad.
            if (str_starts_with($digits, '3606')) {
                $digits = '36'.substr($digits, 4);
            } elseif (str_starts_with($digits, '3708')) {
                $digits = '370'.substr($digits, 4);
            }
            foreach (['886', '880', '977', '972', '966', '971', '856', '855',
                '421', '386', '385', '381', '380', '359',
                '353', '358', '254', '233', '234', '212',
                '95', '94', '93', '92', '91', '90', '86', '84', '82', '81', '66', '63',
                '62', '64', '61', '60', '49', '46', '44',
                '43', '41', '40', '33', '32', '31', '27', '20'] as $code) {
                if (str_starts_with($digits, $code.'0')) {
                    $digits = $code.substr($digits, strlen($code) + 1);
                    break;
                }
            }
        }
        if ($plus === '') {
            // V166: country jana thakle local number sei
            // deshe dial hobe (SA 050.. -> +966...), BD
            // landline bhebe +880 na. Plus chara bare
            // international eo Call thakbe.
            $local = \App\Support\PhoneKey::localToIntl(
                $digits, $country);
            if (preg_match('/^01[3-9]\d{8}$/', $digits) === 1
                && \App\Support\TextGuard::countryKey($country)
                    !== 'malaysia') {
                // BD mobile local dial-i thik (UK shape
                // overlap holeo BD-i, WhatsApp er motoi).
            } elseif ($local !== null) {
                $plus = '+';
                $digits = $local;
            } elseif (preg_match('/^0([2-9]\d{6,8})$/', $digits, $m) === 1
                && (in_array(\App\Support\TextGuard::countryKey($country),
                        ['', 'bangladesh'], true)
                    || preg_match('/^02\d{8}$/', $digits) === 1)) {
                // V162: bare BD landline (02..) 880 diye dial.
                // V163: UK 07700... (11 digit) ekhane na.
                $plus = '+';
                $digits = '880'.$m[1];
            } elseif (preg_match('/^01[3-9]\d{8}$/', $digits) === 1) {
                // Bare BD mobile local dial-i thik.
            } elseif ((strlen($digits) >= 11
                    // V167: WhatsApp er motoi SG/NO/DK
                    // bare 10-digit international e Call.
                    || (strlen($digits) === 10
                        && in_array(\App\Support\TextGuard::countryKey($country),
                            ['singapore', 'norway', 'denmark', 'estonia', 'ee'], true)))
                && ! str_starts_with($digits, '0')
                && self::validIntlDigits($digits)) {
                $plus = '+';
            } else {
                return null;
            }
        } elseif (! self::validIntlDigits($digits)) {
            // V158: age sudhu 10-15 digit dekhlei Call
            // button jeto — +880 vul length, UK/India
            // ek digit kom/beshi, NANP 0/1 area code eo
            // vul number e dial hoto. WhatsApp er guard-i.
            return null;
        }

        return $plus.$digits.($extension !== null ? ';ext='.$extension : '');
    }
}
