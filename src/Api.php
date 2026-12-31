<?php

namespace Laragento;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laragento\JsonApi\JsonApi;
use Laragento\Models\CustomerEntity;
use Laragento\Models\Quote;
use Laragento\Modules\Addresses;
use Laragento\Modules\Agreements;
use Laragento\Modules\Alerts;
use Laragento\Modules\Carts;
use Laragento\Modules\Categories;
use Laragento\Modules\Checkout;
use Laragento\Modules\Comparisons;
use Laragento\Modules\Currencies;
use Laragento\Modules\Customers;
use Laragento\Modules\Emails;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Newsletter;
use Laragento\Modules\Options;
use Laragento\Modules\Orders;
use Laragento\Modules\Payments;
use Laragento\Modules\Products;
use Laragento\Modules\Reviews;
use Laragento\Modules\Search;
use Laragento\Modules\Stores;
use Laragento\Modules\Tokens;
use Laragento\Modules\Urls;
use Laragento\Modules\Wishlists;
use Laragento\Payments\GatewayException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * JSON API of the shop for a Laravel project. One line in routes/api.php: Laragento\Api::routes();
 *
 * A customer is the header "Authorization: Bearer <token>" with a token from POST customer/token or from the REST of Magento,
 * see Modules\Tokens. With it the prices are of the group of the customer, and "mine" is the ID of the customer's cart.
 * The header "Store: de" chooses a store view, as in the API of Magento: the language, the settings and the addresses are its own.
 * The words in an address are the ones that Laravel projects use:
 *   ?include=gallery,related  adds parts, ?fields=name,price,gallery.image leaves only these fields
 *   ?filter[color]=49,50&filter[price]=20-50&sort=-price&page=2&per_page=24  a list of products
 * With "Accept: application/vnd.api+json" the same addresses answer in the standard JSON:API, see JsonApi\JsonApi.
 * The older ?with=gallery and ?color=49 do the same.
 *
 * Your own limits and caching are middleware of your project: Route::middleware('throttle:60,1')->group(...)
 */
class Api
{
    /** An ID in an address: ->where('id', Api::ID). What is longer is not in the database, and PostgreSQL does not even take it */
    public const ID = '\d{1,9}';

    /** @param string[] $payments ways to pay that are allowed although they are off in the admin panel, see Checkout::payments() */
    public static function routes(array $payments = []): void
    {
        Route::middleware(JsonApi::class)->group(fn () => self::all($payments));
    }

    private static function all(array $payments): void
    {
        // with ?include=all the product has all of its parts and the category its products: the whole page with one request
        Route::get('page/{path}', fn (Request $request, string $path) => self::json(self::page($request, $path)))
            ->where('path', '.*');
        // store views with their languages and currencies, and the rates of the currencies
        Route::get('stores', fn (Request $request) => self::show($request, array_values(Stores::make()->views())));
        Route::get('currencies', fn (Request $request) => self::show($request, Currencies::make()->allowed(self::store($request))));
        Route::get('categories', fn (Request $request) => self::show($request, Categories::make()->tree(self::store($request))));
        // ?include=products adds "products", with the same filters as categories/{id}/products
        Route::get('categories/{id}', fn (Request $request, int $id) => self::json(self::category($request, $id)))->where('id', self::ID);
        // ?filter[color]=49,50&filter[price]=20-50&sort=-price&page=2&per_page=24
        Route::get('categories/{id}/products', fn (Request $request, int $id) => self::json(
            Categories::make()->get($id, self::store($request)) ? self::safely(fn () => Categories::make()->products($id, ...self::alone($request))) : null
        ))->where('id', self::ID);
        // the filters without the products; ?filter[color]=49 is what the visitor has chosen already
        Route::get('categories/{id}/filters', function (Request $request, int $id) {
            ['filters' => $filters, 'group' => $group, 'store' => $store] = self::safely(fn () => self::alone($request));

            return self::show($request, Categories::make()->get($id, $store) ? self::safely(fn () => Categories::make()->filters($id, $filters, $group, $store)) : null);
        })->where('id', self::ID);
        // the same with ?q=black jacket
        Route::get('search', fn (Request $request) => self::json(
            self::safely(fn () => Search::make()->products(self::text($request, 'q'), ...self::alone($request)))
        ));
        self::products();
        self::carts();
        self::checkout($payments);
        self::customer();
    }

