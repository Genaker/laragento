<?php

namespace Laragento;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laragento\Models\CustomerEntity;
use Laragento\Models\Quote;
use Laragento\Modules\Addresses;
use Laragento\Modules\Carts;
use Laragento\Modules\Categories;
use Laragento\Modules\Checkout;
use Laragento\Modules\Currencies;
use Laragento\Modules\Customers;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Newsletter;
use Laragento\Modules\Orders;
use Laragento\Modules\Products;
use Laragento\Modules\Reviews;
use Laragento\Modules\Search;
use Laragento\Modules\Stores;
use Laragento\Modules\Tokens;
use Laragento\Modules\Urls;
use Laragento\Modules\Wishlists;

/**
 * JSON API of the shop for a Laravel project. One line in routes/api.php: Laragento\Api::routes();
 *
 * A customer is the header "Authorization: Bearer <token>" with a token from POST customer/token or from the REST of Magento,
 * see Modules\Tokens. With it the prices are of the group of the customer, and "mine" is the ID of the customer's cart.
 * The header "Store: de" chooses a store view, as in the API of Magento: the language, the settings and the addresses are its own.
 * Your own limits and caching are middleware of your project: Route::middleware('throttle:60,1')->group(...)
 */
class Api
{
    /** @param string[] $payments ways to pay that are allowed although they are off in the admin panel, see Checkout::payments() */
    public static function routes(array $payments = []): void
    {
        // with ?with=all the product has all of its parts and the category its products: the whole page with one request
        Route::get('page/{path}', fn (Request $request, string $path) => self::json(self::page($request, $path)))
            ->where('path', '.*');
        // store views with their languages and currencies, and the rates of the currencies
        Route::get('stores', fn () => self::json(array_values(Stores::views())));
        Route::get('currencies', fn (Request $request) => self::json(Currencies::allowed(self::store($request))));
        Route::get('categories', fn (Request $request) => self::json(Categories::tree(self::store($request))));
        // ?with=products adds "products", with the same filters as categories/{id}/products
        Route::get('categories/{id}', fn (Request $request, int $id) => self::json(self::category($request, $id)))->whereNumber('id');
        // ?color=49,50&price=20-50&sort=-price&page=2&per_page=24
        Route::get('categories/{id}/products', fn (Request $request, int $id) => self::json(
            Categories::get($id, self::store($request)) ? self::safely(fn () => Categories::products($id, ...self::listing($request))) : null
        ))->whereNumber('id');
        // the filters without the products; ?color=49 is what the visitor has chosen already
        Route::get('categories/{id}/filters', function (Request $request, int $id) {
            ['filters' => $filters, 'group' => $group, 'store' => $store] = self::listing($request);

            return self::json(Categories::get($id, $store) ? self::safely(fn () => Categories::filters($id, $filters, $group, $store)) : null);
        })->whereNumber('id');
        // the same with ?q=black jacket
        Route::get('search', fn (Request $request) => self::json(
            self::safely(fn () => Search::products(self::text($request, 'q'), ...self::listing($request)))
        ));
        self::products();
        self::carts();
        self::checkout($payments);
        self::customer();
    }

    private static function products(): void
    {
        // ?with=gallery,related or ?with=all adds other parts
        Route::get('products/{id}', fn (Request $request, int $id) => self::json(self::product($request, $id)))->whereNumber('id');
        Route::get('products/sku/{sku}', fn (Request $request, string $sku) => self::json(self::product($request, $sku)))->where('sku', '.+');
        foreach (['configurations', 'related', 'upsell', 'crosssell', 'grouped'] as $part) {
            Route::get("products/{id}/{$part}", fn (Request $request, int $id) => self::json(
                Products::get($id) ? Products::$part($id, self::group($request), self::store($request)) : null
            ))->whereNumber('id');
        }
        foreach (['swatches', 'gallery', 'attributes'] as $part) {
            Route::get("products/{id}/{$part}", fn (Request $request, int $id) => self::json(
                Products::get($id) ? Products::$part($id, self::store($request)) : null
            ))
                ->whereNumber('id');
        }
        Route::get('ratings', fn (Request $request) => self::json(Reviews::ratings(self::store($request))));
        Route::get('products/{id}/reviews', fn (Request $request, int $id) => self::json(
            Products::get($id) ? Reviews::list($id, $request->integer('page', 1), store: self::store($request)) : null
        ))->whereNumber('id');
        // title, text, nickname, stars[Rating]=5; it is seen after an approval in the admin panel
        Route::post('products/{id}/reviews', fn (Request $request, int $id) => self::json(['id' => self::safely(fn () => Reviews::add(
            $id, self::text($request, 'title'), self::text($request, 'text'), self::text($request, 'nickname'),
            (array) $request->input('stars', []), self::visitor($request), self::store($request)
        ))], 201))->whereNumber('id');
    }

