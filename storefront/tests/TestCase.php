<?php

namespace Tests;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;

/** The pages of the store on the real database of a Magento shop with the sample products. Nothing stays there after a test. */
abstract class TestCase extends BaseTestCase
{
    use CustomOptions, DatabaseTransactions, SecondStoreView;

    protected const ADDRESS = [
        'firstname' => 'Anna', 'lastname' => 'Bond', 'street' => '1 Main St', 'city' => 'Calder', 'region_id' => 33,
        'postcode' => '49628-7978', 'country_id' => 'US', 'telephone' => '555-1234',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareShop();
    }

    protected function prepareShop(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        // no discounts of the demo store, one way of delivery and enough products
        DB::table('salesrule')->update(['is_active' => 0]);
        $this->setting('carriers/tablerate/active', 0);
        DB::table('cataloginventory_stock_item')->whereIn('product_id', [$this->id('24-MB01'), $this->id('24-MB04'), $this->id('MH01-M-Black')])
            ->update(['qty' => 10, 'is_in_stock' => 1]);
    }

    /** Every request is a new visit of the same browser: only the session is kept */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $this->app->forgetScopedInstances();
        foreach ($this->app['router']->getRoutes() as $route) {
            $route->flushController();
        }

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    protected function id(string $sku): int
    {
        return (int) DB::table('catalog_product_entity')->where('sku', $sku)->value('entity_id');
    }

    protected function setting(string $path, mixed $value): void
    {
        DB::table('core_config_data')->updateOrInsert(['scope' => 'default', 'scope_id' => 0, 'path' => $path], ['value' => $value]);
    }

    protected function add(string $sku, int $qty = 1, array $options = [])
    {
        return $this->postJson('/checkout/cart', ['product' => $this->id($sku), 'qty' => $qty, 'options' => $options]);
    }
}
