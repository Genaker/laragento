<?php

namespace Laragento\Modules;

use Carbon\CarbonImmutable;
use Laragento\Events\CustomerChanged;
use Laragento\Events\CustomerLoggedIn;
use Laragento\Events\CustomerRegistered;
use Laragento\Events\CustomerRegistering;
use Laragento\Models\CustomerEntity;

/**
 * Registration and login with the accounts of Magento, in both directions: a customer who registers here can log in there
 */
class Customers extends Module
{
    /** What can be added to a customer: the new keys */
    public const PARTS = ['addresses', 'orders', 'wishlist', 'is_subscribed'];

    /**
     * The data of an account, without the password: Customers::make()->get($customer, with: ['addresses', 'orders'])
     *
     * @param CustomerEntity|int $customer the model or its ID: check first who asks
     * @param string[] $with from PARTS; the orders are the last 10, for all of them see Orders::ofCustomer()
     */
    public function get(CustomerEntity|int $customer, array $with = [], int|string|null $store = null): ?array
    {
        if ($unknown = array_diff($with, self::PARTS)) {
            throw new ModuleException('A customer has no part "'.reset($unknown).'", there are '.implode(', ', self::PARTS));
        }
        $customer = is_int($customer) ? CustomerEntity::find($customer) : $customer;
        if (! $customer) {
            return null;
        }
        $result = [
            'id' => (int) $customer->entity_id, 'email' => $customer->email, 'firstname' => $customer->firstname, 'lastname' => $customer->lastname,
            'group' => (int) $customer->group_id, 'website' => (int) $customer->website_id, 'is_active' => (bool) $customer->is_active,
            'created_at' => $customer->created_at?->format('Y-m-d H:i:s'),
        ];
        foreach ($with as $part) {
            $result[$part] = match ($part) {
                'addresses' => Addresses::make()->list($customer),
                'orders' => Orders::make()->ofCustomer($customer)['items'],
                'wishlist' => Wishlists::make()->items($customer, $store),
                'is_subscribed' => Newsletter::make()->isSubscribed($customer, $store),
            };
        }

        return $result;
    }

    /** The account with everything about it */
    public function full(CustomerEntity|int $customer, int|string|null $store = null): ?array
    {
        return $this->get($customer, self::PARTS, $store);
    }

    public function find(string $email, int|string|null $store = null): ?CustomerEntity
    {
        $query = CustomerEntity::where('email', $email);
        if ($this->isPerWebsite()) {
            $query->where('website_id', $this->websiteId($this->storeId($store)));
        }

        return $query->first();
    }

    /** The customer comes in: the same as checkPassword(), with the event CustomerLoggedIn */
    public function login(string $email, #[\SensitiveParameter] string $password, int|string|null $store = null): ?CustomerEntity
    {
        $customer = $this->checkPassword($email, $password, $store);
        $customer && $this->tell(new CustomerLoggedIn($customer));

        return $customer;
    }

    /**
     * The customer if the password is right, otherwise null: the same answer for a wrong password, an unknown e-mail,
     * a blocked account and an e-mail that is not confirmed. After several mistakes the account is blocked for some time.
     */
    public function checkPassword(string $email, #[\SensitiveParameter] string $password, int|string|null $store = null): ?CustomerEntity
    {
        $customer = $this->find($email, $store);
        if (! $customer || ! $customer->is_active || $this->isLocked($customer)) {
            return null;
        }
        if (! MagentoPassword::make()->check($password, $customer->password_hash)) {
            $this->countMistake($customer);

            return null;
        }
        if ($customer->confirmation && Settings::make()->isOn('customer/create_account/confirm', $customer->store_id)) {
            return null;
        }
        if ($customer->failures_num || $customer->lock_expires) {
            $this->save($customer, ['failures_num' => 0, 'first_failure' => null, 'lock_expires' => null]);
        }

        return $customer;
    }

    public function isLocked(CustomerEntity $customer): bool
    {
        $until = $customer->getRawOriginal('lock_expires');

        return $until !== null && CarbonImmutable::parse($until, 'UTC')->isFuture();
    }

    /**
     * Customers::make()->register('anna@example.com', 'Strong-pass-1', 'Anna', 'Bond')
     *
     * The list of customers in the admin panel shows the new one after the index "Customer Grid". Magento sends no e-mail.
     */
    public function register(
        string $email,
        string $password,
        string $firstName,
        string $lastName,
        int|string|null $store = null
    ): CustomerEntity {
        $storeId = $this->storeId($store);
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ModuleException('The e-mail is wrong');
        }
        if (trim($firstName) === '' || trim($lastName) === '') {
            throw new ModuleException('A customer needs a first name and a last name');
        }
        $this->checkStrength($password, $email);
        if ($this->find($email, $storeId)) {
            throw new ModuleException('There is an account with this e-mail already');
        }
        $this->tell(new CustomerRegistering($email, $firstName, $lastName, $storeId));
        $id = $this->table('customer_entity')->insertGetId([
            'website_id' => $this->websiteId($storeId),
            'store_id' => $storeId,
            'group_id' => (int) Settings::make()->get('customer/create_account/default_group', 1, $storeId),
            'email' => $email,
            'firstname' => $firstName,
            'lastname' => $lastName,
            'password_hash' => MagentoPassword::make()->hash($password),
            'rp_token' => null,
            'is_active' => 1,
            'disable_auto_group_change' => 0,
            'created_in' => $this->table('store')->where('store_id', $storeId)->value('name'),
            'created_at' => gmdate('Y-m-d H:i:s'),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], 'entity_id');

        $this->tell(new CustomerRegistered($customer = CustomerEntity::findOrFail($id)));

        return $customer;
    }

    /** The name of a customer, and the e-mail: a new one needs the password, so check it with checkPassword() first */
    public function change(CustomerEntity $customer, string $firstName, string $lastName, ?string $email = null): void
    {
        [$firstName, $lastName, $email] = [trim($firstName), trim($lastName), trim($email ?? $customer->email)];
        if ($firstName === '' || $lastName === '') {
            throw new ModuleException('A customer needs a first name and a last name');
        }
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ModuleException('The e-mail is wrong');
        }
        $other = $this->find($email, (int) $customer->store_id);
        if ($other && (int) $other->entity_id !== (int) $customer->entity_id) {
            throw new ModuleException('There is an account with this e-mail already');
        }
        $this->db()->transaction(function () use ($customer, $firstName, $lastName, $email) {
            // the subscription and the open cart follow the account
            $this->table('newsletter_subscriber')->where('customer_id', $customer->entity_id)->update(['subscriber_email' => $email]);
            $this->table('quote')->where('customer_id', $customer->entity_id)->where('is_active', 1)
                ->update(['customer_email' => $email, 'customer_firstname' => $firstName, 'customer_lastname' => $lastName]);
            $this->save($customer, ['firstname' => $firstName, 'lastname' => $lastName, 'email' => $email]);
        });
        $this->tell(new CustomerChanged($customer));
    }