    private static function carts(): void
    {
        Route::post('carts', fn (Request $request) => self::json(self::cart(Carts::create(self::visitor($request), self::store($request))), 201));
        Route::get('carts/{cart}', fn (Request $request, string $cart) => self::json(self::cart(self::find($request, $cart))));
        // store=de and currency=EUR, one of them or both: the cart follows the visitor
        Route::put('carts/{cart}/store', fn (Request $request, string $cart) => self::json(self::cart(self::safely(function () use ($request, $cart) {
            $cart = self::find($request, $cart);

            return Carts::moveTo($cart, self::view(self::text($request, 'store')) ?? (int) $cart->store_id, self::text($request, 'currency') ?: null);
        }))));
        // sku, qty, options[color]=Black
        Route::post('carts/{cart}/items', fn (Request $request, string $cart) => self::json(self::cart(self::safely(fn () => Carts::add(
            self::find($request, $cart), self::text($request, 'sku'), (float) $request->input('qty', 1), (array) $request->input('options', [])
        )))));
        Route::put('carts/{cart}/items/{sku}', fn (Request $request, string $cart, string $sku) => self::json(self::cart(
            self::safely(fn () => Carts::update(self::find($request, $cart), $sku, (float) $request->input('qty', 1)))
        )))->where('sku', '.*');
        Route::delete('carts/{cart}/items/{sku}', fn (Request $request, string $cart, string $sku) => self::json(self::cart(
            self::safely(fn () => Carts::remove(self::find($request, $cart), $sku))
        )))->where('sku', '.*');
    }

    private static function checkout(array $payments): void
    {
        Route::get('countries', fn (Request $request) => self::json(Addresses::countries(self::store($request))));
        Route::get('payments', fn (Request $request) => self::json(array_values(Checkout::payments(self::store($request), $payments))));
        // ?country_id=US&region_id=12&postcode=90001&method=flatrate_flatrate, everything can be left out
        Route::get('carts/{cart}/totals', fn (Request $request, string $cart) => self::json(self::safely(fn () => Checkout::totals(
            self::find($request, $cart), array_filter([
                'country_id' => self::text($request, 'country_id'), 'region_id' => $request->integer('region_id'),
                'region' => self::text($request, 'region'), 'postcode' => self::text($request, 'postcode'),
            ]), self::text($request, 'method') ?: null, self::text($request, 'payment') ?: null
        ))));
        // code; an empty one takes the coupon off
        Route::put('carts/{cart}/coupon', fn (Request $request, string $cart) => self::json(self::cart(
            self::safely(fn () => Checkout::coupon(self::find($request, $cart), self::text($request, 'code')))
        )));
        // email (of a visitor), address, billing when it is another one, method, payment, and total that the customer saw
        Route::post('carts/{cart}/order', function (Request $request, string $cart) use ($payments) {
            $cart = self::find($request, $cart);
            $billing = $request->input('billing');
            $total = $request->input('total');

            return self::json(['number' => self::safely(fn () => Checkout::place(
                $cart, $cart->customer_id ? $cart->customer_email : self::text($request, 'email'), (array) $request->input('address', []),
                self::text($request, 'method') ?: null, self::text($request, 'payment'),
                is_array($billing) ? $billing : null, is_numeric($total) ? (float) $total : null, $payments
            ))], 201);
        });
    }

