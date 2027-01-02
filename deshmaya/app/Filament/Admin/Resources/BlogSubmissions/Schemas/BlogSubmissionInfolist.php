<?php

namespace App\Filament\Admin\Resources\BlogSubmissions\Schemas;

use App\Models\BlogSubmission;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class BlogSubmissionInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Story and author')
                    ->schema([
                        TextEntry::make('title')->columnSpanFull(),
                        TextEntry::make('author_name'),
                        TextEntry::make('author_email')
                            ->label('Private contact email')
                            ->url(fn (string $state): string => \App\Support\Mailto::href($state)),
                        TextEntry::make('category.name')->placeholder('Editorial team to choose'),
                        TextEntry::make('status')->badge(),
                        TextEntry::make('excerpt')->columnSpanFull(),
                        TextEntry::make('body')->label('Submitted story')->columnSpanFull(),
                    ])
                    ->columns(2),
                Section::make('Cover image')
                    ->schema([
                        ImageEntry::make('journal_image_key')
                            ->label('Submitted cover')
                            ->getStateUsing(fn (BlogSubmission $record): string => $record->getCoverPreviewUrl())
                            ->imageHeight(260)
                            ->columnSpanFull(),
                    ]),
                Section::make('Review')
                    ->schema([
                        TextEntry::make('created_at')->label('Submitted')->dateTime(timezone: config('app.display_timezone')),
                        TextEntry::make('reviewer.name')->label('Reviewed by')->placeholder('Not reviewed'),
                        TextEntry::make('reviewed_at')->dateTime(timezone: config('app.display_timezone'))->placeholder('Not reviewed'),
                    ])
                    ->columns(3),
            ]);
    }
}
