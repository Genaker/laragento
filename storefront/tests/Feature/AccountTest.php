<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laragento\Events\CustomerRegistering;
use Laragento\Models\CustomerEntity;
use Laragento\Modules\Addresses;
use Laragento\Modules\Customers;
use Laragento\Modules\ModuleException;
use Tests\TestCase;

class AccountTest extends TestCase
{
    private const EMAIL = 'store-tests@example.com';

    private const PASSWORD = 'Strong-pass-1';

    /** After a mistake the form is filled in again, but passwords must not stay in the session */
    public function test_passwords_are_not_kept_in_the_session(): void
    {
        $form = ['email' => 'space@example.com', 'firstname' => 'Anna', 'lastname' => 'Bond', 'password' => 'Good-pass-1'];
        foreach (['Good-pass-1' => 'other', 'short' => 'short'] as $password => $again) {
            $this->post('/customer/create', ['password' => $password, 'password_confirmation' => $again] + $form)->assertSessionHasErrors();
            $this->assertSame(['email', 'firstname', 'lastname'], collect(session()->getOldInput())->keys()->sort()->values()->all());
        }
    }

    public function test_registration_login_and_logout(): void
    {
        $this->get('/customer/account')->assertRedirect('/customer/login');
        $form = ['email' => self::EMAIL, 'firstname' => 'Anna', 'lastname' => 'Bond', 'password' => self::PASSWORD];
        $this->post('/customer/create', $form + ['password_confirmation' => 'other'])->assertSessionHasErrors();
        $this->post('/customer/create', $form + ['password_confirmation' => self::PASSWORD])->assertRedirect('/customer/account');
        $this->get('/customer/account')->assertOk()->assertSee(self::EMAIL);
        $this->post('/customer/logout')->assertRedirect('/');
        $this->get('/customer/account')->assertRedirect('/customer/login');

        $this->post('/customer/login', ['email' => self::EMAIL, 'password' => 'wrong'])->assertSessionHasErrors();
        // to the page that the customer wanted
        $this->get('/customer/orders')->assertRedirect('/customer/login');
        $this->post('/customer/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])->assertRedirect('/customer/orders');
        $this->get('/customer/login')->assertRedirect('/customer/account');
    }

    public function test_the_cart_of_a_guest_goes_to_the_customer(): void
    {
        Customers::make()->register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
        $this->add('24-MB01', 2);
        $this->login();
        $this->get('/checkout/cart')->assertSee('$68.00');
        $this->post('/customer/logout');
        $this->get('/checkout/cart')->assertSee('You have no items in your shopping cart.');
        $this->login();
        $this->get('/checkout/cart')->assertSee('$68.00');
    }

    public function test_a_new_password_closes_other_sessions(): void
    {
        $customer = Customers::make()->register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
        $this->login();
        $form = ['password' => 'Another-pass-2', 'password_confirmation' => 'Another-pass-2'];
        $this->put('/customer/password', ['current_password' => 'wrong'] + $form)->assertSessionHasErrors();
        $this->put('/customer/password', ['current_password' => self::PASSWORD] + $form)->assertSessionHas('message');
        $this->get('/customer/account')->assertOk();
        // the same from another computer
        Customers::make()->setPassword($customer->refresh(), 'Third-pass-3');
        $this->get('/customer/account')->assertRedirect('/customer/login');
    }

    public function test_addresses(): void
    {
        Customers::make()->register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
        $this->login();
        $this->post('/customer/addresses', ['address' => ['city' => ''] + self::ADDRESS])->assertSessionHasErrors();
        $this->post('/customer/addresses', ['address' => self::ADDRESS, 'is_default' => 1])->assertRedirect('/customer/addresses');
        $id = DB::table('customer_address_entity')->orderByDesc('entity_id')->value('entity_id');
        $this->get("/customer/addresses/{$id}")->assertOk()->assertSee('Calder');
        $this->post("/customer/addresses/{$id}", ['address' => ['city' => 'Detroit'] + self::ADDRESS])->assertRedirect();
        $this->get('/customer/addresses')->assertSee('Detroit')->assertDontSee('Calder');
        $strange = DB::table('customer_address_entity')->where('entity_id', '<', $id)->value('entity_id');
        $this->get("/customer/addresses/{$strange}")->assertNotFound();
        $this->delete("/customer/addresses/{$id}")->assertRedirect();
        $this->get("/customer/addresses/{$id}")->assertNotFound();
    }

    public function test_orders(): void
    {
        Customers::make()->register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
        $this->login();
        $this->get('/customer/orders')->assertSee('You have placed no orders.');
        $this->add('24-MB01');
        $this->get('/checkout')->assertOk()->assertSee(self::EMAIL);
        $this->postJson('/checkout', ['address' => self::ADDRESS, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo', 'save_address' => 1])->assertOk();
        $number = DB::table('sales_order')->where('customer_email', self::EMAIL)->value('increment_id');
        $this->get('/customer/orders')->assertSee($number)->assertSee('$39.00');
        $this->get("/customer/orders/{$number}")->assertOk()->assertSee('Joust Duffle Bag');
        $this->get('/customer/addresses')->assertSee('Calder');
        // an order of somebody else
        $strange = DB::table('sales_order')->where('customer_email', '<>', self::EMAIL)->value('increment_id');
        if ($strange) {
            $this->get("/customer/orders/{$strange}")->assertNotFound();
        }
    }

    public function test_an_email_is_confirmed_when_magento_wants_it(): void
    {
        $this->setting('customer/create_account/confirm', 1);
        $letters = $this->app['mailer']->getSymfonyTransport();
        $form = ['email' => self::EMAIL, 'firstname' => 'Anna', 'lastname' => 'Bond', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD];
        $this->post('/customer/create', $form)->assertRedirect('/customer/login')->assertSessionHas('message');
        $this->get('/customer/account')->assertRedirect('/customer/login');
        $this->post('/customer/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])->assertSessionHasErrors();
        $this->postJson('/api/customer/token', ['email' => self::EMAIL, 'password' => self::PASSWORD])->assertStatus(401);
        $this->postJson('/api/customer', ['email' => 'app@example.com', 'password' => self::PASSWORD, 'first_name' => 'Anna', 'last_name' => 'Bond'])
            ->assertStatus(202)->assertJsonMissingPath('token');

        $this->assertCount(1, $letters->messages());
        $this->assertSame(1, preg_match('~/customer/confirm/\S+~', $letters->messages()[0]->getOriginalMessage()->getTextBody(), $found));
        $this->get(str_replace('signature=', 'signature=0', $found[0]))->assertForbidden();
        $this->get($found[0])->assertRedirect('/customer/account');
        $this->get('/customer/account')->assertOk()->assertSee(self::EMAIL);
        // only once
        $this->post('/customer/logout');
        $this->get($found[0])->assertRedirect('/customer/login')->assertSessionHasErrors();
        $this->post('/customer/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])->assertRedirect('/customer/account');
    }

    public function test_capitals_in_the_email_are_the_same_account(): void
    {
        Customers::make()->register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
        $this->post('/customer/login', ['email' => ucfirst(self::EMAIL), 'password' => self::PASSWORD])->assertRedirect('/customer/account');
        $this->post('/customer/logout');
        $form = ['email' => strtoupper(self::EMAIL), 'firstname' => 'Anna', 'lastname' => 'Bond', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD];
        $this->post('/customer/create', $form)->assertSessionHasErrors();
        $this->assertSame(1, DB::table('customer_entity')->whereRaw('lower(email) = ?', [self::EMAIL])->count());
    }

    public function test_a_forgotten_password(): void
    {
        Customers::make()->register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
        $letters = $this->app['mailer']->getSymfonyTransport();
        $answer = fn (string $email) => str_replace($email, '', $this->post('/customer/forgot', ['email' => $email])->assertRedirect('/customer/login')->getSession()->get('message'));
        $this->assertSame($answer('nobody@example.com'), $answer(self::EMAIL));
        $this->assertCount(1, $letters->messages());
        $text = $letters->messages()[0]->getOriginalMessage()->getTextBody();
        $this->assertSame(1, preg_match('~'.preg_quote(config('app.url')).'(/customer/reset/\S+)~', $text, $found), $text);
        $link = $found[1];

        $this->get($link)->assertOk()->assertSee('Set a New Password');
        $this->get(str_replace('signature=', 'signature=0', $link))->assertForbidden();
        $new = ['password' => 'Another-pass-2', 'password_confirmation' => 'Another-pass-2'];
        $this->post($link, ['password_confirmation' => 'other'] + $new)->assertSessionHasErrors();
        $this->post($link, $new)->assertRedirect('/customer/login');
        $this->post('/customer/login', ['email' => self::EMAIL, 'password' => 'Another-pass-2'])->assertRedirect('/customer/account');
        // only once, and not for ever
        $this->post($link, $new)->assertForbidden();
        $this->post('/customer/logout');
        $answer(self::EMAIL);
        preg_match('~/customer/reset/\S+~', $letters->messages()[1]->getOriginalMessage()->getTextBody(), $found);
        $this->travel(3)->hours();
        $this->get($found[0])->assertForbidden();
    }

    public function test_the_name_and_the_email(): void
    {
        Customers::make()->register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
        Customers::make()->register('other-'.self::EMAIL, self::PASSWORD, 'Other', 'One');
        $this->login();
        $this->put('/customer/profile', ['firstname' => 'Hanna', 'lastname' => 'Bond', 'email' => self::EMAIL])->assertSessionHas('message');
        $this->get('/customer/account')->assertSee('Hanna Bond');
        $new = ['firstname' => 'Hanna', 'lastname' => 'Bond', 'email' => 'new-'.self::EMAIL];
        $this->put('/customer/profile', $new)->assertSessionHasErrors();
        $this->put('/customer/profile', ['email' => 'other-'.self::EMAIL, 'current_password' => self::PASSWORD] + $new)->assertSessionHasErrors();
        $this->assertNotNull(Customers::make()->find(self::EMAIL));
        $this->put('/customer/profile', ['current_password' => self::PASSWORD] + $new);
        $this->get('/customer/account')->assertOk()->assertSee('new-'.self::EMAIL);
        $this->assertNull(Customers::make()->find(self::EMAIL));
    }

    public function test_a_wish_list(): void
    {
        $id = $this->id('MH01');
        $this->from('/chaz-kangeroo-hoodie.html')->post("/wishlist/{$id}")->assertRedirect('/customer/login');
        Customers::make()->register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
        $this->post('/customer/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])->assertRedirect('/chaz-kangeroo-hoodie.html');
        $this->post("/wishlist/{$id}")->assertSessionHas('message');
        $this->get('/wishlist')->assertOk()->assertSee('Chaz Kangeroo Hoodie');
        $item = DB::table('wishlist_item')->where('product_id', $id)->orderByDesc('wishlist_item_id')->value('wishlist_item_id');
        $this->delete("/wishlist/{$item}");
        $this->get('/wishlist')->assertSee('You have no items in your wish list.');
    }

    public function test_the_newsletter(): void
    {
        $status = fn () => (int) DB::table('newsletter_subscriber')->where('subscriber_email', self::EMAIL)->value('subscriber_status');
        $this->post('/newsletter', ['email' => 'wrong'])->assertSessionHasErrors();
        $this->post('/newsletter', ['email' => self::EMAIL])->assertSessionHas('message');
        $this->assertSame(1, $status());
        $this->post('/newsletter', ['off' => 1])->assertSessionHasErrors();
        Customers::make()->register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
        $this->login();
        $this->get('/customer/account')->assertSee('You are subscribed');
        $this->post('/newsletter', ['off' => 1]);
        $this->assertSame(3, $status());
        $this->post('/newsletter');
        $this->assertSame(1, $status());
    }

    public function test_the_same_order_once_more(): void
    {
        Customers::make()->register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
        $this->login();
        $options = DB::table('eav_attribute as a')->join('catalog_product_entity_int as v', 'v.attribute_id', '=', 'a.attribute_id')
            ->where('v.entity_id', $this->id('MH01-M-Black'))->where('v.store_id', 0)->whereIn('a.attribute_code', ['color', 'size'])->pluck('v.value', 'a.attribute_code')->all();
        $this->add('MH01', 1, $options)->assertOk();
        $this->add('24-MB01', 2)->assertOk();
        $this->postJson('/checkout', ['address' => self::ADDRESS, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo'])->assertOk();
        $number = DB::table('sales_order')->where('customer_email', self::EMAIL)->value('increment_id');
        $this->get("/customer/orders/{$number}")->assertSee('Reorder');
        $this->post("/customer/orders/{$number}/again")->assertRedirect('/checkout/cart')->assertSessionHasNoErrors();
        $this->get('/checkout/cart')->assertSee('$120.00')->assertSee('MH01-M-Black');
        // one of the products is sold out
        DB::table('cataloginventory_stock_item')->where('product_id', $this->id('24-MB01'))->update(['qty' => 0, 'is_in_stock' => 0]);
        $this->post("/customer/orders/{$number}/again")->assertSessionHasErrors();
        $this->post('/customer/orders/999999999/again')->assertSessionHasErrors();
    }

    public function test_the_api_is_the_same_store(): void
    {
        Customers::make()->register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
        $token = $this->postJson('/api/customer/token', ['email' => self::EMAIL, 'password' => self::PASSWORD])->assertOk()->json('token');
        $this->getJson('/api/customer')->assertUnauthorized();
        $this->withToken($token)->getJson('/api/customer')->assertOk()->assertJsonPath('email', self::EMAIL);
        $this->withToken($token)->postJson('/api/carts/mine/items', ['sku' => '24-MB01', 'qty' => 2])->assertOk();
        $this->login();
        $this->get('/checkout/cart')->assertSee('$68.00');
    }

    private function login(): void
    {
        $this->post('/customer/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])->assertRedirect();
    }

    public function test_two_clicks_on_the_registration(): void
    {
        // the other request makes the account after this one has looked for it
        $isFirst = true;
        Event::listen(CustomerRegistering::class, function () use (&$isFirst) {
            if ($isFirst) {
                $isFirst = false;
                Customers::make()->register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
            }
        });
        $form = ['email' => self::EMAIL, 'firstname' => 'Anna', 'lastname' => 'Bond', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD];
        $this->post('/customer/create', $form)->assertRedirect()->assertSessionHasErrors();
        $this->assertSame(1, DB::table('customer_entity')->where('email', self::EMAIL)->count());
    }

    public function test_an_order_is_there_when_its_address_cannot_be_saved(): void
    {
        $customer = Customers::make()->register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
        $this->post('/customer/login', ['email' => self::EMAIL, 'password' => self::PASSWORD]);
        $this->add('24-MB01')->assertOk();
        $this->app->instance(Addresses::class, new class extends Addresses
        {
            public function save(CustomerEntity $customer, array $address, ?int $id = null, bool $isDefault = false): int
            {
                throw new ModuleException('Not now');
            }
        });
        $this->postJson('/checkout', ['address' => self::ADDRESS, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo', 'save_address' => 1])
            ->assertOk()->assertJsonPath('url', route('checkout.success'));
        $this->assertSame(1, DB::table('sales_order')->where('customer_id', $customer->entity_id)->count());
    }
}
