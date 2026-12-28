<?php

namespace Laragento;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laragento\Models\Quote;
use Laragento\Modules\Carts;
use Laragento\Modules\Categories;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Products;
use Laragento\Modules\Urls;

/**
 * JSON API of the shop for a Laravel project. One line in routes/api.php: Laragento\Api::routes();
 *
 * It is what every visitor sees: the prices are of visitors who are not logged in, and only their carts are open here.
 * Login, your own limits and caching are middleware of your project: Route::middleware('throttle:60,1')->group(...)
 */
class Api
{
    public static function routes(): void
    {
        Route::get('page/{path}', fn (string $path) => self::json(self::page($path)))->where('path', '.*');
        Route::get('categories', fn () => self::json(Categories::tree()));
        Route::get('categories/{id}', fn (int $id) => self::json(Categories::get($id)))->whereNumber('id');
        // ?color=49,50&price=20-50&sort=-price&page=2&per_page=24
        Route::get('categories/{id}/products', fn (Request $request, int $id) => self::json(
            Categories::get($id) ? self::safely(fn () => self::products($request, $id)) : null
        ))->whereNumber('id');
        Route::get('products/{id}', fn (int $id) => self::json(Products::get($id)))->whereNumber('id');
        foreach (['configurations', 'swatches', 'gallery', 'related', 'upsell', 'crosssell', 'grouped', 'attributes'] as $part) {
            Route::get("products/{id}/{$part}", fn (int $id) => self::json(
                Products::get($id) ? Products::$part($id) : null
            ))->whereNumber('id');
        }

        Route::post('carts', fn () => self::json(self::cart(Carts::create()), 201));
        Route::get('carts/{cart}', fn (string $cart) => self::json(self::cart(self::find($cart))));
        Route::post('carts/{cart}/items', fn (Request $request, string $cart) => self::json(self::cart(self::safely(fn () => Carts::add(
            self::find($cart), (string) $request->input('sku'), (float) $request->input('qty', 1), (array) $request->input('options', [])
        )))));
        Route::put('carts/{cart}/items/{sku}', fn (Request $request, string $cart, string $sku) => self::json(self::cart(
            self::safely(fn () => Carts::update(self::find($cart), $sku, (float) $request->input('qty')))
        )))->where('sku', '.*');
        Route::delete('carts/{cart}/items/{sku}', fn (string $cart, string $sku) => self::json(self::cart(
            self::safely(fn () => Carts::remove(self::find($cart), $sku))
        )))->where('sku', '.*');
    }

    /** What is at the address, with its content: one request for the first view of a page */
    private static function page(string $path): ?array
    {
        $found = Urls::find($path);
        if ($found === null || $found['redirect'] !== null) {
            return $found;
        }
        $content = match ($found['type']) {
            'product' => Products::get($found['id']),
            'category' => Categories::get($found['id']),
            default => [],
        };

        return $content === null ? null : $found + ['content' => $content];
    }

    private static function products(Request $request, int $id): array
    {
        $filters = [];
        foreach ($request->except(['sort', 'page', 'per_page']) as $code => $value) {
            $filters[$code] = is_array($value) ? $value : explode($code === 'price' ? '-' : ',', (string) $value);
        }

        return Categories::products(
            $id, $filters, (string) $request->input('sort', 'position'), (int) $request->input('page', 1), (int) $request->input('per_page', 12)
        );
    }

    private static function find(string $maskedId): Quote
    {
        $cart = Carts::find($maskedId);

        // the cart of a customer needs a login, as in the REST of Magento
        return $cart && ! $cart->customer_id ? $cart : abort(404);
    }

    private static function cart(Quote $cart): array
    {
        return [
            'id' => Carts::maskedId($cart), 'items' => Carts::items($cart), 'qty' => $cart->items_qty, 'subtotal' => $cart->subtotal,
        ];
    }

    /** What a visitor asked for is not possible: 422 with the reason */
    private static function safely(\Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (ModuleException $e) {
            abort(response()->json(['message' => $e->getMessage()], 422));
        }
    }

    private static function json(mixed $data, int $status = 200)
    {
        return $data === null ? abort(404) : response()->json($data, $status);
    }
}
