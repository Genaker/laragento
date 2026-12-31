<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Laragento\Models\CustomerEntity;
use Laragento\Modules\Cache;
use Laragento\Modules\Customers;
use Tests\Enterprise;
use Tests\TestCase;

/** Several lists of products with names, and only for their customer */
class ShoppingListTest extends TestCase
{
    use Enterprise;

    protected function features(): string
    {
        return 'shopping-lists';
    }

    private function enter(string $email): CustomerEntity
    {
        $customer = Customers::make()->register($email, 'Strong-pass-1', 'Anna', 'Bond', 1);
        $this->post('/customer/login', ['email' => $email, 'password' => 'Strong-pass-1']);

        return $customer;
    }

    private function list(string $name): int
    {
        return (int) basename($this->post('/customer/lists', ['name' => $name])->assertSessionHasNoErrors()->headers->get('Location'));
    }

    public function test_from_the_page_of_a_product(): void
    {
        $page = '/joust-duffle-bag.html';
        $bag = $this->id('24-MB01');
        $this->get($page)->assertOk()->assertSee('Add to a shopping list');
        $this->post('/customer/lists/add', ['product' => $bag])->assertRedirect('/customer/login');
        $this->assertSame(0, DB::table('laragento_shopping_list')->count());

        $customer = $this->enter('lists@example.com');
        $this->get('/customer/account')->assertOk()->assertSee('My Shopping Lists');
        // the first list is made by itself, and the second time it is the only one
        $this->from($page)->post('/customer/lists/add', ['product' => $bag, 'qty' => 2])->assertRedirect($page)->assertSessionHas('message', 'The product is in the list "My list".');
        $this->from($page)->post('/customer/lists/add', ['product' => $bag, 'qty' => 3]);
        $first = (int) DB::table('laragento_shopping_list')->where('customer_id', $customer->entity_id)->value('id');
        $this->assertEquals([5], DB::table('laragento_shopping_list_item')->where('list_id', $first)->pluck('qty')->all());

        // now there is something to choose from
        $office = $this->list('Office');
        $this->from($page)->post('/customer/lists/add', ['product' => $bag, 'qty' => 1])->assertRedirect('/customer/lists/choose');
        $this->get('/customer/lists/choose')->assertOk()->assertSee('Office')->assertSee('My list');
        $this->post('/customer/lists/choose', ['list' => $office])->assertRedirect($page);
        $this->assertSame(1, DB::table('laragento_shopping_list_item')->where('list_id', $office)->count());
        $this->get('/customer/lists/choose')->assertRedirect('/customer/lists');
        $this->from($page)->post('/customer/lists/add', ['product' => $bag]);
        $this->post('/customer/lists/choose', [])->assertSessionHasErrors('name');
        $this->post('/customer/lists/choose', ['name' => 'Home'])->assertRedirect($page);
        $this->get('/customer/lists')->assertOk()->assertSee('Home')->assertSee('Office');
    }

    public function test_the_cart_and_a_list(): void
    {
        $this->enter('lists@example.com');
        $this->post('/customer/lists/cart', ['name' => 'Empty'])->assertSessionHasErrors();
        $this->add('24-MB04', 2);
        $this->postJson('/checkout/cart', ['product' => $this->id('MH01'), 'qty' => 1, 'options' => ['color' => 'Black', 'size' => 'M']])->assertOk();
        $this->get('/checkout/cart')->assertOk()->assertSee('Save the cart as a shopping list');
        $list = (int) basename($this->post('/customer/lists/cart', ['name' => 'Every month'])->assertSessionHasNoErrors()->headers->get('Location'));
        $this->get("/customer/lists/{$list}")->assertOk()->assertSee('Every month')->assertSee('Strive Shoulder Pack')->assertSee('Black');

        // the hoodie twice, the pack is taken out
        [$pack, $hoodie] = DB::table('laragento_shopping_list_item')->where('list_id', $list)->orderBy('id')->pluck('id')->all();
        $this->put("/customer/lists/{$list}", ['items' => [$pack => 0, $hoodie => 2]])->assertSessionHasNoErrors();
        $this->put("/customer/lists/{$list}", ['name' => 'Every week']);
        $before = $this->cart();
        $this->post("/customer/lists/{$list}/cart")->assertRedirect('/checkout/cart')->assertSessionHasNoErrors();
        $this->assertEquals(['24-MB04' => 2, 'MH01-M-Black' => 3], $this->cart());
        $this->assertEquals(['24-MB04' => 2, 'MH01-M-Black' => 1], $before);

        // what is gone is named, the rest is in the cart
        $this->from('/')->post('/customer/lists/add', ['product' => $this->id('24-MB01'), 'qty' => 1]);
        DB::table('cataloginventory_stock_item')->where('product_id', $this->id('24-MB01'))->update(['qty' => 0, 'is_in_stock' => 0]);
        $this->post("/customer/lists/{$list}/cart")->assertRedirect('/checkout/cart');
        $this->assertStringContainsString('Joust Duffle Bag', session('errors')->first());
        $this->assertEquals(5, $this->cart()['MH01-M-Black']);

        $this->delete("/customer/lists/{$list}")->assertRedirect('/customer/lists');
        $this->assertSame([0, 0], [DB::table('laragento_shopping_list')->count(), DB::table('laragento_shopping_list_item')->count()]);
    }

