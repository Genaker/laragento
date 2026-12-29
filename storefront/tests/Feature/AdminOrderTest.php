<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laragento\Modules\Carts;
use Laragento\Modules\Checkout;
use Tests\Enterprise;
use Tests\TestCase;

/** What an admin does with an order in the panel, without the features of STORE_ENTERPRISE */
class AdminOrderTest extends TestCase
{
    use Enterprise;

    private string $number;

    private int $order;

    protected function features(): string
    {
        return '';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->number = Checkout::make()->place(Carts::make()->add(Carts::make()->create(), '24-MB01'), 'anna@example.com', self::ADDRESS, 'flatrate_flatrate', 'checkmo');
        $this->order = (int) DB::table('sales_order')->where('increment_id', $this->number)->value('entity_id');
    }

    public function test_a_comment_and_a_status(): void
    {
        DB::table('sales_order_status')->insert(['status' => 'packing', 'label' => 'Packing']);
        DB::table('sales_order_status_state')->insert(['status' => 'packing', 'state' => 'new', 'is_default' => 0, 'visible_on_front' => 1]);
        $letters = fn () => Mail::mailer('array')->getSymfonyTransport()->messages()->map(fn ($one) => $one->getOriginalMessage()->getTextBody())->all();
        $this->admin();
        $this->act('comment', ['comment' => ''])->assertSessionHasErrors();
        $this->act('comment', ['status' => 'complete'])->assertSessionHasErrors();
        $this->act('comment', ['comment' => 'Call before the delivery'])->assertSessionHasNoErrors();
        $this->assertSame([], $letters());
        $this->act('comment', ['status' => 'packing', 'comment' => 'Almost ready', 'tell' => 1])->assertSessionHasNoErrors();
        $this->assertSame(["Status: Packing\n\nAlmost ready"], $letters());
        $this->assertSame(['new', 'packing', 'packing'], [$this->state(), DB::table('sales_order')->where('entity_id', $this->order)->value('status'), DB::table('sales_order_grid')->where('entity_id', $this->order)->value('status')]);
        $this->assertSame([[0, 0], [1, 1]], DB::table('sales_order_status_history')->where('parent_id', $this->order)->whereIn('comment', ['Call before the delivery', 'Almost ready'])->orderBy('entity_id')->get()
            ->map(fn ($row) => [(int) $row->is_customer_notified, (int) $row->is_visible_on_front])->all());
        $this->get("/manage/orders/{$this->order}")->assertOk()->assertSee('Call before the delivery')->assertSee('Packing');
    }

    public function test_hold_and_cancel(): void
    {
        $this->admin();
        $this->act('hold')->assertSessionHasNoErrors();
        $this->assertSame('holded', $this->state());
        $this->act('hold')->assertSessionHasErrors();
        $this->act('cancel')->assertSessionHasErrors();
        $this->get("/manage/orders/{$this->order}")->assertOk()->assertSee('Take off hold')->assertDontSee('The money has come');
        $this->act('release')->assertSessionHasNoErrors();
        $this->assertSame(['new', null], [$this->state(), DB::table('sales_order')->where('entity_id', $this->order)->value('hold_before_state')]);
        $this->act('cancel')->assertSessionHasNoErrors();
        $this->assertSame('canceled', $this->state());
        $this->act('paid')->assertSessionHasErrors();
    }

    public function test_the_money_has_come(): void
    {
        $this->admin();
        $this->act('paid', ['transaction' => 'BANK-1'])->assertSessionHasNoErrors();
        $this->assertSame('processing', $this->state());
        $this->assertSame('BANK-1', DB::table('sales_invoice')->where('order_id', $this->order)->value('transaction_id'));
        $this->act('paid')->assertSessionHasErrors();
        $this->assertSame(1, DB::table('sales_invoice')->where('order_id', $this->order)->count());
    }

    public function test_the_rights_are_of_magento(): void
    {
        $this->admin('Magento_Sales::actions_view');
        DB::table('authorization_rule')->insert(['role_id' => DB::table('authorization_rule')->max('role_id'), 'resource_id' => 'Magento_Sales::sales_order', 'permission' => 'allow']);
        $this->get("/manage/orders/{$this->order}")->assertOk()->assertDontSee('Status and comment');
        foreach (['comment', 'hold', 'release', 'cancel', 'paid'] as $action) {
            $this->act($action, ['comment' => 'x'])->assertForbidden();
        }
        $this->assertSame('new', $this->state());
    }

    private function act(string $action, array $fields = [])
    {
        return $this->post("/manage/orders/{$this->order}/{$action}", $fields);
    }

    private function state(): string
    {
        return DB::table('sales_order')->where('entity_id', $this->order)->value('state');
    }
}
