<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laragento\Events\AddressesFound;
use Laragento\Events\CartUpdated;
use Laragento\Events\CatalogFound;
use Laragento\Events\CouponChanged;
use Laragento\Events\CustomerChanged;
use Laragento\Events\CustomerLoggedIn;
use Laragento\Events\CustomerRegistered;
use Laragento\Events\CustomerRegistering;
use Laragento\Events\DeliveryFound;
use Laragento\Events\NewsletterChanged;
use Laragento\Events\OrderPlacing;
use Laragento\Events\PaymentsFound;
use Laragento\Events\PricesFound;
use Laragento\Events\ProductAdded;
use Laragento\Events\ProductAdding;
use Laragento\Events\ReviewAdded;
use Laragento\Events\TiersFound;
use Laragento\Events\TotalsCounted;
use Laragento\Events\WishlistAdded;
use Laragento\Modules\Addresses;
use Laragento\Modules\Carts;
use Laragento\Modules\Catalog;
use Laragento\Modules\Categories;
use Laragento\Modules\Checkout;
use Laragento\Modules\Customers;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Newsletter;
use Laragento\Modules\Orders;
use Laragento\Modules\Prices;
use Laragento\Modules\Reviews;
use Laragento\Modules\Tokens;
use Laragento\Modules\Wishlists;
use Tests\TestCase;

/** Your code joins in: it refuses, changes what was found, and hears what was done */
class EventsTest extends TestCase
{
    use DatabaseTransactions;

    private const ADDRESS = [
        'firstname' => 'Anna', 'lastname' => 'Bond', 'street' => ['1 Main St'], 'city' => 'Los Angeles', 'region' => 'CA',
        'postcode' => '90001', 'country_id' => 'US', 'telephone' => '555-1234',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Tokens::make()->useKey('the-key-of-the-tests');
        DB::table('salesrule')->update(['is_active' => 0]);
        $ids = DB::table('catalog_product_entity')->whereIn('sku', ['24-MB01', 'MH01-M-Black'])->pluck('entity_id');
        DB::table('cataloginventory_stock_item')->whereIn('product_id', $ids)->update(['qty' => 10, 'is_in_stock' => 1]);
    }

    public function test_a_listener_refuses(): void
    {
        $cart = Carts::make()->add(Carts::make()->create(), '24-MB01');
        Event::listen(fn (ProductAdding $event) => $event->qty > 2 && throw new ModuleException('Two are enough'));
        $this->assertRefused('Two are enough', fn () => Carts::make()->add($cart, '24-MB01', 3));
        $this->assertEquals(1, $cart->refresh()->items_qty);

        $orders = DB::table('sales_order')->count();
        Event::listen(fn (OrderPlacing $event) => throw new ModuleException("No {$event->total} by {$event->payment} to {$event->address['city']}"));
        $this->assertRefused('No 39 by checkmo to Los Angeles', fn () => $this->place($cart, 'flatrate_flatrate'));
        $this->assertSame([$orders, 1], [DB::table('sales_order')->count(), (int) $cart->refresh()->is_active]);

        Event::listen(fn (CustomerRegistering $event) => throw new ModuleException("No {$event->firstName} in {$event->store}"));
        $this->assertRefused('No Anna in 1', fn () => Customers::make()->register('laragento-events@example.com', 'Strong-pass-1', 'Anna', 'Bond', 1));
        $this->assertFalse(DB::table('customer_entity')->where('email', 'laragento-events@example.com')->exists());
    }

    public function test_an_address_of_a_listener(): void
    {
        $customer = Customers::make()->register('laragento-events@example.com', 'Strong-pass-1', 'Anna', 'Bond', 1);
        Event::listen(function (AddressesFound $found) {
            $found->addresses[] = ['id' => 'shop-7', 'city' => "For {$found->customer->firstname}"] + self::ADDRESS;
        });
        $this->assertSame(['shop-7'], array_column(Addresses::make()->forOrder($customer), 'id'));
        $this->assertSame([], Addresses::make()->list($customer));
    }

    public function test_an_order_on_hold(): void
    {
        $number = $this->place(Carts::make()->add(Carts::make()->create(), '24-MB01'), 'flatrate_flatrate');
        $row = fn () => array_values((array) DB::table('sales_order')->where('increment_id', $number)->first(['state', 'status', 'hold_before_state', 'hold_before_status']));
        $this->assertFalse(Orders::make()->release($number));
        $this->assertTrue(Orders::make()->hold($number, 'Look at it'));
        $this->assertSame(['holded', 'holded', 'new', 'pending'], $row());
        $this->assertFalse(Orders::make()->hold($number));
        $this->assertFalse(Orders::make()->cancel($number));
        $this->assertTrue(Orders::make()->release($number));
        $this->assertSame(['new', 'pending', null, null], $row());
        $this->assertFalse(Orders::make()->hold('no such order'));
    }

