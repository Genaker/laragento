<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Laragento\B2B\Companies;
use Laragento\B2B\OrderApprovals;
use Laragento\B2B\PaymentTerms;
use Laragento\B2B\Role;
use Laragento\Models\CustomerEntity;
use Laragento\Modules\Customers;
use Laragento\Modules\Orders;
use Tests\Enterprise;
use Tests\TestCase;

/** What a company may do with its orders: the smallest one, its addresses, paying later, the approval of a supervisor */
class CompanyOrdersTest extends TestCase
{
    use Enterprise;

    private int $company;

    private CustomerEntity $boss;

    private CustomerEntity $buyer;

    protected function features(): string
    {
        return 'b2b,order-approval';
    }

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('salesrule')->update(['is_active' => 0]);
        [$this->boss, $this->buyer] = array_map(fn ($name) => Customers::make()->register(strtolower($name).'@example.com', 'Strong-pass-1', $name, 'Bond', 1), ['Boss', 'Buyer']);
        $this->company = app(Companies::class)->create('ACME');
        app(Companies::class)->assign($this->boss->entity_id, $this->company);
        app(Companies::class)->assign($this->buyer->entity_id, $this->company);
    }

    public function test_the_smallest_order(): void
    {
        $this->rules(['min_order' => 100]);
        $this->enter($this->buyer);
        $this->add('24-MB01', 2)->assertOk();
        $this->get('/checkout/cart')->assertOk()->assertSee('The smallest order is $100.00')->assertSee('$32.00');
        $this->order()->assertStatus(422)->assertSee('The smallest order is $100.00');
        $this->add('24-MB01')->assertOk();
        $this->get('/checkout/cart')->assertDontSee('The smallest order is');
        $this->order()->assertOk();

        // the general one is for companies too, and an own 0 is no minimum
        config(['b2b.min_order' => 500]);
        $this->rules(['min_order' => null]);
        $this->add('24-MB01')->assertOk();
        $this->order()->assertStatus(422);
        $this->rules(['min_order' => 0]);
        $this->order()->assertOk();
        $this->rules(['min_order' => null]);
        app(Companies::class)->assign($this->buyer->entity_id, null);
        $this->add('24-MB01')->assertOk();
        $this->order()->assertOk();
    }

    public function test_addresses_of_the_company(): void
    {
        app(Companies::class)->setRole($this->boss->entity_id, Role::Supervisor);
        $this->enter($this->boss);
        $this->post('/customer/company/addresses', ['address' => ['street' => '7 Dock Rd']])->assertSessionHasErrors();
        $this->post('/customer/company/addresses', ['address' => ['street' => '7 Dock Rd', 'city' => 'Austin', 'region' => 'TX', 'postcode' => '78701', 'country_id' => 'US', 'telephone' => '555']])->assertSessionHasNoErrors();
        $this->get('/customer/company')->assertOk()->assertSee('7 Dock Rd')->assertSee('Texas');
        $id = DB::table('laragento_company_address')->where('company_id', $this->company)->value('id');

        $this->enter($this->buyer);
        $this->delete("/customer/company/addresses/{$id}")->assertNotFound();
        $this->add('24-MB01')->assertOk();
        $this->get('/checkout')->assertOk()->assertSee('7 Dock Rd')->assertSee("value=\"company-{$id}\"", false);
        $this->order(['address' => null, 'address_id' => "company-{$id}"])->assertOk();
        $address = DB::table('sales_order_address')->where(['parent_id' => DB::table('sales_order')->max('entity_id'), 'address_type' => 'shipping'])->first();
        $this->assertSame(['7 Dock Rd', 'Buyer', 'ACME', 'Texas'], [$address->street, $address->firstname, $address->company, $address->region]);
        // not in the own address book, and nothing for others
        $this->get('/customer/address')->assertDontSee('7 Dock Rd');
        app(Companies::class)->assign($this->buyer->entity_id, null);
        $this->add('24-MB01')->assertOk();
        $this->order(['address' => null, 'address_id' => "company-{$id}"])->assertStatus(422);

        $this->admin();
        $this->get("/manage/companies/{$this->company}")->assertOk()->assertSee('7 Dock Rd');
        $this->delete("/manage/companies/{$this->company}/addresses/{$id}")->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('laragento_company_address')->where('company_id', $this->company)->count());
    }

    public function test_paying_later(): void
    {
        $this->enter($this->buyer);
        $this->add('24-MB01')->assertOk();
        $later = ['payment' => 'purchaseorder', 'details' => ['po_number' => 'PO-77']];
        $this->get('/checkout')->assertOk()->assertDontSee('Pay later by invoice');
        $this->order($later)->assertStatus(422);

        $this->admin();
        $this->put("/manage/companies/{$this->company}/rules", ['payment_days' => 30, 'credit_limit' => 60])->assertSessionHasNoErrors();
        $this->get('/checkout')->assertSee('Pay later by invoice')->assertSee('within 30 days')->assertSee('$60.00');
        $this->order(['details' => []] + $later)->assertStatus(422)->assertSee('purchase order');
        $number = $this->number($this->order($later)->assertOk());
        $payment = DB::table('sales_order as o')->join('sales_order_payment as p', 'p.parent_id', '=', 'o.entity_id')->where('o.increment_id', $number)->first(['p.method', 'p.po_number', 'o.state', 'o.entity_id']);
        $this->assertSame(['purchaseorder', 'PO-77', 'new'], [$payment->method, $payment->po_number, $payment->state]);
        $due = now()->addDays(30)->toDateString();
        $this->get("/customer/orders/{$number}")->assertOk()->assertSee($due);
        $this->assertTrue(DB::table('sales_order_status_history')->where('parent_id', $payment->entity_id)->where('comment', "Pay until: {$due}")->exists());
        $this->get("/manage/orders/{$payment->entity_id}")->assertOk()->assertSee($due)->assertSee('PO-77');
        $this->get("/manage/companies/{$this->company}")->assertOk()->assertSee('$39.00');
        // who leaves the company leaves the debt in it
        app(Companies::class)->assign($this->buyer->entity_id, null);
        $this->assertSame(39.0, app(PaymentTerms::class)->owed($this->company));
        app(Companies::class)->assign($this->buyer->entity_id, $this->company);

        // 39 are not paid yet, so another 39 are over the limit until the money comes
        $this->add('24-MB01')->assertOk();
        $this->get('/checkout')->assertSee('$21.00');
        $this->order($later)->assertStatus(422)->assertSee('credit limit');
        DB::table('sales_order')->where('entity_id', $payment->entity_id)->update(['base_total_paid' => 39]);
        $this->assertSame(0.0, app(PaymentTerms::class)->owed($this->company));
        $this->order($later)->assertOk();
    }

    public function test_an_order_waits_for_the_supervisor(): void
    {
        $this->enter($this->buyer);
        $this->add('24-MB01')->assertOk();
        $this->assertSame('new', $this->state($this->number($this->order()->assertOk())), 'nobody could approve it');

        app(Companies::class)->setRole($this->boss->entity_id, Role::Supervisor);
        $this->add('24-MB01')->assertOk();
        $this->get('/checkout')->assertSee('A supervisor of your company must approve this order');
        $first = $this->number($this->order()->assertOk());
        $this->add('24-MB04')->assertOk();
        $second = $this->number($this->order()->assertOk());
        $this->assertSame(['holded', 'holded'], [$this->state($first), $this->state($second)]);
        $this->get("/customer/orders/{$first}")->assertOk()->assertSee('Approval of the company')->assertSee('Waiting');
        $this->post("/customer/company/customers/{$this->buyer->entity_id}/orders/{$first}/approve")->assertNotFound();

        $this->enter($this->boss);
        $this->get('/customer/company')->assertOk()->assertSee('Wait for your approval: 2')->assertSee($first);
        $page = "/customer/company/customers/{$this->buyer->entity_id}/orders";
        $this->get("{$page}/{$first}")->assertOk()->assertSee('This order waits for your approval');
        $this->post("{$page}/{$first}/approve")->assertSessionHasNoErrors();
        $this->post("{$page}/{$second}/reject", ['comment' => 'Too many bags'])->assertSessionHasNoErrors();
        $this->assertSame(['new', 'canceled'], [$this->state($first), $this->state($second)]);
        $this->assertSame('pending', DB::table('sales_order')->where('increment_id', $first)->value('status'));
        $this->post("{$page}/{$first}/reject")->assertSessionHasErrors();
        $this->get('/customer/company')->assertDontSee('Wait for your approval');
        // the history of the order, which Magento shows too, says who has decided
        $this->assertTrue(DB::table('sales_order_status_history')->where('comment', 'like', 'Approved by Boss Bond (boss@example.com)%')->exists());
        $this->assertTrue(DB::table('sales_order_status_history')->where('comment', 'like', 'Rejected by Boss Bond%Too many bags')->exists());
        $this->get("{$page}/{$second}")->assertSee('Too many bags')->assertSee('Rejected');
        // the own orders of a supervisor do not wait
        $this->add('24-MB01')->assertOk();
        $this->assertSame('new', $this->state($this->number($this->order()->assertOk())));
    }

    public function test_an_approver_decides_and_a_viewer_does_not(): void
    {
        $viewer = Customers::make()->register('viewer@example.com', 'Strong-pass-1', 'Viewer', 'Bond', 1);
        app(Companies::class)->assign($viewer->entity_id, $this->company);
        app(Companies::class)->setRole($viewer->entity_id, Role::Viewer);
        app(Companies::class)->setRole($this->boss->entity_id, Role::Approver);
        $this->enter($this->buyer);
        $this->add('24-MB01')->assertOk();
        $number = $this->number($this->order()->assertOk());
        $this->assertSame('holded', $this->state($number));
        $page = "/customer/company/customers/{$this->buyer->entity_id}/orders/{$number}";
        $this->enter($viewer);
        $this->get('/customer/company')->assertOk()->assertSee($number)->assertDontSee('Wait for your approval');
        $this->get($page)->assertOk()->assertDontSee('This order waits for your approval');
        $this->post("{$page}/approve")->assertForbidden();
        $this->post("{$page}/reject")->assertForbidden();
        $this->assertSame('holded', $this->state($number));
        // who cannot order does not ask for prices either
        $this->add('24-MB01')->assertOk();
        $this->post('/customer/quotes')->assertSessionHasErrors();
        $this->assertSame(0, DB::table('laragento_quote_request')->count());
        $this->enter($this->boss);
        $this->post("{$page}/approve")->assertSessionHasNoErrors();
        $this->assertSame('new', $this->state($number));
    }

    public function test_an_order_of_who_has_left_the_company(): void
    {
        app(Companies::class)->setRole($this->boss->entity_id, Role::Supervisor);
        $this->enter($this->buyer);
        $this->add('24-MB01')->assertOk();
        $first = $this->number($this->order()->assertOk());
        $this->add('24-MB01')->assertOk();
        $second = $this->number($this->order()->assertOk());
        app(Companies::class)->assign($this->buyer->entity_id, null);

        $this->enter($this->boss);
        $page = "/customer/company/customers/{$this->buyer->entity_id}/orders";
        $this->get('/customer/company')->assertOk()->assertSee('Wait for your approval: 2');
        $this->get("{$page}/{$first}")->assertOk()->assertSee('This order waits for your approval')->assertSee('buyer@example.com');
        $this->post("{$page}/{$first}/approve")->assertSessionHasNoErrors();
        $this->assertSame(['new', 'holded'], [$this->state($first), $this->state($second)]);
        // not the orders of somebody else
        $this->get("/customer/company/customers/{$this->buyer->entity_id}/orders/000000001")->assertNotFound();

        // without the company nobody could approve, so the order goes on
        $this->admin();
        $this->delete("/manage/companies/{$this->company}")->assertSessionHasNoErrors();
        $this->assertSame('new', $this->state($second));
        $this->assertFalse(DB::table('laragento_order_approval')->where('number', $second)->exists());
    }

    public function test_only_large_orders_wait(): void
    {
        app(Companies::class)->setRole($this->boss->entity_id, Role::Supervisor);
        $this->rules(['approval_from' => 100]);
        $this->enter($this->buyer);
        $this->add('24-MB01')->assertOk();
        $this->assertSame('new', $this->state($this->number($this->order()->assertOk())));
        $this->add('24-MB01', 3)->assertOk();
        $number = $this->number($this->order()->assertOk());
        $this->assertSame('holded', $this->state($number));
        // "Unhold" in Magento is enough
        Orders::make()->release($number);
        $this->assertCount(0, app(OrderApprovals::class)->waiting($this->company));
    }

    private function rules(array $rules): void
    {
        app(Companies::class)->setRules($this->company, $rules);
    }

    private function order(array $fields = [])
    {
        return $this->postJson('/checkout', $fields + ['address' => self::ADDRESS, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo', 'key' => uniqid()]);
    }

    private function number($answer): string
    {
        return (string) session('order');
    }

    private function state(string $number): string
    {
        return DB::table('sales_order')->where('increment_id', $number)->value('state');
    }

    private function enter(CustomerEntity $customer): void
    {
        $this->post('/customer/logout');
        $this->app->forgetScopedInstances();
        $this->post('/customer/login', ['email' => $customer->email, 'password' => 'Strong-pass-1'])->assertSessionHasNoErrors();
    }

    public function test_wrong_names_in_the_admin_panel(): void
    {
        $this->admin();
        $address = ['street' => '7 Dock Rd', 'city' => 'Austin', 'region' => 'TX', 'postcode' => '78701', 'country_id' => 'US', 'telephone' => '555'];
        $this->post("/manage/companies/{$this->company}/addresses", ['address' => ['firstname' => ['a'], 'lastname' => str_repeat('b', 300)] + $address])->assertRedirect()->assertSessionHasNoErrors();
        $saved = DB::table('laragento_company_address')->where('company_id', $this->company)->first();
        $this->assertSame([null, str_repeat('b', 255)], [$saved->firstname, $saved->lastname]);
        // an e-mail with capitals is the same one
        app(Companies::class)->assign($this->buyer->entity_id, null);
        $this->post("/manage/companies/{$this->company}/customers", ['email' => 'BUYER@example.com'])->assertSessionHasNoErrors();
        $this->assertSame($this->company, (int) app(Companies::class)->ofCustomer($this->buyer->entity_id)?->id);
        $this->post('/manage/customer-prices', ['owner' => 'customer', 'owner_id' => 99999999999, 'scope' => 'all', 'kind' => 'percent', 'value' => 5])->assertSessionHasErrors('owner_id');
        $this->getJson('/manage/companies/data?page=99999999999999999999')->assertOk();
    }
}
