<?php

namespace Tests\Feature;

use Laragento\B2B\Companies;
use Laragento\Models\CustomerEntity;
use Laragento\Modules\Customers;
use Tests\Enterprise;
use Tests\TestCase;

/** A company has only some ways to pay and of delivery */
class CompanyMethodsTest extends TestCase
{
    use Enterprise;

    private int $company;

    private CustomerEntity $buyer;

    protected function features(): string
    {
        return 'company-methods';
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['payment/banktransfer/active', 'payment/checkmo/active', 'carriers/freeshipping/active', 'carriers/flatrate/active'] as $path) {
            $this->setting($path, 1);
        }
        $this->company = app(Companies::class)->create('ACME');
        $this->buyer = Customers::make()->register('buyer@example.com', 'Strong-pass-1', 'Anna', 'Bond', 1);
        app(Companies::class)->assign($this->buyer->entity_id, $this->company);
    }

    public function test_only_the_chosen_ones(): void
    {
        $this->post('/customer/login', ['email' => 'buyer@example.com', 'password' => 'Strong-pass-1']);
        $this->add('24-MB01')->assertOk();
        $this->get('/checkout')->assertOk()->assertSee('value="checkmo"', false)->assertSee('value="banktransfer"', false)->assertSee('value="flatrate_flatrate"', false)->assertSee('value="freeshipping_freeshipping"', false);

        $this->admin();
        // the admin is this customer in the same browser, and sees all of them nevertheless
        app(Companies::class)->setRules($this->company, ['payments' => '["banktransfer"]', 'deliveries' => '["flatrate_flatrate"]']);
        $this->get("/manage/companies/{$this->company}")->assertOk()->assertSee('value="checkmo"', false)->assertSee('value="freeshipping_freeshipping"', false);
        $this->get('/checkout')->assertOk()->assertDontSee('value="checkmo"', false)->assertSee('value="banktransfer"', false)->assertDontSee('value="freeshipping_freeshipping"', false);
        $order = ['address' => self::ADDRESS, 'method' => 'flatrate_flatrate', 'payment' => 'banktransfer'];
        $this->postJson('/checkout', ['payment' => 'checkmo', 'key' => 'a'] + $order)->assertStatus(422);
        $this->postJson('/checkout', ['method' => 'freeshipping_freeshipping', 'key' => 'b'] + $order)->assertStatus(422);
        $this->postJson('/checkout', ['key' => 'c'] + $order)->assertOk();

        // another customer has all of them
        app(Companies::class)->assign($this->buyer->entity_id, null);
        $this->add('24-MB01')->assertOk();
        $this->get('/checkout')->assertSee('value="checkmo"', false)->assertSee('value="freeshipping_freeshipping"', false);
    }

    public function test_an_admin_chooses(): void
    {
        $url = "/manage/companies/{$this->company}/methods";
        $this->put($url, [])->assertRedirect('/manage/login');
        $this->admin();
        $this->put($url, ['payments' => ['checkmo', 'nothing'], 'deliveries' => ['flatrate_flatrate']])->assertSessionHasNoErrors();
        $company = app(Companies::class)->find($this->company);
        $this->assertSame(['["checkmo"]', '["flatrate_flatrate"]'], [$company->payments, $company->deliveries]);
        $this->put($url, ['payments' => ['checkmo'], 'deliveries' => []])->assertSessionHasErrors('deliveries');
        // everything ticked is no rule
        preg_match_all('/name="(payments|deliveries)\[\]" value="([^"]+)"/', $this->get("/manage/companies/{$this->company}")->getContent(), $all);
        $fields = ['payments' => [], 'deliveries' => []];
        foreach ($all[1] as $i => $kind) {
            $fields[$kind][] = $all[2][$i];
        }
        $this->put($url, $fields)->assertSessionHasNoErrors();
        $this->assertSame([null, null], [app(Companies::class)->find($this->company)->payments, app(Companies::class)->find($this->company)->deliveries]);
        $this->put('/manage/companies/999999/methods', $fields)->assertNotFound();
    }
}