    public function setPassword(CustomerEntity $customer, string $password): void
    {
        $this->checkStrength($password, $customer->email);
        $this->save($customer, [
            'password_hash' => MagentoPassword::make()->hash($password), 'rp_token' => null, 'rp_token_created_at' => null,
            'failures_num' => 0, 'first_failure' => null, 'lock_expires' => null,
        ]);
    }

    /** The rules of the shop: the length and how many kinds of characters */
    protected function checkStrength(string $password, string $email): void
    {
        $length = (int) Settings::make()->get('customer/password/minimum_password_length');
        $kinds = (int) Settings::make()->get('customer/password/required_character_classes_number');
        $has = preg_match('/[0-9]+/', $password) + preg_match('/[A-Z]+/', $password) + preg_match('/[a-z]+/', $password)
            + preg_match('/[^a-zA-Z0-9]+/', $password);
        if (mb_strlen($password) < $length || trim($password) !== $password) {
            throw new ModuleException("The password needs {$length} characters or more, without spaces at the ends");
        }
        if ($has < $kinds) {
            throw new ModuleException("The password needs {$kinds} kinds of: small letters, capital letters, digits, other characters");
        }
        if (strcasecmp($password, $email) === 0) {
            throw new ModuleException('The password cannot be the e-mail');
        }
    }

    protected function countMistake(CustomerEntity $customer): void
    {
        $limit = (int) Settings::make()->get('customer/password/lockout_failures');
        $minutes = (int) Settings::make()->get('customer/password/lockout_threshold');
        if (! $limit || ! $minutes) {
            return;
        }
        // the row is locked, so mistakes made at the same time are all counted
        $this->db()->transaction(function () use ($customer, $limit, $minutes) {
            $row = $this->table('customer_entity')->where('entity_id', $customer->entity_id)->lockForUpdate()
                ->first(['failures_num', 'first_failure', 'lock_expires']);
            $mistakes = (int) $row->failures_num + 1;
            $changes = ['failures_num' => $mistakes];
            if ($mistakes === 1 || ! $row->first_failure || $row->lock_expires !== null) {
                // the time of the last block is over, the count starts again
                $changes = ['failures_num' => 1, 'first_failure' => gmdate('Y-m-d H:i:s'), 'lock_expires' => null];
            } elseif ($mistakes >= $limit) {
                $changes['lock_expires'] = gmdate('Y-m-d H:i:s', time() + $minutes * 60);
            }
            $this->save($customer, $changes);
        });
    }

    protected function save(CustomerEntity $customer, array $changes): void
    {
        $this->table('customer_entity')->where('entity_id', $customer->entity_id)->update($changes);
        $customer->refresh();
    }

    protected function isPerWebsite(): bool
    {
        return Settings::make()->isOn('customer/account_share/scope');
    }
}