    /**
     * The description of the API: GET docs is a page of Swagger UI where every request can be tried, GET openapi.json is for programs.
     * Put it next to routes(): Laragento\Api::docs();
     */
    public static function docs(): void
    {
        // the addresses of the API are next to this one, whatever prefix they have; without the host, a proxy can have another one
        $here = fn (Request $request) => preg_replace('~/[^/]*$~', '', $request->getBaseUrl().$request->getPathInfo());
        Route::get('openapi.json', fn (Request $request) => response()->json(ApiDocs::document($here($request))));
        Route::get('docs', fn (Request $request) => response(ApiDocs::page($here($request).'/openapi.json')));
    }

    private static function products(): void
    {
        // ?skus=24-MB01,24-MB04: the products side by side, also for a guest
        Route::get('compare', fn (Request $request) => self::show($request, self::safely(fn () => Comparisons::make()->of(
            Products::make()->idsOf(array_slice(array_filter(explode(',', self::text($request, 'skus'))), 0, Comparisons::LIMIT)), self::group($request), self::store($request)
        ))));
        // ?include=gallery,related or ?include=all adds other parts
        Route::get('products/{id}', fn (Request $request, int $id) => self::json(self::product($request, $id)))->where('id', self::ID);
        Route::get('products/sku/{sku}', fn (Request $request, string $sku) => self::json(self::product($request, $sku)))->where('sku', '.+');
        foreach (['configurations', 'related', 'upsell', 'crosssell', 'grouped'] as $part) {
            Route::get("products/{id}/{$part}", fn (Request $request, int $id) => self::show($request,
                self::isShown($request, $id) ? Products::make()->$part($id, self::group($request), self::store($request)) : null
            ))->where('id', self::ID);
        }
        foreach (['swatches', 'gallery', 'attributes'] as $part) {
            Route::get("products/{id}/{$part}", fn (Request $request, int $id) => self::show($request,
                self::isShown($request, $id) ? Products::make()->$part($id, self::store($request)) : null
            ))
                ->where('id', self::ID);
        }
        Route::get('products/{id}/options', fn (Request $request, int $id) => self::show($request,
            self::isShown($request, $id) ? Options::make()->of($id, self::store($request)) : null
        ))->where('id', self::ID);
        Route::get('ratings', fn (Request $request) => self::show($request, Reviews::make()->ratings(self::store($request))));
        Route::get('products/{id}/reviews', fn (Request $request, int $id) => self::show($request,
            self::isShown($request, $id) ? Reviews::make()->list($id, $request->integer('page', 1), store: self::store($request)) : null
        ))->where('id', self::ID);
        // title, text, nickname, stars[Rating]=5; it is seen after an approval in the admin panel
        Route::post('products/{id}/reviews', fn (Request $request, int $id) => self::json(['id' => self::safely(fn () => Reviews::make()->add(
            $id, self::text($request, 'title'), self::text($request, 'text'), self::text($request, 'nickname'),
            (array) $request->input('stars', []), self::visitor($request), self::store($request)
        ))], 201))->where('id', self::ID)->middleware('throttle:10,1,api-review');
    }

    private static function carts(): void
    {
        Route::post('carts', fn (Request $request) => self::json(self::cart(Carts::make()->create(self::visitor($request), self::store($request))), 201));
        Route::get('carts/{cart}', fn (Request $request, string $cart) => self::show($request, self::cart(self::find($request, $cart))));
        // store=de and currency=EUR, one of them or both: the cart follows the visitor
        Route::put('carts/{cart}/store', fn (Request $request, string $cart) => self::json(self::cart(self::safely(function () use ($request, $cart) {
            $cart = self::find($request, $cart);

            return Carts::make()->moveTo($cart, self::view(self::text($request, 'store')) ?? (int) $cart->store_id, self::text($request, 'currency') ?: null);
        }))));
        // sku, qty, options[color]=Black for a variant, custom[Engraving]=Anna for customizable options
        Route::post('carts/{cart}/items', fn (Request $request, string $cart) => self::json(self::cart(self::safely(fn () => Carts::make()->add(
            self::find($request, $cart), self::text($request, 'sku'), (float) $request->input('qty', 1), (array) $request->input('options', []),
            (array) $request->input('custom', [])
        )))));
        // by the 'id' of a line: two lines can have the same SKU and different options
        Route::put('carts/{cart}/lines/{line}', fn (Request $request, string $cart, int $line) => self::json(self::cart(
            self::safely(fn () => Carts::make()->update(self::find($request, $cart), $line, (float) $request->input('qty', 1)))
        )))->where('line', self::ID);
        Route::delete('carts/{cart}/lines/{line}', fn (Request $request, string $cart, int $line) => self::json(self::cart(
            self::safely(fn () => Carts::make()->remove(self::find($request, $cart), $line))
        )))->where('line', self::ID);
        Route::put('carts/{cart}/items/{sku}', fn (Request $request, string $cart, string $sku) => self::json(self::cart(
            self::safely(fn () => Carts::make()->update(self::find($request, $cart), $sku, (float) $request->input('qty', 1)))
        )))->where('sku', '.*');
        Route::delete('carts/{cart}/items/{sku}', fn (Request $request, string $cart, string $sku) => self::json(self::cart(
            self::safely(fn () => Carts::make()->remove(self::find($request, $cart), $sku))
        )))->where('sku', '.*');
    }

