<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laragento\NovaPoshta\NovaPoshta;
use Tests\Enterprise;
use Tests\TestCase;

/** The delivery to a branch of Nova Poshta and cash on delivery. The API of Nova Poshta is played by the test */
class NovaPoshtaTest extends TestCase
{
    use Enterprise;

    private const CITY = 'db5c88f5-391c-11dd-90d9-001a92567626';

    private const BRANCH = '1ec09d88-e1c2-11e3-8c4a-0050568002cf';

    private const LOCKER = '2ec09d88-e1c2-11e3-8c4a-0050568002cf';

    private const CLOSED = '3ec09d88-e1c2-11e3-8c4a-0050568002cf';

    protected function features(): string
    {
        return 'nova-poshta,cash-on-delivery';
    }

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        // the test customer lives in the US
        config(['nova_poshta.countries' => ['US'], 'nova_poshta.price' => 0, 'nova_poshta.free_from' => 0, 'nova_poshta.rates' => '', 'nova_poshta.types' => ['branch', 'postomat'], 'nova_poshta.cod_deliveries' => []]);
        Http::preventStrayRequests();
        Http::fake([config('nova_poshta.url') => fn (Request $request) => Http::response(['success' => true, 'data' => $this->data($request->data())])]);
    }

    public function test_cities_and_branches_are_found_for_the_checkout(): void
    {
        $this->getJson('/nova-poshta/cities?q=%D0%9B%D1%8C%D0%B2')->assertOk()->assertExactJson([['ref' => self::CITY, 'name' => 'м. Львів, Львівська обл.']]);
        $this->getJson('/nova-poshta/cities?q=%D0%9B')->assertOk()->assertExactJson([]);
        $this->getJson('/nova-poshta/branches?city='.self::CITY)->assertOk()->assertExactJson([
            ['ref' => self::BRANCH, 'name' => 'Відділення №1: вул. Городоцька, 359', 'city' => 'Львів'],
            ['ref' => self::LOCKER, 'name' => 'Поштомат №5501: вул. Наукова, 7', 'city' => 'Львів'],
        ]);
        // without a city the whole country is searched, but only with something to look for
        $this->getJson('/nova-poshta/branches?city=nothing')->assertOk()->assertExactJson([]);
        $this->getJson('/nova-poshta/branches?q=5')->assertOk()->assertExactJson([]);
        $this->getJson('/nova-poshta/branches?q=%D0%9D%D0%B0%D1%83%D0%BA%D0%BE%D0%B2%D0%B0')->assertOk()->assertExactJson([['ref' => self::LOCKER, 'name' => 'Поштомат №5501: вул. Наукова, 7', 'city' => 'Львів']]);
        $this->getJson('/nova-poshta/branches?city='.self::CITY.'&q=359')->assertOk()->assertJsonCount(1)->assertJsonPath('0.ref', self::BRANCH);
        // asked once: the second time it is from the cache
        $this->getJson('/nova-poshta/cities?q=%D0%BB%D1%8C%D0%B2')->assertOk();
        Http::assertSentCount(4);

        config(['nova_poshta.types' => ['branch']]);
        Cache::flush();
        $this->getJson('/nova-poshta/branches?city='.self::CITY)->assertOk()->assertJsonCount(1)->assertJsonPath('0.ref', self::BRANCH);
    }

    public function test_an_order_goes_to_the_chosen_branch_and_is_paid_on_delivery(): void
    {
        $this->add('24-MB01')->assertOk();
        $this->get('/checkout')->assertOk()->assertSee('name="'.NovaPoshta::FIELD.'"', false)->assertSee('Cash On Delivery');
        $totals = $this->postJson('/checkout/totals', ['address' => self::ADDRESS, 'method' => NovaPoshta::CODE])->assertOk();
        $this->assertStringContainsString('By the tariffs of the carrier', json_encode($totals->json()));

        $this->order([])->assertStatus(422)->assertSee('Choose a city and a branch of Nova Poshta');
        $this->order([NovaPoshta::FIELD => self::CLOSED])->assertStatus(422);
        $this->order([NovaPoshta::FIELD => 'x'])->assertStatus(422);
        $this->order([NovaPoshta::FIELD => self::BRANCH])->assertOk();

        $order = DB::table('sales_order')->where('increment_id', session('order'))->first();
        $this->assertSame(NovaPoshta::CODE, $order->shipping_method);
        $this->assertSame('Nova Poshta: Львів, Відділення №1: вул. Городоцька, 359', $order->shipping_description);
        $this->assertEquals(0, $order->shipping_amount);
        $this->assertSame('cashondelivery', DB::table('sales_order_payment')->where('parent_id', $order->entity_id)->value('method'));
        $this->assertSame(['Nova Poshta: Львів, Відділення №1: вул. Городоцька, 359 (79000)'], DB::table('sales_order_status_history')
            ->where('parent_id', $order->entity_id)->where('comment', 'like', 'Nova Poshta%')->pluck('comment')->all());
    }

    public function test_the_shop_can_take_a_price_and_make_it_free_from_a_sum(): void
    {
        config(['nova_poshta.price' => 3.5]);
        $this->add('24-MB01')->assertOk();
        $this->order([NovaPoshta::FIELD => self::LOCKER])->assertOk();
        $this->assertEquals(3.5, DB::table('sales_order')->where('increment_id', session('order'))->value('shipping_amount'));

        config(['nova_poshta.free_from' => 10]);
        $this->add('24-MB01')->assertOk();
        $this->order([NovaPoshta::FIELD => self::LOCKER])->assertOk();
        $this->assertEquals(0, DB::table('sales_order')->where('increment_id', session('order'))->value('shipping_amount'));
    }

    public function test_the_price_can_be_a_table_by_the_sum_of_the_products(): void
    {
        // the bag is 34: 50 up to 30, 20 from 30, free from 100
        config(['nova_poshta.rates' => '100:0, 0:50, 30:20', 'nova_poshta.price' => 9]);
        $this->add('24-MB01')->assertOk();
        $this->order([NovaPoshta::FIELD => self::BRANCH])->assertOk();
        $this->assertEquals(20, DB::table('sales_order')->where('increment_id', session('order'))->value('shipping_amount'));

        $this->add('24-MB01', 3)->assertOk();
        $totals = $this->postJson('/checkout/totals', ['address' => self::ADDRESS, 'method' => NovaPoshta::CODE])->assertOk();
        $this->assertStringNotContainsString('By the tariffs of the carrier', json_encode($totals->json()));
        $this->order([NovaPoshta::FIELD => self::BRANCH])->assertOk();
        $this->assertEquals(0, DB::table('sales_order')->where('increment_id', session('order'))->value('shipping_amount'));
    }

    public function test_it_is_only_for_its_countries_and_other_deliveries_need_no_branch(): void
    {
        $this->add('24-MB01')->assertOk();
        $this->order(['method' => 'flatrate_flatrate'])->assertOk();

        config(['nova_poshta.countries' => ['UA']]);
        $this->add('24-MB01')->assertOk();
        $totals = $this->postJson('/checkout/totals', ['address' => self::ADDRESS, 'method' => 'flatrate_flatrate'])->assertOk();
        $this->assertStringNotContainsString(NovaPoshta::CODE, json_encode($totals->json()));
        $this->order([NovaPoshta::FIELD => self::BRANCH])->assertStatus(422);
    }

    public function test_cash_on_delivery_can_be_only_for_some_deliveries(): void
    {
        config(['nova_poshta.cod_deliveries' => [NovaPoshta::CODE]]);
        $this->add('24-MB01')->assertOk();
        $this->order(['method' => 'flatrate_flatrate'])->assertStatus(422)->assertSee('Cash on delivery is not for this way of delivery');
        $this->order(['method' => 'flatrate_flatrate', 'payment' => 'checkmo'])->assertOk();
    }

    public function test_a_silent_nova_poshta_is_said_to_the_customer(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([config('nova_poshta.url') => Http::response(['success' => false, 'errors' => ['To many requests']])]);
        $this->getJson('/nova-poshta/cities?q=%D0%9B%D1%8C%D0%B2%D1%96%D0%B2')->assertStatus(503)->assertSee('Nova Poshta does not answer now');
        $this->add('24-MB01')->assertOk();
        $this->order([NovaPoshta::FIELD => self::BRANCH])->assertStatus(422)->assertSee('Nova Poshta does not answer now');
        $this->assertNull(session('order'));
    }

    private function order(array $fields)
    {
        return $this->postJson('/checkout', $fields + ['email' => 'np@example.com', 'address' => self::ADDRESS, 'method' => NovaPoshta::CODE, 'payment' => 'cashondelivery', 'key' => uniqid()]);
    }

    /** What the API of Nova Poshta answers, in its own form */
    private function data(array $asked): array
    {
        $branches = [
            ['Ref' => self::BRANCH, 'Description' => 'Відділення №1: вул. Городоцька, 359', 'CityDescription' => 'Львів', 'PostalCodeUA' => '79000', 'CategoryOfWarehouse' => 'Branch', 'WarehouseStatus' => 'Working'],
            ['Ref' => self::LOCKER, 'Description' => 'Поштомат №5501: вул. Наукова, 7', 'CityDescription' => 'Львів', 'PostalCodeUA' => '79060', 'CategoryOfWarehouse' => 'Postomat', 'WarehouseStatus' => 'Working'],
            ['Ref' => self::CLOSED, 'Description' => 'Відділення №9', 'CityDescription' => 'Львів', 'PostalCodeUA' => '', 'CategoryOfWarehouse' => 'Branch', 'WarehouseStatus' => 'Closed'],
        ];
        $properties = $asked['methodProperties'];
        if ($asked['calledMethod'] === 'searchSettlements') {
            return [['TotalCount' => 2, 'Addresses' => [
                ['Present' => 'м. Львів, Львівська обл.', 'DeliveryCity' => self::CITY, 'Warehouses' => 300],
                ['Present' => 'с. Львівка, Одеська обл.', 'DeliveryCity' => '9ec09d88-e1c2-11e3-8c4a-0050568002cf', 'Warehouses' => 0],
            ]]];
        }

        return array_values(array_filter($branches, fn ($one) => isset($properties['Ref']) ? $one['Ref'] === $properties['Ref']
            : ($properties['CityRef'] ?? self::CITY) === self::CITY && str_contains(mb_strtolower($one['Description']), $properties['FindByString'] ?? '')));
    }
}