    private static function customer(): void
    {
        // email, password, and cart when the visitor has one: its products go to the cart of the customer
        Route::post('customer/token', function (Request $request) {
            $customer = Customers::login(self::text($request, 'email'), self::text($request, 'password'), self::store($request));
            if (! $customer) {
                abort(response()->json(['message' => 'The e-mail or the password is wrong, or the account is blocked for some time'], 401));
            }

            return self::welcome($request, $customer);
        });
        Route::post('customer', fn (Request $request) => self::welcome($request, self::safely(fn () => Customers::register(
            self::text($request, 'email'), self::text($request, 'password'), self::text($request, 'first_name'), self::text($request, 'last_name'), self::store($request)
        )), 201));
        Route::get('customer', fn (Request $request) => self::json(self::about(self::customerOf($request))));
        // on all devices
        Route::delete('customer/token', function (Request $request) {
            Tokens::revoke(self::customerOf($request));

            return response()->noContent();
        });
        // first_name, last_name, email; a new e-mail needs the password too
        Route::put('customer', function (Request $request) {
            $customer = self::customerOf($request);
            $email = self::text($request, 'email') ?: $customer->email;
            if (strcasecmp($email, $customer->email) !== 0 && ! Customers::login($customer->email, self::text($request, 'password'), (int) $customer->store_id)) {
                abort(response()->json(['message' => 'A new e-mail needs the right password'], 422));
            }
            self::safely(fn () => Customers::change($customer, self::text($request, 'first_name') ?: $customer->firstname,
                self::text($request, 'last_name') ?: $customer->lastname, $email));

            return self::json(self::about($customer));
        });
        Route::get('customer/wishlist', fn (Request $request) => self::json(Wishlists::items(self::customerOf($request), self::store($request))));
        Route::post('customer/wishlist', function (Request $request) {
            $customer = self::customerOf($request);
            self::safely(fn () => Wishlists::add($customer, self::text($request, 'sku'), (float) $request->input('qty', 1), self::store($request)));

            return self::json(Wishlists::items($customer, self::store($request)), 201);
        });
        Route::delete('customer/wishlist/{item}', function (Request $request, int $item) {
            Wishlists::remove(self::customerOf($request), $item);

            return response()->noContent();
        })->whereNumber('item');
        // email of a visitor, or the token of a customer
        Route::post('newsletter', function (Request $request) {
            self::safely(fn () => Newsletter::subscribe(self::visitor($request) ?? self::text($request, 'email'), self::store($request)));

            return response()->noContent();
        });
        Route::delete('newsletter', function (Request $request) {
            Newsletter::unsubscribe(self::customerOf($request), self::store($request));

            return response()->noContent();
        });
        Route::post('customer/orders/{number}/reorder', function (Request $request, string $number) {
            $cart = Carts::create($customer = self::customerOf($request), self::store($request));

            return self::json(['missed' => self::safely(fn () => Orders::again($customer, $number, $cart)), 'cart' => self::cart($cart->refresh())]);
        });
        Route::get('customer/addresses', fn (Request $request) => self::json(Addresses::list(self::customerOf($request))));
        // the fields of an address, and is_default=1 for the main one
        Route::match(['post', 'put'], 'customer/addresses/{id?}', function (Request $request, ?int $id = null) {
            $customer = self::customerOf($request);
            self::safely(fn () => Addresses::save($customer, $request->all(), $id, $request->boolean('is_default')));

            return self::json(Addresses::list($customer), $id === null ? 201 : 200);
        })->whereNumber('id');
        Route::delete('customer/addresses/{id}', function (Request $request, int $id) {
            Addresses::delete(self::customerOf($request), $id);

            return response()->noContent();
        })->whereNumber('id');
        Route::get('customer/orders', fn (Request $request) => self::json(
            Orders::ofCustomer(self::customerOf($request), $request->integer('page', 1))
        ));
        Route::get('customer/orders/{number}', fn (Request $request, string $number) => self::json(
            Orders::get(self::customerOf($request), $number)
        ));
    }

