<?php

namespace App\Filament\Exports;

use App\Models\ContactMessage;
use App\Support\CsvValue;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class ContactMessageExporter extends Exporter
{
    protected static ?string $model = ContactMessage::class;

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')
                ->label('ID'),
            ExportColumn::make('name')->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            ExportColumn::make('company')->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            ExportColumn::make('country')->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            ExportColumn::make('email')->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            ExportColumn::make('phone')->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            ExportColumn::make('products')->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            ExportColumn::make('subject')->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            ExportColumn::make('message')->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            ExportColumn::make('status')->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            // V155: ke handle korche export e chilo na.
            ExportColumn::make('handled_by')->label('Handled by ID'),
            ExportColumn::make('handler_name')->label('Handled by')
                ->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            ExportColumn::make('ip')->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            ExportColumn::make('user_agent')->formatStateUsing(fn (mixed $state): mixed => CsvValue::neutralize($state)),
            // V160: Dhaka time label shoho (table er motoi).
            ExportColumn::make('read_at')->label('Read at (Dhaka)')
                ->formatStateUsing(fn (mixed $state): ?string => $state
                    ? \Carbon\Carbon::parse($state)
                        ->setTimezone(config('app.display_timezone', 'Asia/Dhaka'))
                        ->format('Y-m-d H:i') : null),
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

    /** V159: handler_name proti row e alada query korto (N+1). */
    public static function modifyQuery(Builder $query): Builder
    {
        return $query->with(['handler' => fn ($q) => $q->withTrashed()]);
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = 'Your contact message export has completed and '.Str::of('row')->counted($export->successful_rows).' exported.';

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' '.Str::of('row')->counted($failedRowsCount).' failed to export.';
        }

        return $body;
    }
}
