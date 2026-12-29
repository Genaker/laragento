<?php

namespace Laragento\Modules;

use Laragento\Events\NewsletterChanged;
use Laragento\Models\CustomerEntity;

/** Subscribers of the newsletter: Marketing > Newsletter Subscribers */
class Newsletter extends Module
{
    private const SUBSCRIBED = 1;
    private const UNSUBSCRIBED = 3;

    /** @param CustomerEntity|string $who a customer, or the e-mail of a visitor */
    public static function subscribe(CustomerEntity|string $who, int|string|null $store = null): void
    {
        $storeId = static::storeId($store);
        $email = $who instanceof CustomerEntity ? $who->email : trim($who);
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ModuleException('The e-mail is wrong');
        }
        if (! Settings::isOn('newsletter/general/active', $storeId)) {
            throw new ModuleException('The newsletter is switched off in this shop');
        }
        if (is_string($who) && ! Settings::isOn('newsletter/subscription/allow_guest_subscribe', $storeId)) {
            throw new ModuleException('Log in to subscribe to the newsletter');
        }
        if (Settings::isOn('newsletter/subscription/confirm', $storeId)) {
            throw new ModuleException('A subscription is confirmed by an e-mail in this shop, it can be made only in Magento');
        }
        static::save($email, self::SUBSCRIBED, $who instanceof CustomerEntity ? (int) $who->entity_id : 0, $storeId);
        static::tell(new NewsletterChanged($email, true, $storeId));
    }

    public static function unsubscribe(CustomerEntity $customer, int|string|null $store = null): void
    {
        $storeId = static::storeId($store);
        if (static::isSubscribed($customer, $storeId)) {
            static::save($customer->email, self::UNSUBSCRIBED, (int) $customer->entity_id, $storeId);
            static::tell(new NewsletterChanged($customer->email, false, $storeId));
        }
    }

    public static function isSubscribed(CustomerEntity $customer, int|string|null $store = null): bool
    {
        return (int) static::find($customer->email, static::storeId($store))?->subscriber_status === self::SUBSCRIBED;
    }

    private static function save(string $email, int $status, int $customerId, int $storeId): void
    {
        $row = static::find($email, $storeId);
        // a visitor who writes the e-mail of a customer does not take the subscription from the account
        $values = ['subscriber_status' => $status, 'change_status_at' => gmdate('Y-m-d H:i:s'), 'store_id' => $storeId]
            + ['customer_id' => $customerId ?: (int) $row?->customer_id];
        $row ? static::table('newsletter_subscriber')->where('subscriber_id', $row->subscriber_id)->update($values)
            : static::table('newsletter_subscriber')->insert($values + ['subscriber_email' => $email, 'subscriber_confirm_code' => bin2hex(random_bytes(16))]);
    }

    private static function find(string $email, int $storeId): ?object
    {
        $stores = static::table('store')->where('website_id', static::websiteId($storeId))->pluck('store_id')->all();

        return static::table('newsletter_subscriber')->where('subscriber_email', $email)->whereIn('store_id', $stores)->first();
    }
}