    private static function checkout(array $payments): void
    {
        Route::get('countries', fn (Request $request) => self::show($request, Addresses::make()->countries(self::store($request))));
        Route::get('payments', fn (Request $request) => self::show($request, array_values(Checkout::make()->payments(
            self::store($request), $payments, self::text($request, 'currency') ?: null
        ))));
        // ?country_id=US&region_id=12&postcode=90001&method=flatrate_flatrate, everything can be left out
        Route::get('carts/{cart}/totals', fn (Request $request, string $cart) => self::show($request, self::safely(fn () => Checkout::make()->totals(
            self::find($request, $cart), array_filter([
                'country_id' => self::text($request, 'country_id'), 'region_id' => $request->integer('region_id'),
                'region' => self::text($request, 'region'), 'postcode' => self::text($request, 'postcode'),
            ]), self::text($request, 'method') ?: null, self::text($request, 'payment') ?: null
        ))));
        // code; an empty one takes the coupon off
        Route::put('carts/{cart}/coupon', fn (Request $request, string $cart) => self::json(self::cart(
            self::safely(fn () => Checkout::make()->coupon(self::find($request, $cart), self::text($request, 'code')))
        )));
        // email (of a visitor), address, billing when it is another one, method, payment, and total that the customer saw.
        // "details" are for a way to pay with "fields". For one online return_url and cancel_url are the pages of your frontend, and the answer
        // has payment_url: send the customer there, and ask GET carts/{cart}/payment when the customer is back.
        // With the header "Idempotency-Key: any-unique-text" a repeated request gives the same order and does not make a second one
        Route::post('carts/{cart}/order', function (Request $request, string $cart) use ($payments) {
            $key = self::keyOf($request);
            $repeated = fn () => Checkout::make()->repeated($key, $cart, $cart === 'mine' ? self::customerOf($request) : null);
            $payment = self::text($request, 'payment');
            [$back, $cancel] = [self::address($request, 'return_url'), self::address($request, 'cancel_url')];
            if (Payments::make()->isOnline($payment) && $back === null) {
                self::safely(fn () => throw new ModuleException('Give return_url: where the customer comes after the payment'));
            }
            $about = fn (string $number) => ['number' => $number] + (Payments::make()->isOnline($payment) ? ['payment_url' => self::open($number, $payment, $back, $cancel)] : []);
            $again = fn (string $number) => self::json($about($number))->header('Idempotency-Replayed', 'true');
            if ($number = $repeated()) {
                return $again($number);
            }
            $billing = $request->input('billing');
            $total = $request->input('total');
            try {
                $quote = self::find($request, $cart);
                self::safely(fn () => Agreements::make()->check((array) $request->input('agreements', []), (int) $quote->store_id));
                $number = self::safely(fn () => Checkout::make()->place(
                    $quote, $quote->customer_id ? $quote->customer_email : self::text($request, 'email'), (array) $request->input('address', []),
                    self::text($request, 'method') ?: null, $payment,
                    is_array($billing) ? $billing : null, is_numeric($total) ? (float) $total : null, $payments, $key, (array) $request->input('details', [])
                ));
            } catch (HttpException|HttpResponseException $e) {
                // the first of two requests at the same time has just finished
                return ($number = $repeated()) ? $again($number) : throw $e;
            }

            return self::json($about($number), 201);
        });
        // what a customer agrees to; the IDs of the required ones go to "agreements" of the order
        Route::get('agreements', fn (Request $request) => self::show($request, Agreements::make()->list(self::store($request))));
        // an order without an account: number, last_name, and proof, which is the e-mail or the postcode of the payer
        Route::post('orders/find', fn (Request $request) => self::json(Orders::make()->ofGuest(
            self::text($request, 'number'), self::text($request, 'last_name'), self::text($request, 'proof'), self::store($request), array_keys(Orders::DOCUMENTS)
        )))->middleware('throttle:10,1,api-order');
        // what is with the payment of the last order of this cart: paid, processing, open (it can still be paid) or canceled
        Route::get('carts/{cart}/payment', fn (Request $request, string $cart) => self::json(self::payment($request, $cart, Payments::make()->sync(...))));
        // the customer does not want to pay: the order is canceled and the cart is open again
        Route::delete('carts/{cart}/payment', fn (Request $request, string $cart) => self::json(self::payment($request, $cart, Payments::make()->cancel(...))));
        // the messages of Stripe, PayPal and others
        Route::post('payments/{code}/webhook', function (Request $request, string $code) {
            Payments::make()->isOnline($code) || abort(404);
            try {
                return response()->json(Payments::make()->notice($code, $request));
            } catch (GatewayException $e) {
                report($e);
                abort(response()->json(['message' => 'The message is not accepted'], 400));
            }
        })->name('laragento.payment');
        // our page for the card, for a provider without its own one: a page for the customer, not for a frontend
        Route::get('payments/{code}/page/{payment}', fn (string $code, string $payment) => self::pageOfPayment($code, $payment))->name('laragento.payment.page');
        Route::post('payments/{code}/page/{payment}', function (Request $request, string $code, string $payment) {
            try {
                $answer = Payments::make()->submit($code, $payment, ['ip' => $request->ip()] + $request->json()->all()) ?? abort(404);
            } catch (GatewayException $e) {
                report($e);
                $answer = ['message' => 'We do not know yet if the payment has come. Look here again in a minute.'];
            }

            preg_match('/^[a-z]{2}/', (string) $request->header('Accept-Language'), $language) && app()->setLocale($language[0]);

            return response()->json(isset($answer['message']) ? ['message' => __($answer['message'])] : $answer);
        });
    }

