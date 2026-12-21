<?php

namespace App\Filament\Admin\Resources\BlogSubmissions;

use App\Filament\Admin\Resources\BlogSubmissions\Pages\ListBlogSubmissions;
use App\Filament\Admin\Resources\BlogSubmissions\Pages\ViewBlogSubmission;
use App\Filament\Admin\Resources\BlogSubmissions\Schemas\BlogSubmissionInfolist;
use App\Filament\Admin\Resources\BlogSubmissions\Tables\BlogSubmissionsTable;
use App\Models\BlogSubmission;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

class BlogSubmissionResource extends Resource
{
    protected static ?string $model = BlogSubmission::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Blog';

    protected static ?string $navigationLabel = 'Reader submissions';

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'title';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    public static function infolist(Schema $schema): Schema
    {
        return BlogSubmissionInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return BlogSubmissionsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBlogSubmissions::route('/'),
            'view' => ViewBlogSubmission::route('/{record}'),
        ];
    }

    public static function getNavigationBadge(): ?string
    {
        $pendingCount = BlogSubmission::query()
            ->where('status', BlogSubmission::STATUS_PENDING)
            ->count();

        return $pendingCount > 0 ? (string) $pendingCount : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'warning';
    }
}
