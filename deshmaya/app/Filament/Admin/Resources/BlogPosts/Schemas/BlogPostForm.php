<?php

namespace App\Filament\Admin\Resources\BlogPosts\Schemas;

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
                            ->fileAttachmentsDisk('public')
                            ->fileAttachmentsDirectory('blog/attachments')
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
                        SpatieMediaLibraryFileUpload::make('featured_image')
                            ->collection('featured')
                            ->disk('public')
                            ->label('Cover image')
                            ->image()
                            ->conversion('preview')
                            ->maxSize(10240)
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