    private static function pageOfPayment(string $code, string $payment): mixed
    {
        try {
            $page = Payments::make()->page($code, $payment) ?? abort(404);
            if (isset($page['form'])) {
                app()->setLocale(substr($page['locale'], 0, 2));
                $page['form'] = $page['form']();
            }
        } catch (GatewayException $e) {
            report($e);
            abort(502);
        }
        if (isset($page['url'])) {
            return redirect()->away($page['url']);
        }
        ob_start();
        require __DIR__.'/Payments/page.php';

        // the address is a secret of the customer
        return response(ob_get_clean())->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer', 'X-Frame-Options' => 'DENY']);
    }

    /** The page of the provider for this order. When there is none now, the order is canceled and the cart is open again */
    private static function open(string $number, string $payment, string $back, ?string $cancel): ?string
    {
        try {
            return Payments::make()->start($number, $back, $cancel, route('laragento.payment', $payment));
        } catch (GatewayException $e) {
            report($e);
            try {
                Payments::make()->cancel($number, 'The payment could not be opened');
            } catch (GatewayException) {
                // Payments::expire() will do it later
            }
            abort(response()->json(['message' => 'The payment does not work now, try again or choose another way to pay'], 502));
        }
    }

    private static function payment(Request $request, string $cart, \Closure $question): array
    {
        $number = Checkout::make()->last($cart, $cart === 'mine' ? self::customerOf($request) : null) ?? abort(404);
        if ($cart !== 'mine' && Orders::make()->isOfCustomer($number)) {
            abort(404);
        }
        try {
            return ['number' => $number, 'state' => self::safely(fn () => $question($number))];
        } catch (GatewayException $e) {
            report($e);
            abort(response()->json(['message' => 'The provider of the payment does not answer now, ask again later'], 502));
        }
    }

    /** An address of a page, or null */
    private static function address(Request $request, string $field): ?string
    {
        $url = self::text($request, $field);
        if ($url !== '' && (! filter_var($url, FILTER_VALIDATE_URL) || ! preg_match('~^https?://~i', $url))) {
            self::safely(fn () => throw new ModuleException("{$field} must be a whole address: https://..."));
        }

        return $url ?: null;
    }