    public function test_a_listener_changes_prices(): void
    {
        $before = [Prices::make()->final('24-MB01'), Prices::make()->final('MH01')];
        Event::listen(function (PricesFound $found) {
            $found->prices = array_map(fn ($price) => $price + 100, $found->prices);
        });
        $this->assertSame([$before[0] + 100, $before[1] + 100], [Prices::make()->final('24-MB01'), Prices::make()->final('MH01')], 'a configurable product is changed once');
        $this->assertEquals(134, Checkout::make()->totals(Carts::make()->add(Carts::make()->create(), '24-MB01'))['subtotal']);
    }

    public function test_a_listener_hides_products_and_categories(): void
    {
        $id = fn (string $sku) => (int) DB::table('catalog_product_entity')->where('sku', $sku)->value('entity_id');
        [$bag, $hoodie, $black] = [$id('24-MB01'), $id('MH01'), $id('MH01-M-Black')];
        $gear = collect(Categories::make()->tree(1))->firstWhere('name', 'Gear');
        $variants = count(Catalog::make()->variantsOf([$hoodie], 1)[$hoodie]);
        $hidden = [[], []];
        Event::listen(function (CatalogFound $found) use (&$hidden) {
            $found->hideProducts($hidden[0]);
            $found->hideCategories($hidden[1]);
        });
        $this->assertSame([$bag, $hoodie], array_values(Catalog::make()->shown([$bag, $hoodie], 1)));

        $hidden = [[$bag, $black], [(int) $gear['id']]];
        $this->assertSame([$hoodie], array_values(Catalog::make()->shown([$bag, $hoodie], 1)));
        $this->assertCount($variants - 1, Catalog::make()->variantsOf([$hoodie], 1)[$hoodie], 'a variant is hidden too');
        $this->assertNotContains((int) $gear['id'], array_column(Categories::make()->tree(1), 'id'));
        $this->assertRefused('is not for sale', fn () => Carts::make()->add(Carts::make()->create(), '24-MB01'));
        // what was in the cart before cannot be ordered
        $hidden = [[], []];
        $cart = Carts::make()->add(Carts::make()->create(), '24-MB01');
        $hidden = [[$bag], []];
        $this->assertRefused('is not for sale', fn () => $this->place($cart, 'flatrate_flatrate'));
    }

    public function test_a_price_from_a_quantity(): void
    {
        $id = (int) DB::table('catalog_product_entity')->where('sku', '24-MB01')->value('entity_id');
        Event::listen(function (TiersFound $found) use ($id) {
            if (in_array($id, $found->ids)) {
                $found->add($id, 1, 30);
                $found->add($id, 5, percent: 25);
            }
        });
        $prices = Prices::make();
        $this->assertSame([30.0, 30.0, 25.5, 25.5], array_map(fn ($qty) => $prices->final('24-MB01', qty: $qty), [1, 4, 5, 9]));
        $this->assertSame(['5' => 25.5], array_map('floatval', $prices->tiers('24-MB01')));
    }

    /** The parts make the total in both currencies, whatever is given */
    public function test_a_part_is_paid_with_a_credit(): void
    {
        $credits = [];
        Event::listen(function (TotalsCounted $counted) use (&$credits) {
            $counted->credits = $credits;
        });
        $placed = null;
        Event::listen(function (OrderPlacing $order) use (&$placed) {
            $placed = $order;
        });
        foreach ([[0.01], [7.77, 3.33], [1000], [-5], [38.99]] as $amounts) {
            $cart = Carts::make()->add(Carts::make()->add(Carts::make()->create(), '24-MB01'), 'MH01', 1, ['color' => 'Black', 'size' => 'M']);
            $credits = [];
            $full = Checkout::make()->totals($cart, self::ADDRESS, 'flatrate_flatrate')['total'];
            $credits = array_map(fn ($amount) => ['label' => 'Card', 'amount' => $amount], $amounts);
            $given = min($full, max(0, array_sum($amounts)));
            $order = DB::table('sales_order')->where('increment_id', $this->place($cart, 'flatrate_flatrate'))->first();
            $this->assertEqualsWithDelta($full - $given, $order->base_grand_total, 0.00001);
            $this->assertEqualsWithDelta($given, array_sum(array_column($placed->credits, 'amount')), 0.00001);
            $this->assertEqualsWithDelta(-$given, $order->base_discount_amount, 0.00001);
            $items = DB::table('sales_order_item')->where('order_id', $order->entity_id)->get();
            $this->assertEqualsWithDelta($given, $items->sum('base_discount_amount') + $order->base_shipping_discount_amount, 0.00001);
            $this->assertGreaterThanOrEqual(0, $items->min('base_discount_amount'));
        }
    }

