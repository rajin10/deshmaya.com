<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Support\LikeSearch;
use App\Models\Product;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    public function index(Request $request): View
    {
        $category = $request->query('category');
        $searchQuery = $request->query('q');

        return $this->listing(
            is_string($category) ? $category : null,
            is_string($searchQuery) ? $searchQuery : null,
        );
    }

    public function category(Request $request, string $slug): View
    {
        // V139: product admin e parent category teo bosano
        // jay, kintu category page sudhu child niye 404 dito
        // — product page er category link dead chilo.
        $category = Category::query()
            ->active()
            ->where('slug', $slug)
            ->firstOrFail();
        $searchQuery = $request->query('q');

        return $this->listing($category->slug, is_string($searchQuery) ? $searchQuery : null);
    }

    private function listing(?string $requestedCategory, ?string $requestedSearch): View
    {
        // V89: lomba search cap; %/_ wildcard na, literal khujbe.
        $searchQuery = mb_substr(trim($requestedSearch ?? ''), 0, 100);
        $searchQuery = $searchQuery !== '' ? $searchQuery : null;

        $categories = Category::query()
            ->active()
            ->with('media')
            ->whereNotNull('parent_id')
            ->ordered()
            ->get();

        $selectedCategory = $requestedCategory;
        $categoryExists = $categories->contains('slug', $selectedCategory);
        // V139: pill list e sudhu child, kintu parent category
        // page o cholbe — na hole parent slug e sob product
        // dekhaito, filter chupchap hariye jeto.
        if (! $categoryExists && $selectedCategory !== null) {
            $categoryExists = Category::query()->active()
                ->where('slug', $selectedCategory)->exists();
        }

        if (! $categoryExists) {
            $selectedCategory = null;
        }

        $products = Product::query()
            ->active()
            ->with(['category', 'media'])
            ->when($selectedCategory, fn ($query) => $query->whereHas(
                'category',
                fn ($categoryQuery) => $categoryQuery->where('slug', $selectedCategory),
            ))
            ->when($searchQuery !== null, function ($query) use ($searchQuery): void {
                $query->where(function ($searchQueryBuilder) use ($searchQuery): void {
                    LikeSearch::apply($searchQueryBuilder, 'name', $searchQuery);
                    LikeSearch::apply($searchQueryBuilder, 'short_description', $searchQuery, 'or');
                    LikeSearch::apply($searchQueryBuilder, 'description', $searchQuery, 'or');
                });
            })
            ->ordered()
            ->get();

        return view('pages.products.index', compact('categories', 'products', 'selectedCategory', 'searchQuery'));
    }

    public function show(string $slug): View
    {
        $product = Product::query()
            ->active()
            ->with(['category.parent', 'media'])
            ->where('slug', $slug)
            ->firstOrFail();

        $relatedProducts = Product::query()
            ->active()
            ->with(['category', 'media'])
            ->where('id', '!=', $product->id)
            ->when($product->category_id, fn ($query) => $query->where('category_id', $product->category_id))
            ->ordered()
            ->limit(8)
            ->get();

        $currentMonth = now()->month;
        $demoSeasonMonths = range(1, 12);

        return view('pages.products.show', compact(
            'product',
            'relatedProducts',
            'currentMonth',
            'demoSeasonMonths',
        ));
    }
}
