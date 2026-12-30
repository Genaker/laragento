<?php

namespace Laragento\OneClick;

use Illuminate\Support\Facades\DB;
use Laragento\Events\PaymentsFound;
use Laragento\Models\CustomerEntity;
use Laragento\Models\Quote;
use Laragento\Modules\Addresses;
use Laragento\Modules\Checkout;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Orders;
use Laragento\Modules\Settings;

/**
 * An order without the checkout: the customer leaves a phone or an e-mail, and an admin calls back. It is a usual order of Magento, so the
 * products are kept for the customer, with a usual way to pay of Magento (Check / Money Order); that somebody has to call, and whom, is in the
 * comment of the order. Its address is the one of the shop until the admin knows more.
 */
class OneClick
{
    /** Only this class may use the own way to pay "callorder", unless it is allowed in the checkout */
    protected bool $isPlacing = false;

    public function __construct(protected Checkout $checkout, protected Addresses $addresses, protected Settings $settings, protected Orders $orders) {}

    /** Is the button at this place: "product" or "cart"? */
    public function isAt(string $place): bool
    {
        return in_array($place, config('one_click.places'), true);
    }

    /** @return array<string, bool> the fields of the form => is it needed */
    public function fields(): array
    {
        $contact = config('one_click.contact');

        return array_filter([
            'name' => config('one_click.name') ? true : null,
            'phone' => in_array($contact, ['phone', 'both'], true) ? true : ($contact === 'any' ? false : null),
            'email' => in_array($contact, ['email', 'both'], true) ? true : ($contact === 'any' ? false : null),
            'comment' => config('one_click.comment') ? false : null,
        ], fn ($isNeeded) => $isNeeded !== null);
    }

    /** @return array{name: string, phone: string, email: string, comment: string} what the customer has left, checked */
    public function check(array $input): array
    {
        $fields = $this->fields();
        $left = [];
        foreach (['name', 'phone', 'email', 'comment'] as $field) {
            $left[$field] = isset($fields[$field]) && is_scalar($input[$field] ?? null) ? mb_substr(trim((string) $input[$field]), 0, $field === 'comment' ? 1000 : 255) : '';
        }
        if (($fields['name'] ?? false) && $left['name'] === '') {
            throw new ModuleException(__('Write your name'));
        }
        if ($left['phone'] !== '' && (strlen(preg_replace('/\D/', '', $left['phone'])) < 7 || ! preg_match('/^[\d\s()+.-]{7,25}$/', $left['phone']))) {
            throw new ModuleException(__('Write a phone number, such as +380 50 123 45 67'));
        }
        if ($left['email'] !== '' && ! filter_var($left['email'], FILTER_VALIDATE_EMAIL)) {
            throw new ModuleException(__('Write an e-mail address'));
        }
        if (($fields['phone'] ?? false) && $left['phone'] === '') {
            throw new ModuleException(__('Write a phone number, such as +380 50 123 45 67'));
        }
        if (($fields['email'] ?? false) && $left['email'] === '') {
            throw new ModuleException(__('Write an e-mail address'));
        }
        if (config('one_click.contact') === 'any' && $left['phone'] === '' && $left['email'] === '') {
            throw new ModuleException(__('Write a phone number or an e-mail address'));
        }

        return $left;
    }

    /** What the cart costs when it is taken at the shop, as Checkout::totals() */
    public function totals(Quote $cart): array
    {
        return $this->checkout->totals($cart, $this->address((int) $cart->store_id, [], null));
    }

    /** @return string the number of the order */
    public function place(Quote $cart, array $left, ?CustomerEntity $customer, ?string $key = null): string
    {
        $store = (int) $cart->store_id;
        $address = $this->address($store, $left, $customer);
        // without an e-mail of the customer the letter about the order comes to the shop: somebody has to call
        $email = $left['email'] ?: $customer?->email ?: $this->settings->get('trans_email/ident_sales/email', null, $store) ?: config('mail.from.address');
        $wanted = config('one_click.delivery');
        $method = $wanted && in_array($wanted, array_column($this->checkout->totals($cart, $address)['methods'], 'code'), true) ? $wanted : null;
        $payment = (string) config('one_click.payment');
        $this->isPlacing = true;
        try {
            // a way to pay of Magento works also when it is off for the usual checkout
            $number = $this->checkout->place($cart, (string) $email, $address, $method, $payment, payments: [$payment], key: $key);
        } finally {
            $this->isPlacing = false;
        }
        $lines = array_filter([__('One-click order: call the customer.'), $left['name'] ? __('Your name').": {$left['name']}" : null,
            $left['phone'] ? __('Phone').": {$left['phone']}" : null, $left['email'] ? __('Email').": {$left['email']}" : null, $left['comment'] ?: null]);
        $this->orders->comment((int) DB::table('sales_order')->where('increment_id', $number)->value('entity_id'), implode("\n", $lines));

        return $number;
    }

    /** The own way to pay "callorder" is not one of the usual checkout, unless the config says so */
    public function found(PaymentsFound $found): void
    {
        if (! $this->isPlacing && ! config('one_click.in_checkout')) {
            unset($found->methods[CallToOrder::CODE]);
        }
    }

    /** The address of the shop from Stores > Configuration > General > Store Information, with the name and the phone of the customer */
    protected function address(int $store, array $left, ?CustomerEntity $customer): array
    {
        $of = fn (string $field) => trim((string) $this->settings->get("general/store_information/{$field}", null, $store));
        $allowed = array_keys($this->addresses->countries($store));
        $country = array_values(array_filter([$of('country_id'), (string) $this->settings->get('general/country/default', null, $store)],
            fn ($code) => in_array($code, $allowed, true)))[0] ?? $allowed[0] ?? '';
        // "Anna Maria Bond" is Anna and Maria Bond
        [$first, $last] = array_pad(explode(' ', $left['name'] ?? '', 2), 2, '');
        $region = $of('region_id');
        if ($region === '' || ! DB::table('directory_country_region')->where('country_id', $country)->where('region_id', $region)->exists()) {
            // some countries need a state: the first one, the admin corrects it after the call
            $region = (string) DB::table('directory_country_region')->where('country_id', $country)->orderBy('region_id')->value('region_id');
        }

        return [
            'firstname' => $first ?: $customer?->firstname ?: '-', 'lastname' => trim($last) ?: ($first ? '-' : ($customer?->lastname ?: '-')),
            'street' => $of('street_line1') ?: '-', 'city' => $of('city') ?: '-', 'postcode' => $of('postcode') ?: '-',
            'country_id' => $country, 'region_id' => $region ?: null, 'telephone' => ($left['phone'] ?? '') ?: '-',
        ];
    }
}
