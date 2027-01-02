<?php

namespace App\Filament\Admin\Resources\ContactMessages\Tables;

use App\Filament\Exports\ContactMessageExporter;
use App\Models\ContactMessage;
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

class ContactMessagesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->label('Received')->dateTime(timezone: config('app.display_timezone'))->sortable(),
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('company')->searchable()->toggleable(),
                TextColumn::make('country')->searchable()->toggleable(),
                TextColumn::make('email')->searchable()->copyable(),
                TextColumn::make('phone')->searchable()->toggleable(),
                TextColumn::make('products')->searchable()->toggleable(),
                TextColumn::make('subject')->searchable()->limit(50),
                // V162: handler list ei dekha jeto na.
                TextColumn::make('handler_name')->label('Handled by')->toggleable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        ContactMessage::STATUS_NEW => 'warning',
                        ContactMessage::STATUS_READ => 'info',
                        ContactMessage::STATUS_REPLIED => 'success',
                        default => 'gray',
                    }),
            ])
            // V162: trashed handler er naam o.
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with(['handler' => fn ($q) => $q->withTrashed()]))
            ->filters([
                SelectFilter::make('status')->options([
                    ContactMessage::STATUS_NEW => 'New',
                    ContactMessage::STATUS_READ => 'Read',
                    ContactMessage::STATUS_REPLIED => 'Replied',
                ])
                    // V155: legacy ' Replied ' casing filter
                    // e porto na — row lukiye thakto.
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
                    ->url(fn (ContactMessage $record): string => \App\Support\Mailto::href($record->email, 'Re: '.$record->subject)),
                Action::make('update_status')
                    ->label('Update status')
                    ->schema([
                        Select::make('status')
                            ->options([
                                ContactMessage::STATUS_NEW => 'New',
                                ContactMessage::STATUS_READ => 'Read',
                                ContactMessage::STATUS_REPLIED => 'Replied',
                            ])
                            ->required(),
                        // V158: Sales form er motoi stale
                        // stamp — purono modal onner change
                        // muche dito.
                        Hidden::make('expected_updated_at'),
                    ])
                    // V155: legacy casing form e option er
                    // sathe milto na — canonical status dao.
                    ->fillForm(function (ContactMessage $record): array {
                        $status = \App\Support\TextGuard::statusKey((string) $record->status);

                        return ['status' => in_array($status, [
                            ContactMessage::STATUS_NEW,
                            ContactMessage::STATUS_READ,
                            ContactMessage::STATUS_REPLIED,
                        ], true) ? $status : $record->status,
                            'expected_updated_at' =>
                                \App\Support\StaleStamp::make($record,
                                    \App\Support\StaleStamp::CONTACT)];
                    })
                    // V153: admin reopen e handler claim theke
                    // jeto, Sales lockout hoto; claim/audit o na.
                    // V155: locked row theke abar hisab —
                    // stale record e handler/claim race hoto,
                    // future message o replied kora jeto,
                    // no-change save eo false audit porto.
                    ->action(function (ContactMessage $record, array $data): void {
                        DB::transaction(function () use ($record, $data): void {
                        $record = ContactMessage::query()
                            ->whereKey($record->id)
                            ->lockForUpdate()->first();
                        if (! $record) {
                            return;
                        }
                        if ($record->created_at
                            && $record->created_at->gt(now())) {
                            Notification::make()
                                ->title('This message is not available yet.')
                                ->danger()->send();

                            return;
                        }
                        // V158: modal kholar pore onno keu
                        // change korle stale save bondho.
                        $expected = $data['expected_updated_at'] ?? null;
                        if (\App\Support\StaleStamp::isStale(
                            is_string($expected) ? $expected
                                : ($expected === null ? null : 'invalid'),
                            $record, \App\Support\StaleStamp::CONTACT)) {
                            Notification::make()
                                ->title('This message changed. Refresh the page, then save again.')
                                ->danger()->send();

                            return;
                        }
                        $actor = auth()->user();
                        $before = $record->status;
                        $hasHandler = \Illuminate\Support\Facades\Schema::hasColumn(
                            'contact_messages', 'handled_by');
                        $beforeHandler = $hasHandler
                            ? $record->handled_by : null;
                        // V154: handler alive Sales path er
                        // motoi — trashed/inactive/role-bodlano
                        // handler thakle claim atke thakto.
                        $handler = ($hasHandler && $record->handled_by)
                            ? \App\Models\User::withTrashed()
                                ->find($record->handled_by) : null;
                        $handlerRole = $handler?->getAttributes()['role'] ?? null;
                        $handlerRole = $handlerRole instanceof \App\Enums\StaffRole
                            ? $handlerRole->value : $handlerRole;
                        $handlerAlive = $handler && ! $handler->trashed()
                            && $handler->is_active !== false
                            && ($handler->is_admin || in_array($handlerRole, [
                                \App\Enums\StaffRole::SalesManager->value,
                                \App\Enums\StaffRole::OperationManager->value,
                            ], true));
                        // V154: replied message e same-status
                        // save e handler/read_at bodlabe na —
                        // ke reply diyeche seta mittha hobe na.
                        $sameReplied = $data['status'] === ContactMessage::STATUS_REPLIED
                            && \App\Support\TextGuard::statusKey((string) $record->status)
                                === ContactMessage::STATUS_REPLIED;
                        $changes = [
                            'status' => $data['status'],
                            'read_at' => $sameReplied
                                ? $record->read_at
                                : ($data['status'] === ContactMessage::STATUS_NEW
                                    ? null
                                    : ($record->read_at ?? now())),
                        ];
                        if ($hasHandler) {
                            $changes['handled_by'] = $sameReplied
                                ? $record->handled_by
                                : ($data['status'] === ContactMessage::STATUS_NEW
                                    ? null
                                    : ($handlerAlive
                                        ? $record->handled_by
                                        : $actor?->id));
                        }
                        // V155: effective change na thakle
                        // update/audit na (legacy casing
                        // same-status o no-change).
                        $effective = [];
                        foreach ($changes as $field => $value) {
                            $current = $record->getAttribute($field);
                            if ($field === 'status') {
                                $current = \App\Support\TextGuard::statusKey((string) $current);
                            } elseif ($field === 'handled_by') {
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
                        \App\Support\Audit::log('contact.status_updated',
                            $record,
                            before: ['status' => $before,
                                'handled_by' => $beforeHandler],
                            after: ['status' => $record->status,
                                'handled_by' => $hasHandler
                                    ? $record->handled_by : null],
                            actor: $actor);
                        });
                    }),
            ])
            // V155: bulk hard-delete bad — audit/restore
            // chara lead chirotore hariye jeto.
            ->headerActions([
                ExportAction::make()
                    ->exporter(ContactMessageExporter::class)
                    ->formats([ExportFormat::Csv]),
            ]);
    }
}