    public function test_somebody_else(): void
    {
        $this->enter('lists@example.com');
        $list = $this->list('Office');
        $this->from('/')->post('/customer/lists/add', ['product' => $this->id('24-MB01')]);
        $item = (int) DB::table('laragento_shopping_list_item')->value('id');
        $this->post('/customer/logout');
        $this->get("/customer/lists/{$list}")->assertRedirect('/customer/login');
        $this->enter('other@example.com');
        $own = $this->list('Mine');
        $this->get("/customer/lists/{$list}")->assertNotFound();
        $this->put("/customer/lists/{$list}", ['name' => 'Theirs'])->assertNotFound();
        $this->post("/customer/lists/{$list}/cart")->assertNotFound();
        $this->delete("/customer/lists/{$list}")->assertNotFound();
        // the item of another list through the own one
        $this->put("/customer/lists/{$own}", ['items' => [$item => 0]]);
        $this->assertTrue(DB::table('laragento_shopping_list_item')->where('id', $item)->exists());
    }

    public function test_what_cannot_be_in_a_list(): void
    {
        $this->enter('lists@example.com');
        foreach ([['product' => 999999], ['product' => $this->id('MH01')], ['product' => $this->id('24-MB01'), 'qty' => -1], []] as $wrong) {
            $this->from('/')->post('/customer/lists/add', $wrong)->assertRedirect()->assertSessionHasErrors();
        }
        $this->assertSame(0, DB::table('laragento_shopping_list_item')->count());
    }

    public function test_nothing_is_left_of_what_did_not_work(): void
    {
        $this->enter('lists@example.com');
        // not the first list, and not one from the cart
        $this->from('/')->post('/customer/lists/add', ['product' => $this->id('24-MB01'), 'qty' => 1e20])->assertSessionHasErrors();
        $this->add('24-MB01')->assertOk();
        $status = DB::table('eav_attribute')->where(['attribute_code' => 'status', 'entity_type_id' => 4])->value('attribute_id');
        DB::table('catalog_product_entity_int')->where(['entity_id' => $this->id('24-MB01'), 'attribute_id' => $status])->update(['value' => 2]);
        Cache::make()->clear();
        $this->app->forgetScopedInstances();
        $this->from('/')->post('/customer/lists/cart', ['name' => 'Every month'])->assertSessionHasErrors();
        $this->assertSame(0, DB::table('laragento_shopping_list')->count());
    }

    public function test_the_largest_quantity(): void
    {
        $this->enter('lists@example.com');
        foreach ([1, 2] as $time) {
            $this->from('/')->post('/customer/lists/add', ['product' => $this->id('24-MB01'), 'qty' => 99999999])->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertEquals(99999999, DB::table('laragento_shopping_list_item')->value('qty'));
    }

    /** @return array<string, float> */
    private function cart(): array
    {
        return DB::table('quote_item as i')->join('quote as q', 'q.entity_id', '=', 'i.quote_id')->where(['q.customer_email' => 'lists@example.com', 'q.is_active' => 1])
            ->whereNull('i.parent_item_id')->orderBy('i.item_id')->pluck('i.qty', 'i.sku')->map(fn ($qty) => (float) $qty)->all();
    }
}
