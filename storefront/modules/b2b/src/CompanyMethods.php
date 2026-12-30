<?php

namespace Laragento\B2B;

use App\Admin\Panel;
use App\Shop;
use Laragento\Events\DeliveryFound;
use Laragento\Events\PaymentsFound;
use Laragento\Modules\Checkout;
use Laragento\Modules\Settings;

/**
 * Which ways to pay and of delivery the customers of a company have; without a list they have all of the store. "Pay later by invoice" is not
 * in the list: the days to pay switch it on. A way of delivery that your own listener adds needs a line in "deliveries" of config/b2b.php.
 */
class CompanyMethods
{
    public function __construct(protected Buyer $buyer, protected Companies $companies, protected Panel $panel, protected Shop $shop, protected Checkout $checkout, protected Settings $settings) {}

    public function paymentsFound(PaymentsFound $found): void
    {
        $allowed = $this->allowed('payments');
        $found->methods = $allowed === null ? $found->methods : array_intersect_key($found->methods, array_flip([...$allowed, PurchaseOrder::CODE]));
    }

    public function deliveryFound(DeliveryFound $found): void
    {
        $allowed = $this->allowed('deliveries');
        $found->methods = $allowed === null ? $found->methods : array_intersect_key($found->methods, array_flip($allowed));
    }

    /** @return array<string, string> code => title of everything there is, for the admin panel */
    public function payments(): array
    {
        return array_diff_key(array_map(fn ($method) => __($method['title']), $this->checkout->payments($this->shop->store(), config('store.payments'))), [PurchaseOrder::CODE => 1]);
    }

    /** @return array<string, string> */
    public function deliveries(): array
    {
        $found = [];
        foreach (['flatrate_flatrate', 'tablerate_bestway', 'freeshipping_freeshipping'] as $code) {
            $carrier = strstr($code, '_', true);
            if ($this->settings->get("carriers/{$carrier}/active", '0', $this->shop->store())) {
                $found[$code] = (string) $this->settings->get("carriers/{$carrier}/title", $carrier, $this->shop->store());
            }
        }

        return $found + array_map(__(...), config('b2b.deliveries'));
    }

    /** @return string[]|null codes, and nothing is all */
    protected function allowed(string $kind): ?array
    {
        // an admin can be a customer in the same browser
        $customer = $this->panel->isAt() ? null : $this->buyer->customer();
        $codes = $customer ? $this->companies->ofCustomer($customer)?->$kind : null;

        return $codes === null ? null : json_decode($codes, true);
    }
}
