<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreBlogSubmissionRequest;
use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\BlogSubmission;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use RuntimeException;

class BlogSubmissionController extends Controller
{
    public function create(): View
    {
        return view('pages.blog-submit', [
            'categories' => BlogCategory::query()->active()->ordered()->get(),
            'imageOptions' => BlogPost::getJournalImageOptions(),
        ]);
    }

    public function store(StoreBlogSubmissionRequest $request): RedirectResponse
    {
        $coverImage = $request->file('cover_image');
        $coverImagePath = $coverImage?->store('blog-submissions', 'local');

        if ($coverImage && ! $coverImagePath) {
            throw new RuntimeException('The uploaded cover image could not be stored.');
        }

        BlogSubmission::query()->create($request->safe()->only([
            'author_name',
            'author_email',
            'title',
            'blog_category_id',
            'excerpt',
            'body',
            'journal_image_key',
        ]) + ['cover_image_path' => $coverImagePath]);

        return to_route('blog.submit')->with(
            'status',
            'Thank you for sharing your story. Our editorial team will review it before anything is published.',
        );
    }
}
