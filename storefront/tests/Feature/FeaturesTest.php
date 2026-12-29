<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Laragento\Modules\Customers;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Enterprise;
use Tests\TestCase;

/** Every feature of STORE_ENTERPRISE works without the others, and what is off is not there */
class FeaturesTest extends TestCase
{
    use Enterprise;

    protected function features(): string
    {
        return $this->providedData()[0];
    }

    #[DataProvider('names')]
    public function test_a_feature_alone(string $feature, array $lists): void
    {
        Customers::make()->register('alone@example.com', 'Strong-pass-1', 'Anna', 'Bond');
        $this->post('/customer/login', ['email' => 'alone@example.com', 'password' => 'Strong-pass-1'])->assertSessionHasNoErrors();
        $this->add('24-MB01')->assertOk();
        foreach (['/', '/joust-duffle-bag.html', '/chaz-kangeroo-hoodie.html', '/gear/bags.html', '/checkout', '/customer/account', '/catalogsearch/result?q=bag'] as $page) {
            $this->get($page)->assertOk();
        }
        $this->admin();
        foreach (['gift-cards', 'balances', 'companies', 'baskets', 'customer-prices', 'customer-catalog', 'quote-requests', 'units'] as $list) {
            $this->get("/manage/{$list}")->assertStatus(in_array($list, $lists, true) ? 200 : 404);
        }
        $customer = DB::table('customer_entity')->where('email', 'alone@example.com')->value('entity_id');
        foreach (["customers/{$customer}", "products/{$this->id('24-MB01')}"] as $page) {
            $this->get("/manage/{$page}")->assertOk();
        }
    }

    public static function names(): array
    {
        return [
            ['', []],
            ['gift-cards', ['gift-cards']],
            ['store-credit', ['balances']],
            ['points', ['balances']],
            ['customer-prices', ['companies', 'baskets', 'customer-prices']],
            ['customer-catalog', ['companies', 'customer-catalog']],
            ['login-only', []],
            ['shopping-lists', []],
            ['quick-order', []],
            ['min-order', ['companies']],
            ['company-addresses', ['companies']],
            ['payment-terms', ['companies']],
            ['order-approval', ['companies']],
            ['quote-requests', ['companies', 'baskets', 'customer-prices', 'quote-requests']],
            ['matrix', []],
            ['po-number', []],
            ['delivery-date', []],
            ['company-methods', ['companies']],
            ['shared-lists', ['companies']],
            ['units', ['units']],
            ['b2b', ['companies', 'baskets', 'customer-prices', 'customer-catalog', 'quote-requests', 'units']],
        ];
    }
}
