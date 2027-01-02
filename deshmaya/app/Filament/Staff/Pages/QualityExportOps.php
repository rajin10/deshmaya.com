<?php

namespace App\Filament\Staff\Pages;

use App\Enums\StaffRole;
use App\Support\Audit;
use App\Models\Product;
use App\Models\QaReview;
use App\Models\QualityCheck;
use App\Models\ShipmentCheck;
use App\Models\Shipment;
use App\Models\Task;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Quality & Export Ops home module: shipment pipeline, quality hold,
 * QA decisions, packing queue. Real counts only; empty stays honest.
 * Quality may hold/release a shipment (quality_hold flag); payment,
 * salary and delete stay Operation Manager only.
 */
class QualityExportOps extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static ?string $navigationLabel = 'Quality & Export';

    protected static ?string $title = 'Quality & Export Ops';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'quality-export-ops';

    protected string $view = 'filament.staff.pages.quality-export-ops';

    public array $pipeline = [];

    public array $shipments = [];

    /** V157: QC select display cap er baire shipment o pabe. */
    public array $qcShipmentOptions = [];

    /** V159: QC select cap 500 silent chilo — total blade e. */
    public int $qcShipmentTotal = 0;

    public int $shipmentsTotal = 0;

    public bool $showAllShipments = false; // V170

    public bool $showAllQc = false; // V180

    public bool $showAllQa = false; // V180

    public bool $showAllQcShipments = false; // V187

    public array $qa = [];

    public int $qaTotal = 0;

    public array $qualityChecks = [];

    public int $qualityChecksTotal = 0;

    public array $exportProgress = [];

    public array $pulse = [];

    /** Premium overview charts; demo rows only when real count is 0. */
    public array $charts = [];

    /** V189: 'in transit'/'in-transit'/'cold chain' separator
     *  variant canonical key-i — casing/space/hyphen ek hisab. */
    private static function keyNorm($value): string
    {
        // V190: NBSP separator-o ("in\u{00A0}transit").
        return \App\Support\TextGuard::statusKey((string) $value);
    }

    public static function canAccess(): bool
    {
        $user = Auth::user();

        // V123: deactivated account purono session diye page/
        // toggleHold write korte parto — canAccessPanel er
        // motoi is_active false hole badha (null = active).
        // V140: legacy invalid role e enum cast 500 dito —
        // raw role diye deny.
        // V189: legacy 'quality export'/'quality-export'
        // known role-i (BdMarket V188 er moto normalize);
        // unknown role ekhono deny.
        $rawRole = \App\Models\User::normalizeRoleValue(
            $user?->getAttributes()['role'] ?? null);

        return (bool) $user && $user->is_active !== false
            && ($user->is_admin
            || in_array($rawRole, [
                StaffRole::QualityExport->value,
                StaffRole::OperationManager->value,
            ], true));
    }

    /** V118: legacy field e contact thakle display mask. */
    private function maskContact(?string $value): ?string
    {
        return \App\Support\ContactGuard::mask($value);
    }

    private function maskText(?string $value): ?string
    {
        return \App\Support\ContactGuard::maskText($value);
    }

    /** Edit input e raw contact dekhano jabe na; faka thakbe. */
    private function inputValue(?string $value): ?string
    {
        return \App\Support\ContactGuard::contains($value) ? '' : $value;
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
     * V150: alada shipment e bhag kora legacy contact (ek
     * product Mango 01712, onno destination 345678) row
     * mask e beriye jeto. Item proti field list nao, onno
     * item er field er sathe jora lege contact hole sei
     * field index gula ferot dao. Prefilter: @/at ba mot
     * 9+ digit, ar kompokkhe ekta fragment moto field.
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
     * V150: destination chart label sibling product/origin
     * label er sathe bhag kora contact kina — destination
     * 01712 + product 345678 hole bar e 01712 beriye jeto,
     * sudhu single-label mask chilo. Pair + bounded triple,
     * ar fragment moto destination (letter nai / @ / dot
     * diye suru) Hidden bucket e jabe.
     *
     * @param  array<int, string>  $labels
     * @param  array<int, string>  $siblings
     * @return array<int, bool>
     */
    private function hiddenDestinationIndexes(array $labels, array $siblings): array
    {
        $items = [];
        foreach ($labels as $label) {
            $items[] = [$label];
        }
        foreach ($siblings as $label) {
            $items[] = [$label];
        }
        $hidden = [];
        $pairHiddenItems = [];
        foreach ($this->crossSplitHidden($items) as $index => $fields) {
            if (! empty($fields[0])) {
                $pairHiddenItems[$index] = true;
                if ($index < count($labels)) {
                    $hidden[$index] = true;
                }
            }
        }
        $candidate = fn (string $label) => preg_match(
            '/[\p{Nd}@.＠．%]|\bat\b|\bdot\b/iu', $label) === 1;
        $pool = [];
        foreach ($items as $index => $item) {
            $label = trim((string) $item[0]);
            if ($label === '' || mb_strlen($label) > 80
                || in_array($label, ['Hidden', 'Unknown', '—'], true)) {
                continue;
            }
            $pool[] = [$index, $label, $candidate($label),
                \App\Support\ContactGuard::digitCount($label),
                str_contains($label, '@')
                    || str_contains($label, '%')
                    || preg_match('/\b(?:at|dot)\b/iu', $label) === 1];
        }
        if (count($pool) > 42) {
            usort($pool, fn ($a, $b) => ($b[2] <=> $a[2])
                ?: mb_strlen($a[1]) <=> mb_strlen($b[1]));
            $pool = array_slice($pool, 0, 42);
        }
        $poolCount = count($pool);
        for ($a = 0; $a < $poolCount; $a++) {
            for ($b = $a + 1; $b < $poolCount; $b++) {
                for ($c = $b + 1; $c < $poolCount; $c++) {
                    $triple = [$pool[$a], $pool[$b], $pool[$c]];
                    // Pair pass e lukano duita diye triple
                    // banale nirdosh destination o lukato.
                    $pairHiddenCount = 0;
                    foreach ($triple as $entry) {
                        if (isset($pairHiddenItems[$entry[0]])) {
                            $pairHiddenCount++;
                        }
                    }
                    if ($pairHiddenCount >= 2) {
                        continue;
                    }
                    if (! $triple[0][2] && ! $triple[1][2]
                        && ! $triple[2][2]) {
                        continue;
                    }
                    if (! $triple[0][4] && ! $triple[1][4]
                        && ! $triple[2][4]
                        && $triple[0][3] + $triple[1][3]
                            + $triple[2][3] < 9) {
                        continue;
                    }
                    if (\App\Support\ContactGuard::splitContains(
                        [$triple[0][1], $triple[1][1], $triple[2][1]])) {
                        foreach ($triple as $entry) {
                            if ($entry[0] < count($labels)) {
                                $hidden[$entry[0]] = true;
                            }
                        }
                    }
                }
            }
        }
        foreach ($labels as $index => $label) {
            $label = trim((string) $label);
            if ($label !== '' && ! in_array($label, ['Hidden', '—'], true)
                && (preg_match('/\p{L}/u', $label) !== 1
                    || str_contains($label, '@')
                    || str_starts_with($label, '.'))) {
                $hidden[$index] = true;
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
        $props = ['shipments', 'qcShipmentOptions', 'qualityChecks', 'qa',
            'charts'];
        $keys = ['label', 'product', 'destination', 'origin', 'note',
            'status_label', 'route', 'grade', 'by',
            'shipment_label', 'task', 'reviewer',
            'product_input', 'destination_input', 'origin_input',
            'note_input'];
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
                $numericLeaf = is_int($key) && false;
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
        // V184: tin tukro alada section e (shipment 01812 +
        // QA 345 + QC 678) pair e mile na bole sob tukroi
        // beriye jeto — bounded triple pass,
        // crossSplitHidden er pool niyom ei (cap 42).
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
        if (! $user) {
            return;
        }

        // V125: future-created shipment/QC count/list e asto.
        $notFuture = fn ($q) => $q->where(fn ($w) => $w
            ->whereNull('created_at')->orWhere('created_at', '<=', now()));
        // V131: legacy 'Held' pipeline e Other, pulse e held —
        // norm status diyei count.
        $counts = Schema::hasTable('shipments')
            ? Shipment::query()->tap($notFuture)
                ->selectRaw(\App\Support\TextGuard::sqlStatusKey('status').' as status, count(*) as total')
                ->groupByRaw(\App\Support\TextGuard::sqlStatusKey('status'))->pluck('total', 'status')
            : collect();
        // V189: 'in transit'/'in-transit' pipeline e Other,
        // pulse e 0 chilo — separator variant canonical
        // status ei jog hobe (pipeline/pulse/chart ek hisab).
        $counts = collect($counts)->reduce(function ($carry, $total, $status) {
            $key = self::keyNorm($status);
            $carry[$key] = ($carry[$key] ?? 0) + (int) $total;

            return $carry;
        }, collect());

        $this->pipeline = [];
        foreach (Shipment::STATUSES as $status) {
            $this->pipeline[] = [
                'status' => $status,
                'label' => ucwords(str_replace('_', ' ', $status)),
                'total' => (int) ($counts[$status] ?? 0),
            ];
        }

        // V116: legacy status pipeline e chilo na — row jog
        // total er sathe milto na.
        $legacyTotal = (int) collect($counts)
            ->reject(fn ($total, $status) => in_array($status, Shipment::STATUSES, true))
            ->sum();
        if ($legacyTotal > 0) {
            $this->pipeline[] = [
                'status' => 'other', 'label' => 'Other (legacy)',
                'total' => $legacyTotal,
            ];
        }

        $this->shipmentsTotal = (int) collect($counts)->sum();
        // V170: cap-100 er majher shipment unreachable chilo
        // — show more e limit 500 (BD notes er motoi).
        $this->showAllShipments = \App\Support\TextGuard::normKey(\App\Support\QueryParam::string(
            request()->query('shipments'))) === 'all';
        $shipmentLimit = $this->showAllShipments ? 2000 : 100; // V188: Show more dead-end na
        $shipmentModels = Schema::hasTable('shipments')
            // V103: active age — purono held shipment 20 delivered
            // er niche hariye gele release kora jeto na.
            // Limit 100; er beshi hole blade e "showing X of Y".
            ? Shipment::query()->tap($notFuture)
                ->orderByRaw("CASE WHEN ".\App\Support\TextGuard::sqlStatusKey('status')." = 'delivered' THEN 1 ELSE 0 END")
                // V134: held shipment age — cap-100 te pore
                // release-i kora jeto na.
                ->orderByRaw("CASE WHEN ".\App\Support\TextGuard::sqlStatusKey('status')." = 'held' THEN 0 ELSE 1 END")
                // V115: overdue ETA age — age newest first e
                // 10 din overdue in-transit niche lukiye thakto.
                // V119: arrival-only overdue sob ETA row er
                // niche porto (Sales V116 er moto coalesce).
                ->orderByRaw('COALESCE(arrival_date, eta) is null')
                ->orderByRaw('COALESCE(arrival_date, eta)')
                ->latest()->orderByDesc('id')->limit($shipmentLimit)->get() // V192 tie-break
            : collect();

        // V147: cap-100 er baire notun shipment (ETA chara)
        // save hoyeo dekhaito na — notun ta pin, held bad na
        // diye sesh non-held row er jaygay.
        if ($this->shipmentsTotal > 100
            && Schema::hasTable('shipments')) {
            $newestShipment = Shipment::query()->tap($notFuture)
                ->latest('id')->first();
            if ($newestShipment
                && ! $shipmentModels->contains('id', $newestShipment->id)) {
                $replaceAt = null;
                foreach ($shipmentModels as $idx => $row) {
                    if (\App\Support\TextGuard::statusKey((string) $row->status) !== 'held') {
                        $replaceAt = $idx;
                    }
                }
                // V148: listed 100 tai held hole non-held row
                // nai bole pin hoto na — tokhon sesh held row
                // er jaygay notun ta (count 100-i thakbe).
                $replaceAt ??= $shipmentModels->count() - 1;
                if ($replaceAt >= 0) {
                    $shipmentModels = $shipmentModels
                        ->reject(fn ($row, $idx) => $idx === $replaceAt)
                        ->push($newestShipment)->values();
                }
            }
        }

        // V147: QC note + tick note bhag kora contact ek page
        // ei dekhaito — shipment group e QC note o check.
        $qcNotesByShipment = Schema::hasTable('quality_checks')
            && $shipmentModels->isNotEmpty()
            ? QualityCheck::query()->tap($notFuture)
                ->whereIn('shipment_id', $shipmentModels->pluck('id'))
                ->orderByDesc('id')->limit(500)
                ->get(['shipment_id', 'note'])
                ->groupBy('shipment_id')
            : collect();

        // Export step + document ticks, one query for all shipments.
        $checks = Schema::hasTable('shipment_checks') && $shipmentModels->isNotEmpty()
            // V124: legacy duplicate tick row thakle first()
            // jeta peto setai dekhaito — sobcheye notun tai asol.
            ? ShipmentCheck::query()->whereIn('shipment_id', $shipmentModels->pluck('id'))
                ->with('doneBy:id,name')
                ->orderByDesc('updated_at')->orderByDesc('id')
                ->get()->groupBy('shipment_id')
            : collect();

        $tickRows = function (array $items, $rows, string $kind) {
            return collect($items)->map(function ($label, $key) use ($rows, $kind) {
                // V140: legacy 'Step'/' Grading ' casing exact
                // match e porto na — done tick open dekhaito.
                // V189: 'cold chain'/'cold-chain' item_key
                // separator variant done tick open dekhaito.
                $row = collect($rows)->first(fn ($c) =>
                    self::keyNorm($c->kind) === $kind
                    && self::keyNorm($c->item_key) === $key);

                return [
                    'key' => $key, 'label' => $label,
                    'done' => (bool) ($row?->is_done),
                    // V137: doneBy naam raw chilo — mask dao.
                    // V189: whitespace naam e mask '' ferot
                    // dey, ?? te faka-i thakto — ?: diye '—'.
                    'by' => $row?->is_done ? ($this->maskContact($row->doneBy?->name) ?: '—') : null,
                    'when' => $row?->is_done && $row->done_at
                        ? $row->done_at->timezone('Asia/Dhaka')->format('d M, h:i A') : null,
                    // V118: legacy tick note eo contact thakte pare.
                    'note' => $this->maskText($row?->note),
                    // V119: tick note edit input (masked hole faka).
                    'note_input' => $this->inputValue($row?->note) ?? '',
                    // V144: group split-mask er jonno raw note/by
                    // local ei thakbe, shipment map e unset hobe
                    // (public snapshot e raw jabe na).
                    'note_raw' => $row?->note,
                    'by_raw' => $row?->is_done ? $row->doneBy?->name : null,
                    // V122: note form er stale stamp.
                    'note_updated_at' => $row?->updated_at?->toDateTimeString(),
                ];
            })->all();
        };

        // V150: alada shipment e bhag kora legacy contact
        // section jure pair-mask (row mask e beriye jeto).
        $shipmentModels = $shipmentModels->values();
        // V173: tick note o cross-shipment pool e — ek
        // shipment er step note "01712", onno shipment er
        // "345678" ek page ei duita half dekhaito (shipment
        // field V150 te mask holeo tick note baki chilo).
        $tickCrossMeta = [];
        $shipmentCross = $this->crossSplitHidden(
            $shipmentModels->map(function (Shipment $s, $rowIndex)
                use ($checks, &$tickCrossMeta) {
                $fields = [
                    ! \App\Support\TextGuard::invisibleOnly((string) ($s->product_name ?? ''))
                        ? $s->product_name : $s->product,
                    ! \App\Support\TextGuard::invisibleOnly((string) ($s->destination ?? ''))
                        ? $s->destination : $s->country,
                    $s->origin, $s->note, $s->status,
                ];
                $rows = $checks[$s->id] ?? collect();
                foreach (['steps' => Shipment::STEPS,
                    'documents' => Shipment::DOCUMENTS] as $listName => $items) {
                    $kind = $listName === 'steps' ? 'step' : 'document';
                    foreach (array_keys($items) as $key) {
                        $row = collect($rows)->first(fn ($c) =>
                            self::keyNorm($c->kind) === $kind
                            && self::keyNorm($c->item_key) === $key);
                        $tickCrossMeta[$rowIndex][] = [$listName, $key];
                        // Contact-like note er masked display-i
                        // pool e (group mask er motoi karon).
                        $fields[] = \App\Support\ContactGuard::contains($row?->note)
                            ? $this->maskText($row?->note) : $row?->note;
                    }
                }

                return $fields;
            })->all());
        $this->shipments = $shipmentModels->map(function (Shipment $s, $rowIndex) use ($checks, $tickRows, $qcNotesByShipment, $shipmentCross, $tickCrossMeta) {
            $rows = $checks[$s->id] ?? collect();
            $steps = $tickRows(Shipment::STEPS, $rows, 'step');
            $docs = $tickRows(Shipment::DOCUMENTS, $rows, 'document');
            $pct = fn (array $list) => (int) round(collect($list)->where('done', true)->count() / max(1, count($list)) * 100);

            // V118: legacy product/destination/origin/note e
            // contact thakle display masked; edit input eo raw
            // dekhano jabe na (faka thakbe, "Hidden" save hobe na).
            // V145: whitespace-only twin fallback atkato.
            $rawProduct = ! \App\Support\TextGuard::invisibleOnly((string) ($s->product_name ?? ''))
                ? $s->product_name : $s->product;
            $rawDestination = ! \App\Support\TextGuard::invisibleOnly((string) ($s->destination ?? ''))
                ? $s->destination : $s->country;

            // V140: field e bhag kora legacy contact row
            // hishebe mask; split-mask hole edit input o faka
            // (na hole input e second half theke jeto).
            $display = [
                'product' => $this->maskContact($rawProduct) ?: 'Shipment #'.$s->id,
                'destination' => $this->maskContact($rawDestination),
                'origin' => $this->maskContact($s->origin),
                'note' => $this->maskText($s->note),
                'status_label' => $this->maskContact($s->statusLabel()) ?: 'No status',
            ];
            $masked = \App\Support\ContactGuard::maskSplitRow(
                ['product' => $rawProduct, 'destination' => $rawDestination,
                    'origin' => $s->origin, 'note' => $s->note,
                    'status_label' => $s->status],
                $display);
            $splitMasked = fn (string $key) => $masked[$key] === 'Hidden'
                && $display[$key] !== 'Hidden';
            // V144: sob step+document note + done-by naam ek
            // group e mask — ek note e "01712", onno note ba
            // done-by naam e "345678" thakle alada alada check
            // e duitai beriye jeto. Shipment field o group e
            // (V140), na hole product+note bhag abar khulto.
            $groupDisplay = ['product' => $masked['product'],
                'destination' => $masked['destination'],
                'origin' => $masked['origin'],
                'note' => $masked['note'],
                'status_label' => $masked['status_label']];
            // Contact-like field er masked display tai group e
            // (tick note er motoi karon, niche).
            $groupRaw = collect(['product' => $rawProduct,
                'destination' => $rawDestination,
                'origin' => $s->origin, 'note' => $s->note,
                'status_label' => $s->status])
                ->map(fn ($raw, $key) =>
                    \App\Support\ContactGuard::contains($raw)
                        ? $groupDisplay[$key] : $raw)->all();
            foreach (['steps' => $steps, 'documents' => $docs]
                as $listName => $list) {
                foreach ($list as $tick) {
                    // Blade order: done-by naam, tarpor note.
                    // Ekta ongsho nijei contact-like hole tar
                    // masked display tai group e dao — raw dile
                    // maskSplitRow puro group check skip korto,
                    // ar masked lekhar baki ongsho o check hobe.
                    $groupRaw[$listName.':'.$tick['key'].':by'] =
                        \App\Support\ContactGuard::contains($tick['by_raw'])
                            ? $tick['by'] : $tick['by_raw'];
                    $groupDisplay[$listName.':'.$tick['key'].':by'] =
                        $tick['by'];
                    $groupRaw[$listName.':'.$tick['key'].':note'] =
                        \App\Support\ContactGuard::contains($tick['note_raw'])
                            ? $tick['note'] : $tick['note_raw'];
                    $groupDisplay[$listName.':'.$tick['key'].':note'] =
                        $tick['note'];
                }
            }
            foreach (($qcNotesByShipment[$s->id] ?? collect())->take(20) as $qi => $qc) {
                $groupRaw['qc:'.$qi] =
                    \App\Support\ContactGuard::contains($qc->note)
                        ? $this->maskText($qc->note) : $qc->note;
                $groupDisplay['qc:'.$qi] = $this->maskText($qc->note);
            }
            $groupMasked = \App\Support\ContactGuard::maskSplitRow(
                $groupRaw, $groupDisplay);
            $applyGroupMask = function (array $list, string $listName)
                use ($groupMasked) {
                return collect($list)->map(function ($tick)
                    use ($groupMasked, $listName) {
                    $by = $groupMasked[$listName.':'.$tick['key'].':by'];
                    if ($by === 'Hidden' && $tick['by'] !== 'Hidden') {
                        $tick['by'] = 'Hidden';
                    }
                    $note = $groupMasked[$listName.':'.$tick['key'].':note'];
                    if ($note === 'Hidden' && $tick['note'] !== 'Hidden') {
                        $tick['note'] = 'Hidden';
                        // Split-masked note input eo faka thakbe,
                        // na hole second half input e theke jeto.
                        $tick['note_input'] = '';
                    }
                    unset($tick['note_raw'], $tick['by_raw']);

                    return $tick;
                })->all();
            };
            $steps = $applyGroupMask($steps, 'steps');
            $docs = $applyGroupMask($docs, 'documents');
            // V173: cross-shipment tick fragment Hidden,
            // note input o faka (second half input e na).
            foreach ($tickCrossMeta[$rowIndex] ?? [] as $pos => [$listName, $tickKey]) {
                if (empty($shipmentCross[$rowIndex][5 + $pos])) {
                    continue;
                }
                if ($listName === 'steps' && isset($steps[$tickKey])) {
                    $steps[$tickKey]['note'] = 'Hidden';
                    $steps[$tickKey]['note_input'] = '';
                }
                if ($listName === 'documents' && isset($docs[$tickKey])) {
                    $docs[$tickKey]['note'] = 'Hidden';
                    $docs[$tickKey]['note_input'] = '';
                }
            }
            // V145: group mask shipment field eo lagbe — age
            // sudhu tick e lagto, product half beriye jeto.
            $masked = [...$masked,
                ...array_intersect_key($groupMasked, $masked)];
            // V150: cross-shipment fragment hole field Hidden,
            // edit input o splitMasked diye faka hobe.
            foreach (['product', 'destination', 'origin', 'note',
                'status_label'] as $fieldIndex => $field) {
                if (! empty($shipmentCross[$rowIndex][$fieldIndex])) {
                    $masked[$field] = 'Hidden';
                }
            }
            $splitMasked = fn (string $key) => $masked[$key] === 'Hidden'
                && $display[$key] !== 'Hidden';

            return [
                'id' => $s->id,
                'product' => $masked['product'],
                // V115: placeholder label edit input e boshe save
                // hole "Shipment #5" asol product hoye jeto.
                'product_input' => $splitMasked('product')
                    ? '' : ($this->inputValue($rawProduct) ?: ''),
                // V130: legacy "Delivered" overdue dekhaito.
                // V192: arrival date thakle setai overdue
                // basis (BD page er motoi) — ETA kal, arrival
                // gotokal hole overdue pill asto na.
                'overdue' => \App\Support\TextGuard::statusKey((string) $s->status) !== 'delivered'
                    && ($s->arrival_date ?? $s->eta)
                    && ($s->arrival_date ?? $s->eta)->toDateString()
                        < now('Asia/Dhaka')->toDateString(),
                'destination' => $masked['destination'],
                'destination_input' => $splitMasked('destination')
                    ? '' : $this->inputValue($rawDestination),
                'origin' => $masked['origin'],
                'origin_input' => $splitMasked('origin')
                    ? '' : $this->inputValue($s->origin),
                'route' => $splitMasked('origin') || $splitMasked('destination')
                    ? 'Hidden'
                    : trim(($this->maskContact($s->origin) ?: 'Bangladesh').' → '.($this->maskContact($rawDestination) ?: '—')),
                // V119: legacy status raw snapshot/form e jeto.
                // V131: known variant ('Held') canonical status —
                // na hole tick/hold/edit lock ulta-palta hoto.
                'status' => in_array(self::keyNorm($s->status),
                    Shipment::STATUSES, true)
                    ? self::keyNorm($s->status)
                    : \App\Support\ContactGuard::statusToken(
                        $s->status, Shipment::STATUSES),
                'status_label' => $masked['status_label'],
                'eta' => $s->eta?->format('d M Y') ?? $s->arrival_date?->format('d M Y') ?? '—',
                // V124: arrival date ke ETA bola hoto (BD page e
                // V122 fix, Quality te baki chilo).
                'eta_label' => $s->eta ? 'ETA' : ($s->arrival_date ? 'Arrival' : 'ETA'),
                'eta_input' => $s->eta?->format('Y-m-d'),
                'departure_input' => $s->departure_date?->format('Y-m-d'),
                'arrival_input' => $s->arrival_date?->format('Y-m-d'),
                'note' => $masked['note'],
                'note_input' => $splitMasked('note')
                    ? '' : $this->inputValue($s->note),
                // V109: edit form er stale guard stamp
                // (field hash shoho — same-second change o
                // stale dhora porbe).
                'updated_at' => \App\Support\StaleStamp::make(
                    $s, \App\Support\StaleStamp::EXPORT_SHIPMENT),
                'steps' => $steps, 'steps_percent' => $pct($steps),
                'documents' => $docs, 'documents_percent' => $pct($docs),
            ];
        })->all();

        // V157: QC form shipment select capped display list
        // theke asto — 101-tomo active shipment link/hold
        // kora jeto na. Alada query, masked label.
        $this->qcShipmentTotal = Schema::hasTable('shipments')
            ? Shipment::query()->tap($notFuture)
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('COALESCE(status, \'\')')." != 'delivered'")
                ->count()
            : 0;
        // V187: cap-500 dead-end chilo — Show more e 2000.
        $this->showAllQcShipments = \App\Support\TextGuard::normKey(
            \App\Support\QueryParam::string(
                request()->query('qc_shipments'))) === 'all';
        // V219: held age (display list motoi) + notun shipment
        // pin — ETA chara notun held cap-500 er baire pore QC
        // link/hold kora jeto na.
        $qcModels = Schema::hasTable('shipments')
            ? Shipment::query()->tap($notFuture)
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('COALESCE(status, \'\')')." != 'delivered'")
                ->orderByRaw("CASE WHEN ".\App\Support\TextGuard::sqlStatusKey('status')." = 'held' THEN 0 ELSE 1 END")
                ->orderByRaw('COALESCE(arrival_date, eta) is null')
                ->orderByRaw('COALESCE(arrival_date, eta)')
                ->orderBy('id')
                ->limit($this->showAllQcShipments ? 5000 : 500)->get()
            : collect();
        if ($this->qcShipmentTotal > $qcModels->count()
            && Schema::hasTable('shipments')) {
            $newestQc = Shipment::query()->tap($notFuture)
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('COALESCE(status, \'\')')." != 'delivered'")
                ->latest('id')->first();
            if ($newestQc
                && ! $qcModels->contains('id', $newestQc->id)) {
                $replaceAt = null;
                foreach ($qcModels as $idx => $row) {
                    if (\App\Support\TextGuard::statusKey((string) $row->status) !== 'held') {
                        $replaceAt = $idx;
                    }
                }
                $replaceAt ??= $qcModels->count() - 1;
                if ($replaceAt >= 0) {
                    $qcModels = $qcModels
                        ->reject(fn ($row, $idx) => $idx === $replaceAt)
                        ->push($newestQc)->values();
                }
            }
        }
        $this->qcShipmentOptions = $qcModels
                ->map(function (Shipment $s) {
                    $rawProduct = ! \App\Support\TextGuard::invisibleOnly((string) ($s->product_name ?? ''))
                        ? $s->product_name : $s->product;
                    $rawDestination = ! \App\Support\TextGuard::invisibleOnly((string) ($s->destination ?? ''))
                        ? $s->destination : $s->country;
                    $display = [
                        'product' => $this->maskContact($rawProduct)
                            ?: 'Shipment #'.$s->id,
                        'destination' => $this->maskContact($rawDestination),
                        'origin' => $this->maskContact($s->origin),
                        // V161: status fragment o row check e.
                        'status_label' => $this->maskContact(
                            $s->statusLabel()) ?: 'No status',
                    ];
                    $masked = \App\Support\ContactGuard::maskSplitRow(
                        ['product' => $rawProduct,
                            'destination' => $rawDestination,
                            'origin' => $s->origin,
                            'status_label' => $s->status],
                        $display);

                    return [
                        'id' => $s->id,
                        'product' => $masked['product'] ?: 'Product?',
                        'route' => trim(($masked['origin'] ?: 'Bangladesh')
                            .' → '.($masked['destination'] ?: '—')),
                        'status_label' => $masked['status_label'],
                        // V161: cross-row check er jonno raw local.
                        '_raw' => [$rawProduct, $rawDestination,
                            $s->origin, $s->status],
                        'eta' => $s->eta?->format('d M Y')
                            ?? $s->arrival_date?->format('d M Y') ?? '—',
                        'eta_label' => $s->eta ? 'ETA'
                            : ($s->arrival_date ? 'Arrival' : 'ETA'),
                    ];
                })->all();

        // V161: shipment list e Hidden fragment QC select e
        // beriye jeto — options jureo cross check.
        $qcCross = $this->crossSplitHidden(array_map(
            fn ($option) => $option['_raw'] ?? [], $this->qcShipmentOptions));
        foreach ($this->qcShipmentOptions as $i => $option) {
            unset($this->qcShipmentOptions[$i]['_raw']);
            if (! empty($qcCross[$i][0])) {
                $this->qcShipmentOptions[$i]['product'] = 'Hidden';
            }
            if (! empty($qcCross[$i][1]) || ! empty($qcCross[$i][2])) {
                $this->qcShipmentOptions[$i]['route'] = 'Hidden';
            }
            if (! empty($qcCross[$i][3])) {
                $this->qcShipmentOptions[$i]['status_label'] = 'Hidden';
            }
        }

        // V109: QC list cap 10 silent chilo — total blade e.
        $this->qualityChecksTotal = Schema::hasTable('quality_checks')
            ? QualityCheck::query()->tap($notFuture)->count() : 0;
        // V180: QC history cap-10, purono record unreachable
        // chilo — shipments er moto Show more.
        $this->showAllQc = \App\Support\TextGuard::normKey(\App\Support\QueryParam::string(
            request()->query('qc'))) === 'all';
        $qcModels = Schema::hasTable('quality_checks')
            ? QualityCheck::query()->tap($notFuture)->with(['checkedBy:id,name',
                    'shipment:id,product_name,product,destination,country,status'])
                ->latest()->orderByDesc('id')
                ->limit($this->showAllQc ? 2000 : 10)->get()
            : collect();
        // V147: QC row te tick note er second half thakle
        // duita section mile phone hoto — tick note o mask e.
        $tickNotesByShipment = Schema::hasTable('shipment_checks')
            && $qcModels->isNotEmpty()
            ? ShipmentCheck::query()
                ->whereIn('shipment_id',
                    $qcModels->pluck('shipment_id')->filter()->unique())
                ->orderByDesc('id')->limit(500)
                ->get(['shipment_id', 'note'])
                ->groupBy('shipment_id')
            : collect();
        $this->qualityChecks = $qcModels
                // V118: legacy QC product/grade/note masked.
                ->map(function (QualityCheck $c) use ($tickNotesByShipment) {
                    // V140: QC + linked shipment field e bhag
                    // kora legacy contact row hishebe mask.
                    // V197: NBSP twin trim e dhora porto na —
                    // product/country fallback (L807 pattern).
                    $shipProduct = $c->shipment
                        ? (! \App\Support\TextGuard::invisibleOnly((string) ($c->shipment->product_name ?? ''))
                            ? $c->shipment->product_name : $c->shipment->product) : null;
                    $shipDestination = $c->shipment
                        ? (! \App\Support\TextGuard::invisibleOnly((string) ($c->shipment->destination ?? ''))
                            ? $c->shipment->destination : $c->shipment->country) : null;
                    $display = [
                        'product' => $this->maskContact($c->product),
                        'grade' => $this->maskContact($c->grade),
                        'note' => $this->maskText($c->note),
                        'ship_product' => $this->maskContact($shipProduct),
                        'ship_destination' => $this->maskContact($shipDestination),
                        'ship_status' => $c->shipment
                            ? $this->maskContact(str_replace('_', ' ', (string) $c->shipment->status)) : null,
                        // V189: whitespace naam e ?: diye '—'.
                        'by' => $this->maskContact($c->checkedBy?->name) ?: '—',
                    ];
                    $qcRaw = ['product' => $c->product, 'grade' => $c->grade,
                        'note' => $c->note, 'ship_product' => $shipProduct,
                        'ship_destination' => $shipDestination,
                        'ship_status' => $c->shipment?->status,
                        'by' => $c->checkedBy?->name];
                    foreach (($tickNotesByShipment[$c->shipment_id] ?? collect())->take(30) as $ti => $tick) {
                        $qcRaw['tick:'.$ti] =
                            \App\Support\ContactGuard::contains($tick->note)
                                ? $this->maskText($tick->note) : $tick->note;
                        $display['tick:'.$ti] = $this->maskText($tick->note);
                    }
                    $masked = \App\Support\ContactGuard::maskSplitRow(
                        $qcRaw, $display);
                    $labelMasked = collect(['ship_product', 'ship_destination', 'ship_status'])
                        ->contains(fn ($key) => $masked[$key] === 'Hidden'
                            && $display[$key] !== 'Hidden');

                    return [
                    'product' => $masked['product'] ?: 'Product?',
                    'grade' => $masked['grade'],
                    'note' => $masked['note'],
                    // V121: unknown/legacy decision raw dekhano
                    // jabe na — known label, na hole Hidden.
                    // V137: legacy 'Pass'/'Hold' Hidden dekhaito.
                    'decision' => in_array(\App\Support\TextGuard::statusKey((string) $c->decision),
                        QualityCheck::DECISIONS, true)
                        ? ucfirst(\App\Support\TextGuard::statusKey((string) $c->decision)) : 'Hidden',
                    // V122: legacy score 1-5 er baire hole raw na.
                    'score' => $c->score !== null && $c->score >= 1 && $c->score <= 5 ? (int) $c->score : null,
                    'by' => $masked['by'], // V137 naam mask
                    'when' => $c->created_at?->timezone('Asia/Dhaka')->format('d M, h:i A'),
                    // V115: kon shipment e hold, history te bojha jeto na.
                    'shipment_label' => $c->shipment && $labelMasked
                        ? 'Hidden'
                        : ($c->shipment
                        ? '#'.$c->shipment->id.' · '
                            .($this->maskContact($shipProduct) ?: '—')
                            .' → '.($this->maskContact($shipDestination) ?: '—')
                            .(filled(trim((string) $c->shipment->status))
                                ? ' ('.$this->maskContact(str_replace('_', ' ', (string) $c->shipment->status)).')'
                                : '')
                        : null),
                    // V179: cross-row check er jonno raw local.
                    '_raw' => array_values($qcRaw),
                    ];
                })->all();
        // V179: QC history row-gular majhe bhag kora legacy
        // contact (ek row 01712, onno row 345678) beriye jeto —
        // row-bhitor mask chilo, cross-row chilo na.
        $qcHistoryCross = $this->crossSplitHidden(array_map(
            fn ($row) => $row['_raw'] ?? [], $this->qualityChecks));
        foreach ($this->qualityChecks as $i => $row) {
            unset($this->qualityChecks[$i]['_raw']);
            foreach (['product', 'grade', 'note'] as $fieldIndex => $field) {
                if (! empty($qcHistoryCross[$i][$fieldIndex])) {
                    $this->qualityChecks[$i][$field] = 'Hidden';
                }
            }
            if (! empty($qcHistoryCross[$i][3])
                || ! empty($qcHistoryCross[$i][4])
                || ! empty($qcHistoryCross[$i][5])) {
                $this->qualityChecks[$i]['shipment_label'] = 'Hidden';
            }
            if (! empty($qcHistoryCross[$i][6])) {
                $this->qualityChecks[$i]['by'] = 'Hidden';
            }
        }

        // Export progress: SOB active shipment er average
        // step/document %. Age list er limit (20) er moddhe
        // thaka shipment diyei count/average hoto — 20 er
        // beshi active thakle progress vul dekhato.
        $activeIds = Schema::hasTable('shipments')
            ? Shipment::query()->tap($notFuture)
                // V130: legacy "Delivered" active progress e dhukto.
                ->where(fn ($q) => $q->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." != 'delivered'")
                    ->orWhereNull('status'))
                ->pluck('id')
            : collect();
        $activeChecks = Schema::hasTable('shipment_checks') && $activeIds->isNotEmpty()
            ? ShipmentCheck::query()->whereIn('shipment_id', $activeIds)
                ->orderByDesc('updated_at')->orderByDesc('id')
                ->get()->groupBy('shipment_id')
            : collect();
        // V155: proti shipment percent round kore average korle
        // rounding jog hoye progress beshi dekhato — raw done
        // count jog kore ekbare round koro.
        $percentFor = function (array $items, string $kind) use ($activeIds, $activeChecks) {
            $doneTotal = $activeIds->sum(function ($id) use ($items, $kind, $activeChecks) {
                // V124: duplicate tick er purono done row percent
                // e count hoto, list e notun not-done dekhaito —
                // jog milto na. Proti key te notun row tai dhoro.
                return collect($activeChecks[$id] ?? [])
                    // V140: legacy casing percent e porto na,
                    // duplicate-o alada count hoto.
                    // V189: separator variant percent eo.
                    ->unique(fn ($c) => self::keyNorm($c->kind)
                        .'|'.self::keyNorm($c->item_key))
                    ->filter(fn ($c) => self::keyNorm($c->kind) === $kind
                        && $c->is_done
                        && array_key_exists(
                            self::keyNorm($c->item_key), $items))
                    ->count();
            });

            return (int) round($doneTotal
                / max(1, $activeIds->count() * count($items)) * 100);
        };
        // V115: sob delivered holeo demo 67/60 dekhato —
        // demo sudhu ekdom shipment na thakle.
        $this->exportProgress = [
            'demo' => $this->shipmentsTotal === 0,
            'steps_percent' => $this->shipmentsTotal === 0 ? 67
                : ($activeIds->isEmpty() ? 0
                    : $percentFor(Shipment::STEPS, 'step')),
            'documents_percent' => $this->shipmentsTotal === 0 ? 60
                : ($activeIds->isEmpty() ? 0
                    : $percentFor(Shipment::DOCUMENTS, 'document')),
            'active' => $activeIds->count(),
        ];

        // V127: future QA total/list e asto, demo badge muchto.
        $this->qaTotal = Schema::hasTable('qa_reviews')
            ? QaReview::query()->tap($notFuture)->count() : 0;
        $this->showAllQa = \App\Support\TextGuard::normKey(\App\Support\QueryParam::string(
            request()->query('qa'))) === 'all';
        $this->qa = Schema::hasTable('qa_reviews')
            ? QaReview::query()->tap($notFuture)->with(['task:id,title', 'reviewer:id,name'])->latest()->orderByDesc('id')->limit($this->showAllQa ? 2000 : 10)->get()
                ->map(function (QaReview $r) {
                    // V143: reviewer naam row er baire chilo —
                    // task title e first half, reviewer name e
                    // second half thakle jora lege dekhaito.
                    $masked = \App\Support\ContactGuard::maskSplitRow(
                        ['task' => $r->task?->title,
                            'reviewer' => $r->reviewer?->name],
                        ['task' => $this->maskText($r->task?->title)
                            ?: 'Task #'.$r->task_id,
                            // V189: whitespace naam e ?: diye '—'.
                            'reviewer' => $this->maskContact(
                                $r->reviewer?->name) ?: '—']);

                    return [
                    // V120: task title e contact thakle raw asto.
                    'task' => $masked['task'],
                    // V121: QC er motoi QA decision known-only.
                    // V137: legacy 'Approved' Hidden dekhaito.
                    'decision' => in_array(\App\Support\TextGuard::statusKey((string) $r->decision),
                        QaReview::DECISIONS, true)
                        ? ucfirst(\App\Support\TextGuard::statusKey((string) $r->decision)) : 'Hidden',
                    'score' => $r->score !== null && $r->score >= 1 && $r->score <= 5 ? (int) $r->score : null,
                    'reviewer' => $masked['reviewer'], // V137 naam mask
                    'when' => $r->created_at?->timezone('Asia/Dhaka')->format('d M, h:i A'),
                    // V179: cross-row check er jonno raw local.
                    '_raw' => [$r->task?->title, $r->reviewer?->name],
                    ];
                })->all()
            : [];
        // V179: QA history teo cross-row bhag contact beriye jeto.
        $qaCross = $this->crossSplitHidden(array_map(
            fn ($row) => $row['_raw'] ?? [], $this->qa));
        foreach ($this->qa as $i => $row) {
            unset($this->qa[$i]['_raw']);
            if (! empty($qaCross[$i][0])) {
                $this->qa[$i]['task'] = 'Hidden';
            }
            if (! empty($qaCross[$i][1])) {
                $this->qa[$i]['reviewer'] = 'Hidden';
            }
        }

        // V130: legacy "Held"/"Packing" pulse e porto na.
        $pulseCount = fn (array $names) => (int) collect($counts)
            ->filter(fn ($total, $status) => in_array(
                self::keyNorm($status), $names, true))->sum();
        $this->pulse = [
            'held' => $pulseCount(['held']),
            'packing' => $pulseCount(['packing']),
            'in_transit' => $pulseCount(['in_transit', 'shipped']),
            // V128: future created_at task pulse/chart e
            // asto (shipment/QC te bad chilo, task e na).
            'qa_waiting' => Schema::hasTable('tasks')
                ? Task::query()->tap($notFuture)
                    // V133: legacy 'Submitted' pulse e asto na.
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('submitted','qa_review')")->count() : 0,
            'my_open' => Schema::hasTable('tasks')
                ? Task::query()->tap($notFuture)->where('assigned_to', $user->id)
                    // V158: unknown/null status open count e asto
                    // na. Submitted/qa_review qa_waiting e alada
                    // count hoy, ekhane na — baki sob open.
                    ->where(fn ($w) => $w->whereNull('status')
                        ->orWhereRaw(\App\Support\TextGuard::sqlStatusKey('status')." NOT IN ('approved','cancelled','submitted','qa_review')"))
                    ->count() : 0,
            'products' => Schema::hasTable('products') ? Product::active()->count() : 0,
        ];

        $this->charts = $this->buildCharts($user, $counts);

        // V183: shipment/QC/QA section-alada tukro page
        // jure pair-mask (chart label shoho).
        $this->pageWideSplitMask();
    }

    /**
     * Chart rows for the premium overview. Real aggregate counts only;
     * a chart with zero real data shows clearly labelled demo rows so
     * the layout is ready, and demo disappears the moment real data
     * arrives. Demo values are never mixed into real counts.
     */
    private function buildCharts($user, $counts): array
    {
        // V127: $notFuture sudhu mount() e chilo — chart e
        // undefined variable, puro Quality page crash korto.
        $notFuture = fn ($q) => $q->where(fn ($w) => $w
            ->whereNull('created_at')->orWhere('created_at', '<=', now()));
        $bar = function (array $rows): array {
            $max = max(1, ...array_map(fn ($r) => (int) $r['total'], $rows ?: [['total' => 0]]));
            foreach ($rows as &$row) {
                $row['percent'] = (int) round(((int) $row['total'] / $max) * 100);
            }

            return $rows;
        };

        $shipmentTotal = (int) collect($counts)->sum();
        $pipelineRows = collect($this->pipeline)->map(fn ($s) => [
            'label' => $s['label'], 'total' => $s['total'],
            'class' => $s['status'] === 'held' ? 'dm-bar-alert'
                : (in_array($s['status'], ['packing', 'other'], true) ? 'dm-bar-warn' : ''),
        ])->all();

        $qaCounts = Schema::hasTable('qa_reviews')
            // V155: null created_at review list/total e asto,
            // chart e asto na — null cholbe, future bad.
            ? QaReview::query()->where(fn ($w) => $w
                    ->whereNull('created_at')
                    ->orWhereBetween('created_at', [now()->subDays(30), now()]))
                // count(score) null score bad dey; avg(score) o.
                // V122: legacy score average 5 er beshi banato.
                // V137: legacy 'Approved' alada group hoye chart
                // e Other/0 dekhaito — norm decision diye group.
                ->selectRaw(\App\Support\TextGuard::sqlStatusKey('decision').' as decision, count(*) as total, count(case when score between 1 and 5 then 1 end) as scored_total, avg(case when score between 1 and 5 then score end) as avg_score')
                ->groupByRaw(\App\Support\TextGuard::sqlStatusKey('decision'))->get()->keyBy('decision')
            : collect();
        $qaTotal = (int) $qaCounts->sum('total');
        // V115: 30 din e QA na thakle demo asto, niche real
        // purono decision thakleo. Demo sudhu all-time 0 hole.
        $qaAllTime = Schema::hasTable('qa_reviews')
            ? QaReview::query()->tap($notFuture)->count() : 0; // V127
        $qaRows = collect(QaReview::DECISIONS)->map(fn ($d) => [
            'label' => ucfirst($d),
            'total' => (int) ($qaCounts[$d]->total ?? 0),
            'class' => $d === 'rework' ? 'dm-bar-warn' : '',
        ])->all();
        // V121: legacy QA decision chart theke hariye jeto —
        // row jog total/average er sathe milto na. Other dao.
        $qaLegacy = (int) $qaCounts
            ->reject(fn ($r, $d) => in_array($d, QaReview::DECISIONS, true))
            ->sum('total');
        if ($qaLegacy > 0) {
            $qaRows[] = ['label' => 'Other', 'total' => $qaLegacy,
                'class' => 'dm-bar-warn'];
        }
        // Average er denominator sudhu score deya review:
        // score chara review count korle average kom dekhato.
        $qaScored = (int) $qaCounts->sum('scored_total');
        $avgScore = $qaScored > 0
            ? round((float) $qaCounts->sum(fn ($r) => (float) ($r->avg_score ?? 0) * (int) ($r->scored_total ?? 0)) / $qaScored, 1)
            : null;

        // V114: destination variant ("United Kingdom" /
        // "united  kingdom" / NBSP) alada bar hoto.
        $destinationRows = Schema::hasTable('shipments')
            ? Shipment::query()->tap($notFuture)->selectRaw('destination, country, count(*) as total') // V126: chart total er sathe milto na
                ->groupBy('destination', 'country')->get()
                // V146: whitespace destination blank bar hoto,
                // country te jog hoto na.
                // V166: UK/England/United Kingdom ek bar.
                // V197: NBSP destination country te merge —
                // trim e NBSP faka hoto na, '—' bar banto.
                ->groupBy(fn ($r) => \App\Support\TextGuard::countryKey(
                    ! \App\Support\TextGuard::invisibleOnly((string) ($r->destination ?? ''))
                        ? $r->destination : $r->country) ?: '—')
                ->map(fn ($g) => [
                    // V118: legacy destination contact-like hole mask.
                    'label' => (string) ($this->maskContact(
                        ! \App\Support\TextGuard::invisibleOnly((string) ($g->sortByDesc('total')->first()->destination ?? ''))
                            ? $g->sortByDesc('total')->first()->destination
                            : $g->sortByDesc('total')->first()->country) ?: '—'),
                    'total' => (int) $g->sum('total'), 'class' => ''])
                // V121: masked destination prottekta alada
                // "Hidden" bar hoto — ek bucket e jog koro.
                ->groupBy('label')
                ->map(fn ($g, $label) => ['label' => (string) $label,
                    'total' => (int) $g->sum('total'), 'class' => ''])
                ->sortByDesc('total')->values()
            : collect();
        // V150: destination label product/origin label er
        // sathe bhag kora contact hole Hidden bucket e —
        // top-5 slice er agei, count jog thik thakbe.
        if ($destinationRows->isNotEmpty()) {
            $siblingLabels = Shipment::query()->tap($notFuture)
                ->select('product_name', 'product', 'origin')
                ->groupBy('product_name', 'product', 'origin')->get()
                ->flatMap(fn ($r) => [
                    // V197: sibling label eo NBSP twin fallback.
                    ! \App\Support\TextGuard::invisibleOnly((string) ($r->product_name ?? ''))
                        ? $r->product_name : $r->product,
                    $r->origin,
                ])
                ->map(fn ($label) => trim((string) $this->maskContact($label)))
                ->filter(fn ($label) => $label !== '')
                ->unique()->values()->all();
            $hiddenDestinations = $this->hiddenDestinationIndexes(
                $destinationRows->pluck('label')->all(), $siblingLabels);
            if ($hiddenDestinations !== []) {
                $destinationRows = $destinationRows
                    ->map(fn ($row, $index) => isset($hiddenDestinations[$index])
                        ? [...$row, 'label' => 'Hidden'] : $row)
                    ->groupBy('label')
                    ->map(fn ($g, $label) => ['label' => (string) $label,
                        'total' => (int) $g->sum('total'), 'class' => ''])
                    ->sortByDesc('total')->values();
            }
        }
        // V121: top 5 er baire shipment hariye jeto — baki
        // sob "Other" row te, total er sathe mile jabe.
        $destinations = $destinationRows->take(5)->all();
        $destinationRest = (int) $destinationRows->slice(5)->sum('total');
        if ($destinationRest > 0) {
            $destinations[] = ['label' => 'Other',
                'total' => $destinationRest, 'class' => 'dm-bar-warn'];
        }

        $weekStart = now('Asia/Dhaka')->subDays(6)->startOfDay();
        $byDay = Schema::hasTable('shipments')
            ? Shipment::query()->whereBetween('created_at', [$weekStart->copy()->utc(), now()])
                ->pluck('created_at')
                ->countBy(fn ($at) => $at->copy()->setTimezone('Asia/Dhaka')->format('Y-m-d'))
            : collect();
        $weekRows = collect(range(6, 0))->map(function ($back) use ($byDay) {
            $day = now('Asia/Dhaka')->subDays($back);

            return ['label' => $day->format('D'), 'total' => (int) ($byDay[$day->format('Y-m-d')] ?? 0), 'class' => ''];
        })->all();

        $taskCounts = Schema::hasTable('tasks')
            ? Task::query()->tap($notFuture)->where('assigned_to', $user->id)
                // V139: legacy 'Approved'/'Cancelled' casing chart
                // e Other hoto, cancelled demo hisab eo dhukto.
                ->selectRaw(\App\Support\TextGuard::sqlStatusKey('status').' as status, count(*) as total')
                ->groupByRaw(\App\Support\TextGuard::sqlStatusKey('status'))
                ->pluck('total', 'status')
            : collect();
        // V120: sudhu cancelled task thakle chart sob 0 real
        // dekhaito, Demo badge asto na. Cancelled bad diye hisab.
        $taskTotal = (int) collect($taskCounts)->sum()
            - (int) ($taskCounts['cancelled'] ?? 0);
        // V116: blocked/qa_review chart e chilo na — task
        // hariye jeto. Cancelled bad diye sob status.
        $taskRows = collect(Task::STATUSES)
            ->reject(fn ($s) => $s === 'cancelled')
            ->map(fn ($s) => [
                'label' => $s === 'qa_review' ? 'QA review'
                    : ucwords(str_replace('_', ' ', $s)),
                'total' => (int) ($taskCounts[$s] ?? 0),
                'class' => $s === 'blocked' ? 'dm-bar-alert'
                    : (in_array($s, ['rework', 'qa_review'], true) ? 'dm-bar-warn' : ''),
            ])->values()->all();
        // V121: legacy task status chart e chilo na, kintu
        // total e chilo — all-zero real chart, demo o na.
        $taskLegacy = (int) collect($taskCounts)
            ->reject(fn ($t, $s) => in_array($s, Task::STATUSES, true))
            ->sum();
        if ($taskLegacy > 0) {
            $taskRows[] = ['label' => 'Other', 'total' => $taskLegacy,
                'class' => 'dm-bar-warn'];
        }

        $demo = fn (array $rows, array $values) => collect($rows)->values()
            ->map(fn ($r, $i) => [...$r, 'total' => $values[$i] ?? 0])->all();

        return [
            'pipeline' => ['demo' => $shipmentTotal === 0,
                'rows' => $bar($shipmentTotal === 0 ? $demo($pipelineRows, [4, 6, 3, 2, 5, 1]) : $pipelineRows)],
            'qa' => ['demo' => $qaAllTime === 0, 'avg_score' => $avgScore,
                'rows' => $bar($qaAllTime === 0 ? $demo($qaRows, [8, 2]) : $qaRows)],
            // V121: total blade er "showing X of Y" note er jonno.
            'destinations' => ['demo' => $shipmentTotal === 0,
                'total' => $shipmentTotal,
                'rows' => $bar($shipmentTotal === 0
                    ? [['label' => 'United Kingdom', 'total' => 6, 'class' => ''],
                        ['label' => 'Malaysia', 'total' => 4, 'class' => ''],
                        ['label' => 'Saudi Arabia', 'total' => 3, 'class' => '']]
                    : $destinations)],
            'week' => ['demo' => $shipmentTotal === 0,
                'rows' => $bar($shipmentTotal === 0 ? $demo($weekRows, [1, 2, 1, 3, 2, 4, 2]) : $weekRows)],
            'tasks' => ['demo' => $taskTotal === 0,
                'rows' => $bar($taskTotal === 0 ? $demo($taskRows, [2, 1, 3, 0, 1, 1, 5, 1]) : $taskRows)],
        ];
    }

    /** Quality hold / release — the one sensitive flag this role holds. */
    public function toggleHold(mixed $shipmentId, mixed $expected = null, mixed $expectedUpdatedAt = null): void
    {
        abort_unless(static::canAccess(), 403);

        // V151: crafted/stale Livewire call e array/non-numeric
        // arg TypeError 500 dito, deleted shipment e
        // ModelNotFound — flash + refresh, crash na.
        $validId = is_int($shipmentId)
            || (is_string($shipmentId)
                && preg_match('/^\d+$/', trim($shipmentId)) === 1);
        if (! $validId
            || ($expected !== null && ! is_string($expected))
            || ($expectedUpdatedAt !== null
                && ! is_string($expectedUpdatedAt))) {
            session()->flash('quality_error',
                'Shipment not found. Refresh the page.');
            $this->mount();

            return;
        }
        $shipmentId = (int) $shipmentId;

        // V118: lock chara duijon ek sathe hold/release korle
        // stale check purono snapshot e pass kore ulta hoto.
        // Locked row te sob check abar; flash/mount commit er pore.
        [$flashKey, $message] = DB::transaction(function () use ($shipmentId, $expected, $expectedUpdatedAt) {
            $shipment = Shipment::query()->whereKey($shipmentId)
                ->lockForUpdate()->first();
            if (! $shipment
                || ($shipment->created_at
                    && $shipment->created_at->gt(now()))) {
                return ['quality_error', 'Shipment not found. Refresh the page.'];
            }
            // V150: double-click e second call ek-i expected/
            // stamp niye error dito, othocho hold/release
            // already hoye geche. Desired state e thakle
            // success; status ghure expected e fire ele
            // (ABA) niche stamp check ei error thakbe.
            $expectedNorm = self::keyNorm($expected);
            $currentNorm = self::keyNorm($shipment->status);
            if ($expected !== null
                && in_array($expectedNorm, ['planned', 'packing', ''], true)
                && $currentNorm === 'held') {
                return ['quality_status', 'Shipment already on quality hold.'];
            }
            if ($expectedNorm === 'held'
                && in_array($currentNorm, ['planned', 'packing'], true)) {
                return ['quality_status',
                    'Hold already released — shipment back to '.$currentNorm.'.'];
            }
            // V108: stale page e hold click ulta hoye release kore
            // dito. Page jeta dekheche seta na mille kichu hobe na.
            // V133: page canonical 'held' pathay, DB te legacy 'Held' thakle
            // exact/token match milto na — hold button atke jeto.
            if ($expected !== null && $shipment->status !== $expected
                && self::keyNorm($shipment->status)
                    !== self::keyNorm($expected)
                && ! \App\Support\ContactGuard::statusMatches(
                    $expected, $shipment->status, Shipment::STATUSES)) {
                return ['quality_error', 'Shipment changed just now — please check the new status.'];
            }
            // V121: status ghure abar ager jaygay ele (hold ->
            // release -> hold) stale page er expected status
            // mile jeto, click e ulta toggle hoto. Stamp check;
            // stamp na pathale purono call ager motoi cholbe.
            // V137: faka stamp (legacy null row) + ekhon stamp
            // ache = stale tab, ulta toggle hobe na. Null stamp
            // (purono call) ager motoi no-check.
            // Hash stamp (edit form er ek-i) hole field
            // change o stale; bare timestamp purono motoi.
            if (is_string($expectedUpdatedAt)
                && (($expectedUpdatedAt !== ''
                        && \App\Support\StaleStamp::isStale(
                            $expectedUpdatedAt, $shipment,
                            \App\Support\StaleStamp::EXPORT_SHIPMENT))
                    || ($expectedUpdatedAt === ''
                        && $shipment->updated_at !== null))) {
                return ['quality_error', 'Changed in another tab. Refresh the page.'];
            }
            $user = Auth::user();
            $beforeStatus = $shipment->status;

            // V103: hold shudhu planned/packing theke — delivered/shipped
            // shipment hold hoye status noshto hoto. Release packing e.
            // V131: legacy 'Held'/'Packing ' toggle e atke jeto.
            $normStatus = self::keyNorm($shipment->status);
            if ($normStatus === 'held') {
                // V117: planned theke hold hole release e packing
                // hoye jeto, packing shuru-i hoy ni. Hold er ager
                // status audit theke ferot (packing hole packing-i).
                $preHold = null;
                try {
                    if (Schema::hasTable('audit_logs')) {
                        // V146: release row o quality_hold chilo
                        // bole pre-hold lookup release row peto.
                        // Sudhu asol hold (after=held) nao.
                        $lastHold = \App\Models\AuditLog::query()
                            ->where('action', 'shipment.quality_hold')
                            ->where('subject_type', Shipment::class)
                            ->where('subject_id', $shipment->id)
                            ->where('after->status', 'held')
                            ->latest('id')->first();
                        $preHold = $lastHold?->before['status'] ?? null;
                    }
                } catch (\Throwable $e) {
                    report($e);
                }
                // V133: audit e legacy 'Planned ' thakle release packing e jeto.
                $preHold = self::keyNorm($preHold);
                $shipment->status = in_array($preHold, ['planned', 'packing'], true)
                    ? $preHold : 'packing';
                $message = 'Hold released — shipment back to '.$shipment->status.'.';
            // V140: faka legacy status eo hold hobe; release
            // pre-hold faka hole packing ei ferot (upore).
            } elseif (in_array($normStatus, ['planned', 'packing', ''], true)) {
                $shipment->status = 'held';
                $message = 'Shipment on quality hold.';
            } else {
                return ['quality_status', 'This shipment already left — quality hold is not possible now.'];
            }
            // V116: user note e stamp jog kore 500 char e kata
            // hoto — note er suru hariye jeto. Hold/release ke
            // koreche audit log ei thake, note untouched.
            $shipment->save();
            // V146: release alada action — hold count/report
            // double hoto na.
            Audit::log($shipment->status === 'held'
                    ? 'shipment.quality_hold'
                    : 'shipment.quality_hold_released', $shipment,
                before: ['status' => $beforeStatus],
                after: ['status' => $shipment->status], actor: $user);

            return ['quality_status', $message];
        });

        session()->flash($flashKey, $message);
        $this->mount();
    }
}
