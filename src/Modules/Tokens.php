<?php

namespace Laragento\Modules;

use Laragento\Models\CustomerEntity;

/**
 * The tokens of customers for the REST and GraphQL of Magento 2.4.4 and newer. A token from here is good there, and a token
 * from there is good here:
 *
 * $token = Tokens::issue(Customers::login($email, $password));
 * $customer = Tokens::customer($token); // null when it is wrong, old or revoked
 *
 * They are signed with the key of the shop. DB::connectMagento() reads it from env.php; in a Laravel project give it once,
 * in a service provider: Tokens::useKey(env('MAGENTO_CRYPT_KEY')). Whoever has this key can log in as any customer.
 */
class Tokens extends Module
{
    private const CUSTOMER = 3;
    private const HASHES = ['HS256' => 'sha256', 'HS384' => 'sha384', 'HS512' => 'sha512'];

    /** @var string[] */
    private static array $keys = [];

    /** @param string $key 'crypt' => 'key' of app/etc/env.php; after a change of the key there are several, the last one is used */
    public static function useKey(#[\SensitiveParameter] string $key): void
    {
        static::$keys = preg_split('/\s+/', trim($key), -1, PREG_SPLIT_NO_EMPTY);
    }

    /** @return string[] from the oldest one, for Secrets */
    public static function keys(): array
    {
        return static::$keys ?: throw new ModuleException('Give the key of the shop first: Tokens::useKey()');
    }

    public static function issue(CustomerEntity $customer): string
    {
        $algorithm = static::algorithm();
        $now = time();
        $minutes = (int) Settings::get('webapi/jwtauth/customer_expiration');
        $body = static::encode(json_encode(['kid' => '1', 'alg' => $algorithm])).'.'.static::encode(json_encode([
            'uid' => (int) $customer->entity_id, 'utypid' => self::CUSTOMER, 'iat' => $now, 'exp' => $now + $minutes * 60,
        ]));

        return $body.'.'.static::encode(static::sign($body, $algorithm));
    }

    public static function customer(?string $token): ?CustomerEntity
    {
        $parts = explode('.', (string) $token);
        if (count($parts) !== 3) {
            return null;
        }
        // the algorithm is of the shop, not the one that the token names
        $algorithm = static::algorithm();
        $header = static::decode($parts[0]);
        if (($header['alg'] ?? null) !== $algorithm
            || ! hash_equals(static::encode(static::sign("{$parts[0]}.{$parts[1]}", $algorithm)), $parts[2])
        ) {
            return null;
        }
        $claims = static::decode($parts[1]) + ['uid' => 0, 'utypid' => 0, 'iat' => 0, 'exp' => 0];
        if ($claims['utypid'] !== self::CUSTOMER || $claims['exp'] <= time()) {
            return null;
        }
        $revoked = static::table('jwt_auth_revoked')->where('user_type_id', self::CUSTOMER)->where('user_id', $claims['uid'])
            ->value('revoke_before');
        if ($revoked !== null && $claims['iat'] <= $revoked) {
            return null;
        }

        return CustomerEntity::where('is_active', 1)->find($claims['uid']);
    }

    /** Log out everywhere: all tokens of the customer until now are not good any more, in Magento too */
    public static function revoke(CustomerEntity $customer): void
    {
        static::table('jwt_auth_revoked')->upsert(
            [['user_type_id' => self::CUSTOMER, 'user_id' => $customer->entity_id, 'revoke_before' => time()]],
            ['user_type_id', 'user_id'], ['revoke_before']
        );
    }

    private static function algorithm(): string
    {
        $algorithm = (string) Settings::get('webapi/jwtauth/jwt_alg');

        return isset(self::HASHES[$algorithm]) ? $algorithm
            : throw new ModuleException("Tokens with the algorithm {$algorithm} are only for Magento");
    }

    private static function sign(string $body, string $algorithm): string
    {
        $keys = static::keys();

        // as Magento makes a short key longer
        return hash_hmac(self::HASHES[$algorithm], $body, str_pad(end($keys), 2048, '&', STR_PAD_BOTH), true);
    }

    private static function encode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function decode(string $data): array
    {
        $values = json_decode((string) base64_decode(strtr($data, '-_', '+/')), true);

        return is_array($values) ? $values : [];
    }
}
