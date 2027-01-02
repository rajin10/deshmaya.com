<?php

namespace App\Filament\Staff\Pages;

use App\Enums\StaffRole;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\BdTarget;
use App\Models\ContactMessage;
use App\Models\PageView;
use App\Models\Payslip;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use App\Support\QueryParam;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/**
 * Business Development market workspace.
 * Real enquiries only. Company name and contact details stay hidden
 * here (safe default) — Sales owns buyer contact and replies.
 */
class BdMarket extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static ?string $navigationLabel = 'Market';

    protected static ?string $title = 'Market';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'market';

    protected string $view = 'filament.staff.pages.bd-market';

    public array $cards = [];

    public array $byCountry = [];

    public int $byCountryTotal = 0;

    public array $byProduct = [];

    public int $byProductTotal = 0;

    public array $latest = [];

    public int $latestTotal = 0;

    public array $csvRows = [];

    public int $days = 90;

    public string $country = '';

    public string $countryLabel = '';

    public string $rangeNotice = '';

    public bool $rangeApplied = false;

    public string $from = '';

    public string $to = '';

    public string $source = 'all';

    public string $buyerType = '';

    public array $buyerTypes = [];

    public array $trend = [];

    public array $newMarkets = [];

    public int $newMarketsTotal = 0;

    public array $productGap = [];

    public int $productGapTotal = 0;

    public string $productGapScope = '';

    public array $season = [];

    public array $certifications = [];

    public array $shipments = [];

    public bool $shipmentsReady = false;

    public int $shipmentsTotal = 0;

    public int $calendarTotal = 0;

    public array $partners = [];

    public int $partnersTotal = 0;

    public array $notesByType = [];

    public array $noteTotals = [];

    public bool $showAllNotes = false; // V168

    public bool $showAllPartners = false; // V168

    public bool $showAllTargets = false; // V170

    public bool $showAllFollowUps = false; // V183

    public bool $showAllShipments = false; // V213

    public array $targets = [];

    public int $targetsTotal = 0;

    public array $followUps = [];

    public int $followUpsTotal = 0;

    public array $weekly = [];

    public array $monthly = [];

    public array $payslips = [];

    // V188: payslip cap-3 silent chilo.
    public int $payslipsTotal = 0;

    public array $scorecard = [];

    public array $calendar = [];

    public array $visits = [];

    public array $topPaths = [];

    public int $topPathsTotal = 0;

    public int $socialCount = 0;

    public array $salesUsers = [];

    public array $people = [];

    public array $noteTypes = BdNote::TYPES;

    public array $noteStatuses = BdNote::STATUSES;

    public array $partnerTypes = BdPartner::TYPES;

    public array $partnerStatuses = BdPartner::STATUSES;

    public string $thisMonth = '';

    /** V140: legacy invalid role string e enum cast 500 dito. */
    private static function rawRole($user): ?string
    {
        // V188: legacy casing/space known role-i (User e ek jayga).
        return \App\Models\User::normalizeRoleValue(
            $user?->getAttributes()['role'] ?? null);
    }

    public static function canAccess(): bool
    {
        $user = Auth::user();

        // V123: deactivated account purono session diye page
        // khulte parto — canAccessPanel er motoi is_active
        // false hole badha (null = active).
        // V140: raw role — invalid legacy role deny, 500 na.
        return (bool) $user && $user->is_active !== false
            && ($user->is_admin
            || in_array(self::rawRole($user), [
                StaffRole::BusinessDevelopment->value,
                StaffRole::OperationManager->value,
            ], true));
    }

    /** V167: creator map ekbar preload — row proti query na. */
    private ?array $creatorMap = null;

    /** V167: malik chole geche kina (controller er ek-i logic). */
    private function creatorOrphaned(?int $createdBy): bool
    {
        if (! $createdBy) {
            return true;
        }
        $this->creatorMap ??= User::withTrashed()
            ->get(['id', 'role', 'is_active', 'is_admin', 'deleted_at'])
            ->keyBy('id')->all();
        $creator = $this->creatorMap[$createdBy] ?? null;

        return ! $creator || $creator->trashed()
            || $creator->is_active === false
            || (! $creator->is_admin
                && ! in_array(self::rawRole($creator), [
                    StaffRole::BusinessDevelopment->value,
                    StaffRole::OperationManager->value,
                ], true));
    }

    /** Delete sudhu owner/OM/admin — orphan eo BD na. */
    private function canDeleteRow(?int $createdBy): bool
    {
        $user = Auth::user();

        return (bool) $user && ($user->is_admin
            || self::rawRole($user) === StaffRole::OperationManager->value
            || $createdBy === $user->id);
    }

    private function mine(?int $createdBy): bool
    {
        // V167: orphan row onno BD edit korte parbe bole
        // status form dekhabe; delete button can_delete diye.
        return $this->canDeleteRow($createdBy)
            || $this->creatorOrphaned($createdBy);
    }

    /**
     * V97: buyer country/product field e email/phone likhle BD
     * page + CSV te beriye jeto (company/email field hidden
     * thakleo). Contact moto hole "Hidden" dekhabe.
     */
    private function maskContact(?string $value): ?string
    {
        // V100: shared guard with the write side, so display
        // mask and save check can never drift apart again.
        return \App\Support\ContactGuard::mask($value);
    }

    /** Long note text: hide only the contact part. */
    private function maskText(?string $value): ?string
    {
        return \App\Support\ContactGuard::maskText($value);
    }

    /**
     * V186: legacy known status/type 'TALKING'/'IMPORTER'
     * raw dekhaito (blade ucfirst sudhu) — known hole
     * canonical value, unknown legacy jemon ache temon-i,
     * masked hole masked-i thakbe.
     */
    private function knownValue(?string $masked, ?string $raw,
        array $known): ?string
    {
        // V190: 'ethnic grocery' separator type-o known.
        $norm = \App\Support\TextGuard::statusKey($raw);

        return in_array($norm, $known, true)
            && ! in_array($masked, [null, '', 'Hidden', '—'], true)
            ? $norm : $masked;
    }

    /**
     * V112: "United Kingdom" / "united  kingdom" alada bar hoto,
     * count split, top bhul; closed variant thakleo new market
     * suggestion asto. Normalized key te merge, boro variant er
     * label thakbe.
     */
    /**
     * V165: buyer "UK" ar "United Kingdom" duitai lekhe —
     * graph/filter/target actual e ek-i desh split hoto.
     * BdMarketController er countryKey er sathe ek-i alias.
     */
    private function countryKey(?string $value): string
    {
        // V166: shared alias map TextGuard e.
        return \App\Support\TextGuard::countryKey($value);
    }

    private function mergeGrouped(array $rows, bool $countryAlias = false,
        bool $nameKey = false): array
    {
        $merged = [];
        foreach ($rows as $row) {
            // V147: whitespace label faka bar hoto, Unknown na.
            $label = trim((string) $this->maskContact($row['label'] ?? null));
            $label = $label !== '' ? $label : 'Unknown';
            // V194: product graph e hyphen variant alada bar
            // hoto — product row nameKey diye merge.
            $key = $countryAlias ? $this->countryKey($label)
                : ($nameKey
                    ? \App\Support\TextGuard::nameKey($label)
                    : \App\Support\TextGuard::normKey($label));
            $merged[$key] ??= ['label' => $label, 'value' => 0,
                'closed' => 0, 'labelValue' => -1];
            $merged[$key]['value'] += (int) $row['value'];
            $merged[$key]['closed'] += (int) ($row['closed'] ?? 0);
            if ((int) $row['value'] > $merged[$key]['labelValue']) {
                $merged[$key]['label'] = $label;
                $merged[$key]['labelValue'] = (int) $row['value'];
            }
        }
        $merged = array_values($merged);
        usort($merged, fn ($a, $b) => $b['value'] <=> $a['value']
            ?: strcmp($a['label'], $b['label']));

        return array_map(fn ($r) => collect($r)
            ->except('labelValue')->all(), $merged);
    }

    /**
     * V148: country='01712' + product='345678' latest row te
     * mask hoto, kintu Top country/product graph ar monthly
     * top e duita half alada label hishebe beriye jeto. Dui
     * label set er moddhe (ar ek set er bhitoreo) jekono
     * pair jora dile contact hole duita label-i Hidden,
     * count re-merge kore ferot dao.
     */
    private function hideSplitLabels(array $left, array $right): array
    {
        $sets = [$left, $right];
        $hide = [[], []];
        // Plain naam jora dile contact hote pare na — digit/
        // @/dot/at/dot thaka label er pair-i sudhu check,
        // na hole boro label set e pair check slow hoto.
        // V154: spelled-digit half ("zero one seven one
        // two") te literal digit nai bole candidate hoto
        // na, graph label e duita half-i beriye jeto.
        $candidateCache = [];
        $candidate = function (string $label) use (&$candidateCache) {
            return $candidateCache[$label] ??= preg_match(
                '/[\p{Nd}@.＠．%]|\bat\b|\bdot\b/iu', $label) === 1
                || \App\Support\ContactGuard::spelledDigitCount($label) >= 3;
        };
        foreach ($sets as $set => $rows) {
            foreach ($rows as $i => $row) {
                $label = (string) ($row['label'] ?? '');
                if (in_array($label, ['Hidden', 'Unknown'], true)) {
                    continue;
                }
                // Ek-i set er porer label + onno set er sob
                // label er sathe pair check.
                $partners = [];
                foreach ($rows as $j => $other) {
                    if ($j > $i) {
                        $partners[] = [$set, $j, $other];
                    }
                }
                if ($set === 0) {
                    foreach ($right as $j => $other) {
                        $partners[] = [1, $j, $other];
                    }
                }
                foreach ($partners as [$otherSet, $j, $other]) {
                    $otherLabel = (string) ($other['label'] ?? '');
                    if (in_array($otherLabel, ['Hidden', 'Unknown'], true)
                        || (! $candidate($label)
                            && ! $candidate($otherLabel))) {
                        continue;
                    }
                    if (\App\Support\ContactGuard::splitContains(
                        [$label, $otherLabel])) {
                        $hide[$set][$i] = true;
                        $hide[$otherSet][$j] = true;
                    }
                }
            }
        }
        // V150: tin label e bhag kora email (country john +
        // product @gmail. + product com) pair e mile na,
        // kintu tin graph label eksathe porlei email bojha
        // jay. Combined label e bounded triple pass: choto
        // fragment, kompokkhe ekta digit/@/dot candidate,
        // ar @/at ba mot 9+ digit na thakle contact hotei
        // pare na bole splitContains daka hobe na.
        // Pair pass e lukano duita label diye triple
        // banale nirdosh tritiyo label o lukato.
        $pairHide = $hide;
        $pool = [];
        foreach ($sets as $set => $rows) {
            foreach ($rows as $i => $row) {
                $label = trim((string) ($row['label'] ?? ''));
                if ($label === '' || mb_strlen($label) > 80
                    || in_array($label, ['Hidden', 'Unknown'], true)) {
                    continue;
                }
                $pool[] = [$set, $i, $label,
                    $candidate($label),
                    \App\Support\ContactGuard::digitCount($label),
                    str_contains($label, '@')
                        || str_contains($label, '%')
                        || preg_match('/\b(?:at|dot)\b/iu', $label) === 1,
                    (int) ($row['value'] ?? 0)];
            }
        }
        // Boro label set e triple khoroch bounded — 42 tar
        // beshi na. V151: candidate+choto age rakhle filler
        // label (P1…P42) asol fragment (john/@gmail./com,
        // beshi count) ke cap er baire pathato. @/at age,
        // tarpor count beshi label, tarpor candidate/choto.
        if (count($pool) > 42) {
            usort($pool, fn ($a, $b) => ($b[5] <=> $a[5])
                ?: ($b[6] <=> $a[6])
                ?: ($b[3] <=> $a[3])
                ?: mb_strlen($a[2]) <=> mb_strlen($b[2]));
            $pool = array_slice($pool, 0, 42);
        }
        $poolCount = count($pool);
        for ($a = 0; $a < $poolCount; $a++) {
            for ($b = $a + 1; $b < $poolCount; $b++) {
                for ($c = $b + 1; $c < $poolCount; $c++) {
                    $triple = [$pool[$a], $pool[$b], $pool[$c]];
                    $pairHiddenCount = 0;
                    foreach ($triple as $entry) {
                        if (! empty($pairHide[$entry[0]][$entry[1]])) {
                            $pairHiddenCount++;
                        }
                    }
                    if ($pairHiddenCount >= 2) {
                        continue;
                    }
                    if (! $triple[0][3] && ! $triple[1][3]
                        && ! $triple[2][3]) {
                        continue;
                    }
                    if (! $triple[0][5] && ! $triple[1][5]
                        && ! $triple[2][5]
                        && $triple[0][4] + $triple[1][4]
                            + $triple[2][4] < 9) {
                        continue;
                    }
                    // 2 Jan 2027: john + @gmail. + Malaysia-o
                    // email moto lage bole sadharon label sob
                    // Hidden hoye jeto. Triple er prottek label
                    // fragment moto (candidate ba choto) hote hobe.
                    $fragmentLike = fn ($entry) => $entry[3]
                        || mb_strlen($entry[2]) <= 4;
                    if (! $fragmentLike($triple[0])
                        || ! $fragmentLike($triple[1])
                        || ! $fragmentLike($triple[2])) {
                        continue;
                    }
                    if (\App\Support\ContactGuard::splitContains(
                        [$triple[0][2], $triple[1][2], $triple[2][2]])) {
                        foreach ($triple as $entry) {
                            $hide[$entry[0]][$entry[1]] = true;
                        }
                    }
                }
            }
        }
        foreach ($sets as $set => $rows) {
            if ($hide[$set] === []) {
                continue;
            }
            foreach (array_keys($hide[$set]) as $i) {
                $rows[$i]['label'] = 'Hidden';
            }
            // V194: second set product — re-merge eo nameKey.
            $sets[$set] = $this->mergeGrouped($rows, false, $set === 1);
        }

        return $sets;
    }

    /** V150: fragment moto field kina — cross-record check er guard. */
    private function fragmentShaped(string $value): bool
    {
        $value = trim($value);
        if ($value === '') {
            return false;
        }
        if (str_contains($value, '@')
            || str_starts_with($value, '.')
            || str_ends_with($value, '.')
            || preg_match('/\p{L}/u', $value) !== 1) {
            return true;
        }

        // V151: glued fragment ("Mango01712") space-boundary
        // na thakay fragment-shaped hoto na, pair check skip
        // hoye half beriye jeto — 4+ digit run jekhanei thakuk.
        // V153: spelled digit half ("zero one seven one two")
        // literal digit nai bole fragment hoto na, pair check
        // skip hoye full spelled phone beriye jeto.
        return (mb_strlen($value) <= 24
                && preg_match('/\p{Nd}{4,}/u', $value) === 1)
            || \App\Support\ContactGuard::spelledDigitCount($value) >= 3;
    }

    /**
     * V150: alada record e bhag kora legacy contact — ek
     * note e 01712, porer note e 345678 thakle row-wise
     * mask e duitai beriye jeto. Item proti field list
     * nao, onno item er field er sathe jora lege contact
     * hole sei field index gula ferot dao. Prefilter:
     * @/at ba mot 9+ digit, ar kompokkhe ekta fragment
     * moto field — sadharon note/shipment atke jabe na.
     *
     * @param  array<int, array<int, ?string>>  $items
     * @return array<int, array<int, bool>>
     */
    private function crossSplitHidden(array $items): array
    {
        $fields = [];
        foreach ($items as $item => $texts) {
            foreach ($texts as $field => $text) {
                $text = trim((string) $text);
                // V153: lomba field er fragment o display check e.
                $candidates = mb_strlen($text) > 80
                    ? \App\Support\ContactGuard::fragments($text)
                    : [$text];
                foreach ($candidates as $text) {
                if ($text === ''
                    || \App\Support\ContactGuard::contains($text)) {
                    continue;
                }
                $fields[] = [$item, $field, $text,
                    \App\Support\ContactGuard::digitCount($text),
                    str_contains($text, '@')
                        || preg_match('/\b(?:at|dot)\b/iu', $text) === 1,
                    $this->fragmentShaped($text)];
                }
            }
        }
        $hidden = [];
        $count = count($fields);
        for ($a = 0; $a < $count; $a++) {
            for ($b = $a + 1; $b < $count; $b++) {
                if ($fields[$a][0] === $fields[$b][0]
                    || (! $fields[$a][5] && ! $fields[$b][5])
                    || (! $fields[$a][4] && ! $fields[$b][4]
                        && $fields[$a][3] + $fields[$b][3] < 9)) {
                    continue;
                }
                if (\App\Support\ContactGuard::splitContains(
                    [$fields[$a][2], $fields[$b][2]])) {
                    $hidden[$fields[$a][0]][$fields[$a][1]] = true;
                    $hidden[$fields[$b][0]][$fields[$b][1]] = true;
                }
            }
        }
        // V151: tin record e bhag kora contact (01712 / 345 /
        // 678 alada note e) pair e mile na, sob half-i beriye
        // jeto. Bounded triple pass: fragment moto field,
        // cap 24, @/at ba mot 9+ digit na hole check na.
        // Pair pass ei duita tukro lukiye thakle triple e
        // tritiyo nirdosh field (Papaya/Malaysia) o lukato
        // — pair-hidden snapshot diye sei triple skip.
        $pairHidden = $hidden;
        $pool = array_values(array_filter($fields,
            fn ($f) => $f[5] || $f[4]
                || preg_match('/^\S{1,30}$/u', $f[2]) === 1));
        if (count($pool) > 24) {
            usort($pool, fn ($a, $b) => ($b[4] <=> $a[4])
                ?: ($b[3] <=> $a[3])
                ?: mb_strlen($a[2]) <=> mb_strlen($b[2]));
            $pool = array_slice($pool, 0, 24);
        }
        $poolCount = count($pool);
        for ($a = 0; $a < $poolCount; $a++) {
            for ($b = $a + 1; $b < $poolCount; $b++) {
                for ($c = $b + 1; $c < $poolCount; $c++) {
                    $triple = [$pool[$a], $pool[$b], $pool[$c]];
                    if ($triple[0][0] === $triple[1][0]
                        && $triple[1][0] === $triple[2][0]) {
                        continue;
                    }
                    $pairHiddenCount = 0;
                    foreach ($triple as $entry) {
                        if (! empty($pairHidden[$entry[0]][$entry[1]])) {
                            $pairHiddenCount++;
                        }
                    }
                    if ($pairHiddenCount >= 2) {
                        continue;
                    }
                    // Ek-i record er duita field jora lege
                    // contact hole row-wise mask ei lukabe —
                    // triple e tritiyo nirdosh field lukabe na.
                    $sameItemPair = false;
                    foreach ([[0, 1], [0, 2], [1, 2]] as [$x, $y]) {
                        if ($triple[$x][0] === $triple[$y][0]
                            && \App\Support\ContactGuard::splitContains(
                                [$triple[$x][2], $triple[$y][2]])) {
                            $sameItemPair = true;
                            break;
                        }
                    }
                    if ($sameItemPair) {
                        continue;
                    }
                    if (! $triple[0][4] && ! $triple[1][4]
                        && ! $triple[2][4]
                        && $triple[0][3] + $triple[1][3]
                            + $triple[2][3] < 9) {
                        continue;
                    }
                    if (\App\Support\ContactGuard::splitContains(
                        [$triple[0][2], $triple[1][2],
                            $triple[2][2]])) {
                        foreach ($triple as $entry) {
                            $hidden[$entry[0]][$entry[1]] = true;
                        }
                    }
                }
            }
        }

        return $hidden;
    }

    /**
     * V183: section-alada check e ek tukro partner/shipment
     * e, arek tukro follow-up/QA/QC history te thakle duitai
     * beriye jeto — page er sob section mile pair-mask.
     * Display/input lekha distinct value diye check (ek-i
     * lekha bar bar check na), date/token/id bad.
     * V184: tin tukro page-wide o bounded triple pass e.
     */
    private function pageWideSplitMask(): void
    {
        $props = ['byCountry', 'byProduct', 'latest', 'csvRows', 'newMarkets',
            'productGap', 'season', 'shipments', 'partners',
            'notesByType', 'targets', 'followUps', 'monthly',
            'calendar', 'topPaths', 'people', 'salesUsers'];
        $keys = ['label', 'name', 'title', 'body', 'note', 'country',
            'product', 'origin', 'destination', 'status',
            'status_label', 'type', 'buyer_type', 'assignee',
            'assignee_name', 'top_country', 'top_product',
            'name_input', 'country_input', 'note_input',
            'title_input', 'body_input'];
        $occurrences = [];
        $collect = function ($node, string $prop, array $path)
            use (&$collect, &$occurrences, $keys) {
            if (! is_array($node)) {
                return;
            }
            foreach ($node as $key => $value) {
                $childPath = [...$path, $key];
                if (is_array($value)) {
                    $collect($value, $prop, $childPath);
                    continue;
                }
                if (! is_string($value)) {
                    continue;
                }
                $numericLeaf = is_int($key) && (($prop === 'productGap')
                        || ($prop === 'csvRows' && $key !== 0));
                if (! $numericLeaf && ! in_array($key, $keys, true)) {
                    continue;
                }
                $occurrences[] = [$prop, $childPath, $key, $value];
            }
        };
        foreach ($props as $prop) {
            $collect($this->{$prop}, $prop, []);
        }
        $candidates = [];
        foreach ($occurrences as $index => $occurrence) {
            $value = trim($occurrence[3]);
            $texts = mb_strlen($value) > 80
                ? \App\Support\ContactGuard::fragments($value)
                : [$value];
            foreach ($texts as $text) {
                $text = trim((string) $text);
                if ($text === '' || in_array($text,
                        ['Hidden', 'Unknown', '—'], true)
                    || \App\Support\ContactGuard::contains($text)) {
                    continue;
                }
                $candidates[$text] ??= ['occ' => [],
                    'fragment' => $this->fragmentShaped($text)
                        || str_contains($text, '@')
                        || preg_match('/\b(?:at|dot)\b/iu', $text) === 1,
                    'digits' => \App\Support\ContactGuard::digitCount($text),
                    'at' => str_contains($text, '@')
                        || preg_match('/\b(?:at|dot)\b/iu', $text) === 1];
                $candidates[$text]['occ'][$index] = true;
            }
        }
        $texts = array_keys($candidates);
        $position = array_flip($texts);
        $hide = [];
        foreach ($texts as $text) {
            $candidate = $candidates[$text];
            if (! $candidate['fragment']) {
                continue;
            }
            // Ek-i tukro dui jaygay: jora dile contact hole
            // duita occurrence-i lukao.
            if (count($candidate['occ']) > 1
                && ($candidate['at'] || $candidate['digits'] * 2 >= 9)
                && \App\Support\ContactGuard::splitContains(
                    [$text, $text])) {
                foreach (array_keys($candidate['occ']) as $index) {
                    $hide[$index] = true;
                }
            }
            foreach ($texts as $other) {
                if ($other === $text
                    || ($candidates[$other]['fragment']
                        && $position[$other] < $position[$text])
                    || (! $candidate['at'] && ! $candidates[$other]['at']
                        && $candidate['digits']
                            + $candidates[$other]['digits'] < 9)) {
                    continue;
                }
                if (\App\Support\ContactGuard::splitContains(
                    [$text, $other])) {
                    foreach (array_keys($candidate['occ']) as $index) {
                        $hide[$index] = true;
                    }
                    foreach (array_keys(
                        $candidates[$other]['occ']) as $index) {
                        $hide[$index] = true;
                    }
                }
            }
        }
        // V184: tin tukro alada section e (partner 01712 +
        // follow-up 345 + arek follow-up 678) pair e mile
        // na bole sob tukroi beriye jeto — bounded triple
        // pass, crossSplitHidden er pool niyom ei (cap 42).
        // Pair pass e lukano tukro diye triple banale
        // nirdosh tritiyo lekha o lukato — pair-hidden
        // text snapshot (sob occurrence lukano holei).
        $pairHiddenTexts = [];
        foreach ($candidates as $text => $candidate) {
            $allHidden = $candidate['occ'] !== [];
            foreach (array_keys($candidate['occ']) as $index) {
                if (empty($hide[$index])) {
                    $allHidden = false;
                    break;
                }
            }
            if ($allHidden) {
                $pairHiddenTexts[$text] = true;
            }
        }
        $pool = array_values(array_filter($texts,
            fn ($t) => $candidates[$t]['fragment']
                || $candidates[$t]['at']
                || preg_match('/^\S{1,30}$/u', $t) === 1));
        if (count($pool) > 42) {
            usort($pool, fn ($a, $b) =>
                ($candidates[$b]['at'] <=> $candidates[$a]['at'])
                ?: ($candidates[$b]['digits']
                    <=> $candidates[$a]['digits'])
                ?: ($candidates[$b]['fragment']
                    <=> $candidates[$a]['fragment'])
                ?: mb_strlen($a) <=> mb_strlen($b));
            $pool = array_slice($pool, 0, 42);
        }
        $poolCount = count($pool);
        for ($a = 0; $a < $poolCount; $a++) {
            for ($b = $a + 1; $b < $poolCount; $b++) {
                for ($c = $b + 1; $c < $poolCount; $c++) {
                    $triple = [$pool[$a], $pool[$b], $pool[$c]];
                    if ((isset($pairHiddenTexts[$triple[0]]) ? 1 : 0)
                        + (isset($pairHiddenTexts[$triple[1]]) ? 1 : 0)
                        + (isset($pairHiddenTexts[$triple[2]]) ? 1 : 0) >= 2) {
                        continue;
                    }
                    if (! $candidates[$triple[0]]['at']
                        && ! $candidates[$triple[1]]['at']
                        && ! $candidates[$triple[2]]['at']
                        && $candidates[$triple[0]]['digits']
                            + $candidates[$triple[1]]['digits']
                            + $candidates[$triple[2]]['digits'] < 9) {
                        continue;
                    }
                    if (\App\Support\ContactGuard::splitContains(
                        $triple)) {
                        foreach ($triple as $text) {
                            foreach (array_keys(
                                $candidates[$text]['occ']) as $index) {
                                $hide[$index] = true;
                            }
                        }
                    }
                }
            }
        }
        // V185: ek-i tukro dui jaygay + arek tukro (partner
        // 01712 + follow-up 345 + arek follow-up 345) —
        // distinct triple e repeat combo chilo na bole sob
        // beriye jeto. Anchor (@/at/dot ba 0 diye shuru
        // digit tukro) chara repeat na — '500'/'2026' er
        // moto sadharon repeat lukabe na.
        $anchor = fn ($t) => $candidates[$t]['at']
            || preg_match('/^\+?0\d/u', $t) === 1;
        foreach ($pool as $repeated) {
            $occ = count($candidates[$repeated]['occ']);
            if ($occ < 2) {
                continue;
            }
            $combos = [];
            if ($occ >= 3 && $anchor($repeated)) {
                $combos[] = [$repeated, $repeated, $repeated];
            }
            foreach ($pool as $other) {
                if ($other === $repeated
                    || (! $anchor($repeated) && ! $anchor($other))
                    || (! $candidates[$repeated]['at']
                        && ! $candidates[$other]['at']
                        && $candidates[$repeated]['digits'] * 2
                            + $candidates[$other]['digits'] < 9)) {
                    continue;
                }
                $combos[] = [$repeated, $repeated, $other];
            }
            foreach ($combos as $combo) {
                $pairHiddenCount = 0;
                foreach ($combo as $text) {
                    if (isset($pairHiddenTexts[$text])) {
                        $pairHiddenCount++;
                    }
                }
                if ($pairHiddenCount >= 2) {
                    continue;
                }
                if (\App\Support\ContactGuard::splitContains(
                    $combo)) {
                    foreach (array_unique($combo) as $text) {
                        foreach (array_keys(
                            $candidates[$text]['occ']) as $index) {
                            $hide[$index] = true;
                        }
                    }
                }
            }
        }
        foreach (array_keys($hide) as $index) {
            [$prop, $path, $key] = $occurrences[$index];
            $node = &$this->{$prop};
            foreach (array_slice($path, 0, -1) as $step) {
                $node = &$node[$step];
            }
            $node[end($path)] = is_string($key)
                && str_ends_with($key, '_input') ? '' : 'Hidden';
            // Buyer type lukale select value o faka — save e
            // asol type muche jabe na (latest cross er motoi).
            if ($key === 'buyer_type'
                && array_key_exists('buyer_type_value', $node)) {
                $node['buyer_type_value'] = null;
                $node['buyer_type_split'] = true;
                $node['buyer_type_known'] = false;
            }
            unset($node);
        }
    }

    public function mount(): void
    {
        $user = Auth::user();
        $days = QueryParam::int(request()->query('days'), 90);
        $this->days = in_array($days, [7, 30, 90], true) ? $days : 90;
        // V97: Dhaka date — UTC te maser prothom 6 ghonta ager
        // month default asto.
        $this->thisMonth = now('Asia/Dhaka')->format('Y-m');
        // V126: future-created row list/total e asto, actionable
        // o chilo (Quality page e V125 e bad chilo, BD te na).
        $notFuture = fn ($q) => $q->where(fn ($w) => $w
            ->whereNull('created_at')->orWhere('created_at', '<=', now()));

        // Custom date range (92) overrides the day chips when valid.
        $from = QueryParam::string(request()->query('from'));
        $to = QueryParam::string(request()->query('to'));
        // checkdate, not createFromFormat: 2026-02-31 must be
        // rejected, not silently rolled over to 3 March.
        $validDate = fn (string $d) => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
        // V111: range bound chilo na — 0001..9999 span e prev
        // window overflow, future to te future enquiry asto;
        // ek-side/reversed range chupchap 90d hoye jeto.
        if ($from !== '' || $to !== '') {
            $todayDhaka = now('Asia/Dhaka')->toDateString();
            $spanOk = $validDate($from) && $validDate($to) && $from <= $to
                && (int) substr($from, 0, 4) >= 2000
                && $to <= $todayDhaka
                && Carbon::parse($from)->diffInDays(Carbon::parse($to)) <= 366;
            // V115: invalid range e typed date muche jeto —
            // form e rekhe dao, sudhu apply koro na.
            $this->from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : '';
            $this->to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) ? $to : '';
            if ($spanOk) {
                $this->rangeApplied = true;
            } else {
                $this->rangeNotice = 'Date range not applied. Pick both dates, within 1 year, up to today.';
            }
        }
        // V99: custom range Dhaka din hishebe; age UTC din chilo,
        // sokal 6 ghontar enquiry bhul dine porto.
        $since = $this->rangeApplied ? Carbon::parse($this->from, 'Asia/Dhaka')->startOfDay()->utc() : now()->subDays($this->days);
        // V119: custom range aj porjonto holeo endOfDay future
        // timestamp (aj 23:00) dhuke jeto; ekhon now te cap.
        $until = $this->rangeApplied
            ? Carbon::parse($this->to, 'Asia/Dhaka')->endOfDay()->utc()->min(now())
            : now();
        // V98: custom range e until endOfDay, tai inclusive din
        // diff+1; age prev window 1 din kom hoto, "vs before"
        // delta boro dekhato. Day chip e diff tai thik.
        $spanDays = max(1, (int) $since->diffInDays($until)
            + ($this->rangeApplied ? 1 : 0));
        $prevSince = $since->copy()->subDays($spanDays);

        // V187: ?source=QUOTE / buyer_type=IMPORTER casing
        // hole filter chupchap bad porto.
        // V190: NBSP-padded param + 'ethnic grocery' type.
        $source = \App\Support\TextGuard::normKey(QueryParam::string(request()->query('source'), 'all'));
        $this->source = in_array($source, ['all', 'quote', 'contact'], true) ? $source : 'all';
        $buyerType = \App\Support\TextGuard::statusKey(QueryParam::string(request()->query('buyer_type')));
        $this->buyerType = in_array($buyerType, BdPartner::TYPES, true) ? $buyerType : '';
        // V119: Message only + buyer type dile duita source-i
        // bad hoye puro page 0 dekhaito. Message e buyer type
        // nai — filter ta ignore koro (select eo All dekhabe).
        if ($this->source === 'contact') {
            $this->buyerType = '';
        }
        // V111: 80 te kata country link filter e 0 dekhato
        // (column 100); space collapse kore nao.
        $this->country = mb_substr(trim(preg_replace(
            '/[\s\p{Z}\p{Cf}]+/u', ' ',
            QueryParam::string(request()->query('country')))), 0, 100);
        // V111: URL e contact-like country raw dekhano jeto.
        $this->countryLabel = $this->country === '' ? ''
            : (string) $this->maskContact($this->country);

        $hasQuotes = Schema::hasTable('quote_requests');
        $hasAssign = $hasQuotes && Schema::hasColumn('quote_requests', 'assigned_to');
        $hasContacts = Schema::hasTable('contact_messages');
        // V111: "United  Kingdom" variant exact filter e porto
        // na. Normalized mile emon sob raw variant nao.
        // V148: contact-like country guess (?country=phone)
        // count diye lukano value confirm kora jeto — Hidden
        // hole variant match na, result faka thakbe.
        // V149: fragment guess (?country=01712) full contact
        // na holeo count diye lukano half confirm hoto.
        // Letter chara / @ / dot-diye-suru guess Hidden motoi.
        // V151: letter-wala fragment ("London 01712",
        // "gmail.", "john at gmail") guess kore count diye
        // lukano value confirm hoto — asol desh er naam e
        // 4+ digit / seshe dot / at-dot word thake na.
        $countryFragment = $this->country !== ''
            && (preg_match('/\p{L}/u', $this->country) !== 1
                || str_contains($this->country, '@')
                || str_starts_with($this->country, '.')
                // V195: 'U.K.' asol desh, fragment na.
                || (str_ends_with($this->country, '.')
                    && \App\Support\TextGuard::countryAliases($this->country) === [])
                || preg_match('/\p{Nd}{4,}/u', $this->country) === 1
                || \App\Support\ContactGuard::spelledDigitCount(
                    $this->country) >= 3
                || preg_match('/\b(?:at|dot)\b/iu',
                    $this->country) === 1);
        $countryHidden = $this->country !== ''
            && ($this->countryLabel === 'Hidden' || $countryFragment);
        $countryVariants = $countryHidden ? [] : [$this->country];
        if ($this->country !== '' && ! $countryHidden) {
            // V165: ?country=UK dile "United Kingdom" enquiry
            // filter e porto na, 0 dekhaito.
            $key = $this->countryKey($this->country);
            $variants = collect();
            if ($hasQuotes) $variants = $variants->concat(QuoteRequest::query()->distinct()->pluck('country'));
            if ($hasContacts) $variants = $variants->concat(ContactMessage::query()->distinct()->pluck('country'));
            $matched = $variants->filter(fn ($c) => $this->countryKey($c) === $key)->unique()->values()->all();
            if ($matched !== []) $countryVariants = $matched;
        }

        // V100: cards filter follow korto na — UK filter koreo
        // global number dekhato. Graph/latest er motoi filter.
        $quoteStats = $hasQuotes && $this->source !== 'contact'
            ? QuoteRequest::query()
            ->when($this->country !== '', fn ($q) => $q->whereIn('country', $countryVariants))
            ->when($this->buyerType !== '' && $hasAssign, fn ($q) => $q->whereRaw(\App\Support\TextGuard::sqlStatusKey('buyer_type').' = ?', [$this->buyerType]))
            ->where('created_at', '>=', $prevSince)->where('created_at', '<=', $until)
            ->selectRaw(
                'SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) as current_total, '
                // V130: legacy "New"/"Closed" card count e porto na.
                .'SUM(CASE WHEN created_at >= ? AND '.\App\Support\TextGuard::sqlStatusKey('status').' = ? THEN 1 ELSE 0 END) as new_total, '
                .'SUM(CASE WHEN created_at >= ? AND '.\App\Support\TextGuard::sqlStatusKey('status').' IN (?, ?) THEN 1 ELSE 0 END) as won_total, '
                .'SUM(CASE WHEN created_at < ? THEN 1 ELSE 0 END) as prev_total',
                [$since, $since, 'new', $since, 'quoted', 'closed', $since]
            )->first() : null;
        $quoteCount = (int) ($quoteStats->current_total ?? 0);
        $newCount = (int) ($quoteStats->new_total ?? 0);
        $contacts = $hasContacts && $this->source !== 'quote'
            && $this->buyerType === ''
            ? ContactMessage::query()
                ->when($this->country !== '', fn ($q) => $q->whereIn('country', $countryVariants))
                ->whereBetween('created_at', [$since, $until])->count() : 0;
        // V102: website messages filter er baire, fixed last
        // 30 din (visits er moto) — age source/buyer-type/
        // country filter e fake 0 dekhaito.
        // V112: future-dated message o 30d count e asto.
        $this->socialCount = $hasContacts ? ContactMessage::query()
            ->where('created_at', '>=', now('Asia/Dhaka')->subDays(29)
                ->startOfDay()->utc())
            ->where('created_at', '<=', now())->count() : 0;
        $wonCount = (int) ($quoteStats->won_total ?? 0);
        $conversion = $quoteCount > 0 ? (int) round($wonCount * 100 / $quoteCount) : 0;
        // V119: "vs before" sudhu quote chilo — Message only
        // filter e sobsomoy 0. Card er source onujayi message o.
        $prevContacts = $hasContacts && $this->source !== 'quote'
            && $this->buyerType === ''
            ? ContactMessage::query()
                ->when($this->country !== '', fn ($q) => $q->whereIn('country', $countryVariants))
                ->where('created_at', '>=', $prevSince)
                ->where('created_at', '<', $since)->count() : 0;
        $delta = ($quoteCount + $contacts)
            - ((int) ($quoteStats->prev_total ?? 0) + $prevContacts);

        $rangeLabel = $this->rangeApplied ? $this->from.' to '.$this->to : $this->days.'d';
        // V155: product gap filter mene chole, kintu note e
        // scope chilo na — global mone hoto. Active filter
        // naam shoho scope lekho (country label masked).
        $this->productGapScope = 'Scope: '
            .($this->country !== '' ? $this->countryLabel : 'all countries')
            .' · '.match ($this->source) {
                'quote' => 'quote only',
                'contact' => 'message only',
                default => 'all sources',
            }
            .' · '.($this->buyerType !== ''
                ? ucwords(str_replace('_', ' ', $this->buyerType))
                : 'all buyer types')
            .' · '.($this->rangeApplied
                ? $this->from.' to '.$this->to
                : 'last '.$this->days.' days').'.';
        // V120: filter e bad pora source er card 0 dekhaito —
        // mone hoto sotti-i kichu nai. "Not in filter" + — dao.
        $quotesOut = $this->source === 'contact';
        $messagesOut = $this->source === 'quote' || $this->buyerType !== '';
        $this->cards = [
            ['label' => $quotesOut ? 'Quotes · not in filter' : 'Quotes '.$rangeLabel,
                'value' => $quotesOut ? '—' : $quoteCount],
            ['label' => $quotesOut ? 'New · not in filter' : 'New',
                'value' => $quotesOut ? '—' : $newCount],
            ['label' => $messagesOut ? 'Messages · not in filter' : 'Messages',
                'value' => $messagesOut ? '—' : $contacts],
            ['label' => 'Products', 'value' => Schema::hasTable('products')
                ? Product::where('is_active', true)->count() : 0],
            ['label' => $quotesOut ? 'Quoted/closed · not in filter' : 'Quoted/closed',
                'value' => $quotesOut ? '—' : $conversion.'%'],
            ['label' => 'vs before', 'value' => ($delta > 0 ? '+' : '').$delta],
        ];

        // Country/product graphs follow the same filters as latest (90/91).
        // V115: message enquiry top country/product e chilo na —
        // "Message only" filter e graph faka, UK message beshi
        // holeo top e Malaysia dekhato. Quote+message union.
        $groupRows = function (string $column) use ($hasQuotes, $hasContacts, $hasAssign, $since, $until, $countryVariants) {
            $rows = [];
            if ($hasQuotes && $this->source !== 'contact') {
                $rows = array_merge($rows, QuoteRequest::query()
                    ->whereBetween('created_at', [$since, $until])
                    ->when($this->country !== '', fn ($q) => $q->whereIn('country', $countryVariants))
                    ->when($this->buyerType !== '' && $hasAssign, fn ($q) => $q->whereRaw(\App\Support\TextGuard::sqlStatusKey('buyer_type').' = ?', [$this->buyerType]))
                    ->select($column)->selectRaw('COUNT(*) as total')
                    ->groupBy($column)->get()
                    ->map(fn ($row) => ['label' => $row->{$column}, 'value' => (int) $row->total])
                    ->all());
            }
            if ($hasContacts && $this->source !== 'quote' && $this->buyerType === '') {
                $contactQuery = ContactMessage::query()
                    ->whereBetween('created_at', [$since, $until])
                    ->when($this->country !== '', fn ($q) => $q->whereIn('country', $countryVariants));
                if ($column === 'product_name') {
                    // V118: subject-only enquiry (products faka)
                    // top product e asto na — subject-i product.
                    // V195: NBSP-only products SQL TRIM e
                    // faka na — PHP te subject fallback.
                    $rows = array_merge($rows, $contactQuery
                        ->select('products', 'subject')
                        ->selectRaw('COUNT(*) as total')
                        ->groupBy('products', 'subject')
                        ->get()
                        ->map(fn ($row) => [
                            'label' => ! \App\Support\TextGuard::invisibleOnly((string) ($row->products ?? ''))
                                ? $row->products : $row->subject,
                            'value' => (int) $row->total])
                        ->all());
                } else {
                    $rows = array_merge($rows, $contactQuery
                        ->select('country')->selectRaw('COUNT(*) as total')
                        ->groupBy('country')->get()
                        ->map(fn ($row) => ['label' => $row->country, 'value' => (int) $row->total])
                        ->all());
                }
            }

            return $rows;
        };
        // V120: top 10 cap silent chilo — total blade e dekhabe.
        // V148: split contact er half duita graph ei label
        // hishebe beroto — pair check kore Hidden + re-merge,
        // tarpor top 10 slice.
        [$mergedCountries, $mergedProducts] = $this->hideSplitLabels(
            $this->mergeGrouped($groupRows('country'), true),
            $this->mergeGrouped($groupRows('product_name'), false, true));
        $this->byCountryTotal = count($mergedCountries);
        $this->byCountry = array_slice($mergedCountries, 0, 10);
        $this->byProductTotal = count($mergedProducts);
        $this->byProduct = array_slice($mergedProducts, 0, 10);

        // Buyer types actually present on enquiries (90, real field only).
        // V102: purono row te contact-like buyer_type thakle
        // filter option e raw beriye jeto — mask kore dao.
        // V103: option shudhu valid TYPES — 'Hidden'/legacy value
        // select korle filter chupchap reset hoto (dead option).
        // V144: legacy ' Importer ' exact match e option/
        // filter e porto na — normalized known type nao.
        $this->buyerTypes = $hasAssign
            ? QuoteRequest::query()
                // V149: future enquiry buyer_type filter option
                // e agei beriye jeto.
                ->where(fn ($w) => $w->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()))
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('buyer_type').' IN ('.implode(',',
                    array_fill(0, count(BdPartner::TYPES), '?')).')',
                    BdPartner::TYPES)
                ->selectRaw(\App\Support\TextGuard::sqlStatusKey('buyer_type').' as buyer_type')
                ->groupByRaw(\App\Support\TextGuard::sqlStatusKey('buyer_type'))
                ->pluck('buyer_type')->values()->all()
            : [];
        // V110: URL e valid buyer_type thakleo quote na thakle
        // select "All" dekhato, filter lukano thakto.
        if ($this->buyerType !== '' && in_array($this->buyerType, BdPartner::TYPES, true)
            && ! in_array($this->buyerType, $this->buyerTypes, true)) {
            $this->buyerTypes[] = $this->buyerType;
        }

        // Latest enquiries merged by source (91). No company/contact (81).
        $rows = collect();
        // V143: assignee naam pore jog hoy — split check er
        // jonno raw row local ei thakbe, public snapshot e na.
        $latestRaw = [];
        if ($hasQuotes && $this->source !== 'contact') {
            $q = QuoteRequest::query()->whereBetween('created_at', [$since, $until]);
            if ($this->country !== '') {
                $q->whereIn('country', $countryVariants);
            }
            if ($this->buyerType !== '' && $hasAssign) {
                $q->whereRaw(\App\Support\TextGuard::sqlStatusKey('buyer_type').' = ?', [$this->buyerType]);
            }
            // V148: ek-i second e onek enquiry ele id tie-break
            // chara sobcheye notun ta cap-15 er baire porte parto.
            $rows = $rows->concat($q->latest()->orderByDesc('id')->limit(15)->get()->map(function (QuoteRequest $r) use ($hasAssign, $user, &$latestRaw) {
                // V140: field e bhag kora legacy contact jora
                // lege dekhaito — row hishebe mask.
                $display = ['country' => $this->maskContact($r->country),
                    'product' => $this->maskContact($r->product_name),
                    'status' => $this->maskContact($r->status) ?: '—',
                    'buyer_type' => $hasAssign
                        ? $this->maskContact($r->buyer_type) : null];
                $masked = \App\Support\ContactGuard::maskSplitRow(
                    ['country' => $r->country, 'product' => $r->product_name,
                        'status' => $r->status,
                        'buyer_type' => $hasAssign ? $r->buyer_type : null],
                    $display);
                $latestRaw[$r->id] = ['country' => $r->country,
                    'product' => $r->product_name, 'status' => $r->status,
                    'buyer_type' => $hasAssign ? $r->buyer_type : null];
                // V143: canonical buyer_type split-masked hole
                // select e 'Hidden' selected hoto na, save e
                // faka giye buyer_type muche jeto. Legacy er
                // moto field omit (known=false), value null.
                $buyerTypeSplit = $masked['buyer_type'] === 'Hidden'
                    && $display['buyer_type'] !== 'Hidden';
                // V144: legacy ' Importer ' known type-i —
                // canonical value select e bosbe, save e heal hobe.
                $buyerTypeNorm = \App\Support\TextGuard::statusKey((string) $r->buyer_type);

                return [
                'id' => $r->id,
                '_sort_id' => $r->id,
                'source' => 'Quote',
                // V188: whitespace label faka row korto.
                'country' => $masked['country'] ?: '—',
                'product' => $masked['product'] ?: 'Product?',
                // V118: legacy status e contact thakle raw
                // beriye jeto — display masked, logic raw key te.
                'status' => $this->knownValue($masked['status'],
                    $r->status, ['new', 'reviewing', 'quoted', 'closed']),
                // V119: raw legacy status snapshot e jeto.
                'status_raw' => \App\Support\ContactGuard::statusToken(
                    $r->status, ['new', 'reviewing', 'quoted', 'closed']),
                // V116: closed quote BD edit korte pare na
                // (controller lock) — form dekhiye dead end na.
                // V130: legacy "Closed" e dead edit form dekhaito.
                'can_edit' => ! ($r->isClosed()
                    && ! ($user && ($user->is_admin
                        || self::rawRole($user)
                            === StaffRole::OperationManager->value))),
                // V158: closed quote e owner select sobar jonnoi
                // hide — server owner change reject kore (V153),
                // form dekhiye dead end hoto. Follow-up/buyer
                // type OM/admin er jonno cholbe.
                'is_closed' => $r->isClosed(),
                'when' => $r->created_at?->diffForHumans(),
                'at' => $r->created_at,
                'assigned_to' => $hasAssign ? $r->assigned_to : null,
                'follow_up_at' => $hasAssign ? $r->follow_up_at?->toDateString() : null,
                // V102: latest row teo buyer_type raw chilo.
                'buyer_type' => $this->knownValue($masked['buyer_type'],
                    $hasAssign ? $r->buyer_type : null, BdPartner::TYPES),
                // V143: select er value alada — split-masked
                // hole null, canonical hole asol type.
                'buyer_type_value' => ! $buyerTypeSplit
                    && in_array($buyerTypeNorm, BdPartner::TYPES, true)
                    ? $buyerTypeNorm : null,
                'buyer_type_split' => $buyerTypeSplit,
                // V111: legacy/contact-like buyer_type select e
                // na thakle save e null hoye jeto.
                // V145: whitespace buyer_type Sales-set na.
                'buyer_type_known' => ! $buyerTypeSplit
                    && (! $hasAssign || $r->buyer_type === null
                    || \App\Support\TextGuard::statusKey((string) $r->buyer_type) === ''
                    || in_array($buyerTypeNorm, BdPartner::TYPES, true)),
                // V99: stale form lock er jonno render time stamp.
                'updated_at' => $r->updated_at?->toDateTimeString(),
                // V177: cross-row split check er raw field,
                // snapshot er age bad jabe (assignee pore).
                '_raw' => [$r->country, $r->product_name, $r->status,
                    $hasAssign ? $r->buyer_type : null, null],
                ];
            }));
        }
        if ($hasContacts && $this->source !== 'quote' && $this->buyerType === '') {
            $c = ContactMessage::query()->whereBetween('created_at', [$since, $until]);
            if ($this->country !== '') {
                $c->whereIn('country', $countryVariants);
            }
            $rows = $rows->concat($c->latest()->orderByDesc('id')->limit(15)->get()->map(function (ContactMessage $r) {
                $masked = \App\Support\ContactGuard::maskSplitRow(
                    ['country' => $r->country,
                        // V147: whitespace products subject lukato.
                        // V195: NBSP-only products subject lukabe na.
                        'product' => ! \App\Support\TextGuard::invisibleOnly((string) ($r->products ?? ''))
                            ? $r->products : $r->subject,
                        'status' => $r->status],
                    ['country' => $this->maskContact($r->country),
                        'product' => $this->maskContact(
                            ! \App\Support\TextGuard::invisibleOnly((string) ($r->products ?? ''))
                                ? $r->products : $r->subject),
                        'status' => $this->maskContact($r->status) ?: '—']);

                return [
                'id' => null,
                '_sort_id' => $r->id,
                'source' => 'Message',
                // V188: whitespace label faka row korto.
                'country' => $masked['country'] ?: '—',
                'product' => $masked['product'] ?: 'Product?',
                'status' => $this->knownValue($masked['status'],
                    $r->status, ['new', 'read', 'replied']),
                'status_raw' => \App\Support\ContactGuard::statusToken(
                    $r->status, ['new', 'read', 'replied']),
                'when' => $r->created_at?->diffForHumans(),
                'at' => $r->created_at,
                'assigned_to' => null,
                'follow_up_at' => null,
                'buyer_type' => null,
                'buyer_type_value' => null,
                'buyer_type_split' => false,
                'buyer_type_known' => true,
                'is_closed' => false,
                '_raw' => [$r->country,
                    ! \App\Support\TextGuard::invisibleOnly((string) ($r->products ?? ''))
                        ? $r->products : $r->subject,
                    $r->status, null, null],
                ];
            }));
        }
        // V148: merged sort eo at desc, tarpor id desc —
        // _sort_id sudhu sort er jonno, snapshot e jabe na.
        $this->latest = $rows->sort(fn ($a, $b) =>
            (($b['at']?->timestamp ?? 0) <=> ($a['at']?->timestamp ?? 0))
            ?: (($b['_sort_id'] ?? 0) <=> ($a['_sort_id'] ?? 0)))
            ->take(15)
            ->map(fn ($r) => collect($r)->except(['at', '_sort_id'])->all())
            ->values()->all();
        // V114: 15 cap silent chilo — 16 number enquiry ache
        // kina bojha jeto na. Filtered total blade e dekhabe.
        $this->latestTotal = $quoteCount + $contacts;
        // Current assignee inactive/role-bodle gele salesUsers
        // list e thake na; naam ta row te dao jate form e
        // selected option dekhay, save e owner muche na jay.
        if ($hasAssign) {
            // V134: owner soft-deleted hole naam/inactive
            // lukiye "unassigned" mone hoto, assign dead-end.
            $assigneeRows = User::withTrashed()
                ->whereIn('id', collect($this->latest)
                    ->pluck('assigned_to')->filter()->unique())
                ->get(['id', 'name', 'is_active', 'deleted_at',
                    'role', 'is_admin'])->keyBy('id');
            $this->latest = collect($this->latest)->map(function ($r) use ($assigneeRows, $latestRaw) {
                // V137: assignee naam raw chilo — contact-like
                // naam BD page e beriye jeto, mask dao.
                $assigneeName = ! empty($r['assigned_to'])
                    ? ($assigneeRows[$r['assigned_to']]->name ?? null) : null;
                $display = [
                    'country' => $r['country'] ?? null,
                    'product' => $r['product'] ?? null,
                    'status' => $r['status'] ?? null,
                    'buyer_type' => $r['buyer_type'] ?? null,
                    'assignee_name' => $this->maskContact($assigneeName),
                ];
                // V143: assignee naam row er baire chilo —
                // product e first half, assignee name e second
                // half thakle jora lege dekhaito.
                $masked = isset($latestRaw[$r['id'] ?? 0])
                    ? \App\Support\ContactGuard::maskSplitRow(
                        [...$latestRaw[$r['id']],
                            'assignee_name' => $assigneeName],
                        $display)
                    : $display;
                $buyerTypeSplit = ($r['buyer_type_split'] ?? false)
                    || ($masked['buyer_type'] === 'Hidden'
                        && $display['buyer_type'] !== 'Hidden');
                $raw = $r['_raw'] ?? [null, null, null, null, null];
                $raw[4] = $assigneeName;

                return [
                '_raw' => $raw,
                ...$r,
                // V188: whitespace label faka row korto.
                'country' => $masked['country'] ?: '—',
                'product' => $masked['product'] ?: 'Product?',
                'status' => $masked['status'],
                'buyer_type' => $masked['buyer_type'],
                // V143: assignee karone split-mask holeo
                // buyer_type select omit, save e muche na.
                'buyer_type_value' => $buyerTypeSplit
                    ? null : ($r['buyer_type_value'] ?? null),
                'buyer_type_split' => $buyerTypeSplit,
                'buyer_type_known' => ! $buyerTypeSplit
                    && ($r['buyer_type_known'] ?? true),
                'assignee_name' => $masked['assignee_name'],
                // V176: controller departed owner (role
                // Sales/OM e nai, ba user-i nai) reassign
                // korte dey, kintu page flag sudhu inactive/
                // trashed dekhaito — BD bujhto na owner geche.
                'assignee_inactive' => ! empty($r['assigned_to'])
                    && (! isset($assigneeRows[$r['assigned_to']])
                        || $assigneeRows[$r['assigned_to']]->is_active === false
                        || ! empty($assigneeRows[$r['assigned_to']]->deleted_at)
                        || (! $assigneeRows[$r['assigned_to']]->is_admin
                            && ! in_array(self::rawRole(
                                $assigneeRows[$r['assigned_to']]), [
                                StaffRole::SalesManager->value,
                                StaffRole::OperationManager->value,
                            ], true))),
                ];
            })->all();
        }
        // V177: alada latest row e bhag kora legacy contact
        // (ek country 01712, onno product 345678) row-wise
        // mask e beriye jeto, CSV teo. Assembled row jure
        // (assignee shoho) raw field e cross pair-mask —
        // display te ek tukro agei Hidden hole onno tukro
        // beriye jeto. Tarpor CSV, _raw snapshot e jabe na.
        $latestCross = $this->crossSplitHidden(
            collect($this->latest)->map(fn ($r) => $r['_raw'] ?? [
                $r['country'] ?? null, $r['product'] ?? null,
                $r['status'] ?? null, $r['buyer_type'] ?? null,
                $r['assignee_name'] ?? null,
            ])->all());
        foreach ($this->latest as $rowIndex => $row) {
            unset($this->latest[$rowIndex]['_raw']);
        }
        if ($latestCross !== []) {
            foreach ($latestCross as $rowIndex => $fields) {
                foreach (['country', 'product', 'status',
                    'buyer_type', 'assignee_name']
                    as $fieldIndex => $field) {
                    if (! empty($fields[$fieldIndex])
                        && array_key_exists(
                            $field, $this->latest[$rowIndex])) {
                        $this->latest[$rowIndex][$field] = 'Hidden';
                    }
                }
                // Buyer type cross-mask hole select value o
                // faka — save e asol type muche jabe na.
                if (! empty($fields[3])) {
                    $this->latest[$rowIndex]['buyer_type_value'] = null;
                    $this->latest[$rowIndex]['buyer_type_split'] = true;
                    $this->latest[$rowIndex]['buyer_type_known'] = false;
                }
            }
        }
        $this->csvRows = collect($this->latest)
            ->map(fn ($r) => [$r['source'], $r['country'], $r['product'], $r['status']])->all();

        // Demand trend: real quote count per week, last 8 weeks (45).
        $this->trend = [];
        if ($hasQuotes) {
            // V100: Dhaka week; age UTC Monday sokal 6ta theke
            // week suru hoto, prothom 6 ghontar quote bhul week e.
            $start = now('Asia/Dhaka')->startOfWeek()->subWeeks(7);
            // V112: cholti week er future-dated quote o count hoto.
            $dates = QuoteRequest::query()
                ->where('created_at', '>=', $start->copy()->utc())
                ->where('created_at', '<=', now())
                ->pluck('created_at');
            for ($i = 0; $i < 8; $i++) {
                $weekStart = $start->copy()->addWeeks($i);
                $weekEnd = $weekStart->copy()->addWeek();
                $utcStart = $weekStart->copy()->utc();
                $utcEnd = $weekEnd->copy()->utc();
                $this->trend[] = [
                    'label' => $weekStart->format('d M'),
                    'value' => $dates->filter(
                        fn ($d) => $d >= $utcStart && $d < $utcEnd)->count(),
                ];
            }
        }

        // New market suggestion: enquiry ache, closed nai (47).
        // V112: variant merge er por closed check — ek variant e
        // closed thakle puro country suggestion theke bad.
        // V115: message-only country new market suggestion e asto na.
        // V117: future-dated enquiry ajkei suggestion banaito,
        // future closed asol suggestion muche dito.
        // V154: legacy null created_at enquiry suggestion ei
        // asto na — not-future (null cholbe, future bad).
        $newMarketRows = $hasQuotes ? QuoteRequest::query()
            ->tap($notFuture)
            ->whereNotNull('country')->where('country', '!=', '')
            ->select('country')->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN ".\App\Support\TextGuard::sqlStatusKey('status')." = 'closed' THEN 1 ELSE 0 END) as closed_total")
            ->groupBy('country')->get()
            ->map(fn ($r) => ['label' => $r->country,
                'value' => (int) $r->total,
                'closed' => (int) $r->closed_total])->all() : [];
        if ($hasContacts) {
            $newMarketRows = array_merge($newMarketRows, ContactMessage::query()
                ->tap($notFuture)
                ->whereNotNull('country')->where('country', '!=', '')
                ->select('country')->selectRaw('COUNT(*) as total')
                ->groupBy('country')->get()
                ->map(fn ($r) => ['label' => $r->country,
                    'value' => (int) $r->total, 'closed' => 0])->all());
        }
        // V150: country 01712 + product 345678 hole graph e
        // Hidden holeo new market suggestion e 01712 beriye
        // jeto — product label set er sathe pair/triple check
        // kore nao, tarpor fragment moto label (letter nai /
        // @ ache / dot diye suru) suggestion thekei bad.
        $siblingRows = [];
        if ($hasQuotes) {
            $siblingRows = array_merge($siblingRows, QuoteRequest::query()
                ->tap($notFuture)
                ->whereNotNull('product_name')
                ->where('product_name', '!=', '')
                ->select('product_name')->groupBy('product_name')->get()
                ->map(fn ($r) => ['label' => $r->product_name,
                    'value' => 1])->all());
        }
        if ($hasContacts) {
            $siblingRows = array_merge($siblingRows, ContactMessage::query()
                ->tap($notFuture)
                ->select('products', 'subject')
                ->groupBy('products', 'subject')
                ->get()
                ->map(fn ($r) => ['label' => ! \App\Support\TextGuard::invisibleOnly((string) ($r->products ?? ''))
                        ? $r->products : $r->subject,
                    'value' => 1])
                ->filter(fn ($r) => trim((string) $r['label']) !== '')
                ->values()->all());
        }
        [$newMarketMerged] = $this->hideSplitLabels(
            $this->mergeGrouped($newMarketRows, true),
            $this->mergeGrouped($siblingRows, false, true));
        // V117: contact-like country merge hoye "Hidden"
        // market suggestion hoto.
        // V156: fragment country ("London 01712") new market
        // suggestion + Maps link e beriye jeto — target
        // country guard er fragment niyom-i ekhaneo.
        $openNewMarkets = array_values(array_filter(
            $newMarketMerged,
            fn ($r) => $r['closed'] === 0
                && ! in_array($r['label'], ['Hidden', 'Unknown'], true)
                && preg_match('/\p{L}/u', $r['label']) === 1
                && ! str_contains($r['label'], '@')
                && ! str_starts_with(trim($r['label']), '.')
                && (! str_ends_with(trim($r['label']), '.')
                    || \App\Support\TextGuard::countryAliases($r['label']) !== [])
                && preg_match('/\p{Nd}{4,}/u', $r['label']) !== 1
                && \App\Support\ContactGuard::spelledDigitCount(
                    $r['label']) < 3
                && preg_match('/\b(?:at|dot)\b/iu',
                    $r['label']) !== 1));
        // V116: cap 8 silent chilo — total blade e dekhabe.
        $this->newMarketsTotal = count($openNewMarkets);
        $this->newMarkets = array_slice($openNewMarkets, 0, 8);

        // Product gap + season calendar (83, 87).
        if (Schema::hasTable('products')) {
            // V112: double-space product name asked er sathe
            // milto na, gap e bhul kore asto. Cap 10 silent chilo.
            // V194: hyphen asked product gap e theke jeto.
            $norm = fn ($n) => \App\Support\TextGuard::nameKey($n);
            // V167: plural fold duita side ei — "Mangoes"/
            // "Chillies" asked hole "Mango"/"Chilli" gap e
            // thakto. Choto word (stem 3 er kom) fold na,
            // ss/us/is sesh word o na — false match eriye.
            $fold = function (string $key): string {
                return implode(' ', array_map(function (string $word) {
                    if (mb_strlen($word) > 4
                        && str_ends_with($word, 'es')) {
                        return mb_substr($word, 0, -2);
                    }
                    if (mb_strlen($word) > 3
                        && str_ends_with($word, 's')
                        && ! str_ends_with($word, 'ss')
                        && ! str_ends_with($word, 'us')
                        && ! str_ends_with($word, 'is')) {
                        return mb_substr($word, 0, -1);
                    }

                    return $word;
                }, explode(' ', $key)));
            };
            $asked = [];
            // V117: "Green chilli, mango" split hoto na, duita
            // product-i gap e theke jeto.
            // V167: "Mango and Chilli" / "Okra & Brinjal" /
            // "Beans + Taro" o split hobe. 3 letter er choto
            // tukro ("a", "of") asked na — false match hobe na.
            $addAsked = function ($text) use ($norm, $fold, &$asked) {
                $parts = preg_split('/[,;\n&+]+|\band\b/iu',
                    (string) $text) ?: [];
                foreach ([$text, ...$parts] as $part) {
                    $key = $fold($norm($part));
                    if (mb_strlen($key) >= 3) {
                        $asked[$key] = true;
                    }
                }
            };
            // V119: product gap filter manto na — UK filter eo
            // Malaysia enquiry product gap theke muche dito.
            if ($hasQuotes && $this->source !== 'contact') {
                foreach (QuoteRequest::query()
                    ->whereBetween('created_at', [$since, $until])
                    ->when($this->country !== '', fn ($q) => $q->whereIn('country', $countryVariants))
                    ->when($this->buyerType !== '' && $hasAssign, fn ($q) => $q->whereRaw(\App\Support\TextGuard::sqlStatusKey('buyer_type').' = ?', [$this->buyerType]))
                    ->whereNotNull('product_name')->distinct()
                    ->pluck('product_name') as $productText) {
                    $addAsked($productText);
                }
            }
            // V115: message e chaowa product gap e theke jeto.
            if ($hasContacts && $this->source !== 'quote'
                && $this->buyerType === '') {
                foreach (ContactMessage::query()
                    ->whereBetween('created_at', [$since, $until])
                    ->when($this->country !== '', fn ($q) => $q->whereIn('country', $countryVariants))
                    ->whereNotNull('products')->distinct()->pluck('products') as $productsText) {
                    $addAsked($productsText);
                }
                // V117: message subject product holeo gap e thakto.
                // V118: subject e "Mango, chilli" thakle split
                // hoto na, duitai gap e theke jeto.
                foreach (ContactMessage::query()
                    ->whereBetween('created_at', [$since, $until])
                    ->when($this->country !== '', fn ($q) => $q->whereIn('country', $countryVariants))
                    ->whereNotNull('subject')->distinct()->pluck('subject') as $subject) {
                    $addAsked($subject);
                }
            }
            // V167: product rename hole slug e purono naam
            // thake — name ba slug-words, jekono ekta asked
            // er sathe mille gap na.
            $products = Product::query()->where('is_active', true)->orderBy('name')
                ->get(['id', 'name', 'slug', 'season_months']);
            $gap = $products->reject(function (Product $p) use ($norm, $fold, $asked) {
                $nameKey = $fold($norm($p->name));
                // Slug er seshe unique number (mango-2) bad.
                $slugKey = $fold(preg_replace('/ \d+$/', '',
                    $norm(str_replace('-', ' ', (string) $p->slug))) ?? '');

                return (mb_strlen($nameKey) >= 3 && isset($asked[$nameKey]))
                    || (mb_strlen($slugKey) >= 3 && isset($asked[$slugKey]));
            });
            $this->productGapTotal = $gap->count();
            // V119: gap/season e product name raw chilo.
            // V189: whitespace product naam faka row hoto.
            $this->productGap = $gap->take(10)
                ->map(fn (Product $p) => $this->maskContact($p->name) ?: 'Product?')
                ->values()->all();
            $monthNames = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
            $this->season = $products->map(fn (Product $p) => [
                // V189: whitespace product naam faka row hoto.
                'name' => $this->maskContact($p->name) ?: 'Product?',
                // V124: legacy season e duplicate/ulta order
                // month thakle "Dec, Jan, Dec" dekhaito.
                'months' => filled($p->season_months)
                    ? collect($p->season_months)->map(fn ($m) => (int) $m)
                        ->unique()->sort()
                        ->map(fn ($m) => $monthNames[$m] ?? null)
                        ->filter()->implode(', ')
                    : '',
            ])->all();
        }

        // Certification names only — no claim, verify with OM (88).
        $this->certifications = [
            'Export Registration, EPB',
            'Jute Trade License',
            'Food Grain Trade Licence',
            'BFVAPEA Membership',
            'Horticulture Export Registration',
            'DCCI Membership',
        ];

        // Shipment route view, read-only + guarded (89).
        // V213: shipments cap-10 te majher row unreachable
        // chilo (Show more chiloi na) — onno list moto.
        $this->showAllShipments = \App\Support\TextGuard::normKey(\App\Support\QueryParam::string(
            request()->query('shipments'))) === 'all';
        $this->shipmentsReady = Schema::hasTable('shipments');
        if ($this->shipmentsReady) {
            // V112: cap 10 silent chilo — total blade e dekhabe.
            $this->shipmentsTotal = Shipment::query()->tap($notFuture)->count();
            $cols = collect(['product_name', 'product', 'origin', 'destination', 'country', 'status', 'departure_date', 'arrival_date', 'eta'])
                ->filter(fn ($c) => Schema::hasColumn('shipments', $c))->all();
            // V101: latest 10 e purono in-transit hariye jeto
            // (Sales e V98 active-first hoise, BD te na).
            // V121: delivered sheshe, tarpor kachher ETA/arrival
            // age (Quality page er moto coalesce, date na thakle
            // sheshe), tarpor latest. Column na thakle skip.
            $hasEta = Schema::hasColumn('shipments', 'eta');
            $hasArrival = Schema::hasColumn('shipments', 'arrival_date');
            $shipmentRows = Shipment::query()->tap($notFuture)
                ->when(Schema::hasColumn('shipments', 'status'),
                    fn ($q) => $q->orderByRaw(
                        "CASE WHEN ".\App\Support\TextGuard::sqlStatusKey('status')." = 'delivered' THEN 1 ELSE 0 END"))
                ->when($hasEta && $hasArrival,
                    fn ($q) => $q->orderByRaw('COALESCE(arrival_date, eta) is null')
                        ->orderByRaw('COALESCE(arrival_date, eta)'))
                ->when($hasEta && ! $hasArrival,
                    fn ($q) => $q->orderByRaw('eta is null')->orderBy('eta'))
                ->when(! $hasEta && $hasArrival,
                    fn ($q) => $q->orderByRaw('arrival_date is null')
                        ->orderBy('arrival_date'))
                ->latest()->orderByDesc('id')
                ->limit($this->showAllShipments ? 2000 : 10)
                ->get($cols ? array_merge(['id'], $cols) : ['id']);
            // V148: cap-10 te notun shipment (ETA chara) route
            // list ei asto na — notun ta pin, count 10-i thakbe.
            if (! $this->showAllShipments && $this->shipmentsTotal > 10) {
                $newestShipment = Shipment::query()->tap($notFuture)
                    ->latest('id')
                    ->first($cols ? array_merge(['id'], $cols) : ['id']);
                if ($newestShipment
                    && ! $shipmentRows->contains('id', $newestShipment->id)) {
                    $shipmentRows = $shipmentRows->slice(0, 9)
                        ->push($newestShipment)->values();
                }
            }
            // V150: alada shipment e bhag kora legacy contact
            // (product Mango 01712 + onno destination 345678)
            // row mask e beriye jeto — section jure pair-mask.
            $shipmentRows = $shipmentRows->values();
            $shipmentCross = $this->crossSplitHidden(
                $shipmentRows->map(fn (Shipment $s) => [
                    ! \App\Support\TextGuard::invisibleOnly((string) ($s->product_name ?? ''))
                        ? $s->product_name : ($s->product ?? null),
                    $s->origin ?? null,
                    ! \App\Support\TextGuard::invisibleOnly((string) ($s->destination ?? ''))
                        ? $s->destination : ($s->country ?? null),
                    $s->status ?? null,
                ])->values()->all());
            $this->shipments = $shipmentRows
                // V102: shipment product/origin/destination raw
                // chilo — contact-like text BD page e beriye jeto.
                ->map(function (Shipment $s, $rowIndex) use ($shipmentCross) {
                    // V140: bhag kora legacy contact row mask.
                    // V144/V145: faka/whitespace twin fallback atkato.
                    $rawProduct = ! \App\Support\TextGuard::invisibleOnly((string) ($s->product_name ?? ''))
                        ? $s->product_name : ($s->product ?? null);
                    $rawDestination = ! \App\Support\TextGuard::invisibleOnly((string) ($s->destination ?? ''))
                        ? $s->destination : ($s->country ?? null);
                    $masked = \App\Support\ContactGuard::maskSplitRow(
                        ['product' => $rawProduct,
                            'origin' => $s->origin ?? null,
                            'destination' => $rawDestination,
                            'status' => $s->status ?? null],
                        ['product' => $this->maskContact($rawProduct),
                            'origin' => $this->maskContact($s->origin ?? null),
                            'destination' => $this->maskContact($rawDestination),
                            'status' => $this->maskContact($s->status ?? null)]);
                    foreach (['product', 'origin', 'destination', 'status']
                        as $fieldIndex => $field) {
                        if (! empty($shipmentCross[$rowIndex][$fieldIndex])) {
                            $masked[$field] = 'Hidden';
                        }
                    }

                    return [
                    'product' => $masked['product'] ?: 'Product?',
                    'origin' => $masked['origin'] ?: '—',
                    'destination' => $masked['destination'] ?: '—',
                    'status' => $masked['status'],
                    'status_raw' => \App\Support\ContactGuard::statusToken(
                        $s->status ?? null, Shipment::STATUSES),
                    'departure' => isset($s->departure_date) ? Carbon::parse($s->departure_date)->format('d M Y') : null,
                    'arrival' => isset($s->arrival_date) ? Carbon::parse($s->arrival_date)->format('d M Y') : (isset($s->eta) ? Carbon::parse($s->eta)->format('d M Y') : null),
                    // V122: ETA ke arrival ("in") bolto; status
                    // eo raw underscore (In_transit) asto.
                    'arrival_is_eta' => ! isset($s->arrival_date) && isset($s->eta),
                    // V140: status split-mask hole label eo Hidden.
                    // V186: legacy 'IN_TRANSIT' label eo boro
                    // hater asto — known hole canonical label
                    // (Quality statusLabel er motoi), unknown
                    // legacy jemon ache temon-i.
                    'status_label' => $masked['status'] === 'Hidden'
                        ? 'Hidden'
                        : ($this->maskContact(ucwords(str_replace(
                            '_', ' ', $this->knownValue(
                                (string) ($s->status ?? ''),
                                $s->status ?? null,
                                Shipment::STATUSES) ?? ''))) ?: '—'),
                    ];
                })->all();
        }

        // V168: cap er majher row unreachable chilo — show
        // more e limit bare (order/pin ek-i).
        $this->showAllNotes = \App\Support\TextGuard::normKey(\App\Support\QueryParam::string(
            request()->query('notes'))) === 'all';
        $this->showAllPartners = \App\Support\TextGuard::normKey(\App\Support\QueryParam::string(
            request()->query('partners'))) === 'all';
        // V170: target cap-30 teo show more chilo na.
        $this->showAllTargets = \App\Support\TextGuard::normKey(\App\Support\QueryParam::string(
            request()->query('targets'))) === 'all';
        // V169: Show more er poreo 50/200 cap e majher row
        // unreachable chilo — onno pool er moto 500.
        $noteLimit = $this->showAllNotes ? 2000 : 10; // V188: 500 te Show more dead-end chilo
        $partnerLimit = $this->showAllPartners ? 2000 : 50;

        // Partners (42/43), notes by type (41/48/49/86/95-100), targets (44/94).
        if (Schema::hasTable('bd_partners')) {
            // V109: cap 50 silent chilo — total blade e dekhabe.
            $this->partnersTotal = BdPartner::query()->tap($notFuture)->count();
            // V99: closed partner age ele active purono partner
            // 30 er baire hariye jeto, status/delete dead end.
            $partnerRows = BdPartner::query()->tap($notFuture)
                ->orderByRaw("CASE WHEN ".\App\Support\TextGuard::sqlStatusKey('status')." = 'closed' THEN 1 ELSE 0 END")
                // V134: purono active partner age (cap-50).
                ->oldest()->orderBy('id')->limit($partnerLimit)->get(); // V192 tie-break
            // V146: 51st partner save hoyeo list e asto na —
            // notun ta pin kore dao (sesher ta bad diye).
            if ($this->partnersTotal > $partnerLimit) {
                $newestPartner = BdPartner::query()->tap($notFuture)
                    ->latest('id')->first();
                if ($newestPartner
                    && ! $partnerRows->contains('id', $newestPartner->id)) {
                    $partnerRows = $partnerRows->slice(0, $partnerLimit - 1)
                        ->push($newestPartner)->values();
                }
            }
            // V150: alada partner e bhag kora legacy contact
            // o section jure pair-mask (shipment er motoi).
            $partnerRows = $partnerRows->values();
            $partnerCross = $this->crossSplitHidden(
                $partnerRows->map(fn (BdPartner $p) => [
                    $p->name, $p->country, $p->type, $p->status,
                    $p->contact_note,
                ])->values()->all());
            $this->partners = $partnerRows
                // V100: partner/note/calendar raw display hoto —
                // purono row te contact thakle sob BD dekhto.
                ->map(function (BdPartner $p, $rowIndex) use ($partnerCross) {
                    $masked = \App\Support\ContactGuard::maskSplitRow(
                        ['name' => $p->name, 'country' => $p->country,
                            'type' => $p->type, 'status' => $p->status,
                            'note' => $p->contact_note],
                        ['name' => $this->maskText($p->name),
                            'country' => $this->maskContact($p->country),
                            'type' => $this->maskContact($p->type),
                            'status' => $this->maskContact($p->status) ?: '—',
                            'note' => $this->maskText($p->contact_note)]);
                    foreach (['name', 'country', 'type', 'status', 'note']
                        as $fieldIndex => $field) {
                        if (! empty($partnerCross[$rowIndex][$fieldIndex])) {
                            $masked[$field] = 'Hidden';
                        }
                    }

                    return [
                    'id' => $p->id,
                    'name' => $masked['name'] ?: 'Partner?',
                    'country' => $masked['country'] ?: '—',
                    // V118: legacy type/status contact-like hole
                    // mask; form logic status_raw diye cholbe.
                    'type' => $this->knownValue($masked['type'],
                        $p->type, BdPartner::TYPES),
                    'status' => $this->knownValue($masked['status'],
                        $p->status, BdPartner::STATUSES),
                    // V119: form value te raw legacy status na,
                    // token (controller miliye ney).
                    'status_raw' => \App\Support\ContactGuard::statusToken(
                        $p->status, BdPartner::STATUSES),
                    'note' => $masked['note'],
                    // V170: edit prefill masked===raw holei raw —
                    // legit "Hidden..." lekha faka hoye save e
                    // muche jeto (blade str_contains check).
                    'name_input' => $masked['name'] === $p->name
                        ? $p->name : '',
                    'country_input' => $masked['country'] === $p->country
                        ? $p->country : '',
                    'note_input' => $masked['note'] === $p->contact_note
                        ? $p->contact_note : '',
                    // V186: legacy 'Importer' type edit form e
                    // preselect hoto na — canonical value dao,
                    // save e heal hobe (buyer_type er motoi).
                    // V190: 'ethnic grocery' preselect-o hobe.
                    'type_value' => in_array(
                        \App\Support\TextGuard::statusKey((string) $p->type),
                        BdPartner::TYPES, true)
                        ? \App\Support\TextGuard::statusKey((string) $p->type) : '',
                    'mine' => $this->mine($p->created_by),
                    'can_delete' => $this->canDeleteRow($p->created_by),
                    'updated_at' => $p->updated_at?->toDateTimeString(),
                    ];
                })->all();
        }
        if (Schema::hasTable('bd_notes')) {
            // V99: sob type mile latest 200 nile ek type er 200
            // note onno type (fair/sample) pura lukiye dito.
            foreach (BdNote::TYPES as $type => $label) {
                // V109: per-type cap 10 silent chilo.
                // V144: legacy ' Market ' exact match e section
                // e porto na, Other e jeto — normalized type.
                $this->noteTotals[$type] = BdNote::query()->tap($notFuture)
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('type').' = ?', [$type])->count();
                // V114: open/planned/sent/received age — 10 notun
                // done note purono open note lukiye dito.
                $noteRows = BdNote::query()->tap($notFuture)
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('type').' = ?', [$type])
                    // V131: received o terminal — cap-10 te open note lukato.
                    ->orderByRaw("CASE WHEN ".\App\Support\TextGuard::sqlStatusKey('status')." IN ('done','closed','received') THEN 1 ELSE 0 END")
                    // V134: purono open note age — cap-10 te
                    // oldest open hariye unactionable hoto.
                    ->oldest()->orderBy('id')->limit($noteLimit)->get(); // V192 tie-break
                // V146: 11th note save hoyeo list e asto na,
                // status/delete hoto na — notun ta pin.
                if (($this->noteTotals[$type] ?? 0) > $noteLimit) {
                    $newestNote = BdNote::query()->tap($notFuture)
                        ->whereRaw(\App\Support\TextGuard::sqlStatusKey('type').' = ?', [$type])
                        ->latest('id')->first();
                    if ($newestNote
                        && ! $noteRows->contains('id', $newestNote->id)) {
                        $noteRows = $noteRows->slice(0, $noteLimit - 1)
                            ->push($newestNote)->values();
                    }
                }
                $this->notesByType[$type] = $noteRows
                    ->map(function (BdNote $n) {
                        $masked = \App\Support\ContactGuard::maskSplitRow(
                            ['title' => $n->title, 'body' => $n->body,
                                'country' => $n->country, 'status' => $n->status],
                            ['title' => $this->maskText($n->title),
                                'body' => $this->maskText($n->body),
                                'country' => $this->maskContact($n->country),
                                'status' => $this->maskContact($n->status) ?: '—']);

                        return [
                        'id' => $n->id,
                        'title' => $masked['title'] ?: 'Note?',
                        'body' => $masked['body'],
                        'country' => $masked['country'] ?: '—',
                        'status' => $this->knownValue($masked['status'],
                            $n->status, BdNote::STATUSES),
                        // V170: partner er motoi edit prefill —
                        // legit "Hidden..." body muche jeto na.
                        'title_input' => $masked['title'] === $n->title
                            ? $n->title : '',
                        'body_input' => $masked['body'] === $n->body
                            ? $n->body : '',
                        'country_input' => $masked['country'] === $n->country
                            ? $n->country : '',
                        'status_raw' => \App\Support\ContactGuard::statusToken(
                            $n->status, BdNote::STATUSES),
                        'date' => $n->event_date?->format('d M Y'),
                        'date_value' => $n->event_date?->toDateString(), // V168 edit
                        // V122: past-due open note e overdue
                        // signal chilo na.
                        'overdue' => $n->event_date
                            && $n->event_date->toDateString() < now('Asia/Dhaka')->toDateString()
                            // V130: legacy "Done" note overdue dekhaito.
                            && ! in_array(\App\Support\TextGuard::statusKey((string) $n->status), ['done', 'closed', 'received'], true),
                        'mine' => $this->mine($n->created_by),
                        'can_delete' => $this->canDeleteRow($n->created_by),
                        'updated_at' => $n->updated_at?->toDateTimeString(),
                        ];
                    })->values()->all();
            }
            // V122: unknown/legacy type er note kono section
            // ei asto na — status/delete kora jeto na. Other
            // bucket e dao.
            // V127: Other bucket/calendar e future row asto.
            // V144: Other sudhu normalized-unknown type (null
            // shoho) — typed section er total er sathe milbe.
            $otherNotes = fn () => BdNote::query()->tap($notFuture)
                ->where(fn ($q) => $q->whereNull('type')
                    ->orWhereRaw(\App\Support\TextGuard::sqlStatusKey('type').' NOT IN ('.implode(',',
                        array_fill(0, count(BdNote::TYPES), '?')).')',
                        array_keys(BdNote::TYPES)));
            $otherTotal = $otherNotes()->count();
            if ($otherTotal > 0) {
                $this->noteTypes['_other'] = 'Other note';
                $this->noteTotals['_other'] = $otherTotal;
                $otherRows = $otherNotes()
                    // V131: received o terminal — cap-10 te open note lukato.
                    ->orderByRaw("CASE WHEN ".\App\Support\TextGuard::sqlStatusKey('status')." IN ('done','closed','received') THEN 1 ELSE 0 END")
                    // V144: typed section er moto purono age —
                    // latest hole purono open note lukiye jeto.
                    ->oldest()->orderBy('id')->limit($noteLimit)->get(); // V192 tie-break
                // V148: typed section e pin chilo, Other e na —
                // 11th legacy-type note status/delete hoto na.
                if ($otherTotal > $noteLimit) {
                    $newestOther = $otherNotes()->latest('id')->first();
                    if ($newestOther
                        && ! $otherRows->contains('id', $newestOther->id)) {
                        $otherRows = $otherRows->slice(0, $noteLimit - 1)
                            ->push($newestOther)->values();
                    }
                }
                $this->notesByType['_other'] = $otherRows
                    ->map(function (BdNote $n) {
                        $masked = \App\Support\ContactGuard::maskSplitRow(
                            ['title' => $n->title, 'body' => $n->body,
                                'country' => $n->country, 'status' => $n->status],
                            ['title' => $this->maskText($n->title),
                                'body' => $this->maskText($n->body),
                                'country' => $this->maskContact($n->country),
                                'status' => $this->maskContact($n->status) ?: '—']);

                        return [
                        'id' => $n->id,
                        'title' => $masked['title'] ?: 'Note?',
                        'body' => $masked['body'],
                        'country' => $masked['country'] ?: '—',
                        'status' => $this->knownValue($masked['status'],
                            $n->status, BdNote::STATUSES),
                        // V170: partner er motoi edit prefill —
                        // legit "Hidden..." body muche jeto na.
                        'title_input' => $masked['title'] === $n->title
                            ? $n->title : '',
                        'body_input' => $masked['body'] === $n->body
                            ? $n->body : '',
                        'country_input' => $masked['country'] === $n->country
                            ? $n->country : '',
                        'status_raw' => \App\Support\ContactGuard::statusToken(
                            $n->status, BdNote::STATUSES),
                        'date' => $n->event_date?->format('d M Y'),
                        'date_value' => $n->event_date?->toDateString(), // V168 edit
                        'overdue' => $n->event_date
                            && $n->event_date->toDateString() < now('Asia/Dhaka')->toDateString()
                            // V130: legacy "Done" note overdue dekhaito.
                            && ! in_array(\App\Support\TextGuard::statusKey((string) $n->status), ['done', 'closed', 'received'], true),
                        'mine' => $this->mine($n->created_by),
                        'can_delete' => $this->canDeleteRow($n->created_by),
                        'updated_at' => $n->updated_at?->toDateTimeString(),
                        ];
                    })->values()->all();
            }
            // V150: alada note e bhag kora legacy contact
            // (ek title 01712, onno title 345678) section
            // alada holeo ek page ei dekhay — dekhano sob
            // note mile pair-mask, id diye apply.
            $shownNoteIds = collect($this->notesByType)
                ->flatten(1)->pluck('id')->unique()->values();
            if ($shownNoteIds->count() > 1) {
                $rawNotes = BdNote::query()
                    ->whereIn('id', $shownNoteIds)->get()->keyBy('id');
                $noteCross = $this->crossSplitHidden(
                    $shownNoteIds->map(fn ($id) => [
                        $rawNotes[$id]->title ?? null,
                        $rawNotes[$id]->body ?? null,
                        $rawNotes[$id]->country ?? null,
                        $rawNotes[$id]->status ?? null,
                    ])->all());
                if ($noteCross !== []) {
                    $crossById = [];
                    foreach ($noteCross as $index => $fields) {
                        $crossById[$shownNoteIds[$index]] = $fields;
                    }
                    foreach ($this->notesByType as $type => $rows) {
                        foreach ($rows as $rowIndex => $row) {
                            foreach (['title', 'body', 'country', 'status']
                                as $fieldIndex => $field) {
                                if (! empty($crossById[$row['id']][$fieldIndex])) {
                                    $this->notesByType[$type][$rowIndex][$field]
                                        = 'Hidden';
                                    // V170: cross-mask hole edit
                                    // prefill o faka.
                                    if (isset($this->notesByType[$type]
                                            [$rowIndex][$field.'_input'])) {
                                        $this->notesByType[$type]
                                            [$rowIndex][$field.'_input'] = '';
                                    }
                                }
                            }
                        }
                    }
                }
            }
            // V178: partner ar note ek page ei dekhay — ek
            // tukro partner e, arek tukro note e thakle
            // section-alada check e duitai beriye jeto.
            // Dekhano partner+note mile cross check, du
            // section ei Hidden + edit prefill faka.
            $shownPartnerIds = collect($this->partners)
                ->pluck('id')->unique()->values();
            if ($shownPartnerIds->isNotEmpty()
                && $shownNoteIds->isNotEmpty()) {
                $rawPartners = BdPartner::query()
                    ->whereIn('id', $shownPartnerIds)->get()->keyBy('id');
                $rawAllNotes = BdNote::query()
                    ->whereIn('id', $shownNoteIds)->get()->keyBy('id');
                $combined = $shownPartnerIds->map(fn ($id) => [
                        $rawPartners[$id]->name ?? null,
                        $rawPartners[$id]->country ?? null,
                        $rawPartners[$id]->type ?? null,
                        $rawPartners[$id]->status ?? null,
                        $rawPartners[$id]->contact_note ?? null,
                    ])->concat($shownNoteIds->map(fn ($id) => [
                        $rawAllNotes[$id]->title ?? null,
                        $rawAllNotes[$id]->body ?? null,
                        $rawAllNotes[$id]->country ?? null,
                        $rawAllNotes[$id]->status ?? null,
                    ]))->values()->all();
                $combinedCross = $this->crossSplitHidden($combined);
                $partnerCount = $shownPartnerIds->count();
                foreach ($combinedCross as $index => $fields) {
                    if ($index < $partnerCount) {
                        $partnerId = $shownPartnerIds[$index];
                        foreach ($this->partners as $rowIndex => $row) {
                            if ($row['id'] !== $partnerId) {
                                continue;
                            }
                            foreach (['name', 'country', 'type',
                                'status', 'note'] as $fieldIndex => $field) {
                                if (! empty($fields[$fieldIndex])) {
                                    $this->partners[$rowIndex][$field]
                                        = 'Hidden';
                                    if (isset($this->partners[$rowIndex]
                                            [$field.'_input'])) {
                                        $this->partners[$rowIndex]
                                            [$field.'_input'] = '';
                                    }
                                }
                            }
                        }
                    } else {
                        $noteId = $shownNoteIds[$index - $partnerCount];
                        foreach ($this->notesByType as $type => $rows) {
                            foreach ($rows as $rowIndex => $row) {
                                if ($row['id'] !== $noteId) {
                                    continue;
                                }
                                foreach (['title', 'body', 'country',
                                    'status'] as $fieldIndex => $field) {
                                    if (! empty($fields[$fieldIndex])) {
                                        $this->notesByType[$type]
                                            [$rowIndex][$field] = 'Hidden';
                                        if (isset($this->notesByType[$type]
                                                [$rowIndex][$field.'_input'])) {
                                            $this->notesByType[$type]
                                                [$rowIndex][$field.'_input']
                                                = '';
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
            // Calendar: dated notes (75).
            // V112: cap 10 silent chilo — total blade e dekhabe.
            // V114: done/closed note calendar e na.
            // V122: past-due open note calendar theke hariye
            // jeto — overdue shoho dao, age overdue.
            // V125: received sample complete — calendar/overdue na.
            $calendarBase = fn () => BdNote::query()->tap($notFuture)
                ->whereNotNull('event_date')
                // V129: NULL status SQL NOT IN e porto na — calendar theke hariye jeto.
                ->where(fn ($q) => $q->whereNull('status')
                    ->orWhereRaw(\App\Support\TextGuard::sqlStatusKey('status')." NOT IN ('done','closed','received')"));
            $this->calendarTotal = $calendarBase()->count();
            // V124: 10+ overdue note thakle kalke fair/visit
            // calendar theke hariye jeto. 5 overdue + 5 upcoming,
            // slot faka thakle baki overdue diye bharo.
            $todayDhaka = now('Asia/Dhaka')->toDateString();
            $overdueNotes = $calendarBase()
                ->whereDate('event_date', '<', $todayDhaka)
                ->orderBy('event_date')->orderBy('id')->limit(5)->get(); // V192 tie-break
            $upcomingNotes = $calendarBase()
                ->whereDate('event_date', '>=', $todayDhaka)
                ->orderBy('event_date')->orderBy('id')
                ->limit(10 - $overdueNotes->count())->get(); // V192 tie-break
            $shownNotes = $overdueNotes->count() + $upcomingNotes->count();
            if ($shownNotes < 10) {
                $overdueNotes = $overdueNotes->concat($calendarBase()
                    ->whereDate('event_date', '<', $todayDhaka)
                    ->whereNotIn('id', $overdueNotes->pluck('id'))
                    ->orderBy('event_date')->orderBy('id')->limit(10 - $shownNotes)->get()); // V192 tie-break
            }
            $calendarRows = $overdueNotes->concat($upcomingNotes)->values();
            // V150: calendar label eo alada note e bhag kora
            // legacy contact pair-mask.
            // V179: calendar sudhu nijer row-gular majhe check
            // korto — V178 e note section e Hidden howa tukro
            // calendar label diye beriye jeto. Partner+note
            // shown pool o cross check e dao.
            $calendarPool = $calendarRows->map(fn (BdNote $n) => [
                    $n->title, $n->country,
                ])->all();
            if (($shownPartnerIds ?? collect())->isNotEmpty()) {
                foreach (BdPartner::query()
                    ->whereIn('id', $shownPartnerIds)->get() as $p) {
                    $calendarPool[] = [$p->name, $p->country, $p->type,
                        $p->status, $p->contact_note];
                }
            }
            if (($shownNoteIds ?? collect())->isNotEmpty()) {
                foreach (BdNote::query()
                    ->whereIn('id', $shownNoteIds)->get() as $n) {
                    $calendarPool[] = [$n->title, $n->body,
                        $n->country, $n->status];
                }
            }
            $calendarCross = $this->crossSplitHidden($calendarPool);
            $this->calendar = $calendarRows
                ->map(function (BdNote $n, $rowIndex) use ($calendarCross) {
                    // V140: title+country bhag kora contact o mask.
                    // V144: ' Market ' label eo known type-i —
                    // age sudhu "Note" dekhaito.
                    $noteType = \App\Support\TextGuard::statusKey((string) $n->type);
                    $masked = \App\Support\ContactGuard::maskSplitRow(
                        ['label' => $n->title, 'country' => $n->country],
                        // V190: faka title e 'Market: ' na, 'Note?'.
                        ['label' => (BdNote::TYPES[$noteType] ?? 'Note')
                                .': '.($this->maskText($n->title) ?: 'Note?'),
                            'country' => $this->maskContact($n->country)]);
                    if (! empty($calendarCross[$rowIndex][0])) {
                        $masked['label'] = 'Hidden';
                    }
                    if (! empty($calendarCross[$rowIndex][1])) {
                        $masked['country'] = 'Hidden';
                    }

                    return [
                    'date' => $n->event_date->format('d M Y'),
                    // V122: legacy type raw label e contact
                    // beriye jeto — known type chara "Note".
                    'label' => $masked['label'],
                    'country' => $masked['country'],
                    'overdue' => $n->event_date->toDateString()
                        < now('Asia/Dhaka')->toDateString(),
                    ];
                })->all();
        }
        if (Schema::hasTable('bd_targets')) {
            // V109: cap 30 silent chilo — list er same window
            // (last month theke) total blade e dekhabe.
            // V118: 31 Mar e subMonth overflow kore March ei
            // thakto, February target lukiye jeto.
            // V145: padded month (' 2026-12') list/total theke
            // hariye jeto, duplicate row o banto.
            // V216: Bengali-digit/tab month SQL string
            // compare e vul dike jeto (purono month o list e
            // asto) — target table choto, PHP monthKey filter
            // + sort, cap/pin ager motoi.
            $cutoffMonth = now('Asia/Dhaka')->startOfMonth()
                ->subMonth()->format('Y-m');
            $allTargets = BdTarget::query()->tap($notFuture)
                ->orderBy('id')->get()
                ->filter(fn ($t) => \App\Support\TextGuard::monthKey(
                    (string) $t->month) >= $cutoffMonth)
                ->sortBy(fn ($t) => [
                    \App\Support\TextGuard::monthKey((string) $t->month)
                        >= $this->thisMonth ? 0 : 1,
                    \App\Support\TextGuard::monthKey((string) $t->month),
                    (string) $t->country,
                ])->values();
            $this->targetsTotal = $allTargets->count();
            $targetLimit = $this->showAllTargets ? 2000 : 30; // V170
            $targetRows = $allTargets->take($targetLimit)->values();
            // V147: cap-30 er baire notun target save hoyeo
            // dekhaito na, delete o hoto na — notun ta pin.
            if ($this->targetsTotal > $targetLimit) {
                $newestTarget = $allTargets->sortByDesc('id')->first();
                if ($newestTarget
                    && ! $targetRows->contains('id', $newestTarget->id)) {
                    $targetRows = $targetRows->slice(0, $targetLimit - 1)
                        ->push($newestTarget)->values();
                }
            }
            // V119: protita target er jonno puro month er sob
            // country PHP te asto (30 target = 60 scan). Ekhon
            // month proti ek grouped query, norm-merge ekbar.
            $actualByMonth = [];
            // V122: legacy vul month (garbage/2026-13) puro
            // page crash ba vul month er actual dekhato.
            $validMonth = fn ($m) => is_string($m)
                && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m) === 1;
            foreach ($targetRows->pluck('month')
                ->map(fn ($m) => \App\Support\TextGuard::monthKey((string) $m))->unique() as $month) {
                if (! $validMonth($month)) {
                    $actualByMonth[$month] = [];
                    continue;
                }
                $from = Carbon::createFromFormat('!Y-m', $month, 'Asia/Dhaka')->startOfMonth()->utc();
                // V112: future month/future-dated enquiry actual
                // e asto, month shurur agei progress dekhato.
                $to = Carbon::createFromFormat('!Y-m', $month, 'Asia/Dhaka')->endOfMonth()->utc()
                    ->min(now());
                $counts = [];
                foreach (array_filter([
                    $hasQuotes ? QuoteRequest::class : null,
                    $hasContacts ? ContactMessage::class : null,
                ]) as $model) {
                    foreach ($model::query()
                        ->whereBetween('created_at', [$from, $to])
                        ->select('country')->selectRaw('COUNT(*) as total')
                        ->groupBy('country')->get() as $row) {
                        // V165: UK target er actual e United
                        // Kingdom enquiry-o dhoro.
                        $key = $this->countryKey($row->country);
                        $counts[$key] = ($counts[$key] ?? 0) + (int) $row->total;
                    }
                }
                $actualByMonth[$month] = $counts;
            }
            $this->targets = $targetRows
                ->map(function (BdTarget $t) use ($actualByMonth, $validMonth) {
                    $actual = $actualByMonth[\App\Support\TextGuard::monthKey((string) $t->month)]
                        [$this->countryKey($t->country)] ?? 0;

                    return [
                        // V102: target country raw chilo, mask dao.
                        'id' => $t->id,
                        'country' => $this->maskContact($t->country) ?: '—',
                        'month' => $validMonth(\App\Support\TextGuard::monthKey((string) $t->month))
                            ? \App\Support\TextGuard::monthKey((string) $t->month) : 'Invalid month',
                        'target' => (int) $t->target_enquiries, 'actual' => $actual,
                        // V115: 25/10 ke 100% bolto; text e asol
                        // percent, bar blade e cap hobe.
                        'percent' => $t->target_enquiries > 0
                            ? (int) round($actual * 100 / $t->target_enquiries)
                            : ($actual > 0 ? 100 : 0),
                        'mine' => $this->mine($t->created_by),
                        'can_delete' => $this->canDeleteRow($t->created_by),
                        'updated_at' => $t->updated_at?->toDateTimeString(),
                    ];
                })->all();
            // V179: target country sudhu single-field mask chilo —
            // du target ba target-vs-partner/note bhag contact
            // ek page ei beriye jeto.
            $targetPool = $targetRows->map(fn (BdTarget $t) => [
                $t->country])->values()->all();
            if (($shownPartnerIds ?? collect())->isNotEmpty()) {
                foreach (BdPartner::query()
                    ->whereIn('id', $shownPartnerIds)->get() as $p) {
                    $targetPool[] = [$p->name, $p->country, $p->type,
                        $p->status, $p->contact_note];
                }
            }
            if (($shownNoteIds ?? collect())->isNotEmpty()) {
                foreach (BdNote::query()
                    ->whereIn('id', $shownNoteIds)->get() as $n) {
                    $targetPool[] = [$n->title, $n->body,
                        $n->country, $n->status];
                }
            }
            $targetCross = $this->crossSplitHidden($targetPool);
            foreach ($this->targets as $i => $row) {
                if (! empty($targetCross[$i][0])) {
                    $this->targets[$i]['country'] = 'Hidden';
                }
            }
        }

        // Follow-up due list: overdue + next 7 days (52).
        if ($hasAssign) {
            // V183: cap-15 er baire follow-up assign/clear
            // kora jeto na — notes/partners er moto Show more.
            // V188: ?followups=ALL casing sweep e bad porechilo.
            $this->showAllFollowUps = \App\Support\TextGuard::normKey(
                \App\Support\QueryParam::string(
                    request()->query('followups'))) === 'all';
            $followLimit = $this->showAllFollowUps ? 2000 : 15;
            // V134: trashed owner er naam/flag o dekhabe.
            $names = User::withTrashed()->pluck('name', 'id');
            // V122: inactive owner er follow-up normal dekhaito
            // — BD bujhto na OM ke bolte hobe.
            // V136: trashed owner is_active true thakleo inactive.
            // V176: latest er motoi role-departed/missing
            // owner-o flag e (raw role, enum cast na).
            $ownerRows = User::withTrashed()
                ->get(['id', 'is_active', 'deleted_at', 'role',
                    'is_admin'])->keyBy('id');
            // V109: cap 15 silent chilo — due list er total.
            // V115: country filter follow-up e lagto na — UK
            // filter koreo Malaysia row te assign form asto.
            // V116: source/buyer-type filter follow-up eo —
            // message-only filter e quote follow-up asto.
            // V125: future-created quote follow-up e asto kintu
            // Save dead error dito.
            $this->followUpsTotal = QuoteRequest::query()
                ->where(fn ($q) => $q->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()))
                ->whereNotNull('follow_up_at')
                ->when($this->source === 'contact', fn ($q) => $q->whereRaw('1 = 0'))
                ->when($this->buyerType !== '', fn ($q) => $q->whereRaw(\App\Support\TextGuard::sqlStatusKey('buyer_type').' = ?', [$this->buyerType]))
                ->when($this->country !== '', fn ($q) => $q->whereIn('country', $countryVariants))
                ->whereDate('follow_up_at', '<=', now('Asia/Dhaka')->addDays(7)->toDateString())
                ->where(fn ($q) => $q->whereNull('status')
                    ->orWhereRaw(\App\Support\TextGuard::sqlStatusKey('status')." != 'closed'"))->count();
            // V110: due-soon age + notun overdue age order e
            // sobcheye purono overdue cap er baire hariye jeto;
            // abar sudhu purono age hole kalke due lukaito (V100).
            // 8 purono overdue + 7 due-soon, duitai dekhabe.
            $followUpBase = fn () => QuoteRequest::query()
                ->where(fn ($q) => $q->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()))
                ->whereNotNull('follow_up_at')
                ->when($this->source === 'contact', fn ($q) => $q->whereRaw('1 = 0'))
                ->when($this->buyerType !== '', fn ($q) => $q->whereRaw(\App\Support\TextGuard::sqlStatusKey('buyer_type').' = ?', [$this->buyerType]))
                ->when($this->country !== '', fn ($q) => $q->whereIn('country', $countryVariants))
                ->where(fn ($q) => $q->whereNull('status')
                    ->orWhereRaw(\App\Support\TextGuard::sqlStatusKey('status')." != 'closed'"));
            // V189: show-more e overdue-i puro 2000 cap kheye
            // due-tomorrow starve korto — overdue prothome
            // ordhek share, due-soon nijer share pabe; due-soon
            // kom hole niche baki slot overdue diyei bharbe.
            $overdueRows = $followUpBase()
                ->whereDate('follow_up_at', '<', now('Asia/Dhaka')->toDateString())
                ->orderBy('follow_up_at')->orderBy('id')
                ->limit($this->showAllFollowUps
                    ? intdiv($followLimit, 2) : 8)->get();
            $dueSoonRows = $followUpBase()
                ->whereDate('follow_up_at', '>=', now('Asia/Dhaka')->toDateString())
                ->whereDate('follow_up_at', '<=', now('Asia/Dhaka')->addDays(7)->toDateString())
                ->orderBy('follow_up_at')->orderBy('id')
                ->limit(max(0, $followLimit - $overdueRows->count()))->get();
            // V111: due-soon kom hole baki slot porer overdue
            // diye bharo (20 overdue te matro 8 dekhaito).
            $shown = $overdueRows->count() + $dueSoonRows->count();
            if ($shown < $followLimit) {
                $moreOverdue = $followUpBase()
                    ->whereDate('follow_up_at', '<', now('Asia/Dhaka')->toDateString())
                    ->whereNotIn('id', $overdueRows->pluck('id'))
                    ->orderBy('follow_up_at')->orderBy('id')->limit($followLimit - $shown)->get();
                $overdueRows = $overdueRows->concat($moreOverdue);
            }
            // V177: follow-up row guloteo alada row e bhag
            // kora legacy contact beriye jeto — raw field e
            // cross pair-mask (shipment/partner er motoi).
            $followUpRows = $overdueRows->concat($dueSoonRows)->values();
            $followUpCross = $this->crossSplitHidden(
                $followUpRows->map(fn (QuoteRequest $r) => [
                    $r->product_name, $r->country, $r->status,
                    $r->assigned_to
                        ? ($names[$r->assigned_to] ?? null) : null,
                ])->all());
            $this->followUps = $followUpRows
                ->map(function (QuoteRequest $r, $rowIndex) use ($names, $ownerRows, $followUpCross) {
                    $masked = \App\Support\ContactGuard::maskSplitRow(
                        ['product' => $r->product_name, 'country' => $r->country,
                            'status' => $r->status,
                            'assignee' => $r->assigned_to
                                ? ($names[$r->assigned_to] ?? null) : null],
                        ['product' => $this->maskContact($r->product_name),
                            'country' => $this->maskContact($r->country),
                            'status' => $this->maskContact($r->status) ?: '—',
                            'assignee' => $r->assigned_to
                                ? $this->maskContact($names[$r->assigned_to] ?? null)
                                : null]);
                    foreach (['product', 'country', 'status', 'assignee']
                        as $fieldIndex => $field) {
                        if (! empty($followUpCross[$rowIndex][$fieldIndex])) {
                            $masked[$field] = 'Hidden';
                        }
                    }

                    return [
                    // V102: row thekei assign/clear kora jabe —
                    // id + stale stamp + current owner/date dao.
                    'id' => $r->id,
                    'updated_at' => $r->updated_at?->toDateTimeString(),
                    'assigned_to' => $r->assigned_to,
                    'follow_up_at' => $r->follow_up_at->toDateString(),
                    'product' => $masked['product'] ?: 'Product?',
                    'country' => $masked['country'] ?: '—',
                    'status' => $this->knownValue($masked['status'],
                        $r->status,
                        ['new', 'reviewing', 'quoted', 'closed']),
                    'status_raw' => \App\Support\ContactGuard::statusToken(
                        $r->status, ['new', 'reviewing', 'quoted', 'closed']),
                    'date' => $r->follow_up_at->format('d M Y'),
                    // V97: due today mane overdue na (date cast
                    // midnight, isPast sokal thekei true hoto).
                    'overdue' => $r->follow_up_at->toDateString()
                        < now('Asia/Dhaka')->toDateString(),
                    // V137: follow-up assignee naam o masked.
                    'assignee' => $masked['assignee'],
                    'assignee_inactive' => (bool) $r->assigned_to
                        && (! isset($ownerRows[$r->assigned_to])
                            || $ownerRows[$r->assigned_to]->is_active === false
                            || ! empty($ownerRows[$r->assigned_to]->deleted_at)
                            || (! $ownerRows[$r->assigned_to]->is_admin
                                && ! in_array(self::rawRole(
                                    $ownerRows[$r->assigned_to]), [
                                    StaffRole::SalesManager->value,
                                    StaffRole::OperationManager->value,
                                ], true))),
                    ];
                })->all();
        }

        // Weekly BD report (53) + monthly summary (54), real counts.
        // V116: rolling 7 din ke "this/last week" bola hoto —
        // demand trend er moto Dhaka calendar week.
        $week = now('Asia/Dhaka')->startOfWeek()->utc();
        $prevWeek = $week->copy()->subWeek();
        // V112: boundary instant duita window tei count hoto
        // (whereBetween inclusive) — before window end exclusive.
        $countBetween = fn ($model, $from, $to, $exclusiveEnd = false) => Schema::hasTable((new $model)->getTable())
            ? $model::where('created_at', '>=', $from)
                ->where('created_at', $exclusiveEnd ? '<' : '<=', $to)
                ->count() : 0;
        $this->weekly = [
            ['label' => 'Quotes', 'now' => $countBetween(QuoteRequest::class, $week, now()),
                'before' => $countBetween(QuoteRequest::class, $prevWeek, $week, true)],
            ['label' => 'Messages', 'now' => $countBetween(ContactMessage::class, $week, now()),
                'before' => $countBetween(ContactMessage::class, $prevWeek, $week, true)],
            ['label' => 'New partners', 'now' => $countBetween(BdPartner::class, $week, now()),
                'before' => $countBetween(BdPartner::class, $prevWeek, $week, true)],
            ['label' => 'Notes added', 'now' => $countBetween(BdNote::class, $week, now()),
                'before' => $countBetween(BdNote::class, $prevWeek, $week, true)],
        ];
        // V99: monthly/scorecard Dhaka month; age maser prothom
        // 6 ghonta ager month dekhaito.
        $monthStart = now('Asia/Dhaka')->startOfMonth()->utc();
        // V110: heading "Monthly summary" kintu top country/
        // product filter/range onujayi bodle jeto — count gular
        // moto ekhon sobsomoy ei month er.
        // V112: variant split e top bhul hoto — merge kore nao.
        // V115: monthly top eo message enquiry dhoro.
        $topOf = function (string $column) use ($hasQuotes, $hasContacts, $monthStart) {
            $rows = [];
            if ($hasQuotes) {
                $rows = array_merge($rows, QuoteRequest::query()
                    ->where('created_at', '>=', $monthStart)
                    ->where('created_at', '<=', now())
                    ->whereNotNull($column)->where($column, '!=', '')
                    ->select($column)->selectRaw('COUNT(*) as total')
                    ->groupBy($column)->get()
                    ->map(fn ($r) => ['label' => $r->{$column},
                        'value' => (int) $r->total])->all());
            }
            if ($hasContacts) {
                $contactQuery = ContactMessage::query()
                    ->where('created_at', '>=', $monthStart)
                    ->where('created_at', '<=', now());
                if ($column === 'product_name') {
                    // V118: monthly top product eo subject-only
                    // enquiry dhoro (top products er motoi).
                    $rows = array_merge($rows, $contactQuery
                        ->select('products', 'subject')
                        ->selectRaw('COUNT(*) as total')
                        ->groupBy('products', 'subject')
                        ->get()
                        ->map(fn ($r) => [
                            'label' => ! \App\Support\TextGuard::invisibleOnly((string) ($r->products ?? ''))
                                ? $r->products : $r->subject,
                            'value' => (int) $r->total])
                        ->filter(fn ($r) => trim((string) $r['label']) !== '')
                        ->values()->all());
                } else {
                    $rows = array_merge($rows, $contactQuery
                        ->whereNotNull('country')->where('country', '!=', '')
                        ->select('country')->selectRaw('COUNT(*) as total')
                        ->groupBy('country')->get()
                        ->map(fn ($r) => ['label' => $r->country,
                            'value' => (int) $r->total])->all());
                }
            }

            // V117: Hidden/Unknown monthly top hote parto.
            // V165: monthly top country teo alias merge.
            return array_values(array_filter(
                $this->mergeGrouped($rows, $column === 'country',
                    $column === 'product_name'),
                fn ($r) => ! in_array($r['label'], ['Hidden', 'Unknown'], true)));
        };
        // V148: monthly top country/product eo split half
        // jora lege beroto — graph er motoi pair check, tarpor
        // Hidden bad diye top nao.
        [$monthlyCountries, $monthlyProducts] = $this->hideSplitLabels(
            $topOf('country'), $topOf('product_name'));
        $monthlyTop = fn (array $ranked) => collect($ranked)
            ->first(fn ($r) => ! in_array($r['label'],
                ['Hidden', 'Unknown'], true))['label'] ?? null;
        $this->monthly = [
            'month' => now('Asia/Dhaka')->format('F Y'),
            'quotes' => $countBetween(QuoteRequest::class, $monthStart, now()),
            'messages' => $countBetween(ContactMessage::class, $monthStart, now()),
            'partners' => $countBetween(BdPartner::class, $monthStart, now()),
            'notes' => $countBetween(BdNote::class, $monthStart, now()),
            // Top country/product: ei month er (heading er motoi).
            'top_country' => $this->maskContact($monthlyTop($monthlyCountries)),
            'top_product' => $this->maskContact($monthlyTop($monthlyProducts)),
        ];

        // Website visits 7/30 days (84).
        if (Schema::hasTable('page_views')) {
            $this->visits = [
                'd7' => (int) PageView::where('viewed_on', '>=', now('Asia/Dhaka')->subDays(6)->toDateString())->where('viewed_on', '<=', now('Asia/Dhaka')->toDateString())->sum('views'),
                'd30' => (int) PageView::where('viewed_on', '>=', now('Asia/Dhaka')->subDays(29)->toDateString())->where('viewed_on', '<=', now('Asia/Dhaka')->toDateString())->sum('views'),
            ];
            // V148: mask er age limit 5 chilo — ek-i masked
            // label er variant gula alada count niye top-5
            // slot kheye jeto, asol top path lukiye jeto.
            // Sob grouped path ene masked label e merge, tarpor 5.
            $pathRows = PageView::query()
                ->where('viewed_on', '>=', now('Asia/Dhaka')->subDays(29)->toDateString())
                ->where('viewed_on', '<=', now('Asia/Dhaka')->toDateString())
                ->select('path')->selectRaw('SUM(views) as total')
                ->groupBy('path')->get()
                // V120: path e query te email/phone thakle raw
                // beriye jeto — mask kore dao.
                ->map(fn ($r) => ['label' => $this->maskText($r->path) ?: '—',
                    'value' => (int) $r->total])
                ->groupBy('label')
                ->map(fn ($g, $label) => ['label' => (string) $label,
                    'value' => (int) $g->sum('value')])
                ->sort(fn ($a, $b) => $b['value'] <=> $a['value']
                    ?: strcmp($a['label'], $b['label']))
                ->values()->all();
            // V150: /a/01712 + /b/345678 duita path top-5 e
            // eksathe beriye jeto. Top-5 slice er age label
            // set er bhitore pair/triple check, ar path er
            // boro digit/@ fragment alada koreo pair check
            // (segment er karone full label jora mile na).
            [$pathRows] = $this->hideSplitLabels($pathRows, []);
            $pathCross = $this->crossSplitHidden(
                collect($pathRows)->map(function ($row) {
                    $fragments = [];
                    if (preg_match_all('/\p{Nd}{5,}/u',
                        $row['label'], $digitRuns)) {
                        $fragments = $digitRuns[0];
                    }
                    foreach (explode('/', $row['label']) as $segment) {
                        if (str_contains($segment, '@')
                            || (str_contains($segment, '.')
                                && preg_match('/\p{L}/u', $segment) === 1)) {
                            $fragments[] = $segment;
                        }
                    }

                    return $fragments;
                })->all());
            if ($pathCross !== []) {
                foreach (array_keys($pathCross) as $index) {
                    $pathRows[$index]['label'] = 'Hidden';
                }
                $pathRows = $this->mergeGrouped($pathRows);
            }
            // V186: top-5 cap silent chilo — total blade e.
            $this->topPathsTotal = count($pathRows);
            $this->topPaths = array_slice($pathRows, 0, 5);
        }

        // Own payslip (61). V117: held payslip lukiye thakto
        // ("No approved payslip yet"), ar order creation diye
        // chilo — purono month regenerate hole cholti month
        // 3 tar baire jeto. Run month diye order.
        if ($user && Schema::hasTable('payslips') && Schema::hasTable('payroll_runs')) {
            $this->payslipsTotal = Payslip::query()
                ->where('payslips.user_id', $user->id)
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('payslips.status')." IN ('approved','released','held')")
                ->count();
            $this->payslips = Payslip::query()->with('run')
                ->join('payroll_runs', 'payroll_runs.id', '=', 'payslips.payroll_run_id')
                ->where('payslips.user_id', $user->id)
                // V137: legacy 'Held'/'Approved' exact whereIn e
                // porto na — payslip lukiye thakto.
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('payslips.status')." IN ('approved','released','held')")
                // V147: padded month order/label noshto korto.
                ->orderByRaw('TRIM(payroll_runs.month) DESC')
                ->orderByDesc('payslips.id')
                ->select('payslips.*')->limit(3)->get()
                ->map(fn (Payslip $p) => [
                    // V124: legacy vul month raw dekhaito (target
                    // er motoi Invalid month, contact leak na).
                    'month' => is_string($p->run?->month)
                        && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', trim($p->run->month)) === 1
                        ? trim($p->run->month) : 'Invalid month',
                    'net' => \App\Support\Money::display($p->net),
                    // V137: blade 'held' exact compare kore —
                    // legacy 'Held' canonical kore dao.
                    'status' => \App\Support\TextGuard::statusKey((string) $p->status),
                ])->all();
        }

        // Own scorecard this month (76).
        if ($user) {
            // V112: future-dated row scorecard e asto (monthly
            // count e asto na) — upper bound now.
            $this->scorecard = [
                ['label' => 'My notes', 'value' => Schema::hasTable('bd_notes')
                    ? BdNote::where('created_by', $user->id)->whereBetween('created_at', [$monthStart, now()])->count() : 0],
                ['label' => 'My partners', 'value' => Schema::hasTable('bd_partners')
                    ? BdPartner::where('created_by', $user->id)->whereBetween('created_at', [$monthStart, now()])->count() : 0],
                ['label' => 'My open tasks', 'value' => Schema::hasTable('tasks')
                    ? Task::query()->tap($notFuture)->where('assigned_to', $user->id)
                        // V133: legacy 'New' scorecard e asto na.
                        // V158: unknown/null status open count e
                        // asto na. Submitted/qa_review review-te
                        // ache, worker er open na (OPEN_STATUSES
                        // eo chilo na) — approved/cancelled/
                        // submitted/qa_review chara sob open.
                        ->where(fn ($w) => $w->whereNull('status')
                            ->orWhereRaw(\App\Support\TextGuard::sqlStatusKey('status')." NOT IN ('approved','cancelled','submitted','qa_review')"))
                        ->count() : 0],
                ['label' => 'My done tasks', 'value' => Schema::hasTable('tasks')
                    ? Task::where('assigned_to', $user->id)
                        ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'approved'")
                        // V101: updated_at diye count hoto — pore row
                        // update hole ager month er done kaj ei
                        // month e count hoto. completed_at asol.
                        ->where(fn ($q) => $q->whereBetween('completed_at', [$monthStart, now()])
                            ->orWhere(fn ($q2) => $q2->whereNull('completed_at')
                                ->whereBetween('updated_at', [$monthStart, now()])))
                        ->count() : 0],
            ];
        }

        // People for assign/task selects (no contact details).
        // V97: role-less user select e asto, server sobsomoy
        // reject korto. Staff/admin sudhu.
        // V137: legacy invalid role string wala user thakle
        // enum cast e puro page crash korto. SQL ei sudhu
        // valid StaffRole (ba admin) nao.
        // V142: Viewer task assignee hote pare na.
        // V190: legacy-role staff o assign picker e.
        $people = User::query()
            ->where(fn ($q) => $q
                ->where(fn ($staff) => $staff->withNormalizedRoles(
                    array_filter(StaffRole::cases(),
                        fn (StaffRole $r) => $r !== StaffRole::Viewer)))
                ->orWhere('is_admin', true))
            ->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', true))
            ->orderBy('name')->get(['id', 'name', 'role', 'is_admin']);
        // V137: select e naam raw chilo — contact-like naam mask.
        // V142: ek-i masked naam hole #id, vul manush na.
        $labels = $people->mapWithKeys(fn (User $p) => [
            // V190: faka naam 'Hidden' na (mask mone hoto).
            $p->id => $this->maskContact($p->name) ?: '—',
        ]);
        // V195: suffix deya label asol naam er sathe
        // mile gele abar suffix — unique na howa porjonto.
        for ($round = 0; $round < 5; $round++) {
            $labelCounts = $labels->countBy(
                fn ($label) => \App\Support\TextGuard::nameKey($label));
            $changed = false;
            foreach ($labels as $id => $labelText) {
                if (($labelCounts[\App\Support\TextGuard::nameKey($labelText)] ?? 0) > 1) {
                    $labels[$id] = $labelText.' #'.$id;
                    $changed = true;
                }
            }
            if (! $changed) {
                break;
            }
        }
        $label = fn (User $p) => $labels[$p->id];
        $this->people = $people->map(fn (User $p) => [
            'id' => $p->id, 'name' => $label($p),
        ])->all();
        $this->salesUsers = $people
            ->filter(fn (User $p) => $p->is_admin
                || in_array(self::rawRole($p), [
                    StaffRole::SalesManager->value,
                    StaffRole::OperationManager->value,
                ], true))
            ->map(fn (User $p) => ['id' => $p->id, 'name' => $label($p)])
            ->values()->all();

        // Filtering is done; a contact-like country must not
        // ride out in the Livewire snapshot as a public property.
        if ($this->countryLabel === 'Hidden') {
            $this->country = 'Hidden';
        }

        // V183: section-alada tukro page jure pair-mask.
        $this->pageWideSplitMask();
    }
}
