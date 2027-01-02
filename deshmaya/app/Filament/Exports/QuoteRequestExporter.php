<?php

namespace App\Filament\Exports;

use App\Models\QuoteRequest;
use App\Support\CsvValue;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class QuoteRequestExporter extends Exporter
{
    protected static ?string $model = QuoteRequest::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')
                ->label('ID'),
            ExportColumn::make('name')->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            ExportColumn::make('company')->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            ExportColumn::make('email')->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            ExportColumn::make('phone')->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            ExportColumn::make('country')->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            ExportColumn::make('product_id'),
            ExportColumn::make('product_name')->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            ExportColumn::make('quantity'),
            ExportColumn::make('unit')->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            ExportColumn::make('message')->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            ExportColumn::make('status')->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            // V155: pipeline field export e chilo na — ke
            // owner, koto amount, follow-up/close kobe
            // export theke bojha jeto na.
            ExportColumn::make('assigned_to')->label('Assigned owner ID'),
            ExportColumn::make('owner_name')->label('Assigned owner')
                ->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            ExportColumn::make('note')->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            ExportColumn::make('amount'),
            // V160: padded legacy currency export eo space
            // shoho jeto; buyer_type export e chilo-i na.
            ExportColumn::make('currency')->formatStateUsing(
                fn (mixed $state): mixed => CsvValue::neutralize(
                    is_string($state) ? strtoupper(trim($state)) : $state)),
            ExportColumn::make('buyer_type')->label('Buyer type')
                ->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            ExportColumn::make('follow_up_at'),
            // V160: timestamp UTC te export hoto, table Dhaka
            // — 6 ghonta pichano, date-boundary te bhul din.
            ExportColumn::make('closed_at')->label('Closed at (Dhaka)')
                ->formatStateUsing(fn (mixed $state): ?string => $state
                    ? \Carbon\Carbon::parse($state)
                        ->setTimezone(config('app.display_timezone', 'Asia/Dhaka'))
                        ->format('Y-m-d H:i') : null),
            ExportColumn::make('ip')->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            ExportColumn::make('user_agent')->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            ExportColumn::make('created_at')->label('Created at (Dhaka)')
                ->formatStateUsing(fn (mixed $state): ?string => $state
                    ? \Carbon\Carbon::parse($state)
                        ->setTimezone(config('app.display_timezone', 'Asia/Dhaka'))
                        ->format('Y-m-d H:i') : null),
            ExportColumn::make('updated_at')->label('Updated at (Dhaka)')
                ->formatStateUsing(fn (mixed $state): ?string => $state
                    ? \Carbon\Carbon::parse($state)
                        ->setTimezone(config('app.display_timezone', 'Asia/Dhaka'))
                        ->format('Y-m-d H:i') : null),
        ];
    }

    /** V159: owner_name proti row e alada query korto (N+1). */
    public static function modifyQuery(Builder $query): Builder
    {
        return $query->with(['owner' => fn ($q) => $q->withTrashed()]);
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Your quote request export has completed and '.Str::of('row')->counted($export->successful_rows).' exported.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' '.Str::of('row')->counted($failedRowsCount).' failed to export.';
        }

        return $body;
    }
}
