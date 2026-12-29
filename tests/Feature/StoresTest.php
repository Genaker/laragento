<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laragento\Modules\Addresses;
use Laragento\Modules\Carts;
use Laragento\Modules\Categories;
use Laragento\Modules\Checkout;
use Laragento\Modules\Content;
use Laragento\Modules\Currencies;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Products;
use Laragento\Modules\Stores;
use Tests\SecondStoreView;
use Tests\TestCase;

/** Languages, currencies and the content of the pages */
class StoresTest extends TestCase
{
    use DatabaseTransactions, SecondStoreView;

    private const ADDRESS = [
        'firstname' => 'Anna', 'lastname' => 'Bond', 'street' => '1 Main St', 'city' => 'Los Angeles', 'region' => 'CA',
        'postcode' => '90001', 'country_id' => 'US', 'telephone' => '555-1234',
    ];

    public function test_store_views(): void
    {
        $this->assertSame(['default'], array_keys(Stores::make()->views()));
        $id = $this->secondStoreView();
        $views = Stores::make()->views();
        $this->assertSame(['default', 'uk'], array_keys($views));
        $this->assertSame(['uk_UA', 'EUR', false], [$views['uk']['locale'], $views['uk']['currency'], $views['uk']['is_default']]);
        $this->assertSame(['en_US', 'USD', true], [$views['default']['locale'], $views['default']['currency'], $views['default']['is_default']]);
        $this->assertSame('default', Stores::make()->first()['code']);
        $this->assertSame($views, Stores::make()->views('uk'));

        DB::table('store')->where('store_id', $id)->update(['is_active' => 0]);
        $this->assertSame(['default'], array_keys(Stores::make()->views()));
        $this->expectException(ModuleException::class);
        Stores::make()->first('nothing');
    }

    public function test_the_same_page_in_another_view(): void
    {
        $id = $this->secondStoreView();
        $this->assertSame('sportyvna-sumka.html', Stores::make()->translate('joust-duffle-bag.html', 'default', 'uk'));
        $this->assertSame('joust-duffle-bag.html', Stores::make()->translate('sportyvna-sumka.html', $id, 1));
        $this->assertSame('gear/bags.html', Stores::make()->translate('gear/bags.html', 1, $id));
        $this->assertNull(Stores::make()->translate('nothing.html', 1, $id));
        $this->assertSame('Спортивна сумка', Products::make()->get('24-MB01', 0, 'uk')['name']);
        $this->assertSame('Joust Duffle Bag', Products::make()->get('24-MB01')['name']);
    }

    public function test_countries_are_in_the_language_of_the_view(): void
    {
        $id = $this->secondStoreView();
        $this->assertSame('United States', Addresses::make()->countries()['US']['name']);
        $this->assertSame('Michigan', Addresses::make()->countries()['US']['regions'][33]);
        DB::table('directory_country_region_name')->insert(['locale' => 'uk_UA', 'region_id' => 33, 'name' => 'Мічиган']);
        $countries = Addresses::make()->countries($id);
        $this->assertSame('Мічиган', $countries['US']['regions'][33]);
        $this->assertSame('Україна', $countries['UA']['name']);
        DB::table('core_config_data')->insert(['scope' => 'stores', 'scope_id' => $id, 'path' => 'general/country/allow', 'value' => 'UA,PL']);
        $this->assertSame(['PL', 'UA'], array_keys(Addresses::make()->countries($id)));
    }

    public function test_currencies(): void
    {
        $this->allowEur(0.7067);
        $this->assertEquals(['USD' => 1.0, 'EUR' => 0.7067], Currencies::make()->allowed());
        $this->assertSame(36.75, Currencies::make()->convert(52, 'EUR'));
        $this->assertSame(52.0, Currencies::make()->convert(52, 'USD'));
        $this->assertSame('$1,234.50', Currencies::make()->format(1234.5, 'USD'));
        $this->assertStringContainsString('1.234,50', Currencies::make()->format(1234.5, 'EUR', 'de_DE'));

        // allowed, but nobody gave a rate
        DB::table('core_config_data')->where('path', 'currency/options/allow')->update(['value' => 'USD,EUR,PLN']);
        DB::table('directory_currency_rate')->where('currency_to', 'PLN')->delete();
        $this->assertArrayNotHasKey('PLN', Currencies::make()->allowed());
        $this->expectException(ModuleException::class);
        Currencies::make()->rate('PLN');
    }

