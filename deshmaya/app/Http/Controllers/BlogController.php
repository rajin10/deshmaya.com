<?php

namespace App\Http\Controllers;

use App\Models\BlogCategory;
use App\Models\BlogPost;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;

class BlogController extends Controller
{
    public function index(Request $request): View
    {
        $category = null;

        if ($request->filled('category')) {
            $category = BlogCategory::query()
                ->active()
                ->where('slug', $request->query('category'))
                ->firstOrFail();
        }

        $categories = BlogCategory::query()
            ->active()
            ->ordered()
            ->whereHas('posts', fn (Builder $query): Builder => $query->published())
            ->withCount(['posts' => fn (Builder $query): Builder => $query->published()])
            ->get();

        $postQuery = BlogPost::query()
            ->published()
            ->with('category')
            ->whereHas('category', fn (Builder $query): Builder => $query->active())
            ->when($category, fn (Builder $query): Builder => $query->where('blog_category_id', $category->id));

        $featuredPost = (clone $postQuery)
            ->orderByDesc('is_featured')
            ->orderByDesc('published_at')
            ->first();

        $posts = (clone $postQuery)
            ->when($featuredPost, fn (Builder $query): Builder => $query->whereKeyNot($featuredPost->getKey()))
            ->orderByDesc('published_at')
            ->paginate(9)
            ->withQueryString();

        return view('pages.certification', [
            'activeCategory' => $category,
            'categories' => $categories,
            'featuredPost' => $featuredPost,
            'posts' => $posts,
        ]);
    }

    public function show(string $slug): View
    {
        $post = BlogPost::query()
            ->published()
            ->with('category')
            ->whereHas('category', fn (Builder $query): Builder => $query->active())
            ->where('slug', $slug)
            ->firstOrFail();

        $relatedPosts = BlogPost::query()
            ->published()
            ->with('category')
            ->where('blog_category_id', $post->blog_category_id)
            ->whereKeyNot($post->getKey())
            ->orderByDesc('published_at')
            ->limit(3)
            ->get();

        return view('pages.blog-show', [
            'blogPost' => $post,
            'relatedPosts' => $relatedPosts,
        ]);
    }
}
