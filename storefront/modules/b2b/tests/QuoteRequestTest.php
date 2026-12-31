<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laragento\B2B\CustomerPrices;
use Laragento\Models\CustomerEntity;
use Laragento\Modules\Customers;
use Laragento\Modules\Prices;
use Tests\CustomOptions;
use Tests\Enterprise;
use Tests\TestCase;

/** A customer asks for a price, an admin offers one, and it is the price of the customer until some day */
class QuoteRequestTest extends TestCase
{
    use CustomOptions, Enterprise;

    private CustomerEntity $buyer;

    protected function features(): string
    {
        return 'quote-requests';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->buyer = Customers::make()->register('buyer@example.com', 'Strong-pass-1', 'Anna', 'Bond', 1);
        $this->post('/customer/login', ['email' => 'buyer@example.com', 'password' => 'Strong-pass-1'])->assertSessionHasNoErrors();
    }

    public function test_from_the_cart_to_the_offer(): void
    {
        $this->post('/customer/quotes', [])->assertSessionHasErrors();
        $this->add('24-MB01', 10)->assertOk();
        $this->add('MH01', 5, ['size' => 'M', 'color' => 'Black'])->assertOk();
        $this->get('/checkout/cart')->assertOk()->assertSee('Ask for a better price');
        $this->post('/customer/quotes', ['message' => 'We buy every month'])->assertSessionHasNoErrors();
        $id = DB::table('laragento_quote_request')->where('customer_id', $this->buyer->entity_id)->value('id');
        $this->get("/customer/quotes/{$id}")->assertOk()->assertSee('We buy every month')->assertSee('MH01-M-Black')->assertDontSee('All to the cart');
        $this->post("/customer/quotes/{$id}/cart")->assertNotFound();

        $this->admin();
        $this->getJson('/manage/quote-requests/data')->assertOk()->assertSee('buyer@example.com');
        $this->get("/manage/quote-requests/{$id}")->assertOk()->assertSee('We buy every month')->assertSee('$34.00');
        [$bag, $hoodie] = DB::table('laragento_quote_request_item')->where('request_id', $id)->orderBy('id')->pluck('id')->all();
        $until = now()->addDays(5)->toDateString();
        $this->post("/manage/quote-requests/{$id}/answer", ['prices' => [$bag => ''], 'until' => $until])->assertSessionHasErrors();
        $this->post("/manage/quote-requests/{$id}/answer", ['prices' => [$bag => 20, $hoodie => 41.5], 'until' => $until, 'answer' => 'Only for you'])->assertSessionHasNoErrors();
        $this->post("/manage/quote-requests/{$id}/reject")->assertSessionHasErrors();

        $this->app->forgetScopedInstances();
        $this->get('/customer/quotes')->assertOk()->assertSee('Answered');
        $this->get("/customer/quotes/{$id}")->assertSee('Only for you')->assertSee('$20.00')->assertSee('$41.50');
        DB::table('quote')->where('customer_id', $this->buyer->entity_id)->update(['is_active' => 0]);
        $this->app->forgetScopedInstances();
        $this->post("/customer/quotes/{$id}/cart")->assertSessionHasNoErrors()->assertRedirect('/checkout/cart');
        $this->get('/checkout/cart')->assertOk()->assertSee('$200.00')->assertSee('$207.50');
        $this->app->forgetScopedInstances();
        $this->assertSame([34.0, 20.0], [Prices::make()->final('24-MB01', qty: 9), Prices::make()->final('24-MB01', qty: 10)]);

        // the next day after the last one
        $this->travelTo(now()->addDays(7));
        $this->app->forgetScopedInstances();
        $this->assertSame(34.0, Prices::make()->final('24-MB01', qty: 10));
        $this->get("/customer/quotes/{$id}")->assertDontSee('All to the cart');
    }

    public function test_only_the_own_ones(): void
    {
        $this->add('24-MB01')->assertOk();
        $this->post('/customer/quotes', [])->assertSessionHasNoErrors();
        $id = DB::table('laragento_quote_request')->max('id');
        $this->post('/customer/logout');
        $this->get("/customer/quotes/{$id}")->assertRedirect('/customer/login');
        Customers::make()->register('other@example.com', 'Strong-pass-1', 'Olha', 'Bond', 1);
        $this->app->forgetScopedInstances();
        $this->post('/customer/login', ['email' => 'other@example.com', 'password' => 'Strong-pass-1']);
        $this->get("/customer/quotes/{$id}")->assertNotFound();
        $this->admin('Magento_Customer::manage');
        $this->post("/manage/quote-requests/{$id}/reject")->assertForbidden();
    }

    public function test_a_price_with_days_replaces_the_usual_one(): void
    {
        $prices = app(CustomerPrices::class);
        $today = $prices->today();
        // the days of the shop, not of the server: around midnight they are not the same
        $day = fn (int $days) => Carbon::parse($today)->addDays($days)->toDateString();
        $prices->save('customer', $this->buyer->entity_id, 'all', percent: 10);
        $prices->save('customer', $this->buyer->entity_id, 'all', percent: 20, from: $day(3), to: $day(5));
        $prices->save('customer', $this->buyer->entity_id, 'all', percent: 5, from: $day(4), to: $day(4));
        $price = function (int $days) {
            $this->travelTo(now()->addDays($days));
            $this->app->forgetScopedInstances();
            $price = Prices::make()->final('24-MB01');
            $this->travelBack();

            return round($price, 2);
        };
        // 10%, then 20% and not both, one day in it with 5%, and 10% again
        $this->assertSame([30.6, 27.2, 32.3, 27.2, 30.6], array_map($price, [0, 3, 4, 5, 7]));
        $this->assertSame(3, DB::table('laragento_price')->where('owner_id', $this->buyer->entity_id)->count());
        $this->assertNotEmpty($today);

        $this->admin();
        $this->get("/manage/customers/{$this->buyer->entity_id}")->assertOk()->assertSee($day(3))->assertSee('Always');
        $this->post('/manage/customer-prices', ['owner' => 'customer', 'owner_id' => $this->buyer->entity_id, 'scope' => 'all', 'kind' => 'percent', 'value' => 5, 'from' => $day(5), 'to' => $day(3)])->assertSessionHasErrors('to');
    }

    /** The engraving costs the same as before and is not paid twice */
    public function test_an_offer_for_a_product_with_an_option(): void
    {
        $option = $this->customOption('24-MB01', 'Engraving', price: 5);
        $this->postJson('/checkout/cart', ['product' => $this->id('24-MB01'), 'qty' => 2, 'custom' => [$option => 'Anna']])->assertOk();
        $this->post('/customer/quotes', [])->assertSessionHasNoErrors();
        $item = DB::table('laragento_quote_request_item')->orderByDesc('id')->first();
        $this->assertEquals(34, $item->usual, 'the price of the product, without the option');
    }
}
