<?php

namespace App\Support;

/**
 * V120: stale-form stamp. Age sudhu updated_at second
 * precision e compare hoto — ek-i second e onner change
 * stale form diye muche jeto. Ekhon stamp = updated_at +
 * endpoint er field gulor HMAC hash. Purono bare timestamp
 * stamp o cholbe (purono form/test), hash thakle full
 * stamp mile kina dekhe.
 */
class StaleStamp
{
    /** Quote status/assign/details form er field. */
    public const QUOTE = ['status', 'assigned_to', 'note',
        'amount', 'currency', 'follow_up_at'];

    public const CONTACT = ['status', 'read_at', 'handled_by']; // V136 claim

    /** Sales shipment edit form status + ETA + note (V167) pathay.
     *  V169: note stamp e na thakay ek-i second e note-only
     *  change stale form diye chupchap muche jeto. */
    public const SHIPMENT = ['status', 'eta', 'note'];

    /** Quality shipment edit form er sob field — bare
     *  updated_at stamp e ek-i second er ETA change stale
     *  form diye muche jeto. */
    public const EXPORT_SHIPMENT = ['product', 'product_name',
        'destination', 'country', 'origin', 'status',
        'departure_date', 'arrival_date', 'eta', 'note'];

    public const STOCK = ['stock_status', 'is_active'];

    /** V174: greeting edit form er field. */
    public const GREETING = ['name', 'remind_on', 'type', 'note'];

    /** V161: employee edit form er field. */
    public const EMPLOYEE = ['designation', 'employee_code',
        'phone', 'is_active'];

    /** V161: attendance correction form er field. */
    public const ATTENDANCE = ['check_in_at', 'check_out_at', 'status'];

    /** V175: dashboard options (per-user sidebar) form er field. */
    public const DASHBOARD_OPTIONS = ['dashboard_options'];

    /** V178: salary structure form er field — purono tab
     *  theke save hole onno tab er change muche jeto. */
    public const SALARY_STRUCTURE = ['basic', 'allowances_total',
        'overtime_rate_per_hour', 'deductions_total', 'mode',
        'is_active', 'effective_from'];

    /** Form render er somoy er stamp (updated_at|hash). */
    public static function make(object $model, array $fields): ?string
    {
        $updatedAt = $model->updated_at?->toDateTimeString();
        $values = [];
        foreach ($fields as $field) {
            $values[] = self::value($model->{$field});
        }
        $hash = substr(hash_hmac('sha256',
            get_class($model).'|'.($model->id ?? '').'|'.($updatedAt ?? '')
                .'|'.implode("\x1F", $values),
            (string) config('app.key')), 0, 16);

        // V123: legacy row te updated_at null hole stamp-i
        // thakto na, stale form onner change muche dito.
        // Hash-only stamp dao ("legacy|hash"); field bodlale
        // hash bodlabe, isStale dhore felbe.
        return ($updatedAt ?? 'legacy').'|'.$hash;
    }

    /**
     * Pathano stamp current row er sathe mile na = stale.
     * Stamp na pathale stale na (purono form ager moto).
     */
    public static function isStale(?string $sent, object $model, array $fields): bool
    {
        if ($sent === null || $sent === '') {
            return false;
        }
        if (str_contains($sent, '|')) {
            return ! hash_equals((string) self::make($model, $fields), $sent);
        }

        // Purono bare timestamp stamp: ager compare-i.
        return $sent !== $model->updated_at?->toDateTimeString();
    }

    /** Producer/consumer dui jaygay ek-i string hobe. */
    private static function value(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? '1' : '0',
            $value instanceof \DateTimeInterface =>
                $value->format('Y-m-d H:i:s'),
            is_float($value) => number_format($value, 2, '.', ''),
            is_array($value) => (string) json_encode($value),
            default => (string) $value,
        };
    }
}
