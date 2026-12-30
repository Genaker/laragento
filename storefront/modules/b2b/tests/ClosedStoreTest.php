<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laragento\B2B\Companies;
use Laragento\Models\CustomerEntity;
use Laragento\Modules\Tokens;
use Tests\Enterprise;
use Tests\TestCase;

/** The store is only for customers, and an admin approves them */
class ClosedStoreTest extends TestCase
{
    use Enterprise;

    private const FORM = ['firstname' => 'Anna', 'lastname' => 'Bond', 'email' => 'new@example.com', 'company' => 'ACME', 'telephone' => '555-1234', 'message' => 'We sell bags'];

    protected function features(): string
    {
        return 'login-only,approval';
    }

    public function test_a_visitor_sees_only_the_login(): void
    {
        foreach (['/', '/gear/bags.html', '/joust-duffle-bag.html', '/catalogsearch/result?q=bag', '/checkout', '/checkout/cart', '/sitemap.xml', '/no-such-page', '/privacy-policy-cookie-restriction-mode'] as $page) {
            $this->get($page)->assertRedirect('/customer/login');
        }
        $this->getJson('/search/suggest?q=bag')->assertUnauthorized();
        $this->add('24-MB01')->assertUnauthorized();
        // no menu with categories on the pages that are open
        foreach (['/customer/login', '/customer/create', '/customer/forgot', '/contact'] as $page) {
            $this->get($page)->assertOk()->assertDontSee('/gear.html');
        }
        $this->get('/robots.txt')->assertOk();
        $this->get('/manage/login')->assertOk();
        // without the panel its empty address opens nothing
        config(['admin.path' => '']);
        $this->get('/')->assertRedirect('/customer/login');
        config(['admin.path' => 'manage']);
        config(['b2b.open_pages' => ['privacy-policy-cookie-restriction-mode']]);
        $this->get('/privacy-policy-cookie-restriction-mode')->assertOk();

        $bag = $this->id('24-MB01');
        $this->getJson("/api/products/{$bag}")->assertNotFound();
        $this->assertSame([], $this->getJson('/api/categories')->assertOk()->json('data') ?? []);
        $this->assertSame(0, $this->getJson('/api/search?q=bag')->assertOk()->json('total'));
    }

    public function test_a_request_is_approved(): void
    {
        $this->get('/customer/create')->assertOk()->assertSee('Request an Account')->assertDontSee('type="password"', false);
        $this->post('/customer/create', ['email' => 'wrong'] + self::FORM)->assertSessionHasErrors('email');
        $this->post('/customer/create', self::FORM)->assertRedirect('/customer/login');
        // the same one again changes the row
        $this->post('/customer/create', ['message' => 'And watches'] + self::FORM)->assertRedirect('/customer/login');
        $this->assertSame(1, DB::table('laragento_account_request')->count());
        $this->assertFalse(DB::table('customer_entity')->where('email', 'new@example.com')->exists());
        $id = (int) DB::table('laragento_account_request')->value('id');
        // not through the API either
        $this->postJson('/api/customer', ['email' => 'new@example.com', 'password' => 'Strong-pass-1', 'first_name' => 'Anna', 'last_name' => 'Bond'])->assertStatus(422);
        $this->post("/manage/account-requests/{$id}/approve", self::FORM + ['group' => 1])->assertRedirect('/manage/login');

        $this->admin();
        $this->getJson('/manage/account-requests/data')->assertOk()->assertSee('new@example.com')->assertSee('Waiting');
        $this->get("/manage/account-requests/{$id}")->assertOk()->assertSee('And watches')->assertSee('value="ACME"', false);
        // the admin corrects the name
        $to = $this->post("/manage/account-requests/{$id}/approve", ['firstname' => 'Ann', 'group' => 2] + self::FORM)->assertSessionHasNoErrors()->headers->get('Location');
        $customer = CustomerEntity::findOrFail((int) basename($to));
        $this->assertSame(['Ann', 2, 'ACME'], [$customer->firstname, (int) $customer->group_id, app(Companies::class)->ofCustomer($customer->entity_id)->name]);
        $this->get($to)->assertOk()->assertSee('new@example.com')->assertSee('The customer gets a letter with a link to set the password');
        // only once
        $this->post("/manage/account-requests/{$id}/approve", self::FORM + ['group' => 1]);
        $this->assertSame('This request is decided already', session('errors')->first());
        $this->post("/manage/account-requests/{$id}/reject");
        $this->assertSame('This request is decided already', session('errors')->first());

        // the customer sets the password with the link and comes in
        $this->app->terminate();
        preg_match('~https?://[^/]+(/customer/reset/\S+)~', $this->letters(), $link);
        $this->post($link[1], ['password' => 'Strong-pass-1', 'password_confirmation' => 'Strong-pass-1'])->assertRedirect('/customer/login');
        $this->get('/joust-duffle-bag.html')->assertRedirect('/customer/login');
        $this->post('/customer/login', ['email' => 'new@example.com', 'password' => 'Strong-pass-1'])->assertRedirect('/joust-duffle-bag.html');
        $this->get('/')->assertOk()->assertSee('/gear.html');
        $this->add('24-MB01')->assertOk();
        $token = Tokens::make()->issue(CustomerEntity::findOrFail($customer->entity_id));
        $this->post('/customer/logout');
        $this->get('/')->assertRedirect('/customer/login');
        $this->getJson("/api/products/{$this->id('24-MB01')}", ['Authorization' => "Bearer {$token}"])->assertOk();
    }