    private static function customer(): void
    {
        // email, password, and cart when the visitor has one: its products go to the cart of the customer
        Route::post('customer/token', function (Request $request) {
            $customer = Customers::make()->login(self::text($request, 'email'), self::text($request, 'password'), self::store($request));
            if (! $customer) {
                abort(response()->json(['message' => 'The e-mail or the password is wrong, or the account is blocked for some time'], 401));
            }

            return self::welcome($request, $customer);
        })->middleware('throttle:20,1,api-login');
        Route::post('customer', function (Request $request) {
            $customer = self::safely(fn () => Customers::make()->register(
                self::text($request, 'email'), self::text($request, 'password'), self::text($request, 'first_name'), self::text($request, 'last_name'), self::store($request)
            ));

            // "Require Emails Confirmation" of Magento: no token before the link of the letter is opened
            return Customers::make()->needsConfirmation($customer)
                ? self::json(['message' => 'Confirm the e-mail with the link of the letter, then log in', 'customer' => self::about($customer)], 202)
                : self::welcome($request, $customer, 201);
        })->middleware('throttle:20,1,api-register');
        Route::get('customer', fn (Request $request) => self::show($request, self::about(self::customerOf($request))));
        // on all devices
        Route::delete('customer/token', function (Request $request) {
            Tokens::make()->revoke(self::customerOf($request));

            return response()->noContent();
        });
        // first_name, last_name, email; a new e-mail needs the password too
        Route::put('customer', function (Request $request) {
            $customer = self::customerOf($request);
            $email = self::text($request, 'email') ?: $customer->email;
            if (strcasecmp($email, $customer->email) !== 0 && ! Customers::make()->hasPassword($customer, self::text($request, 'password'))) {
                abort(response()->json(['message' => 'A new e-mail needs the right password'], 422));
            }
            self::safely(fn () => Customers::make()->change($customer, self::text($request, 'first_name') ?: $customer->firstname,
                self::text($request, 'last_name') ?: $customer->lastname, $email));

            return self::json(self::about($customer));
        });
        Route::get('customer/compare', fn (Request $request) => self::show($request, Comparisons::make()->ofCustomer(self::customerOf($request), self::store($request))));
        Route::post('customer/compare', function (Request $request) {
            $customer = self::customerOf($request);
            self::safely(fn () => Comparisons::make()->add($customer, self::text($request, 'sku'), self::store($request)));

            return self::json(Comparisons::make()->ofCustomer($customer, self::store($request)), 201);
        });
        Route::delete('customer/compare', function (Request $request) {
            Comparisons::make()->clear(self::customerOf($request));

            return response()->noContent();
        });
        Route::delete('customer/compare/{sku}', function (Request $request, string $sku) {
            $customer = self::customerOf($request);
            self::safely(fn () => Comparisons::make()->remove($customer, $sku));

            return response()->noContent();
        })->where('sku', '.+');
        Route::get('customer/wishlist', fn (Request $request) => self::show($request, Wishlists::make()->items(self::customerOf($request), self::store($request))));
        Route::post('customer/wishlist', function (Request $request) {
            $customer = self::customerOf($request);
            self::safely(fn () => Wishlists::make()->add($customer, self::text($request, 'sku'), (float) $request->input('qty', 1), self::store($request)));

            return self::json(Wishlists::make()->items($customer, self::store($request)), 201);
        });
        // the code is for GET wishlists/{code}, which needs no token
        Route::post('customer/wishlist/share', fn (Request $request) => self::json(['code' => Wishlists::make()->share(self::customerOf($request))]));
        Route::delete('customer/wishlist/share', function (Request $request) {
            Wishlists::make()->unshare(self::customerOf($request));

            return response()->noContent();
        });
        Route::get('wishlists/{code}', fn (Request $request, string $code) => self::show($request, Wishlists::make()->shared($code, self::group($request), self::store($request))));
        Route::delete('customer/wishlist/{item}', function (Request $request, int $item) {
            Wishlists::make()->remove(self::customerOf($request), $item);

            return response()->noContent();
        })->where('item', self::ID);
        // "tell me when": type is stock or price
        Route::get('customer/alerts', fn (Request $request) => self::show($request, Alerts::make()->list(self::customerOf($request), self::store($request))));
        Route::post('customer/alerts', function (Request $request) {
            $customer = self::customerOf($request);
            self::safely(fn () => Alerts::make()->add($customer, self::text($request, 'sku'), self::text($request, 'type'), self::store($request)));

            return self::json(Alerts::make()->list($customer, self::store($request)), 201);
        });
        Route::delete('customer/alerts/{type}/{product}', function (Request $request, string $type, int $product) {
            Alerts::make()->remove(self::customerOf($request), $type, $product);

            return response()->noContent();
        })->whereIn('type', ['stock', 'price'])->where('product', self::ID);
        // the form "Contact us"
        Route::post('contact', function (Request $request) {
            self::safely(fn () => Emails::make()->sendContact(...array_map(fn ($field) => self::text($request, $field), ['name', 'email', 'text', 'phone']), store: self::store($request)));

            return response()->noContent();
        })->middleware('throttle:5,1,api-contact');
        // email of a visitor, or the token of a customer
        Route::post('newsletter', function (Request $request) {
            self::safely(fn () => Newsletter::make()->subscribe(self::visitor($request) ?? self::text($request, 'email'), self::store($request)));

            return response()->noContent();
        })->middleware('throttle:10,1,api-newsletter');
        Route::delete('newsletter', function (Request $request) {
            Newsletter::make()->unsubscribe(self::customerOf($request), self::store($request));

            return response()->noContent();
        });
        Route::post('customer/orders/{number}/reorder', function (Request $request, string $number) {
            $cart = Carts::make()->create($customer = self::customerOf($request), self::store($request));

            return self::json(['missed' => self::safely(fn () => Orders::make()->again($customer, $number, $cart)), 'cart' => self::cart($cart->refresh())]);
        });
        Route::get('customer/addresses', fn (Request $request) => self::show($request, Addresses::make()->list(self::customerOf($request))));
        // the fields of an address, and is_default=1 for the main one
        Route::match(['post', 'put'], 'customer/addresses/{id?}', function (Request $request, ?int $id = null) {
            $customer = self::customerOf($request);
            self::safely(fn () => Addresses::make()->save($customer, $request->all(), $id, $request->boolean('is_default')));

            return self::json(Addresses::make()->list($customer), $id === null ? 201 : 200);
        })->where('id', self::ID);
        Route::delete('customer/addresses/{id}', function (Request $request, int $id) {
            Addresses::make()->delete(self::customerOf($request), $id);

            return response()->noContent();
        })->where('id', self::ID);
        Route::get('customer/orders', fn (Request $request) => self::show($request,
            Orders::make()->ofCustomer(self::customerOf($request), $request->integer('page', 1))
        ));
        Route::get('customer/orders/{number}', fn (Request $request, string $number) => self::show($request,
            Orders::make()->get(self::customerOf($request), $number, array_keys(Orders::DOCUMENTS))
        ));
    }

