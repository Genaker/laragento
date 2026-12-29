<?php

namespace Laragento\Modules;

use Carbon\CarbonImmutable;
use Laragento\Events\CustomerChanged;
use Laragento\Events\CustomerLoggedIn;
use Laragento\Events\CustomerRegistered;
use Laragento\Models\CustomerEntity;

/**
 * Registration and login with the accounts of Magento, in both directions: a customer who registers here can log in there
 */
class Customers extends Module
{
    /** What can be added to a customer: the new keys */
    public const PARTS = ['addresses', 'orders', 'wishlist', 'is_subscribed'];

    /**
     * The data of an account, without the password: Customers::get($customer, with: ['addresses', 'orders'])
     *
     * @param CustomerEntity|int $customer the model or its ID: check first who asks
     * @param string[] $with from PARTS; the orders are the last 10, for all of them see Orders::ofCustomer()
     */
    public static function get(CustomerEntity|int $customer, array $with = [], int|string|null $store = null): ?array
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
                'addresses' => Addresses::list($customer),
                'orders' => Orders::ofCustomer($customer)['items'],
                'wishlist' => Wishlists::items($customer, $store),
                'is_subscribed' => Newsletter::isSubscribed($customer, $store),
            };
        }

        return $result;
    }

    /** The account with everything about it */
    public static function full(CustomerEntity|int $customer, int|string|null $store = null): ?array
    {
        return static::get($customer, self::PARTS, $store);
    }

    public static function find(string $email, int|string|null $store = null): ?CustomerEntity
    {
        $query = CustomerEntity::where('email', $email);
        if (static::isPerWebsite()) {
            $query->where('website_id', static::websiteId(static::storeId($store)));
        }

        return $query->first();
    }

    /** The customer comes in: the same as checkPassword(), with the event CustomerLoggedIn */
    public static function login(string $email, #[\SensitiveParameter] string $password, int|string|null $store = null): ?CustomerEntity
    {
        $customer = static::checkPassword($email, $password, $store);
        $customer && static::tell(new CustomerLoggedIn($customer));

        return $customer;
    }

    /**
     * The customer if the password is right, otherwise null: the same answer for a wrong password, an unknown e-mail,
     * a blocked account and an e-mail that is not confirmed. After several mistakes the account is blocked for some time.
     */
    public static function checkPassword(string $email, #[\SensitiveParameter] string $password, int|string|null $store = null): ?CustomerEntity
    {
        $customer = static::find($email, $store);
        if (! $customer || ! $customer->is_active || static::isLocked($customer)) {
            return null;
        }
        if (! Passwords::check($password, $customer->password_hash)) {
            static::countMistake($customer);

            return null;
        }
        if ($customer->confirmation && Settings::isOn('customer/create_account/confirm', $customer->store_id)) {
            return null;
        }
        if ($customer->failures_num || $customer->lock_expires) {
            static::save($customer, ['failures_num' => 0, 'first_failure' => null, 'lock_expires' => null]);
        }

        return $customer;
    }

    public static function isLocked(CustomerEntity $customer): bool
    {
        $until = $customer->getRawOriginal('lock_expires');

        return $until !== null && CarbonImmutable::parse($until, 'UTC')->isFuture();
    }

    /**
     * Customers::register('anna@example.com', 'Strong-pass-1', 'Anna', 'Bond')
     *
     * The list of customers in the admin panel shows the new one after the index "Customer Grid". Magento sends no e-mail.
     */
    public static function register(
        string $email,
        string $password,
        string $firstName,
        string $lastName,
        int|string|null $store = null
    ): CustomerEntity {
        $storeId = static::storeId($store);
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ModuleException('The e-mail is wrong');
        }
        if (trim($firstName) === '' || trim($lastName) === '') {
            throw new ModuleException('A customer needs a first name and a last name');
        }
        static::checkStrength($password, $email);
        if (static::find($email, $storeId)) {
            throw new ModuleException('There is an account with this e-mail already');
        }
        $id = static::table('customer_entity')->insertGetId([
            'website_id' => static::websiteId($storeId),
            'store_id' => $storeId,
            'group_id' => (int) Settings::get('customer/create_account/default_group', 1, $storeId),
            'email' => $email,
            'firstname' => $firstName,
            'lastname' => $lastName,
            'password_hash' => Passwords::hash($password),
            'rp_token' => null,
            'is_active' => 1,
            'disable_auto_group_change' => 0,
            'created_in' => static::table('store')->where('store_id', $storeId)->value('name'),
            'created_at' => gmdate('Y-m-d H:i:s'),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], 'entity_id');

        static::tell(new CustomerRegistered($customer = CustomerEntity::findOrFail($id)));

        return $customer;
    }

    /** The name of a customer, and the e-mail: a new one needs the password, so check it with checkPassword() first */
    public static function change(CustomerEntity $customer, string $firstName, string $lastName, ?string $email = null): void
    {
        [$firstName, $lastName, $email] = [trim($firstName), trim($lastName), trim($email ?? $customer->email)];
        if ($firstName === '' || $lastName === '') {
            throw new ModuleException('A customer needs a first name and a last name');
        }
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ModuleException('The e-mail is wrong');
        }
        $other = static::find($email, (int) $customer->store_id);
        if ($other && (int) $other->entity_id !== (int) $customer->entity_id) {
            throw new ModuleException('There is an account with this e-mail already');
        }
        static::db()->transaction(function () use ($customer, $firstName, $lastName, $email) {
            // the subscription and the open cart follow the account
            static::table('newsletter_subscriber')->where('customer_id', $customer->entity_id)->update(['subscriber_email' => $email]);
            static::table('quote')->where('customer_id', $customer->entity_id)->where('is_active', 1)
                ->update(['customer_email' => $email, 'customer_firstname' => $firstName, 'customer_lastname' => $lastName]);
            static::save($customer, ['firstname' => $firstName, 'lastname' => $lastName, 'email' => $email]);
        });
        static::tell(new CustomerChanged($customer));
    }

    public static function setPassword(CustomerEntity $customer, string $password): void
    {
        static::checkStrength($password, $customer->email);
        static::save($customer, [
            'password_hash' => Passwords::hash($password), 'rp_token' => null, 'rp_token_created_at' => null,
            'failures_num' => 0, 'first_failure' => null, 'lock_expires' => null,
        ]);
    }

    /** The rules of the shop: the length and how many kinds of characters */
    private static function checkStrength(string $password, string $email): void
    {
        $length = (int) Settings::get('customer/password/minimum_password_length');
        $kinds = (int) Settings::get('customer/password/required_character_classes_number');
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

    private static function countMistake(CustomerEntity $customer): void
    {
        $limit = (int) Settings::get('customer/password/lockout_failures');
        $minutes = (int) Settings::get('customer/password/lockout_threshold');
        if (! $limit || ! $minutes) {
            return;
        }
        // the row is locked, so mistakes made at the same time are all counted
        static::db()->transaction(function () use ($customer, $limit, $minutes) {
            $row = static::table('customer_entity')->where('entity_id', $customer->entity_id)->lockForUpdate()
                ->first(['failures_num', 'first_failure', 'lock_expires']);
            $mistakes = (int) $row->failures_num + 1;
            $changes = ['failures_num' => $mistakes];
            if ($mistakes === 1 || ! $row->first_failure || $row->lock_expires !== null) {
                // the time of the last block is over, the count starts again
                $changes = ['failures_num' => 1, 'first_failure' => gmdate('Y-m-d H:i:s'), 'lock_expires' => null];
            } elseif ($mistakes >= $limit) {
                $changes['lock_expires'] = gmdate('Y-m-d H:i:s', time() + $minutes * 60);
            }
            static::save($customer, $changes);
        });
    }

    private static function save(CustomerEntity $customer, array $changes): void
    {
        static::table('customer_entity')->where('entity_id', $customer->entity_id)->update($changes);
        $customer->refresh();
    }

    private static function isPerWebsite(): bool
    {
        return Settings::isOn('customer/account_share/scope');
    }
}
