<?php

namespace App\Filament\Admin\Resources\BlogCategories\Schemas;

use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class BlogCategoryForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Category details')
                    ->schema([
                        TextInput::make('name')->required()->maxLength(120),
                        TextInput::make('slug')
                            ->maxLength(150)
                            ->unique(ignoreRecord: true)
                            ->rules(['alpha_dash'])
                            ->helperText('Leave blank to generate from the category name.'),
                        Textarea::make('description')->rows(3)->maxLength(2000)->columnSpanFull(),
                        TextInput::make('sort_order')->numeric()->integer()->minValue(0)->default(0)->required(),
                        Toggle::make('is_active')->label('Visible on the blog')->default(true),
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