    /** What is at the address, with its content: one request for the first view of a page */
    private static function page(Request $request, string $path): ?array
    {
        self::safely(fn () => self::fields($request)->check(['type', 'id', 'category', 'redirect', 'code', 'content']));
        $found = Urls::make()->find($path, self::store($request));
        if ($found === null || $found['redirect'] !== null) {
            return $found;
        }
        $content = match ($found['type']) {
            'product' => self::product($request, $found['id'], self::fields($request)->under('content')),
            'category' => self::category($request, $found['id'], self::fields($request)->under('content')),
            default => [],
        };

        // the fields of the content are chosen already
        return $content === null ? null : array_filter($found + ['content' => $content], fn ($key) => self::fields($request)->needs($key), ARRAY_FILTER_USE_KEY);
    }

    private static function product(Request $request, int|string $product, ?Fields $fields = null): ?array
    {
        $fields ??= self::fields($request);
        $with = self::with($request);

        return self::safely(fn () => Products::make()->get(
            $product, self::group($request), self::store($request), $with === ['all'] ? Products::PARTS : $with, $fields
        ));
    }

    private static function category(Request $request, int $id, ?Fields $fields = null): ?array
    {
        $fields ??= self::fields($request);
        $category = Categories::make()->get($id, self::store($request));
        $with = self::with($request);
        if ($unknown = array_diff($with, ['all', 'products'])) {
            return self::safely(fn () => throw new ModuleException('A category has no part "'.reset($unknown).'"'));
        }

        if ($category && ($with || ! $fields->isAll() && $fields->needs('products'))) {
            $category['products'] = self::safely(fn () => Categories::make()->products($id, ...['fields' => $fields->under('products')] + self::listing($request)));
            $fields = $fields->plus(...$with ? ['products'] : []);
        }

        return self::safely(fn () => $fields->pick($category));
    }