    /** What is at the address, with its content: one request for the first view of a page */
    private static function page(Request $request, string $path): ?array
    {
        $found = Urls::find($path, self::store($request));
        if ($found === null || $found['redirect'] !== null) {
            return $found;
        }
        $content = match ($found['type']) {
            'product' => self::product($request, $found['id']),
            'category' => self::category($request, $found['id']),
            default => [],
        };

        return $content === null ? null : $found + ['content' => $content];
    }

    private static function product(Request $request, int|string $product): ?array
    {
        $with = self::with($request);

        return self::safely(fn () => Products::get(
            $product, self::group($request), self::store($request), $with === ['all'] ? Products::PARTS : $with
        ));
    }

    private static function category(Request $request, int $id): ?array
    {
        $category = Categories::get($id, self::store($request));
        $with = self::with($request);
        if ($unknown = array_diff($with, ['all', 'products'])) {
            return self::safely(fn () => throw new ModuleException('A category has no part "'.reset($unknown).'"'));
        }

        return $category && $with
            ? $category + ['products' => self::safely(fn () => Categories::products($id, ...self::listing($request)))]
            : $category;
    }

    /** @return string[] ?with=gallery,related */
    private static function with(Request $request): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', self::text($request, 'with'))))));
    }

    private static function listing(Request $request): array
    {
        $filters = [];
        foreach ($request->except(['q', 'sort', 'page', 'per_page', 'with']) as $code => $value) {
            $filters[$code] = is_array($value) ? $value : explode($code === 'price' ? '-' : ',', (string) $value);
        }

        return [
            'filters' => $filters, 'sort' => self::text($request, 'sort') ?: 'position', 'page' => $request->integer('page', 1),
            'perPage' => $request->integer('per_page', 12), 'group' => self::group($request), 'store' => self::store($request),
        ];
    }

    /** The customer of the token; null without a token, and 401 with a wrong one */
    private static function visitor(Request $request): ?CustomerEntity
    {
        return $request->bearerToken() === null ? null : self::customerOf($request);
    }

    private static function customerOf(Request $request): CustomerEntity
    {
        return Tokens::customer($request->bearerToken())
            ?? abort(response()->json(['message' => 'Log in first: the token is missing, old or wrong'], 401));
    }

    /** The store view of the header "Store: de"; null is the main one */
    private static function store(Request $request): ?int
    {
        return self::safely(fn () => self::view((string) $request->header('Store')));
    }

    private static function view(string $code): ?int
    {
        return $code === '' ? null : Stores::views()[$code]['id'] ?? throw new ModuleException("There is no store \"{$code}\"");
    }

    private static function group(Request $request): int
    {
        return (int) (self::visitor($request)->group_id ?? 0);
    }

    private static function welcome(Request $request, CustomerEntity $customer, int $status = 200)
    {
        $cart = Carts::find(self::text($request, 'cart'));
        if ($cart && ! $cart->customer_id) {
            Carts::giveTo($cart, $customer);
        }

        return self::json(['token' => self::safely(fn () => Tokens::issue($customer)), 'customer' => self::about($customer)], $status);
    }

    private static function about(CustomerEntity $customer): array
    {
        return [
            'id' => (int) $customer->entity_id, 'email' => $customer->email, 'group' => (int) $customer->group_id,
            'first_name' => $customer->firstname, 'last_name' => $customer->lastname,
        ];
    }

    private static function find(Request $request, string $cart): Quote
    {
        if ($cart === 'mine') {
            return Carts::create(self::customerOf($request), self::store($request));
        }
        $found = Carts::find($cart);

        // the cart of a customer needs a login, as in the REST of Magento
        return $found && ! $found->customer_id ? $found : abort(404);
    }

    private static function cart(Quote $cart): array
    {
        return [
            'id' => $cart->customer_id ? 'mine' : Carts::maskedId($cart), 'items' => Carts::items($cart),
            'qty' => $cart->items_qty, 'subtotal' => $cart->subtotal, 'currency' => $cart->quote_currency_code,
        ];
    }

    private static function text(Request $request, string $field): string
    {
        $value = $request->input($field);

        return is_scalar($value) ? (string) $value : '';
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
