<?php

namespace App\Filament\Admin\Resources\BlogPosts\Schemas;

use App\Models\BlogPost;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class BlogPostForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Article')
                    ->schema([
                        TextInput::make('title')
                            ->required()
                            ->maxLength(180)
                            ->columnSpanFull(),
                        TextInput::make('slug')
                            ->maxLength(200)
                            ->unique(ignoreRecord: true)
                            ->rules(['alpha_dash'])
                            ->helperText('Leave blank to generate from the title.'),
                        Select::make('blog_category_id')
                            ->label('Category')
                            ->relationship('category', 'name', modifyQueryUsing: fn ($query) => $query->active()->ordered())
                            ->searchable()
                            ->preload()
                            ->required(),
                        TextInput::make('author_name')
                            ->default('Deshmaya Export Team')
                            ->required()
                            ->maxLength(180),
                        Textarea::make('excerpt')
                            ->label('Short introduction')
                            ->required()
                            ->rows(3)
                            ->maxLength(600)
                            ->columnSpanFull(),
                        RichEditor::make('body')
                            ->label('Article content')
                            ->required()
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
                Section::make('Publishing')
                    ->schema([
                        Select::make('status')
                            ->options([
                                'draft' => 'Draft',
                                'published' => 'Published',
                            ])
                            ->default('draft')
                            ->required(),
                        DateTimePicker::make('published_at')
                            ->label('Publish date')
                            ->default(now())
                            ->seconds(false)
                            ->required(),
                        Toggle::make('is_featured')
                            ->label('Feature this article')
                            ->helperText('Featured articles are highlighted at the top of the blog.')
                            ->default(false),
                        TextInput::make('views_count')
                            ->label('Verified views total')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->default(0)
                            ->required()
                            ->helperText('Set a verified historical total. New unique visits are added automatically.'),
                        TextInput::make('likes_count')
                            ->label('Verified likes total')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->default(0)
                            ->required()
                            ->helperText('Set a verified historical total. Reader likes are added and removed automatically.'),
                        TextInput::make('shares_count')
                            ->label('Verified shares total')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->default(0)
                            ->required()
                            ->helperText('Set a verified historical total. Successful share actions are added automatically.'),
                        SpatieMediaLibraryFileUpload::make('featured_image')
                            ->collection('featured')
                            ->disk('public')
                            ->label('Custom cover image')
                            ->helperText('A custom cover image takes priority over the selected gallery image.')
                            ->image()
                            ->conversion('preview')
                            ->maxSize(15360)
                            ->columnSpanFull(),
                        Select::make('journal_image_key')
                            ->label('Gallery fallback cover')
                            ->options(collect(BlogPost::getJournalImageOptions())
                                ->mapWithKeys(fn (array $option, string $key): array => [$key => $option['label']])
                                ->all())
                            ->required()
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
                Section::make('Search engine listing')
                    ->schema([
                        TextInput::make('seo_title')->maxLength(70),
                        Textarea::make('seo_description')->rows(3)->maxLength(180)->columnSpanFull(),
                    ])
                    ->columns(2),
            ]);
    }
}
