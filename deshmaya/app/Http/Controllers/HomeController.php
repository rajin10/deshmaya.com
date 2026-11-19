<?php

namespace App\Http\Controllers;

use App\Models\Product;
use Illuminate\Contracts\View\View;

class HomeController extends Controller
{
    public function __invoke(): View
    {
        $carouselProducts = Product::query()
            ->active()
            ->with('media')
            ->ordered()
            ->limit(12)
            ->get();

        return view('pages.home', compact('carouselProducts'));
    }
}
