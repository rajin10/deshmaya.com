<?php

namespace App\Filament\Admin\Resources\QuoteRequests\Tables;

use App\Filament\Exports\QuoteRequestExporter;
use App\Models\QuoteRequest;
use Filament\Actions\Action;
use Filament\Actions\ExportAction;
use Filament\Actions\Exports\Enums\ExportFormat;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class QuoteRequestsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->label('Received')->dateTime(timezone: config('app.display_timezone'))->sortable(),
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('company')->searchable()->toggleable(),
                TextColumn::make('email')->searchable()->copyable(),
                TextColumn::make('phone')->searchable()->toggleable(),
                TextColumn::make('country')->searchable()->sortable(),
                TextColumn::make('product_name')->searchable()->label('Product'),
                TextColumn::make('quantity')->numeric(decimalPlaces: 3)->label('Quantity'),
                // V162: unit/owner list ei dekha jeto na.
                TextColumn::make('unit')->toggleable(),
                TextColumn::make('owner_name')->label('Owner')->toggleable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        QuoteRequest::STATUS_NEW => 'warning',
                        QuoteRequest::STATUS_REVIEWING => 'info',
                        QuoteRequest::STATUS_QUOTED => 'success',
                        QuoteRequest::STATUS_CLOSED => 'gray',
                        default => 'gray',
                    }),
            ])
            // V162: trashed owner er naam o (accessor
            // relationLoaded hole query kore na).
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with(['owner' => fn ($q) => $q->withTrashed()]))
            ->filters([
                SelectFilter::make('status')->options([
                    QuoteRequest::STATUS_NEW => 'New',
                    QuoteRequest::STATUS_REVIEWING => 'Reviewing',
                    QuoteRequest::STATUS_QUOTED => 'Quoted',
                    QuoteRequest::STATUS_CLOSED => 'Closed',
                ])
                    // V155: legacy ' Quoted ' casing filter e
                    // porto na — row lukiye thakto.
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['value'] ?? null,
                            fn (Builder $query, string $value): Builder => $query
                                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status').' = ?',
                                    [\App\Support\TextGuard::normKey($value)]))),
                Filter::make('created_at')
                    ->schema([
                        DatePicker::make('from')->label('Received from'),
                        DatePicker::make('until')->label('Received until'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $query, string $date): Builder => $query->where(
                            'created_at',
                            '>=',
                            Carbon::parse($date, config('app.display_timezone'))->startOfDay()->utc(),
                        ))
                        ->when($data['until'] ?? null, fn (Builder $query, string $date): Builder => $query->where(
                            'created_at',
                            '<',
                            Carbon::parse($date, config('app.display_timezone'))->addDay()->startOfDay()->utc(),
                        ))),
            ])
            // V158: ek-i second e asa lead er order
            // unstable chilo — id tiebreak dao.
            ->defaultSort(fn (Builder $query): Builder => $query
                ->orderByDesc('created_at')->orderByDesc('id'), 'desc')
            ->recordActions([
                ViewAction::make(),
                Action::make('reply')
                    ->label('Reply by email')
                    ->url(fn (QuoteRequest $record): string => \App\Support\Mailto::href($record->email, 'Re: Quote request')),
                Action::make('update_status')
                    ->label('Update status')
                    ->schema([
                        Select::make('status')
                            ->options([
                                QuoteRequest::STATUS_NEW => 'New',
                                QuoteRequest::STATUS_REVIEWING => 'Reviewing',
                                QuoteRequest::STATUS_QUOTED => 'Quoted',
                                QuoteRequest::STATUS_CLOSED => 'Closed',
                            ])
                            ->required(),
                        // V158: Sales form er motoi stale
                        // stamp — purono modal onner change
                        // muche dito.
                        Hidden::make('expected_updated_at'),
                    ])
                    // V155: legacy casing form e option er
                    // sathe milto na — canonical status dao.
                    ->fillForm(function (QuoteRequest $record): array {
                        $status = \App\Support\TextGuard::statusKey((string) $record->status);

                        return ['status' => in_array($status, [
                            QuoteRequest::STATUS_NEW,
                            QuoteRequest::STATUS_REVIEWING,
                            QuoteRequest::STATUS_QUOTED,
                            QuoteRequest::STATUS_CLOSED,
                        ], true) ? $status : $record->status,
                            'expected_updated_at' =>
                                \App\Support\StaleStamp::make($record,
                                    \App\Support\StaleStamp::QUOTE)];
                    })
                    // V153: admin status Sales path er claim/
                    // closed_at/audit bypass korto — unowned
                    // close e credit/audit thakto na.
                    // V155: locked row theke abar hisab —
                    // stale record e owner/claim race hoto,
                    // future quote o claim/close kora jeto,
                    // no-change save eo false audit porto.
                    ->action(function (QuoteRequest $record, array $data): void {
                        DB::transaction(function () use ($record, $data): void {
                        $record = QuoteRequest::query()
                            ->whereKey($record->id)
                            ->lockForUpdate()->first();
                        if (! $record) {
                            return;
                        }
                        if ($record->created_at
                            && $record->created_at->gt(now())) {
                            Notification::make()
                                ->title('This quote is not available yet.')
                                ->danger()->send();

                            return;
                        }
                        // V158: modal kholar pore onno keu
                        // change korle stale save bondho.
                        $expected = $data['expected_updated_at'] ?? null;
                        if (\App\Support\StaleStamp::isStale(
                            is_string($expected) ? $expected
                                : ($expected === null ? null : 'invalid'),
                            $record, \App\Support\StaleStamp::QUOTE)) {
                            Notification::make()
                                ->title('This quote changed. Refresh the page, then save again.')
                                ->danger()->send();

                            return;
                        }
                        $actor = auth()->user();
                        $before = $record->status;
                        $beforeOwner = $record->assigned_to;
                        // V154: owner alive mane Sales path er
                        // motoi — trashed/inactive/role-bodlano
                        // owner thakle claim atke thakto.
                        $owner = $record->assigned_to
                            ? \App\Models\User::withTrashed()
                                ->find($record->assigned_to) : null;
                        $ownerRole = $owner?->getAttributes()['role'] ?? null;
                        $ownerRole = $ownerRole instanceof \App\Enums\StaffRole
                            ? $ownerRole->value : $ownerRole;
                        $ownerAlive = $owner && ! $owner->trashed()
                            && $owner->is_active !== false
                            && ($owner->is_admin || in_array($ownerRole, [
                                \App\Enums\StaffRole::SalesManager->value,
                                \App\Enums\StaffRole::OperationManager->value,
                            ], true));
                        $changes = ['status' => $data['status']];
                        // V154: closed quote e same-status save e
                        // owner bodlabe na — je close koreche
                        // credit tar-i, admin touch e rewrite na.
                        $sameClosed = $data['status'] === QuoteRequest::STATUS_CLOSED
                            && \App\Support\TextGuard::statusKey((string) $record->status)
                                === QuoteRequest::STATUS_CLOSED;
                        if (! $sameClosed && $record->assigned_to
                            && ! $ownerAlive
                            && $data['status'] === QuoteRequest::STATUS_NEW) {
                            $changes['assigned_to'] = null;
                        } elseif (! $sameClosed
                            && (($record->assigned_to && ! $ownerAlive)
                                || ($record->assigned_to === null
                                    && $data['status'] !== QuoteRequest::STATUS_NEW))) {
                            $changes['assigned_to'] = $actor?->id;
                        }
                        if (\Illuminate\Support\Facades\Schema::hasColumn(
                            'quote_requests', 'closed_at')) {
                            $changes['closed_at'] =
                                $data['status'] === QuoteRequest::STATUS_CLOSED
                                    ? ($record->isClosed()
                                        ? $record->closed_at : now())
                                    : null;
                        }
                        // V155: effective change na thakle
                        // update/audit na (legacy casing
                        // same-status o no-change).
                        $effective = [];
                        foreach ($changes as $field => $value) {
                            $current = $record->getAttribute($field);
                            if ($field === 'status') {
                                $current = \App\Support\TextGuard::statusKey((string) $current);
                            } elseif ($field === 'assigned_to') {
                                $current = $current === null
                                    ? null : (int) $current;
                                $value = $value === null
                                    ? null : (int) $value;
                            } elseif ($current instanceof \DateTimeInterface) {
                                $current = $current->format('Y-m-d H:i:s');
                            }
                            $new = $value instanceof \DateTimeInterface
                                ? $value->format('Y-m-d H:i:s') : $value;
                            if ($current !== $new) {
                                $effective[$field] = $value;
                            }
                        }
                        if ($effective === []) {
                            return;
                        }
                        $record->update($effective);
                        \App\Support\Audit::log('quote.status_updated',
                            $record,
                            before: ['status' => $before,
                                'assigned_to' => $beforeOwner],
                            after: ['status' => $record->status,
                                'assigned_to' => $record->assigned_to],
                            actor: $actor);
                        });
                    }),
            ])
            // V155: bulk hard-delete bad — audit/restore
            // chara lead chirotore hariye jeto.
            ->headerActions([
                ExportAction::make()
                    ->exporter(QuoteRequestExporter::class)
                    ->formats([ExportFormat::Csv]),
            ]);
    }
}
