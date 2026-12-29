<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Languages are store views of Magento */
class SwitchersTest extends TestCase
{
    public function test_a_language(): void
    {
        $this->get('/joust-duffle-bag.html')->assertDontSee('data-switcher="store"', false);
        $this->secondStoreView();
        $this->get('/joust-duffle-bag.html')->assertSee('data-switcher="store"', false)->assertSee('Українська')->assertSee('Add to Cart');

        // the same product, at its address in the other language, with the currency of the view
        $this->post('/change', ['store' => 'uk', 'path' => 'joust-duffle-bag.html'])->assertRedirect('/sportyvna-sumka.html');
        $this->get('/sportyvna-sumka.html')->assertOk()->assertSee('<html lang="uk"', false)
            ->assertSee('Спортивна сумка')->assertSee('Додати до кошика')->assertSee('17,00')->assertDontSee('Add to Cart');
        $this->get('/gear/bags.html')->assertOk()->assertSee('Спортивна сумка');
        $this->get('/catalogsearch/result?q=yoga')->assertSee('Результати пошуку')->assertSee(' товар');
        $this->postJson('/checkout/cart', ['product' => $this->id('24-MB01'), 'qty' => 0])->assertStatus(422)
            ->assertJsonPath('message', 'Кількість має бути більшою за нуль');

        $this->post('/change', ['store' => 'default', 'path' => 'sportyvna-sumka.html'])->assertRedirect('/joust-duffle-bag.html');
        $this->post('/change', ['store' => 'nothing', 'path' => 'women.html'])->assertRedirect('/women.html');
        $this->post('/change', ['store' => 'uk', 'path' => '//example.com'])->assertRedirect('/');
    }

    public function test_a_currency(): void
    {
        $this->allowEur();
        $this->add('24-MB01', 2)->assertOk();
        $this->post('/change', ['currency' => 'EUR', 'path' => 'checkout/cart'])->assertRedirect('/checkout/cart');
        $this->get('/checkout/cart')->assertSee('€17.00')->assertSee('€34.00')->assertDontSee('$17')->assertDontSee('$34');
        $this->get('/joust-duffle-bag.html')->assertSee('€17.00');
        $this->get('/gear/bags.html?price[from]=17&price[to]=17')->assertSee('Joust Duffle Bag');
        $this->post('/change', ['currency' => 'XXX', 'path' => ''])->assertRedirect('/');
        $this->get('/joust-duffle-bag.html')->assertSee('€17.00');
    }

    public function test_an_order_in_the_other_view(): void
    {
        $id = $this->secondStoreView();
        $this->add('24-MB04')->assertOk();
        $this->post('/change', ['store' => 'uk', 'path' => 'checkout']);
        // 32 + 5 + 8.25% of 32 = 39.64 in the base currency; 16 + 2.50 + 1.32 in EUR
        $numbers = $this->postJson('/checkout/totals', ['address' => self::ADDRESS, 'method' => 'flatrate_flatrate'])->assertOk()->json();
        $this->assertEquals(39.64, $numbers['total']);
        $this->assertStringContainsString('19,82', $numbers['summary']);
        $this->postJson('/checkout', [
            'email' => 'store-tests@example.com', 'address' => self::ADDRESS, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo', 'total' => 39.64,
        ])->assertOk();
        $order = DB::table('sales_order')->where('customer_email', 'store-tests@example.com')->first();
        $this->assertEquals([$id, 'EUR', 19.82, 39.64], [$order->store_id, $order->order_currency_code, $order->grand_total, $order->base_grand_total]);
        $this->get('/checkout/success')->assertSee('Дякуємо за покупку!')->assertSee($order->increment_id);
    }

    public function test_every_text_has_a_translation(): void
    {
        $known = json_decode(file_get_contents(lang_path('uk.json')), true, flags: JSON_THROW_ON_ERROR);
        $files = [...glob(base_path('themes/laragento/views/*.php')), ...glob(base_path('themes/laragento/views/*/*.php')), ...glob(app_path('*.php')), ...glob(app_path('Http/*/*.php')), ...glob(app_path('Enterprise/*.php')), ...glob(app_path('B2B/*.php')), ...glob(app_path('B2B/*/*.php')), ...glob(app_path('ShoppingLists/*.php')), ...glob(app_path('Admin/*.php')), ...glob(base_path('themes/laragento/views/*/*/*.php'))];
        foreach ($files as $file) {
            preg_match_all('/(?:__|trans_choice)\(\s*(?:\'([^\']+)\'|"([^"]+)")/', file_get_contents($file), $found, PREG_SET_ORDER);
            foreach ($found as $one) {
                $this->assertArrayHasKey($one[2] ?? $one[1], $known, basename($file));
            }
        }
    }
}