    /** @return string[] ?include=gallery,related */
    private static function with(Request $request): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', self::text($request, 'include') ?: self::text($request, 'with'))))));
    }

    /** A list has no parts to add; it is better to say so than to forget them */
    private static function alone(Request $request): array
    {
        if (self::with($request)) {
            throw new ModuleException('"include" is for one product or one category, not for a list');
        }

        return self::listing($request);
    }

    /** ?fields=name,price is for reading: something that was changed has the whole answer */
    private static function fields(Request $request): Fields
    {
        $fields = $request->isMethodSafe() ? $request->query('fields') : null;

        return Fields::of(is_string($fields) ? $fields : null);
    }

    private static function listing(Request $request): array
    {
        $filters = [];
        $wanted = $request->input('filter', []);
        if (! is_array($wanted)) {
            throw new ModuleException('A filter has the name of an attribute: filter[color]=49');
        }
        // color=49 without "filter" is a filter only for an attribute of the filters: utm_source and the like are not
        $short = array_intersect_key($request->except(['q', 'sort', 'page', 'per_page', 'filter', 'fields', 'include', 'with']), Categories::make()->filterable() + ['price' => 1]);
        foreach ($wanted + $short as $code => $value) {
            $filters[$code] = is_array($value) ? $value : explode($code === 'price' ? '-' : ',', (string) $value);
        }

        return [
            'filters' => $filters, 'sort' => self::text($request, 'sort') ?: 'position', 'page' => $request->integer('page', 1),
            'perPage' => $request->integer('per_page', 12), 'group' => self::group($request), 'store' => self::store($request),
            'fields' => self::fields($request),
        ];
    }

    /** Is the product in this store, for this customer? Only that: the parts of a product do not need the whole of it */
    private static function isShown(Request $request, int $id): bool
    {
        return (bool) Products::make()->cards([$id], self::group($request), self::store($request), 'id');
    }

    private static function keyOf(Request $request): ?string
    {
        $key = trim((string) $request->header('Idempotency-Key'));
        if (strlen($key) > 255) {
            self::safely(fn () => throw new ModuleException('The Idempotency-Key is too long, 255 letters are enough'));
        }

        return $key === '' ? null : $key;
    }

    /** The customer of the token; null without a token, and 401 with a wrong one */
    private static function visitor(Request $request): ?CustomerEntity
    {
        return $request->bearerToken() === null ? null : self::customerOf($request);
    }

    private static function customerOf(Request $request): CustomerEntity
    {
        return Tokens::make()->customer($request->bearerToken())
            ?? abort(response()->json(['message' => 'Log in first: the token is missing, old or wrong'], 401));
    }

    /** The store view of the header "Store: de"; null is the main one */
    private static function store(Request $request): ?int
    {
        return self::safely(fn () => self::view((string) $request->header('Store')));
    }

    private static function view(string $code): ?int
    {
        return $code === '' ? null : Stores::make()->views()[$code]['id'] ?? throw new ModuleException("There is no store \"{$code}\"");
    }

    private static function group(Request $request): int
    {
        return (int) (self::visitor($request)->group_id ?? 0);
    }

    private static function welcome(Request $request, CustomerEntity $customer, int $status = 200)
    {
        $cart = Carts::make()->find(self::text($request, 'cart'));
        if ($cart && ! $cart->customer_id) {
            Carts::make()->giveTo($cart, $customer);
        }

        return self::json(['token' => self::safely(fn () => Tokens::make()->issue($customer)), 'customer' => self::about($customer)], $status);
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
            return Carts::make()->create(self::customerOf($request), self::store($request));
        }
        $found = Carts::make()->find($cart);

        // the cart of a customer needs a login, as in the REST of Magento
        return $found && ! $found->customer_id ? $found : abort(404);
    }

    private static function cart(Quote $cart): array
    {
        return [
            'id' => $cart->customer_id ? 'mine' : Carts::make()->maskedId($cart), 'items' => Carts::make()->items($cart),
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

    /** An answer that the request makes smaller with ?fields= */
    private static function show(Request $request, mixed $data)
    {
        return self::json(self::safely(fn () => self::fields($request)->pick($data)));
    }

    private static function json(mixed $data, int $status = 200)
    {
        if ($data === null) {
            abort(404);
        }

        return response()->json($data, $status);
    }
}
