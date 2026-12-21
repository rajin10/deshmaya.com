<?php

namespace App\Filament\Admin\Resources\BlogSubmissions\Pages;

use App\Filament\Admin\Resources\BlogSubmissions\BlogSubmissionResource;
use Filament\Resources\Pages\ListRecords;

class ListBlogSubmissions extends ListRecords
{
    protected static string $resource = BlogSubmissionResource::class;
}
