<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Laragento\B2B\Companies;
use Laragento\Models\CustomerEntity;
use Laragento\Modules\Customers;
use Tests\Enterprise;
use Tests\TestCase;

/** The owner shows a shopping list to the company; the others look and buy, and change nothing */
class SharedListTest extends TestCase
{
    use Enterprise;

    protected function features(): string
    {
        return 'shared-lists';
    }

    public function test_the_company_sees_a_shared_list(): void
    {
        [$anna, $john, $eve] = array_map(fn ($name) => Customers::make()->register(strtolower($name).'@example.com', 'Strong-pass-1', $name, 'Bond', 1), ['Anna', 'John', 'Eve']);
        $company = app(Companies::class)->create('ACME');
        app(Companies::class)->assign($anna->entity_id, $company);
        app(Companies::class)->assign($john->entity_id, $company);
        app(Companies::class)->assign($eve->entity_id, app(Companies::class)->create('Globex'));

        $this->enter($anna);
        $this->from('/joust-duffle-bag.html')->post('/customer/lists/add', ['product' => $this->id('24-MB01'), 'qty' => 2]);
        $list = (int) DB::table('laragento_shopping_list')->where('customer_id', $anna->entity_id)->value('id');
        $url = "/customer/lists/{$list}";
        $this->enter($john);
        $this->get($url)->assertNotFound();
        $this->get('/customer/lists')->assertOk()->assertDontSee('Lists of colleagues');

        $this->enter($anna);
        $this->get($url)->assertOk()->assertSee('My company sees this list');
        $this->put($url, ['name' => 'Office', 'is_shared' => 1])->assertSessionHasNoErrors();
        $item = DB::table('laragento_shopping_list_item')->where('list_id', $list)->value('id');
        $this->put($url, ['items' => [$item => 3]]);
        $this->assertTrue((bool) DB::table('laragento_shopping_list')->where('id', $list)->value('is_shared'), 'new quantities do not hide it');

        $this->enter($john);
        $this->get('/customer/lists')->assertOk()->assertSee('Lists of colleagues')->assertSee('Office')->assertSee('Anna Bond');
        $this->get($url)->assertOk()->assertSee('A list of Anna Bond')->assertDontSee("items[{$item}]", false)->assertDontSee('Remove the list');
        $this->put($url, ['name' => 'Mine'])->assertNotFound();
        $this->put($url, ['items' => [$item => 0]])->assertNotFound();
        $this->delete($url)->assertNotFound();
        $this->post("{$url}/cart")->assertRedirect('/checkout/cart')->assertSessionHasNoErrors();
        $this->get('/checkout/cart')->assertSee('Joust Duffle Bag');

        $this->enter($eve);
        $this->get($url)->assertNotFound();
        $this->post("{$url}/cart")->assertNotFound();
        $this->enter($anna);
        $this->put($url, ['name' => 'Office']);
        $this->enter($john);
        $this->get($url)->assertNotFound();
        // who has left the company does not show the list any more
        DB::table('laragento_shopping_list')->where('id', $list)->update(['is_shared' => true]);
        $this->get($url)->assertOk();
        app(Companies::class)->assign($anna->entity_id, null);
        $this->get($url)->assertNotFound();
    }

    private function enter(CustomerEntity $customer): void
    {
        $this->post('/customer/logout');
        $this->post('/customer/login', ['email' => $customer->email, 'password' => 'Strong-pass-1'])->assertSessionHasNoErrors();
    }
}
