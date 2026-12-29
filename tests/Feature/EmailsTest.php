<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laragento\Email\Template;
use Laragento\Modules\Cache;
use Laragento\Modules\Carts;
use Laragento\Modules\Checkout;
use Laragento\Modules\Emails;
use Tests\CustomOptions;
use Tests\TestCase;

class EmailsTest extends TestCase
{
    use CustomOptions;
    use DatabaseTransactions;

    private const EMAIL = 'laragento-emails@example.com';

    protected function setUp(): void
    {
        parent::setUp();
        $this->skipUnlessDatabaseReachable();
        config(['mail.default' => 'array']);
        DB::table('salesrule')->update(['is_active' => 0]);
        foreach (['carriers/tablerate/active' => 0, 'sales_email/order/enabled' => 1, 'general/store_information/name' => 'Bags & Co', 'general/store_information/phone' => '555-77'] as $path => $value) {
            $this->setting($path, $value);
        }
        $ids = DB::table('catalog_product_entity')->whereIn('sku', ['24-MB01', '24-MB04'])->pluck('entity_id');
        DB::table('cataloginventory_stock_item')->whereIn('product_id', $ids)->update(['qty' => 10, 'is_in_stock' => 1]);
    }

    public function test_an_email_of_an_order(): void
    {
        $this->customOption('24-MB01', 'Engraving');
        $number = $this->order(['Engraving' => '{{var order.protect_code}} <b>Anna</b>']);
        $email = Emails::make()->order($number, 'https://shop.example.com/');
        $this->assertSame([self::EMAIL, 'Anna O\'Neil', 'Your Bags & Co order confirmation'], [$email['to'], $email['name'], $email['subject']]);
        $this->assertSame(['email' => 'sales@example.com', 'name' => 'Sales'], $email['from']);
        $this->assertSame([], $email['copies']);
        foreach (['Bags &amp; Co', 'Anna O&#039;Neil,', "#{$number}", 'https://shop.example.com/', '555-77', 'Joust Duffle Bag', '$34.00', '$39.00', 'Flat Rate', 'Check / Money order', '1 Main St', 'Shipping Info'] as $text) {
            $this->assertStringContainsString($text, $email['html']);
        }
        // the customer has written it: it is a text, not a template and not HTML
        $this->assertStringContainsString('{{var order.protect_code}} &lt;b&gt;Anna&lt;/b&gt;', $email['html']);
        $this->assertStringNotContainsString('<b>Anna</b>', $email['html']);
        $this->assertNull(Emails::make()->order('nothing'));
    }

    public function test_a_template_of_the_admin_panel(): void
    {
        $id = DB::table('email_template')->insertGetId([
            'template_code' => 'Laragento test', 'template_type' => 2, 'template_subject' => 'Order {{var order.increment_id}} for {{var order_data.customer_name}}',
            'template_text' => '{{template config_path="design/email/header_template"}}[{{if store_hours}}open{{else}}closed{{/if}}] {{trans "Hi %name" name=$order_data.customer_name |raw}} '
                .'{{config path="general/store_information/phone"}} {{layout handle="sales_email_order_items" order=$order area="frontend"}} <a href="{{var this.getUrl($store,\'customer/account/\',[_nosid:1])}}">account</a>{{unknown}}',
            'template_styles' => '.mine { color: red }',
        ], 'template_id');
        $this->setting('sales_email/order/guest_template', $id);
        $number = $this->order();
        $email = Emails::make()->order($number, 'https://shop.example.com');
        $this->assertSame("Order {$number} for Anna O'Neil", $email['subject']);
        foreach (['[closed]', 'Hi Anna O&#039;Neil', '555-77', 'Joust Duffle Bag', '.mine { color: red }', 'href="https://shop.example.com/customer/account/"'] as $text) {
            $this->assertStringContainsString($text, $email['html']);
        }
        $this->assertStringNotContainsString('{{', $email['html']);
    }

    public function test_conditions_inside_of_conditions(): void
    {
        $template = new Template(['a' => 1, 'b' => '', 'c' => ['d' => '<i>']], fn ($path) => "/{$path}", fn ($text) => $text, fn () => '?');
        $this->assertSame('123', $template->render('{{depend a}}1{{if b}}no{{depend a}}no{{/depend}}{{else}}2{{/if}}3{{/depend}}{{depend b}}no{{if a}}no{{else}}no{{/if}}{{/depend}}'));
        $this->assertSame('&lt;i&gt; <i> ? /x', $template->render('{{var c.d}} {{var c.d|raw}} {{other}} {{store url="x"}}<!--@subject no @-->'));
        $this->assertSame('', $template->render('{{var c}}{{var nothing.here}}{{trans}}'));
    }

    public function test_it_is_sent_once(): void
    {
        $this->setting('sales_email/order/copy_to', 'boss@example.com, stock@example.com');
        $number = $this->order();
        $this->assertTrue(Emails::make()->sendOrder($number));
        $this->assertFalse(Emails::make()->sendOrder($number));
        $message = $this->sent()[0];
        $this->assertCount(1, $this->sent());
        $this->assertSame([self::EMAIL, 'sales@example.com'], [$message->getTo()[0]->getAddress(), $message->getFrom()[0]->getAddress()]);
        $this->assertSame(['boss@example.com', 'stock@example.com'], array_map(fn ($one) => $one->getAddress(), $message->getBcc()));
        $this->assertEquals([1, 1], array_values((array) DB::table('sales_order')->where('increment_id', $number)->first(['email_sent', 'send_email'])));

        $this->setting('sales_email/order/copy_method', 'copy');
        $this->assertTrue(Emails::make()->sendOrder($this->order()));
        $this->assertCount(4, $this->sent());
        $this->assertSame([], $this->sent()[1]->getBcc());
    }

    public function test_when_it_is_not_sent(): void
    {
        $number = $this->order();
        $this->setting('sales_email/order/enabled', 0);
        $this->assertFalse(Emails::make()->sendOrder($number));
        $this->setting('sales_email/order/enabled', 1);
        $this->setting('sales_email/general/async_sending', 1);
        $this->assertFalse(Emails::make()->sendOrder($number), 'Magento sends it');
        $this->setting('sales_email/general/async_sending', 0);
        $this->assertFalse(Emails::make()->sendOrder('nothing'));

        // the mail server is broken: the next time it is sent
        config(['mail.default' => 'broken', 'mail.mailers.broken' => ['transport' => 'nothing']]);
        try {
            Emails::make()->sendOrder($number);
            $this->fail('A broken mail server');
        } catch (\InvalidArgumentException) {
        }
        config(['mail.default' => 'array']);
        $this->assertTrue(Emails::make()->sendOrder($number));
        $this->assertCount(1, $this->sent());
    }

    private function sent(): array
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()->map(fn ($one) => $one->getOriginalMessage())->all();
    }

    private function order(array $options = []): string
    {
        $address = ['firstname' => 'Anna', 'lastname' => "O'Neil", 'street' => ['1 Main St'], 'city' => 'Los Angeles', 'region' => 'CA', 'postcode' => '90001', 'country_id' => 'US', 'telephone' => '555-1234'];

        return Checkout::make()->place(Carts::make()->add(Carts::make()->create(), '24-MB01', 1, [], $options), self::EMAIL, $address, 'flatrate_flatrate', 'checkmo');
    }

    private function setting(string $path, mixed $value): void
    {
        DB::table('core_config_data')->updateOrInsert(['scope' => 'default', 'scope_id' => 0, 'path' => $path], ['value' => $value]);
        Cache::make()->clear();
    }
}
