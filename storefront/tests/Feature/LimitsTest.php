<?php

namespace Tests\Feature;

use App\Pictures;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laragento\Modules\Customers;
use Laragento\Modules\Tokens;
use Tests\TestCase;

/** Limits of requests, and what a visitor must not be able to ask for without an end */
class LimitsTest extends TestCase
{
    public function test_every_limit_counts_for_itself(): void
    {
        $limits = collect(Route::getRoutes())->flatMap(fn ($route) => array_map(fn ($limit) => [$limit, $route->uri()], preg_grep('/^throttle:/', $route->gatherMiddleware())));
        $this->assertGreaterThan(15, $limits->count());
        foreach ($limits as [$limit, $address]) {
            // without a name Laravel counts all limits of one address together
            $this->assertCount(3, explode(',', $limit), "{$address}: {$limit}");
        }
        $names = $limits->reject(fn ($limit) => str_starts_with($limit[1], 'api'))->map(fn ($limit) => explode(',', $limit[0])[2]);
        $this->assertSame($names->count(), $names->unique()->count());
    }

    public function test_looking_at_products_does_not_close_the_forms(): void
    {
        $this->withMiddleware(ThrottleRequests::class);
        for ($i = 0; $i < 12; $i++) {
            $this->get('/stock/'.$this->id('24-MB01'))->assertOk();
        }
        // the limit of this form is 5 in a minute
        $this->post('/contact', ['name' => 'Anna', 'email' => 'anna@example.com', 'comment' => 'Hello'])->assertSessionHasNoErrors()->assertRedirect();
        for ($i = 0; $i < 5; $i++) {
            $answer = $this->post('/contact', ['name' => 'Anna', 'email' => 'anna@example.com', 'comment' => 'Hello']);
        }
        $answer->assertStatus(429);
        $this->get('/stock/'.$this->id('24-MB01'))->assertOk();
    }

    public function test_a_picture_has_one_name(): void
    {
        $pictures = app(Pictures::class);
        $this->assertSame('catalog/product/a/b/ab.jpg', $pictures->path('https://shop.example.com/media/catalog/product/a/b/ab.jpg'));
        foreach (['ab.jpg?1.jpg', 'ab.jpg%3F1.jpg', '../ab.jpg', 'ab.jpg#1.jpg'] as $name) {
            $this->assertNull($pictures->path("/media/catalog/product/a/b/{$name}"), $name);
        }
        $this->get('/img/480/catalog/product/a/b/ab.jpg%3F1.jpg.avif')->assertNotFound();
        // files of customers are not pictures of the store
        foreach (['customer/a.jpg', 'custom_options/quote/a.jpg', 'import/a.jpg'] as $path) {
            $this->assertNull($pictures->file($path));
        }
    }

    public function test_a_code_is_not_a_list(): void
    {
        $this->add('24-MB01')->assertOk();
        $this->postJson('/checkout/totals', ['method' => ['x'], 'payment' => ['y']])->assertOk();
    }

    public function test_a_page_that_cannot_be_shown_says_why(): void
    {
        $this->add('24-MB01')->assertOk();
        $this->setting('tax/calculation/algorithm', 'UNIT_BASE_CALCULATION');
        $this->from('/checkout')->get('/checkout')->assertStatus(422)->assertSee('Home');
        // in the cart the visitor can still take the products out
        $this->get('/checkout/cart')->assertOk()->assertSee('counted only by Magento')->assertSee('Update Shopping Cart');
    }

    /** Robots ask such things every day: the answer is that the question is wrong, not that the store is broken */
    public function test_a_wrong_question_is_not_a_broken_store(): void
    {
        foreach (['/catalogsearch/result?q[]=bag', '/search/suggest?q[]=bag', '/swatches?ids[]=1', '/catalogsearch/result?q=%FF'] as $url) {
            $this->get($url)->assertStatus(400);
        }
        foreach (['/stock/99999999999999999999', '/api/products/99999999999999999999', '/api/products/9999999999'] as $url) {
            $this->get($url)->assertNotFound();
        }
        $this->post('/customer/login', ['email' => ['a'], 'password' => 'b'])->assertStatus(400);
        $this->put('/checkout/coupon', ['code' => "\xFF"])->assertStatus(400);
        $this->get('/women/tops-women.html?color[a][b]=1')->assertOk();
        // the letters of an address are not spoiled on the way
        $this->get('/'.rawurlencode('сумка-€'))->assertNotFound();
    }

    /** More than the columns of Magento take: a word for the customer, and nothing is broken */
    public function test_what_does_not_fit_into_the_tables(): void
    {
        $customer = Customers::make()->register('limits@example.com', 'Strong-pass-1', 'Anna', 'Bond');
        $this->withToken(Tokens::make()->issue($customer));
        $long = str_repeat('Довге ім’я ', 30);
        $email = str_repeat('a', 60).'@'.str_repeat(str_repeat('b', 50).'.', 3).'com';
        $order = ['email' => $email, 'address' => self::ADDRESS, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo'];
        foreach ([
            ['PUT', '/api/customer', ['first_name' => $long]],
            ['POST', '/api/customer', ['email' => 'new@example.com', 'password' => 'Strong-pass-1', 'first_name' => $long, 'last_name' => 'Bond']],
            ['POST', '/api/customer/wishlist', ['sku' => '24-MB01', 'qty' => 1e20]],
            ['POST', '/api/carts/mine/items', ['sku' => '24-MB01', 'qty' => 1e20]],
            ['POST', '/api/carts/mine/items', ['sku' => 'MH01', 'options' => ['color' => ['Black'], 'size' => 'M']]],
            ['POST', '/api/customer/addresses', ['region_id' => '99999999999999999999'] + self::ADDRESS],
            ['POST', '/api/products/'.$this->id('24-MB01').'/reviews', ['title' => 'Good', 'text' => 'Good', 'nickname' => 'Anna', 'stars' => ['Rating' => 99999999999]]],
        ] as [$method, $url, $fields]) {
            $this->assertSame(422, $this->json($method, $url, $fields)->status(), "{$method} {$url}");
        }
        // a customer is subscribed with the own e-mail, a visitor writes one
        $this->flushHeaders()->postJson('/api/newsletter', ['email' => $email])->assertStatus(422);
        $cart = $this->postJson('/api/carts')->json('id');
        $this->postJson("/api/carts/{$cart}/items", ['sku' => '24-MB01'])->assertOk();
        $this->postJson("/api/carts/{$cart}/order", $order)->assertStatus(422);
    }

    /** Names, and a postcode that is not in English letters */
    public function test_long_and_foreign_words_are_in_an_order(): void
    {
        $name = str_repeat('Їжак', 50);
        $customer = Customers::make()->register('limits@example.com', 'Strong-pass-1', $name, $name);
        $this->withToken(Tokens::make()->issue($customer));
        $this->postJson('/api/carts/mine/items', ['sku' => '24-MB01'])->assertOk();
        $address = ['firstname' => $name, 'lastname' => $name, 'postcode' => 'індекс'] + self::ADDRESS;
        $this->postJson('/api/carts/mine/order', ['email' => 'limits@example.com', 'address' => $address, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo'])->assertSuccessful();
        $this->assertSame(mb_substr($name, 0, 128), DB::table('sales_order')->where('customer_id', $customer->entity_id)->value('customer_firstname'));
    }
}
