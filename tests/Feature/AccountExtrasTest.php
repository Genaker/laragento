<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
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
        DB::table('core_config_data')->updateOrInsert(['scope' => 'default', 'scope_id' => 0, 'path' => 'newsletter/subscription/confirm'], ['value' => 1]);
        $this->expectException(ModuleException::class);
        Newsletter::make()->subscribe($anna);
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