    public function test_a_cart_follows_the_visitor(): void
    {
        $id = $this->secondStoreView();
        DB::table('salesrule')->update(['is_active' => 0]);
        $cart = Carts::make()->add(Carts::make()->create(), '24-MB01', 3);
        $this->assertEquals(['USD', 102, 102], [$cart->quote_currency_code, $cart->subtotal, $cart->base_subtotal]);

        // the view has its own currency, and a visitor may keep the old one
        $cart = Carts::make()->moveTo($cart, $id, 'EUR');
        $this->assertEquals([$id, 'EUR', 51, 102], [$cart->store_id, $cart->quote_currency_code, $cart->subtotal, $cart->base_subtotal]);
        $item = Carts::make()->items($cart)[0];
        $this->assertEquals(['Спортивна сумка', 34, 102, 17, 51], [$item['name'], $item['price'], $item['total'], $item['own_price'], $item['own_total']]);
        // a currency that is not allowed becomes the one of the view
        $this->assertSame('EUR', Carts::make()->moveTo($cart, $id, 'XXX')->quote_currency_code);
        $this->assertSame('USD', Carts::make()->moveTo($cart, 1, 'USD')->quote_currency_code);
    }

    public function test_an_order_in_another_currency(): void
    {
        $id = $this->secondStoreView();
        DB::table('salesrule')->update(['is_active' => 0]);
        DB::table('core_config_data')->updateOrInsert(['scope' => 'default', 'scope_id' => 0, 'path' => 'carriers/tablerate/active'], ['value' => 0]);
        DB::table('cataloginventory_stock_item')->update(['qty' => 100, 'is_in_stock' => 1]);
        $cart = Carts::make()->moveTo(Carts::make()->add(Carts::make()->create(), '24-MB01', 1), $id, 'EUR');
        $totals = Checkout::make()->totals($cart, self::ADDRESS, 'flatrate_flatrate');
        $this->assertEquals([34, 5, 39], [$totals['subtotal'], $totals['shipping'], $totals['total']]);
        $this->assertEquals(
            ['code' => 'EUR', 'rate' => 0.5, 'subtotal' => 17, 'discount' => 0, 'shipping' => 2.5, 'tax' => 0, 'total' => 19.5, 'subtotal_with_tax' => 17, 'shipping_with_tax' => 2.5], $totals['currency']
        );

        $number = Checkout::make()->place($cart, 'laragento-eur@example.com', self::ADDRESS, 'flatrate_flatrate', 'checkmo', null, 39, ['checkmo']);
        $order = DB::table('sales_order')->where('customer_email', 'laragento-eur@example.com')->first();
        $this->assertSame($number, $order->increment_id);
        $this->assertEquals([$id, 'EUR', 'USD', 19.5, 39, 0.5],
            [$order->store_id, $order->order_currency_code, $order->base_currency_code, $order->grand_total, $order->base_grand_total, $order->base_to_order_rate]);
    }

    public function test_content(): void
    {
        $home = Content::make()->home();
        $this->assertNotNull($home);
        $this->assertNull(Content::make()->page('there-is-no-such-page'));

        $parts = Content::make()->parts('<p>{{trans "Hello"}}</p><img src="{{media url="wysiwyg/a.jpg"}}">'
            .'{{widget type="Magento\\CatalogWidget\\Block\\Product\\ProductsList" title="Bags" products_count="4" '
            .'conditions_encoded="^[`1`:^[`type`:`Magento||CatalogWidget||Model||Rule||Condition||Combine`,`aggregator`:`all`,`value`:`1`,`new_child`:``^],'
            .'`1--1`:^[`type`:`Magento||CatalogWidget||Model||Rule||Condition||Product`,`attribute`:`sku`,`operator`:`()`,`value`:`24-MB01, 24-MB04`^]^]"}}'
            .'{{unknown thing="1"}}<b>end</b>');
        $this->assertSame(['html', 'products', 'html'], array_column($parts, 'type'));
        $this->assertStringContainsString('<p>Hello</p>', $parts[0]['html']);
        $this->assertStringContainsString('/media/wysiwyg/a.jpg', $parts[0]['html']);
        $this->assertSame('Bags', $parts[1]['title']);
        $this->assertEqualsCanonicalizing(['24-MB01', '24-MB04'], array_column($parts[1]['items'], 'sku'));
        $this->assertStringNotContainsString('{{', $parts[2]['html']);
    }

    public function test_a_block_in_a_text_in_both_ways(): void
    {
        $id = DB::table('cms_block')->insertGetId(['title' => 'One', 'identifier' => 'one-more', 'content' => '<b>One</b>', 'is_active' => 1], 'block_id');
        DB::table('cms_block_store')->insert(['block_id' => $id, 'store_id' => 0]);
        foreach (['id="one-more"', "id=\"{$id}\"", 'class="Magento\Cms\Block\Block" block_id="one-more"'] as $way) {
            $this->assertSame('<b>One</b>', Content::make()->html("{{block {$way}}}"), $way);
        }
    }

