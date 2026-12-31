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
    public function subscribe(CustomerEntity|string $who, int|string|null $store = null): void
    {
        $storeId = $this->storeId($store);
        $email = $who instanceof CustomerEntity ? $who->email : trim($who);
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
            throw new ModuleException('The e-mail is wrong');
        }
        if (! Settings::make()->isOn('newsletter/general/active', $storeId)) {
            throw new ModuleException('The newsletter is switched off in this shop');
        }
        if (is_string($who) && ! Settings::make()->isOn('newsletter/subscription/allow_guest_subscribe', $storeId)) {
            throw new ModuleException('Log in to subscribe to the newsletter');
        }
        if (Settings::make()->isOn('newsletter/subscription/confirm', $storeId)) {
            throw new ModuleException('A subscription is confirmed by an e-mail in this shop, it can be made only in Magento');
        }
        // a visitor cannot subscribe a customer again who has unsubscribed: only the customer does that, logged in
        if (is_string($who) && $this->find($email, $storeId)?->customer_id) {
            return;
        }
        $this->save($email, self::SUBSCRIBED, $who instanceof CustomerEntity ? (int) $who->entity_id : 0, $storeId);
        $this->tell(new NewsletterChanged($email, true, $storeId));
    }

    public function unsubscribe(CustomerEntity $customer, int|string|null $store = null): void
    {
        $storeId = $this->storeId($store);
        if ($this->isSubscribed($customer, $storeId)) {
            $this->save($customer->email, self::UNSUBSCRIBED, (int) $customer->entity_id, $storeId);
            $this->tell(new NewsletterChanged($customer->email, false, $storeId));
        }
    }

    public function isSubscribed(CustomerEntity $customer, int|string|null $store = null): bool
    {
        return (int) $this->find($customer->email, $this->storeId($store))?->subscriber_status === self::SUBSCRIBED;
    }

    protected function save(string $email, int $status, int $customerId, int $storeId): void
    {
        $row = $this->find($email, $storeId);
        // a visitor who writes the e-mail of a customer does not take the subscription from the account
        $values = ['subscriber_status' => $status, 'change_status_at' => gmdate('Y-m-d H:i:s'), 'store_id' => $storeId]
            + ['customer_id' => $customerId ?: (int) $row?->customer_id];
        $row ? $this->table('newsletter_subscriber')->where('subscriber_id', $row->subscriber_id)->update($values)
            : $this->table('newsletter_subscriber')->insert($values + ['subscriber_email' => $email, 'subscriber_confirm_code' => bin2hex(random_bytes(16))]);
    }

    protected function find(string $email, int $storeId): ?object
    {
        $stores = $this->table('store')->where('website_id', $this->websiteId($storeId))->pluck('store_id')->all();

        return $this->firstInAnyCase(fn () => $this->table('newsletter_subscriber')->whereIn('store_id', $stores), 'subscriber_email', $email);
    }
}