    public function test_a_request_is_rejected(): void
    {
        $this->post('/customer/create', self::FORM);
        $id = (int) DB::table('laragento_account_request')->value('id');
        $this->admin();
        $this->post("/manage/account-requests/{$id}/reject", ['answer' => 'Only for shops'])->assertRedirect();
        $this->get("/manage/account-requests/{$id}")->assertOk()->assertSee('Rejected')->assertSee('Only for shops')->assertDontSee('/approve');
        $this->app->terminate();
        $this->assertStringContainsString('Only for shops', $this->letters());
        $this->assertFalse(DB::table('customer_entity')->where('email', 'new@example.com')->exists());
        // they may ask again
        $this->post('/customer/create', self::FORM)->assertRedirect('/customer/login');
        $this->assertSame(2, DB::table('laragento_account_request')->count());
    }

    public function test_the_admin_makes_a_customer(): void
    {
        $this->admin();
        $this->get('/manage/account-requests')->assertOk()->assertSee('New customer without a request');
        $fields = ['firstname' => 'Anna', 'lastname' => 'Bond', 'email' => 'new@example.com', 'company' => '', 'group' => 1, 'store' => 1];
        $this->post('/manage/account-requests', ['group' => 0] + $fields)->assertSessionHasErrors('group');
        $this->post('/manage/account-requests', $fields)->assertSessionHasNoErrors()->assertRedirectContains('/manage/customers/');
        $this->assertSame(1, DB::table('customer_entity')->where('email', 'new@example.com')->count());
        $this->post('/manage/account-requests', $fields);
        $this->assertSame('There is an account with this e-mail already', session('errors')->first());
        $this->post('/customer/create', self::FORM);
        $this->assertSame('There is an account with this e-mail already', session('errors')->first());
    }

    public function test_an_admin_without_the_right(): void
    {
        $this->post('/customer/create', self::FORM);
        $id = (int) DB::table('laragento_account_request')->value('id');
        $this->admin('Magento_Sales::sales_order');
        $this->get('/manage/account-requests')->assertForbidden();
        $this->post("/manage/account-requests/{$id}/approve", self::FORM + ['group' => 1])->assertForbidden();
        $this->post("/manage/account-requests/{$id}/reject")->assertForbidden();
        $this->post('/manage/account-requests', self::FORM + ['group' => 1, 'store' => 1])->assertForbidden();
    }

    private function letters(): string
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()->map(fn ($letter) => quoted_printable_decode($letter->toString()))->implode("\n");
    }
}
