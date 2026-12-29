<?php

namespace Tests\Feature;

use App\B2B\Companies;
use Illuminate\Support\Facades\DB;
use Laragento\Models\CustomerEntity;
use Laragento\Modules\Carts;
use Laragento\Modules\Checkout;
use Laragento\Modules\Customers;
use Tests\Enterprise;
use Tests\TestCase;

/** A supervisor manages the own company in the account, and nothing else */
class SupervisorTest extends TestCase
{
    use Enterprise;

    private int $company;

    private CustomerEntity $boss;

    private CustomerEntity $buyer;

    private CustomerEntity $stranger;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->boss, $this->buyer, $this->stranger] = array_map(fn ($name) => Customers::make()->register(strtolower($name).'@example.com', 'Strong-pass-1', $name, 'Bond', 1), ['Boss', 'Buyer', 'Stranger']);
        $companies = app(Companies::class);
        $this->company = $companies->create('ACME');
        $companies->assign($this->boss->entity_id, $this->company);
        $companies->assign($this->buyer->entity_id, $this->company);
        $companies->assign($this->stranger->entity_id, $companies->create('Globex'));
        $companies->supervise($this->boss->entity_id, true);
    }

    public function test_a_supervisor_sees_the_orders_of_the_company(): void
    {
        $numbers = [];
        foreach ([$this->boss, $this->buyer, $this->stranger] as $i => $customer) {
            $numbers[$i] = Checkout::make()->place(Carts::make()->add(Carts::make()->create(), '24-MB04'), $customer->email, self::ADDRESS, 'flatrate_flatrate', 'checkmo');
            DB::table('sales_order')->where('increment_id', $numbers[$i])->update(['customer_id' => $customer->entity_id]);
        }
        $this->enter($this->boss);
        $this->get('/customer/account')->assertOk()->assertSee('My Company');
        $this->get('/customer/company')->assertOk()->assertSee('ACME')->assertSee('buyer@example.com', false)->assertSee($numbers[0])->assertSee($numbers[1])
            ->assertDontSee($numbers[2])->assertDontSee('stranger@example.com', false);
        $this->get("/customer/company?customer={$this->buyer->entity_id}")->assertOk()->assertSee($numbers[1])->assertDontSee($numbers[0]);
        $this->get("/customer/company?customer={$this->stranger->entity_id}")->assertNotFound();
        $this->get("/customer/company/customers/{$this->buyer->entity_id}/orders/{$numbers[1]}")->assertOk()->assertSee('buyer@example.com', false);
        $this->get("/customer/company/customers/{$this->stranger->entity_id}/orders/{$numbers[2]}")->assertNotFound();
        $this->get("/customer/company/customers/{$this->buyer->entity_id}/orders/{$numbers[2]}")->assertNotFound();
    }

    public function test_a_supervisor_adds_and_removes_customers(): void
    {
        $this->enter($this->boss);
        DB::table('customer_entity')->where('entity_id', $this->boss->entity_id)->update(['group_id' => 2]);
        $this->app->forgetScopedInstances();
        $this->post('/customer/company/customers', ['firstname' => 'Anna', 'lastname' => 'Bond', 'email' => 'wrong'])->assertSessionHasErrors('email');
        $this->post('/customer/company/customers', ['firstname' => 'Anna', 'lastname' => 'Bond', 'email' => 'anna@example.com', 'company' => 'Globex', 'group' => 3])->assertSessionHasNoErrors();
        $anna = CustomerEntity::where('email', 'anna@example.com')->firstOrFail();
        $this->assertSame([$this->company, false, 2], [(int) app(Companies::class)->ofCustomer($anna->entity_id)->id, (bool) app(Companies::class)->ofCustomer($anna->entity_id)->is_supervisor, (int) $anna->group_id]);
        // nobody is taken from somewhere else
        $this->post('/customer/company/customers', ['firstname' => 'A', 'lastname' => 'B', 'email' => 'stranger@example.com']);
        $this->assertSame('There is an account with this e-mail already', session('errors')->first());

        $this->delete("/customer/company/customers/{$anna->entity_id}")->assertRedirect('/customer/company');
        $this->assertNull(app(Companies::class)->ofCustomer($anna->entity_id));
        $this->assertTrue(CustomerEntity::whereKey($anna->entity_id)->exists());
        $this->delete("/customer/company/customers/{$this->stranger->entity_id}")->assertNotFound();
        $this->delete("/customer/company/customers/{$this->boss->entity_id}")->assertForbidden();
    }

    public function test_only_a_supervisor(): void
    {
        $this->get('/customer/company')->assertRedirect('/customer/login');
        $this->enter($this->buyer);
        $this->get('/customer/account')->assertOk()->assertDontSee('My Company');
        $this->get('/customer/company')->assertNotFound();
        $this->post('/customer/company/customers', ['firstname' => 'Anna', 'lastname' => 'Bond', 'email' => 'anna@example.com'])->assertNotFound();
        $this->delete("/customer/company/customers/{$this->boss->entity_id}")->assertNotFound();
        // in another company it is over
        app(Companies::class)->assign($this->boss->entity_id, app(Companies::class)->idOf('Globex'));
        $this->assertNull(app(Companies::class)->supervisedBy($this->boss->entity_id));
    }

    public function test_an_admin_chooses_the_supervisor(): void
    {
        $url = "/manage/companies/{$this->company}/customers/";
        $this->put($url.$this->buyer->entity_id, ['on' => 1])->assertRedirect('/manage/login');
        $this->admin();
        $this->get("/manage/companies/{$this->company}")->assertOk()->assertSee('Make a supervisor')->assertSee('Not a supervisor');
        $this->put($url.$this->buyer->entity_id, ['on' => 1])->assertSessionHasNoErrors();
        $this->assertNotNull(app(Companies::class)->supervisedBy($this->buyer->entity_id));
        $this->put($url.$this->buyer->entity_id, ['on' => 0]);
        $this->assertNull(app(Companies::class)->supervisedBy($this->buyer->entity_id));
        $this->put($url.$this->stranger->entity_id, ['on' => 1])->assertNotFound();
    }

    private function enter(CustomerEntity $customer): void
    {
        $this->post('/customer/login', ['email' => $customer->email, 'password' => 'Strong-pass-1'])->assertSessionHasNoErrors();
    }
}
