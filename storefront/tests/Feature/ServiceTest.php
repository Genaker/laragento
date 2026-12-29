<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laragento\Modules\Customers;
use Tests\TestCase;

/** What a visitor needs besides buying: contact, an old order, terms, "tell me when", and the check against robots */
class ServiceTest extends TestCase
{
    private const EMAIL = 'laragento-service@example.com';

    private const PASSWORD = 'Strong-pass-1';

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'array']);
    }

    public function test_contact(): void
    {
        $this->setting('contact/email/recipient_email', 'boss@example.com');
        $this->get('/')->assertSee(route('contact'))->assertSee(route('guest.form'));
        $this->get('/contact')->assertOk()->assertSee('Contact Us')->assertDontSee('data-captcha', false);
        $body = ['name' => 'Anna', 'email' => self::EMAIL, 'comment' => 'Where is it?'];
        $this->post('/contact', $body)->assertRedirect('/contact')->assertSessionHas('message');
        $this->assertSame('boss@example.com', $this->mails()[0]->getTo()[0]->getAddress());
        // a robot thinks that it was sent
        $this->post('/contact', $body + ['hideit' => 'x'])->assertRedirect('/contact')->assertSessionHasNoErrors();
        $this->from('/contact')->post('/contact', ['comment' => ''] + $body)->assertRedirect('/contact')->assertSessionHasErrors();
        $this->assertCount(1, $this->mails());
        // the mail server is broken: the visitor keeps the text
        config(['mail.default' => 'broken', 'mail.mailers.broken' => ['transport' => 'nothing']]);
        $this->from('/contact')->post('/contact', $body)->assertRedirect('/contact')->assertSessionHasErrors()->assertSessionHasInput('comment');
        $this->setting('contact/contact/enabled', 0);
        $this->get('/contact')->assertNotFound();
    }

    public function test_an_order_without_an_account(): void
    {
        $this->add('24-MB01')->assertOk();
        $this->postJson('/checkout', $this->order())->assertOk();
        $order = DB::table('sales_order')->where('customer_email', self::EMAIL)->first();
        DB::table('sales_shipment')->insert(['store_id' => 1, 'order_id' => $order->entity_id, 'increment_id' => 'TEST-S1', 'total_qty' => 1]);
        $shipment = DB::table('sales_shipment')->where('increment_id', 'TEST-S1')->value('entity_id');
        foreach (['ups' => '1Z 999', 'custom' => 'OWN-7'] as $carrier => $number) {
            DB::table('sales_shipment_track')->insert(['parent_id' => $shipment, 'order_id' => $order->entity_id, 'carrier_code' => $carrier, 'title' => strtoupper($carrier), 'track_number' => $number]);
        }
        $this->get('/sales/guest/view')->assertRedirect('/sales/guest/form');
        $this->get('/sales/guest/form')->assertOk();
        $right = ['number' => $order->increment_id, 'lastname' => 'bond', 'proof' => self::EMAIL];
        $this->from('/sales/guest/form')->post('/sales/guest/form', ['proof' => 'other@example.com'] + $right)->assertRedirect('/sales/guest/form')->assertSessionHasErrors();
        $this->get('/sales/guest/view')->assertRedirect('/sales/guest/form');
        $this->post('/sales/guest/form', $right)->assertRedirect('/sales/guest/view');
        $this->get('/sales/guest/view')->assertOk()->assertSee('Joust Duffle Bag')->assertSee('Shipment #TEST-S1')->assertSee('tracknum=1Z%20999', false)
            ->assertSee('<b>OWN-7</b>', false)->assertDontSee('Reorder');
    }

    public function test_the_order_in_the_account_and_the_letter_about_an_invoice(): void
    {
        $this->login();
        $this->add('24-MB01')->assertOk();
        $this->postJson('/checkout', $this->order())->assertOk();
        $order = DB::table('sales_order')->where('customer_email', self::EMAIL)->first();
        DB::table('sales_invoice')->insert(['store_id' => 1, 'order_id' => $order->entity_id, 'increment_id' => 'TEST-I1', 'state' => 2, 'grand_total' => 39, 'order_currency_code' => 'USD']);
        $this->get("/customer/orders/{$order->increment_id}")->assertOk()->assertSee('Invoice #TEST-I1')->assertSee('Reorder');
        $sent = count($this->mails());
        $this->artisan('laragento:emails:send', ['type' => 'invoice', 'number' => 'TEST-I1'])->assertSuccessful();
        $this->artisan('laragento:emails:send', ['type' => 'invoice', 'number' => 'TEST-I1'])->assertFailed();
        $this->artisan('laragento:emails:send', ['type' => 'other', 'number' => 'TEST-I1'])->assertFailed();
        $this->assertCount($sent + 1, $this->mails());
    }

    public function test_terms_and_conditions(): void
    {
        DB::table('checkout_agreement')->update(['is_active' => 0]);
        $id = DB::table('checkout_agreement')->insertGetId(['name' => 'Terms', 'content' => 'Be <kind>', 'checkbox_text' => 'I agree', 'is_active' => 1, 'is_html' => 0, 'mode' => 1], 'agreement_id');
        DB::table('checkout_agreement_store')->insert(['agreement_id' => $id, 'store_id' => 0]);
        $this->add('24-MB01')->assertOk();
        $this->get('/checkout')->assertOk()->assertDontSee('agreements[]', false);
        $this->setting('checkout/options/enable_agreements', 1);
        $this->get('/checkout')->assertOk()->assertSee('agreements[]', false)->assertSee('Be &lt;kind&gt;', false);
        $this->postJson('/checkout', $this->order())->assertStatus(422)->assertJsonPath('message', 'Agree to the terms and conditions before you place the order');
        $this->postJson('/checkout', ['agreements' => [$id]] + $this->order())->assertOk();
    }

    public function test_tell_me_when(): void
    {
        $page = '/joust-duffle-bag.html';
        $button = route('alerts.add', ['price', $this->id('24-MB01')]);
        $this->get($page)->assertDontSee($button);
        $this->setting('catalog/productalert/allow_price', 1);
        $this->get($page)->assertSee($button)->assertDontSee(route('alerts.add', ['stock', $this->id('24-MB01')]));
        // a guest logs in and comes back to the product
        $this->from($page)->post($button)->assertRedirect('/customer/login');
        $this->login(url($page));
        $this->from($page)->post($button)->assertRedirect($page)->assertSessionHas('message');
        $this->get('/customer/alerts')->assertOk()->assertSee('Joust Duffle Bag')->assertSee('Lower price');
        $this->get('/productalert/unsubscribe/price/product/1/')->assertRedirect('/customer/alerts');
        $this->delete('/customer/alerts/price/'.$this->id('24-MB01'))->assertRedirect('/customer/alerts');
        $this->assertSame(0, DB::table('product_alert_price')->where('product_id', $this->id('24-MB01'))->count());
    }

    public function test_captcha(): void
    {
        $keys = ['captcha.services.turnstile.key' => 'site-key', 'captcha.services.turnstile.secret' => 'the-secret'];
        config($keys);
        Http::preventStrayRequests();
        Http::fake(['challenges.cloudflare.com/*' => fn ($request) => Http::response(['success' => $request['response'] === 'good' && $request['secret'] === 'the-secret']),
            'www.google.com/*' => Http::response(['success' => true])]);
        $this->get('/contact')->assertSee('data-captcha="turnstile" data-key="site-key"', false)->assertDontSee('the-secret');
        foreach (['/customer/login', '/customer/create', '/customer/forgot', '/sales/guest/form', '/joust-duffle-bag.html'] as $page) {
            $this->get($page)->assertSee('data-captcha', false);
        }
        $body = ['name' => 'Anna', 'email' => self::EMAIL, 'comment' => 'Hello'];
        foreach ([[], ['cf-turnstile-response' => 'bad'], ['cf-turnstile-response' => ['good']]] as $answer) {
            $this->from('/contact')->post('/contact', $body + $answer)->assertSessionHasErrors();
        }
        $this->assertCount(0, $this->mails());
        $this->post('/contact', $body + ['cf-turnstile-response' => 'good'])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->mails());
        foreach (['/customer/login', '/customer/create', '/customer/forgot', '/sales/guest/form', '/review/'.$this->id('24-MB01')] as $form) {
            $this->postJson($form)->assertStatus(422)->assertJsonPath('message', 'Confirm that you are not a robot');
        }

        // the checkout only when it is in the list
        $this->add('24-MB01')->assertOk();
        $this->get('/checkout')->assertDontSee('data-captcha', false);
        config(['captcha.forms' => ['checkout']]);
        $this->get('/checkout')->assertSee('data-captcha', false);
        $this->postJson('/checkout', $this->order())->assertStatus(422);
        $this->postJson('/checkout', ['cf-turnstile-response' => 'good'] + $this->order())->assertOk();

        // with the keys of both the setting chooses, and without it the first one
        config(['captcha.forms' => ['contact'], 'captcha.services.recaptcha.key' => 'google-key', 'captcha.services.recaptcha.secret' => 'x']);
        $this->get('/contact')->assertSee('google-key');
        config(['captcha.use' => 'turnstile']);
        $this->get('/contact')->assertSee('site-key')->assertDontSee('google-key');
    }

    public function test_captcha_that_does_not_answer(): void
    {
        config(['captcha.services.recaptcha.key' => 'k', 'captcha.services.recaptcha.secret' => 's']);
        Http::fake(['www.google.com/*' => Http::response('', 503)]);
        $this->postJson('/contact', ['name' => 'Anna', 'email' => self::EMAIL, 'comment' => 'x', 'g-recaptcha-response' => 'good'])->assertStatus(422)->assertSee('does not answer');
        $this->assertCount(0, $this->mails());
    }

    private function login(?string $next = null): void
    {
        Customers::make()->register(self::EMAIL, self::PASSWORD, 'Anna', 'Bond');
        $answer = $this->post('/customer/login', ['email' => self::EMAIL, 'password' => self::PASSWORD]);
        $answer->assertRedirect($next ?? '/customer/account');
    }

    private function order(): array
    {
        return ['email' => self::EMAIL, 'address' => self::ADDRESS, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo', 'key' => 'service'];
    }

    private function mails(): array
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()->map(fn ($one) => $one->getOriginalMessage())->all();
    }
}
