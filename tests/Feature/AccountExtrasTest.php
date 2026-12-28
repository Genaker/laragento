<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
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
        $anna = Customers::register(self::EMAIL, 'Strong-pass-1', 'Anna', 'Bond');
        $other = Customers::register('other-'.self::EMAIL, 'Strong-pass-1', 'Other', 'One');
        $this->assertSame([], Wishlists::items($anna));
        $item = Wishlists::add($anna, 'MH01');
        $this->assertSame($item, Wishlists::add($anna, 'MH01', 2));
        Wishlists::add($anna, '24-MB01');
        $this->assertEquals(['MH01' => 3, '24-MB01' => 1], array_column(Wishlists::items($anna), 'qty', 'sku'));
        Wishlists::remove($other, $item);
        $this->assertCount(2, Wishlists::items($anna));
        Wishlists::remove($anna, $item);
        $this->assertSame(['24-MB01'], array_column(Wishlists::items($anna), 'sku'));
        $this->expectException(ModuleException::class);
        Wishlists::add($anna, 'nothing');
    }

    public function test_the_newsletter(): void
    {
        $anna = Customers::register(self::EMAIL, 'Strong-pass-1', 'Anna', 'Bond');
        Newsletter::subscribe($anna);
        Newsletter::subscribe(self::EMAIL);
        $this->assertTrue(Newsletter::isSubscribed($anna));
        $this->assertEquals([$anna->entity_id], DB::table('newsletter_subscriber')->where('subscriber_email', self::EMAIL)->pluck('customer_id')->all());
        Customers::change($anna, 'Hanna', 'Bond', 'new-'.self::EMAIL);
        $this->assertTrue(Newsletter::isSubscribed($anna));
        Newsletter::unsubscribe($anna);
        $this->assertFalse(Newsletter::isSubscribed($anna));
        DB::table('core_config_data')->updateOrInsert(['scope' => 'default', 'scope_id' => 0, 'path' => 'newsletter/subscription/confirm'], ['value' => 1]);
        $this->expectException(ModuleException::class);
        Newsletter::subscribe($anna);
    }

    public function test_api(): void
    {
        Tokens::useKey('the-key-of-the-tests');
        $anna = Customers::register(self::EMAIL, 'Strong-pass-1', 'Anna', 'Bond');
        $this->getJson('/api/customer/wishlist')->assertUnauthorized();
        $this->postJson('/api/newsletter', ['email' => 'visitor-'.self::EMAIL])->assertNoContent();
        $this->withToken(Tokens::issue($anna));
        $item = $this->postJson('/api/customer/wishlist', ['sku' => '24-MB01'])->assertCreated()->json('0.item');
        $this->deleteJson("/api/customer/wishlist/{$item}")->assertNoContent();
        $this->getJson('/api/customer/wishlist')->assertOk()->assertExactJson([]);
        $this->postJson('/api/newsletter')->assertNoContent();
        $this->assertTrue(Newsletter::isSubscribed($anna));
        $this->deleteJson('/api/newsletter')->assertNoContent();
        $this->putJson('/api/customer', ['first_name' => 'Hanna'])->assertOk()->assertJsonPath('first_name', 'Hanna');
        $this->putJson('/api/customer', ['email' => 'new-'.self::EMAIL, 'password' => 'wrong'])->assertStatus(422);
        $this->putJson('/api/customer', ['email' => 'new-'.self::EMAIL, 'password' => 'Strong-pass-1'])->assertOk()->assertJsonPath('email', 'new-'.self::EMAIL);
        $this->postJson('/api/customer/orders/999999999/reorder')->assertStatus(422);
    }
}
