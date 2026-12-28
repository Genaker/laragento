<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Laragento\Modules\Customers;
use Tests\TestCase;

class AccountTest extends TestCase
{
    private const EMAIL = 'store-tests@example.com';
    private const PASSWORD = 'Strong-pass-1';

    public function test_registration_login_and_logout(): void
    {
        $this->get('/customer/account')->assertRedirect('/customer/login');
        $form = ['email' => self::EMAIL, 'firstname' => 'Anna', 'lastname' => 'Bond', 'password' => self::PASSWORD];
        $this->post('/customer/create', $form + ['password_again' => 'other'])->assertSessionHasErrors();
        $this->post('/customer/create', $form + ['password_again' => self::PASSWORD])->assertRedirect('/customer/account');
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
        Customers::register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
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
        $customer = Customers::register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
        $this->login();
        $form = ['password' => 'Another-pass-2', 'password_again' => 'Another-pass-2'];
        $this->put('/customer/password', ['current_password' => 'wrong'] + $form)->assertSessionHasErrors();
        $this->put('/customer/password', ['current_password' => self::PASSWORD] + $form)->assertSessionHas('message');
        $this->get('/customer/account')->assertOk();
        // the same from another computer
        Customers::setPassword($customer->refresh(), 'Third-pass-3');
        $this->get('/customer/account')->assertRedirect('/customer/login');
    }

    public function test_addresses(): void
    {
        Customers::register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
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
        Customers::register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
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

    public function test_the_api_is_the_same_store(): void
    {
        Customers::register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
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
}
