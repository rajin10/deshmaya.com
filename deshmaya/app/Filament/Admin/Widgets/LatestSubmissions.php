<?php

namespace App\Filament\Admin\Widgets;

use App\Filament\Admin\Resources\BlogSubmissions\BlogSubmissionResource;
use App\Filament\Admin\Resources\ContactMessages\ContactMessageResource;
use App\Filament\Admin\Resources\QuoteRequests\QuoteRequestResource;
use App\Models\BlogSubmission;
use App\Models\ContactMessage;
use App\Models\QuoteRequest;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class LatestSubmissions extends Widget
{
    protected static bool $isLazy = false;

    protected string $view = 'filament.admin.widgets.latest-submissions';

    protected int|string|array $columnSpan = 'full';

    /**
     * @return array{ submissions: Collection<int, array<string, mixed>> }
     */
    protected function getViewData(): array
    {
        // V158: legacy null created_at te widget crash korto
        // (->timezone() null e), future-dated lead "latest"
        // hoye age asto. Future bad, null sobcheye purono
        // (sese) — onno Sales latest hisab er motoi.
        $latest = fn (Builder $query): Builder => $query
            ->where(fn (Builder $query): Builder => $query
                ->whereNull('created_at')
                ->orWhere('created_at', '<=', now()))
            ->orderByRaw('created_at IS NULL')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(5);

        $contacts = $latest(ContactMessage::query())
            ->get(['id', 'name', 'subject', 'created_at'])
            ->map(fn (ContactMessage $record): array => [
                'type' => 'Contact message',
                'name' => $record->name,
                'detail' => $record->subject,
                'created_at' => $record->created_at
                    ?->timezone(config('app.display_timezone')),
                'url' => ContactMessageResource::getUrl('view', ['record' => $record]),
            ]);

        $quotes = $latest(QuoteRequest::query())
            ->get(['id', 'name', 'product_name', 'created_at'])
            ->map(fn (QuoteRequest $record): array => [
                'type' => 'Quote request',
                'name' => $record->name,
                'detail' => $record->product_name ?: 'Product not specified',
                'created_at' => $record->created_at
                    ?->timezone(config('app.display_timezone')),
                'url' => QuoteRequestResource::getUrl('view', ['record' => $record]),
            ]);

        $blogStories = $latest(BlogSubmission::query())
            ->get(['id', 'title', 'author_name', 'created_at'])
            ->map(fn (BlogSubmission $record): array => [
                'type' => 'Blog story',
                'name' => $record->author_name,
                'detail' => $record->title,
                'created_at' => $record->created_at
                    ?->timezone(config('app.display_timezone')),
                'url' => BlogSubmissionResource::getUrl('view', ['record' => $record]),
            ]);

        return [
            'submissions' => $contacts
                ->concat($quotes)
                ->concat($blogStories)
                // V158: null date sese thakbe.
                ->sortByDesc(fn (array $row): string => $row['created_at']
                    ?->format('Y-m-d H:i:s') ?? '')
                ->take(5)
                ->values(),
        ];
    }
}
