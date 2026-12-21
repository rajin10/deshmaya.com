<?php

namespace App\Filament\Admin\Resources\BlogSubmissions\Tables;

use App\Filament\Admin\Resources\BlogSubmissions\BlogSubmissionResource;
use App\Models\BlogSubmission;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class BlogSubmissionsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('journal_image_key')
                    ->label('Cover')
                    ->state(fn (BlogSubmission $record): string => $record->getCoverPreviewUrl())
                    ->square(),
                TextColumn::make('title')->searchable()->sortable()->wrap(),
                TextColumn::make('author_name')->label('Author')->searchable()->sortable(),
                TextColumn::make('author_email')->label('Private email')->searchable()->copyable(),
                TextColumn::make('category.name')->label('Suggested topic')->placeholder('Choose on publish'),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        BlogSubmission::STATUS_PENDING => 'warning',
                        BlogSubmission::STATUS_PUBLISHED => 'success',
                        BlogSubmission::STATUS_REJECTED => 'gray',
                        default => 'gray',
                    }),
                TextColumn::make('created_at')->label('Submitted')->dateTime(timezone: config('app.display_timezone'))->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->options([
                    BlogSubmission::STATUS_PENDING => 'Pending review',
                    BlogSubmission::STATUS_PUBLISHED => 'Published',
                    BlogSubmission::STATUS_REJECTED => 'Rejected',
                ]),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordUrl(fn (BlogSubmission $record): string => BlogSubmissionResource::getUrl('view', ['record' => $record]))
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}
