<?php

namespace App\Http\Controllers;

use App\Support\Catalog;
use Illuminate\Contracts\View\View;
use Laragento\Models\CatalogCategoryEntity;
use Laragento\Models\CatalogProductEntity;

class HomeController extends Controller
{
    public function index(): View
    {
        $productCount = CatalogProductEntity::count();
        $categoryCount = CatalogCategoryEntity::count();

        return view('home', [
            'productCount' => $productCount,
            'categoryCount' => $categoryCount,
            'featuredCategoryId' => Catalog::largestCategoryId(),
        ]);
    }
}
