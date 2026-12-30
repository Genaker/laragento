<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laragento\Modules\Agreements;
use Laragento\Modules\Alerts;
use Laragento\Modules\Cache;
use Laragento\Modules\Comparisons;
use Laragento\Modules\Customers;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Newsletter;
use Laragento\Modules\Tokens;
use Laragento\Modules\Wishlists;
use Tests\TestCase;

class AccountExtrasTest extends TestCase
{
    use DatabaseTransactions;

    private const EMAIL = 'laragento-extras@example.com';

    public function test_a_wish_list(): void
    {
        $anna = Customers::make()->register(self::EMAIL, 'Strong-pass-1', 'Anna', 'Bond');
        $other = Customers::make()->register('other-'.self::EMAIL, 'Strong-pass-1', 'Other', 'One');
        $this->assertSame([], Wishlists::make()->items($anna));
        $item = Wishlists::make()->add($anna, 'MH01');
        $this->assertSame($item, Wishlists::make()->add($anna, 'MH01', 2));
        Wishlists::make()->add($anna, '24-MB01');
        $this->assertEquals(['MH01' => 3, '24-MB01' => 1], array_column(Wishlists::make()->items($anna), 'qty', 'sku'));
        Wishlists::make()->remove($other, $item);
        $this->assertCount(2, Wishlists::make()->items($anna));
        Wishlists::make()->remove($anna, $item);
        $this->assertSame(['24-MB01'], array_column(Wishlists::make()->items($anna), 'sku'));
        $this->expectException(ModuleException::class);
        Wishlists::make()->add($anna, 'nothing');
    }

    public function test_a_shared_wish_list(): void
    {
        $anna = Customers::make()->register(self::EMAIL, 'Strong-pass-1', 'Anna', 'Bond');
        Wishlists::make()->add($anna, '24-MB01', 2);
        $this->assertNull(Wishlists::make()->code($anna));
        // a list has a code from the start, and it opens nothing
        $hidden = DB::table('wishlist')->where('customer_id', $anna->entity_id)->value('sharing_code');
        $this->assertNull(Wishlists::make()->shared($hidden));

        $code = Wishlists::make()->share($anna);
        $this->assertSame([$code, $code], [Wishlists::make()->share($anna), Wishlists::make()->code($anna)]);
        $list = Wishlists::make()->shared($code);
        $this->assertSame(['Anna', ['24-MB01'], [2.0]], [$list['name'], array_column($list['items'], 'sku'), array_column($list['items'], 'qty')]);
        $this->assertArrayNotHasKey('item', $list['items'][0]);
        $this->assertNull(Wishlists::make()->shared(strtoupper($code).'x'));
        $this->assertNull(Wishlists::make()->shared(''));

        Wishlists::make()->unshare($anna);
        $this->assertNull(Wishlists::make()->code($anna));
        $this->assertNotSame($code, Wishlists::make()->share($anna));
        $this->assertNull(Wishlists::make()->shared($code));
        // an empty list can be shared before the first product
        $this->assertSame([], Wishlists::make()->shared(Wishlists::make()->share(Customers::make()->register('other-'.self::EMAIL, 'Strong-pass-1', 'Other', 'One')))['items']);
    }

    public function test_a_comparison(): void
    {
        $anna = Customers::make()->register(self::EMAIL, 'Strong-pass-1', 'Anna', 'Bond');
        $other = Customers::make()->register('other-'.self::EMAIL, 'Strong-pass-1', 'Other', 'One');
        $this->assertSame(['products' => [], 'attributes' => []], Comparisons::make()->ofCustomer($anna));
        $list = DB::table('catalog_compare_list')->insertGetId(['list_id_mask' => str_repeat('a', 32), 'customer_id' => $anna->entity_id], 'list_id');
        foreach (['24-MB04', 'MH01', '24-MB04'] as $sku) {
            Comparisons::make()->add($anna, $sku);
        }
        $this->assertEquals([$list, $list], DB::table('catalog_compare_item')->where('customer_id', $anna->entity_id)->pluck('list_id')->all());

        ['products' => $products, 'attributes' => $attributes] = Comparisons::make()->ofCustomer($anna);
        $this->assertSame(['24-MB04', 'MH01'], array_column($products, 'sku'));
        $rows = array_column($attributes, null, 'code');
        [$bag, $hoodie] = array_column($products, 'id');
        $this->assertSame([$bag => '24-MB04', $hoodie => 'MH01'], $rows['sku']['values']);
        // only the bag has it
        $this->assertSame([$bag], array_keys($rows['activity']['values']));
        $this->assertStringContainsString(', ', $rows['activity']['values'][$bag]);
        $this->assertTrue($rows['description']['is_html']);

        Comparisons::make()->remove($other, 'MH01');
        $this->assertCount(2, Comparisons::make()->ids($anna));
        Comparisons::make()->remove($anna, 'MH01');
        // what a guest had; a product that was deleted meanwhile is left out
        Comparisons::make()->giveTo($anna, [$bag, $hoodie, 999999999]);
        $this->assertSame([$bag, $hoodie], Comparisons::make()->ids($anna));
        Comparisons::make()->clear($anna);
        $this->assertSame([], Comparisons::make()->ids($anna));
    }