    public function test_links_settings_and_variables_in_texts(): void
    {
        $setting = fn (string $path, string $value) => DB::table('core_config_data')->updateOrInsert(['scope' => 'default', 'scope_id' => 0, 'path' => $path], ['value' => $value]);
        $setting('general/store_information/phone', '555 <1>');
        $setting('general/store_information/region_id', '12');
        $setting('payment/some/password', 'secret');
        $this->assertSame('555 &lt;1&gt;, California, ', Content::make()->html(
            '{{config path="general/store_information/phone"}}, {{config path="general/store_information/region_id"}}, {{config path="payment/some/password"}}'
        ));
        $id = DB::table('variable')->insertGetId(['code' => 'hours', 'name' => 'Hours'], 'variable_id');
        DB::table('variable_value')->insert(['variable_id' => $id, 'store_id' => 0, 'plain_value' => "from 9\n<to 18>", 'html_value' => '']);
        $this->assertSame("from 9<br />\n&lt;to 18&gt;", Content::make()->html('{{customVar code=hours}}'));
        DB::table('variable_value')->insert(['variable_id' => $id, 'store_id' => 1, 'plain_value' => '', 'html_value' => '<b>always</b>']);
        \Laragento\Modules\Cache::make()->newRequest();
        $this->assertSame('<b>always</b>', Content::make()->html('{{customVar code="hours"}}'));
        $this->assertSame('', Content::make()->html('{{customVar code="nothing"}}'));

        $page = DB::table('cms_page')->where('identifier', 'about-us')->value('page_id');
        $link = fn (string $values) => Content::make()->html('{{widget type="Magento\\'.$values.'}}');
        $this->assertSame('<a href="/about-us" title="About us">About us</a>', $link('Cms\Block\Widget\Page\Link" page_id="'.$page.'"'));
        $this->assertSame('<div><a href="/about-us" title="T &amp; T">Who we are</a></div>', $link('Cms\Block\Widget\Page\Link" anchor_text="Who we are" title="T & T" template="widget/link/link_block.phtml" page_id="'.$page.'"'));
        $this->assertMatchesRegularExpression('~^<a href="/men[^"]*">Men</a>$~', $link('Catalog\Block\Category\Widget\Link" id_path="category/11"'));
        $this->assertSame('<a href="/joust-duffle-bag.html">Joust Duffle Bag</a>', $link('Catalog\Block\Product\Widget\Link" id_path="product/1"'));
        $this->assertSame('', $link('Catalog\Block\Product\Widget\Link" id_path="product/99999999"'));
        $this->assertSame('404 Not Found', Content::make()->notFound()['title']);
    }

    public function test_cards_and_categories(): void
    {
        $id = fn (string $sku) => (int) DB::table('catalog_product_entity')->where('sku', $sku)->value('entity_id');
        $cards = array_column(Products::make()->cards([$id('24-MB01'), $id('MH01')]), null, 'sku');
        $this->assertFalse($cards['24-MB01']['is_from']);
        // all variants of the hoodie cost the same until one becomes cheaper
        $this->assertFalse($cards['MH01']['is_from']);
        $this->setAttribute('product', $id('MH01-M-Black'), 'special_price', 10);
        DB::table('catalog_product_index_price')->where('entity_id', $id('MH01'))->update(['min_price' => 10]);
        $this->assertTrue(Products::make()->cards([$id('MH01')])[0]['is_from']);

        $women = DB::table('url_rewrite')->where(['request_path' => 'women.html', 'store_id' => 1])->value('entity_id');
        $this->assertSame('PAGE', Categories::make()->get((int) $women)['mode']);
        $bags = DB::table('url_rewrite')->where(['request_path' => 'gear/bags.html', 'store_id' => 1])->value('entity_id');
        $this->assertSame('PRODUCTS', Categories::make()->get((int) $bags)['mode']);
    }

    public function test_api(): void
    {
        $this->secondStoreView();
        $product = DB::table('catalog_product_entity')->where('sku', '24-MB01')->value('entity_id');
        $this->getJson('/api/stores')->assertOk()->assertJsonPath('1.code', 'uk')->assertJsonPath('1.locale', 'uk_UA');
        $this->getJson('/api/currencies')->assertOk()->assertJsonPath('EUR', 0.5);
        $this->getJson("/api/products/{$product}")->assertJsonPath('name', 'Joust Duffle Bag');
        $this->getJson("/api/products/{$product}", ['Store' => 'uk'])->assertJsonPath('name', 'Спортивна сумка');
        $this->getJson('/api/page/sportyvna-sumka.html', ['Store' => 'uk'])->assertJsonPath('content.name', 'Спортивна сумка');
        $this->getJson('/api/page/sportyvna-sumka.html')->assertNotFound();
        $this->getJson('/api/categories', ['Store' => 'nothing'])->assertStatus(422);

        $cart = $this->postJson('/api/carts')->assertCreated()->assertJsonPath('currency', 'USD')->json('id');
        $this->postJson("/api/carts/{$cart}/items", ['sku' => '24-MB01', 'qty' => 2])->assertOk();
        $this->putJson("/api/carts/{$cart}/store", ['store' => 'uk', 'currency' => 'EUR'])->assertOk()
            ->assertJsonPath('currency', 'EUR')->assertJsonPath('items.0.name', 'Спортивна сумка');
        $this->putJson("/api/carts/{$cart}/store", ['store' => 'nothing'])->assertStatus(422);
        $this->getJson("/api/carts/{$cart}/totals")->assertJsonPath('currency.code', 'EUR');
    }
}
