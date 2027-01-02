<?php

namespace App\Http\Controllers;

use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\BlogPostEngagement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class BlogController extends Controller
{
    public function index(Request $request): View
    {
        $category = null;

        // V89: ?category[]=x array where() te giye 500 dito.
        $categorySlug = $request->query('category');
        if (is_string($categorySlug) && $categorySlug !== '') {
            $category = BlogCategory::query()
                ->active()
                ->where('slug', $categorySlug)
                ->firstOrFail();
        }

        $categories = BlogCategory::query()
            ->active()
            ->ordered()
            ->whereHas('posts', fn (Builder $query): Builder => $query->published())
            ->withCount(['posts' => fn (Builder $query): Builder => $query->published()])
            ->get();

        $postQuery = $this->withLikeStatus(
            BlogPost::query()
                ->published()
                ->with('category')
                ->whereHas('category', fn (Builder $query): Builder => $query->active())
                ->when($category, fn (Builder $query): Builder => $query->where('blog_category_id', $category->id)),
            $this->visitorHash($request),
        );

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

    public function show(Request $request, string $slug): View
    {
        $post = $this->findPublishedPost($slug);
        $visitorHash = $this->visitorHash($request);
        $post->recordViewForVisitor($visitorHash);
        $likedByVisitor = $post->engagements()
            ->where('visitor_hash', $visitorHash)
            ->where('type', BlogPostEngagement::TYPE_LIKE)
            ->exists();

        $relatedPosts = $this->withLikeStatus(
            BlogPost::query()
                ->published()
                ->with('category')
                ->where('blog_category_id', $post->blog_category_id)
                ->whereKeyNot($post->getKey())
                ->orderByDesc('published_at')
                ->limit(3),
            $this->visitorHash($request),
        )->get();

        $previousPost = BlogPost::query()->published()
            ->where('published_at', '<', $post->published_at)
            ->orderByDesc('published_at')->first();
        $nextPost = BlogPost::query()->published()
            ->where('published_at', '>', $post->published_at)
            ->orderBy('published_at')->first();

        return view('pages.blog-show', [
            'blogPost' => $post,
            'likedByVisitor' => $likedByVisitor,
            'relatedPosts' => $relatedPosts,
            'previousPost' => $previousPost,
            'nextPost' => $nextPost,
        ]);
    }

    public function toggleLike(Request $request, string $slug): JsonResponse|RedirectResponse
    {
        $post = $this->findPublishedPost($slug);
        $liked = $post->toggleLikeForVisitor($this->visitorHash($request));

        if ($request->expectsJson()) {
            return response()->json([
                'liked' => $liked,
                'likes_count' => $post->likes_count,
            ]);
        }

        return to_route('blog.show', $post->slug);
    }

    public function recordShare(Request $request, string $slug): JsonResponse|RedirectResponse
    {
        $post = $this->findPublishedPost($slug);
        $post->recordShare();

        if ($request->expectsJson()) {
            return response()->json([
                'shares_count' => $post->shares_count,
            ]);
        }

        return to_route('blog.show', $post->slug);
    }

    private function findPublishedPost(string $slug): BlogPost
    {
        return BlogPost::query()
            ->published()
            ->with('category')
            ->whereHas('category', fn (Builder $query): Builder => $query->active())
            ->where('slug', $slug)
            ->firstOrFail();
    }

    private function visitorHash(Request $request): string
    {
        return hash_hmac('sha256', $request->session()->getId(), (string) config('app.key'));
    }

    private function withLikeStatus(Builder $query, string $visitorHash): Builder
    {
        return $query->withExists([
            'engagements as liked_by_visitor' => fn (Builder $query): Builder => $query
                ->where('visitor_hash', $visitorHash)
                ->where('type', BlogPostEngagement::TYPE_LIKE),
        ]);
    }
}