    public function test_a_comparison_has_a_limit(): void
    {
        $anna = Customers::make()->register(self::EMAIL, 'Strong-pass-1', 'Anna', 'Bond');
        $ids = DB::table('catalog_product_entity')->where('type_id', 'configurable')->orderBy('entity_id')->limit(Comparisons::LIMIT + 2)->pluck('entity_id')->map(fn ($id) => (int) $id)->all();
        Comparisons::make()->giveTo($anna, $ids);
        $this->assertSame(array_slice($ids, 0, Comparisons::LIMIT), Comparisons::make()->ids($anna));
        // it is there already
        Comparisons::make()->add($anna, $ids[0]);
        $this->expectException(ModuleException::class);
        Comparisons::make()->add($anna, end($ids));
    }

    public function test_the_newsletter(): void
    {
        $anna = Customers::make()->register(self::EMAIL, 'Strong-pass-1', 'Anna', 'Bond');
        Newsletter::make()->subscribe($anna);
        Newsletter::make()->subscribe(self::EMAIL);
        $this->assertTrue(Newsletter::make()->isSubscribed($anna));
        $this->assertEquals([$anna->entity_id], DB::table('newsletter_subscriber')->where('subscriber_email', self::EMAIL)->pluck('customer_id')->all());
        Customers::make()->change($anna, 'Hanna', 'Bond', 'new-'.self::EMAIL);
        $this->assertTrue(Newsletter::make()->isSubscribed($anna));
        Newsletter::make()->unsubscribe($anna);
        $this->assertFalse(Newsletter::make()->isSubscribed($anna));
        // only the customer subscribes again, not a visitor who knows the e-mail
        Newsletter::make()->subscribe('new-'.self::EMAIL);
        $this->assertFalse(Newsletter::make()->isSubscribed($anna));
        DB::table('core_config_data')->updateOrInsert(['scope' => 'default', 'scope_id' => 0, 'path' => 'newsletter/subscription/confirm'], ['value' => 1]);
        $this->expectException(ModuleException::class);
        Newsletter::make()->subscribe($anna);
    }

    public function test_terms_and_conditions(): void
    {
        DB::table('checkout_agreement')->update(['is_active' => 0]);
        $ids = [];
        foreach ([['Terms', 'a < b', 0, 1, 0], ['Privacy', '<b>Bold</b>', 1, 0, 1], ['Of another store', 'x', 0, 1, 999]] as [$name, $content, $isHtml, $mode, $store]) {
            $ids[] = $id = DB::table('checkout_agreement')->insertGetId(['name' => $name, 'content' => $content, 'checkbox_text' => "I agree: {$name}", 'is_active' => 1, 'is_html' => $isHtml, 'mode' => $mode], 'agreement_id');
            $store === 999 || DB::table('checkout_agreement_store')->insert(['agreement_id' => $id, 'store_id' => $store]);
        }
        $this->setting('checkout/options/enable_agreements', 0);
        $this->assertSame([], Agreements::make()->list());
        Agreements::make()->check([]);
        $this->setting('checkout/options/enable_agreements', 1);
        $this->assertSame([['Terms', 'a &lt; b', true], ['Privacy', '<b>Bold</b>', false]], array_map(fn ($one) => [$one['name'], $one['html'], $one['is_required']], Agreements::make()->list()));
        $this->getJson('/api/agreements')->assertOk()->assertJsonPath('0.label', 'I agree: Terms');
        Agreements::make()->check([(string) $ids[0]]);
        $this->expectException(ModuleException::class);
        Agreements::make()->check([$ids[1]]);
    }

