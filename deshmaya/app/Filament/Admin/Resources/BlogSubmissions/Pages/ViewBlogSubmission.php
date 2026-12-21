<?php

namespace App\Filament\Admin\Resources\BlogSubmissions\Pages;

use App\Filament\Admin\Resources\BlogSubmissions\BlogSubmissionResource;
use App\Models\BlogCategory;
use App\Models\BlogSubmission;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewBlogSubmission extends ViewRecord
{
    protected static string $resource = BlogSubmissionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('publish')
                ->label('Publish story')
                ->color('success')
                ->icon('heroicon-o-check-circle')
                ->schema([
                    Select::make('blog_category_id')
                        ->label('Publish under')
                        ->options(fn (): array => BlogCategory::query()->active()->ordered()->pluck('name', 'id')->all())
                        ->default(fn (BlogSubmission $record): ?int => $record->blog_category_id)
                        ->required(),
                ])
                ->modalHeading('Publish this story?')
                ->modalDescription('The story will be visible on the Deshmaya Journal as soon as you publish it.')
                ->modalSubmitActionLabel('Publish now')
                ->visible(fn (BlogSubmission $record): bool => $record->status === BlogSubmission::STATUS_PENDING)
                ->action(function (BlogSubmission $record, array $data): void {
                    $record->publishToBlog((int) $data['blog_category_id'], (int) auth()->id());

                    Notification::make()
                        ->title('Story published')
                        ->body('The article is now live in the Deshmaya Journal.')
                        ->success()
                        ->send();
                }),
            Action::make('reject')
                ->label('Reject submission')
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription('This story will be kept in the dashboard as rejected and will not appear publicly.')
                ->visible(fn (BlogSubmission $record): bool => $record->status === BlogSubmission::STATUS_PENDING)
                ->action(function (BlogSubmission $record): void {
                    $record->rejectBy((int) auth()->id());

                    Notification::make()
                        ->title('Submission rejected')
                        ->success()
                        ->send();
                }),
        ];
    }
}
