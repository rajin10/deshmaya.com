<?php

namespace App\Http\Requests;

use App\Models\BlogPost;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreBlogSubmissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'author_name' => ['required', 'string', 'max:180'],
            'author_email' => ['required', 'email', 'max:254'],
            'title' => ['required', 'string', 'max:180'],
            'blog_category_id' => [
                'nullable',
                Rule::exists('blog_categories', 'id')
                    ->where(fn ($query) => $query->where('is_active', true)->whereNull('deleted_at')),
            ],
            'excerpt' => ['required', 'string', 'min:30', 'max:600'],
            'body' => ['required', 'string', 'min:100', 'max:50000'],
            'journal_image_key' => ['required', 'string', Rule::in(array_keys(BlogPost::getJournalImageOptions()))],
            'cover_image' => [
                'nullable',
                'image',
                'mimes:jpg,jpeg,png,webp,avif',
                'max:15360',
                'dimensions:max_width=6000,max_height=6000',
            ],
            'rights_confirmation' => ['accepted'],
        ];
    }
}