    public function test_tell_me_when(): void
    {
        Tokens::make()->useKey('the-key-of-the-tests');
        $anna = Customers::make()->register(self::EMAIL, 'Strong-pass-1', 'Anna', 'Bond');
        $id = (int) DB::table('catalog_product_entity')->where('sku', '24-MB01')->value('entity_id');
        $this->withToken(Tokens::make()->issue($anna));
        $this->postJson('/api/customer/alerts', ['sku' => '24-MB01', 'type' => 'price'])->assertStatus(422);
        $this->setting('catalog/productalert/allow_price', 1);
        $this->setting('catalog/productalert/allow_stock', 1);
        $this->postJson('/api/customer/alerts', ['sku' => '24-MB01', 'type' => 'price'])->assertCreated()->assertJsonPath('0.alert', 'price')->assertJsonPath('0.sku', '24-MB01');
        // the second time the row is the same, and it waits again
        DB::table('product_alert_price')->where('customer_id', $anna->entity_id)->update(['status' => 1, 'price' => 1]);
        $this->assertSame([], Alerts::make()->list($anna));
        Alerts::make()->add($anna, '24-MB01', 'price');
        $rows = DB::table('product_alert_price')->where('customer_id', $anna->entity_id)->get();
        $this->assertSame([1, 34.0, 0], [$rows->count(), (float) $rows[0]->price, (int) $rows[0]->status]);

        $this->postJson('/api/customer/alerts', ['sku' => '24-MB01', 'type' => 'stock'])->assertStatus(422);
        DB::table('cataloginventory_stock_item')->where('product_id', $id)->update(['qty' => 0, 'is_in_stock' => 0]);
        DB::table('cataloginventory_stock_status')->where('product_id', $id)->update(['qty' => 0, 'stock_status' => 0]);
        $this->postJson('/api/customer/alerts', ['sku' => '24-MB01', 'type' => 'stock'])->assertCreated();
        $this->assertEqualsCanonicalizing(['stock', 'price'], array_column(Alerts::make()->list($anna), 'alert'));
        $this->deleteJson("/api/customer/alerts/stock/{$id}")->assertNoContent();
        $this->getJson('/api/customer/alerts')->assertOk()->assertJsonCount(1);
        $this->postJson('/api/customer/alerts', ['sku' => '24-MB01', 'type' => 'other'])->assertStatus(422);
    }

    private function setting(string $path, mixed $value): void
    {
        DB::table('core_config_data')->updateOrInsert(['scope' => 'default', 'scope_id' => 0, 'path' => $path], ['value' => $value]);
        Cache::make()->clear();
    }

    public function test_api(): void
    {
        Tokens::make()->useKey('the-key-of-the-tests');
        $anna = Customers::make()->register(self::EMAIL, 'Strong-pass-1', 'Anna', 'Bond');
        $this->getJson('/api/customer/wishlist')->assertUnauthorized();
        $this->postJson('/api/newsletter', ['email' => 'visitor-'.self::EMAIL])->assertNoContent();
        $this->withToken(Tokens::make()->issue($anna));
        $this->postJson('/api/customer/compare', ['sku' => '24-MB01'])->assertCreated()->assertJsonPath('products.0.sku', '24-MB01');
        $this->postJson('/api/customer/compare', ['sku' => 'nothing'])->assertStatus(422);
        $this->deleteJson('/api/customer/compare/24-MB01')->assertNoContent();
        $this->getJson('/api/customer/compare')->assertOk()->assertExactJson(['products' => [], 'attributes' => []]);
        $this->getJson('/api/compare?skus=MH01,24-MB04,nothing')->assertOk()->assertJsonPath('products.*.sku', ['MH01', '24-MB04']);
        $this->getJson('/api/compare')->assertOk()->assertJsonPath('products', []);
        $item = $this->postJson('/api/customer/wishlist', ['sku' => '24-MB01'])->assertCreated()->json('0.item');
        $code = $this->postJson('/api/customer/wishlist/share')->assertOk()->json('code');
        $this->getJson("/api/wishlists/{$code}")->assertOk()->assertJsonPath('name', 'Anna')->assertJsonPath('items.0.sku', '24-MB01');
        $this->deleteJson('/api/customer/wishlist/share')->assertNoContent();
        $this->getJson("/api/wishlists/{$code}")->assertNotFound();
        $this->deleteJson("/api/customer/wishlist/{$item}")->assertNoContent();
        $this->getJson('/api/customer/wishlist')->assertOk()->assertExactJson([]);
        $this->postJson('/api/newsletter')->assertNoContent();
        $this->assertTrue(Newsletter::make()->isSubscribed($anna));
        $this->deleteJson('/api/newsletter')->assertNoContent();
        $this->putJson('/api/customer', ['first_name' => 'Hanna'])->assertOk()->assertJsonPath('first_name', 'Hanna');
        $this->putJson('/api/customer', ['email' => 'new-'.self::EMAIL, 'password' => 'wrong'])->assertStatus(422);
        $this->putJson('/api/customer', ['email' => 'new-'.self::EMAIL, 'password' => 'Strong-pass-1'])->assertOk()->assertJsonPath('email', 'new-'.self::EMAIL);
        $this->postJson('/api/customer/orders/999999999/reorder')->assertStatus(422);
    }
}