    public function test_a_way_of_delivery_and_of_payment(): void
    {
        Event::listen(function (DeliveryFound $found) {
            $found->methods['post_office'] = ['code' => 'post_office', 'title' => 'Post office', 'price' => 3.5];
        });
        $cart = Carts::make()->add(Carts::make()->create(), '24-MB01');
        $number = $this->place($cart, 'post_office');
        $order = DB::table('sales_order')->where('increment_id', $number)->first();
        $this->assertEquals(['post_office', 'Post office', 3.5, 37.5], [$order->shipping_method, $order->shipping_description, $order->shipping_amount, $order->grand_total]);

        Event::listen(function (PaymentsFound $found) {
            unset($found->methods['checkmo']);
        });
        $this->assertArrayNotHasKey('checkmo', Checkout::make()->payments());
        $this->assertRefused('Choose a way to pay', fn () => $this->place(Carts::make()->add(Carts::make()->create(), '24-MB01'), 'post_office'));
    }

    public function test_what_was_done(): void
    {
        $heard = [];
        foreach ([ProductAdded::class, CartUpdated::class, CouponChanged::class, CustomerRegistered::class, CustomerLoggedIn::class,
            CustomerChanged::class, NewsletterChanged::class, ReviewAdded::class, WishlistAdded::class] as $event) {
            Event::listen($event, function (object $event) use (&$heard) {
                $heard[] = $event;
            });
        }
        $names = function () use (&$heard) {
            [$names, $heard] = [array_map('class_basename', $heard), []];

            return $names;
        };
        $id = (int) DB::table('catalog_product_entity')->where('sku', '24-MB01')->value('entity_id');
        $cart = Carts::make()->add(Carts::make()->create(), '24-MB01', 2);
        $this->assertSame([$id, 2.0], [$heard[0]->product, $heard[0]->qty]);
        Carts::make()->update($cart, '24-MB01', 3);
        Carts::make()->remove($cart, '24-MB01');
        $this->assertSame([[$id, 3.0], [$id, 0.0]], [[$heard[1]->product, $heard[1]->qty], [$heard[2]->product, $heard[2]->qty]]);
        Checkout::make()->coupon($cart, '');
        $this->assertNull($heard[3]->code);
        $this->assertSame(['ProductAdded', 'CartUpdated', 'CartUpdated', 'CouponChanged'], $names());

        $customer = Customers::make()->register('laragento-events@example.com', 'Strong-pass-1', 'Anna', 'Bond');
        $this->assertNotNull(Customers::make()->checkPassword($customer->email, 'Strong-pass-1'));
        $this->assertNull(Customers::make()->login($customer->email, 'wrong'));
        $this->assertSame(['CustomerRegistered'], $names(), 'to check a password is not to come in');
        Customers::make()->login($customer->email, 'Strong-pass-1');
        Customers::make()->change($customer, 'Anna', 'Smith');
        Newsletter::make()->subscribe($customer);
        Newsletter::make()->unsubscribe($customer);
        Newsletter::make()->unsubscribe($customer);
        Reviews::make()->add('24-MB01', 'Great bag', 'It is light', 'Anna', [], $customer);
        Wishlists::make()->add($customer, '24-MB01');
        $this->assertSame(['CustomerLoggedIn', 'CustomerChanged', 'NewsletterChanged', 'NewsletterChanged', 'ReviewAdded', 'WishlistAdded'], $names());
    }

    private function place(object $cart, string $delivery): string
    {
        return Checkout::make()->place($cart, 'laragento-events@example.com', self::ADDRESS, $delivery, 'checkmo');
    }

    private function assertRefused(string $text, \Closure $do): void
    {
        try {
            $do();
        } catch (ModuleException $e) {
            $this->assertStringContainsString($text, $e->getMessage());

            return;
        }
        $this->fail("Nobody has refused: {$text}");
    }
}
