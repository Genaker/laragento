<?php

namespace Laragento\B2B;

use App\Shop;
use Laragento\Events\OrderPlacing;
use Laragento\Models\Quote;
use Laragento\Modules\ModuleException;

/**
 * The smallest order of a company: its own sum, or the general one from STORE_MIN_ORDER. It is compared with the products, without delivery
 * and taxes, in the base currency. Customers without a company have only the minimum of Magento, which works as before.
 */
class MinimumOrder
{
    public function __construct(protected Companies $companies, protected Shop $shop) {}

    public function of(?int $customer): float
    {
        $company = $customer ? $this->companies->ofCustomer($customer) : null;

        return $company ? (float) ($company->min_order ?? config('b2b.min_order')) : 0;
    }

    public function placing(OrderPlacing $placing): void
    {
        // with the prices of now: those of the cart are from its last change
        if (round($this->of((int) $placing->cart->customer_id) - $placing->subtotal, 2) > 0) {
            throw new ModuleException(__('The smallest order is :sum', ['sum' => $this->shop->money($this->of((int) $placing->cart->customer_id))]));
        }
    }

    /** What must be added yet, in the base currency */
    public function missing(Quote $cart): float
    {
        return max(0, round($this->of((int) $cart->customer_id) - (float) $cart->base_subtotal, 2));
    }
}
