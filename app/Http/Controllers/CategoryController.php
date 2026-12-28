<?php

namespace App\Http\Controllers;

use App\Support\Catalog;
use App\Support\EavFlattener;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Laragento\Models\CatalogCategoryEntity;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class CategoryController extends Controller
{
    private const LIST_ATTRIBUTES = ['name', 'is_active'];

    private const PRODUCT_GRID_ATTRIBUTES = ['name', 'price'];

    public function show(Request $request, int $id): View
    {
        $category = CatalogCategoryEntity::find($id);
        if ($category === null) {
            throw new NotFoundHttpException("Category {$id} not found");
        }

        $attrs = EavFlattener::flattenCategory($id, self::LIST_ATTRIBUTES);
        if (! ($attrs['is_active'] ?? false)) {
            throw new NotFoundHttpException("Category {$id} is switched off");
        }

        $perPage = 12;
        $totalProducts = Catalog::productsOfCategory($id)->count();
        $totalPages = max(1, (int) ceil($totalProducts / $perPage));
        $page = min($totalPages, max(1, (int) $request->query('page', 1)));

        // A real DB-level LIMIT/OFFSET, not "pull every product_id in the
        // category into memory and slice it in PHP" -- category_id=2 in a
        // stock Magento sample-data install already has 1000+ products, and
        // that number only grows for a real catalog.
        $pageIds = Catalog::productsOfCategory($id)
            ->orderBy('position')
            // many products have the same position; without this one could be on two pages and another on none
            ->orderBy('product_id')
            ->skip(($page - 1) * $perPage)
            ->take($perPage)
            ->pluck('product_id');

        // One query per EAV value table for every product on this page,
        // not one query per table *per product* -- flattenProduct() in a
        // loop here would be an N+1 query bug for a 12-product grid.
        $attrsByProduct = EavFlattener::flattenProducts($pageIds->all(), self::PRODUCT_GRID_ATTRIBUTES);

        $prices = Catalog::prices($pageIds->all());

        $products = $pageIds->map(function (int $productId) use ($attrsByProduct, $prices) {
            $productAttrs = $attrsByProduct[$productId] ?? [];

            return [
                'entity_id' => $productId,
                'name' => $productAttrs['name'] ?? "Product {$productId}",
                'price' => $prices[$productId] ?? $productAttrs['price'] ?? null,
            ];
        });

        return view('category', [
            'categoryId' => $id,
            'categoryName' => $attrs['name'] ?? "Category {$id}",
            'products' => $products,
            'page' => $page,
            'perPage' => $perPage,
            'totalProducts' => $totalProducts,
            'totalPages' => $totalPages,
        ]);
    }
}
