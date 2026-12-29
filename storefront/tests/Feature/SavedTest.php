<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Laragento\Modules\Comparisons;
use Laragento\Modules\Customers;
use Laragento\Modules\Wishlists;
use Tests\TestCase;

/** The hearts and the comparison */
class SavedTest extends TestCase
{
    private const EMAIL = 'saved@example.com';

    private const PASSWORD = 'Strong-pass-1';

    private const PAGE = '/catalog/product_compare';

    public function test_a_guest_compares(): void
    {
        $this->get(self::PAGE)->assertOk()->assertSee('You have no items to compare.')->assertSee('NOINDEX', false);
        [$bag, $hoodie] = [$this->id('24-MB04'), $this->id('MH01')];
        $this->postJson("/compare/{$bag}")->assertOk()->assertJson(['wishes' => null, 'compared' => [$bag]]);
        // without JavaScript
        $this->from('/chaz-kangeroo-hoodie.html')->post("/compare/{$hoodie}")->assertRedirect('/chaz-kangeroo-hoodie.html')->assertSessionHas('message');
        $this->get(self::PAGE)->assertOk()->assertSeeInOrder(['data-sku="24-MB04"', 'data-sku="MH01"'], false)
            ->assertSee('Strive Shoulder Pack')->assertSee('Choose options')->assertSee('Activity')->assertSee('<div class="prose">', false);
        $this->deleteJson("/compare/{$bag}")->assertOk()->assertJsonPath('compared', [$hoodie]);
        $this->from(self::PAGE)->delete('/compare')->assertRedirect(self::PAGE);
        $this->get(self::PAGE)->assertSee('You have no items to compare.');
        $this->postJson('/compare/999999999')->assertStatus(422)->assertJsonStructure(['message']);
    }

    public function test_the_comparison_of_a_guest_goes_to_the_customer(): void
    {
        [$bag, $hoodie] = [$this->id('24-MB04'), $this->id('MH01')];
        $anna = Customers::make()->register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
        Comparisons::make()->add($anna, $hoodie);
        $this->postJson("/compare/{$bag}")->assertOk();
        $this->post('/customer/login', ['email' => self::EMAIL, 'password' => self::PASSWORD]);
        $this->assertSame([$hoodie, $bag], Comparisons::make()->ids($anna));
        $this->get(self::PAGE)->assertSee('data-sku="24-MB04"', false)->assertSee('data-sku="MH01"', false);
        $this->delete('/compare');
        $this->assertSame([], Comparisons::make()->ids($anna));

        // the next person at this computer sees nothing of it
        $this->postJson("/compare/{$bag}")->assertOk();
        $this->post('/customer/logout');
        $this->get(self::PAGE)->assertSee('You have no items to compare.');
        $this->assertSame([$bag], Comparisons::make()->ids($anna));
    }

    public function test_a_list_of_presents(): void
    {
        $anna = Customers::make()->register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
        Wishlists::make()->add($anna, '24-MB04', 2);
        $this->post('/wishlist/share')->assertRedirect('/customer/login');
        $this->post('/customer/login', ['email' => self::EMAIL, 'password' => self::PASSWORD]);
        $this->get('/wishlist')->assertSee('Share the list')->assertDontSee('Copy link');
        $this->post('/wishlist/share')->assertRedirect('/wishlist');
        $path = '/wishlist/shared/index/code/'.Wishlists::make()->code($anna);
        $this->get('/wishlist')->assertSee('Copy link')->assertSee($path);

        // a friend without an account
        $this->post('/customer/logout');
        $this->get($path)->assertOk()->assertSee('Wish list: Anna')->assertSee('Strive Shoulder Pack')->assertSee('Wanted: 2')
            ->assertSee('NOINDEX', false)->assertDontSee('Bond')->assertDontSee(self::EMAIL);
        Wishlists::make()->unshare($anna);
        $this->get($path)->assertNotFound();
    }

    public function test_the_hearts(): void
    {
        $id = $this->id('24-MB04');
        $this->get('/gear/bags.html')->assertSee("/wishlist/{$id}")->assertSee("/compare/{$id}")->assertSee('"wishes":null', false);
        Customers::make()->register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
        $this->post('/customer/login', ['email' => self::EMAIL, 'password' => self::PASSWORD]);
        $this->get('/')->assertSee('"wishes":{}', false);
        $item = $this->postJson("/wishlist/{$id}")->assertOk()->json("wishes.{$id}");
        $this->assertEquals($id, DB::table('wishlist_item')->where('wishlist_item_id', $item)->value('product_id'));
        $this->get('/gear/bags.html')->assertSee("\"wishes\":{\"{$id}\":{$item}}", false);
        $this->deleteJson("/wishlist/{$item}")->assertOk()->assertContent('{"message":"The product is not in your wish list any more.","wishes":{},"compared":[]}');
    }
}
