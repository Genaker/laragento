<?php

namespace Laragento\Modules;

use Laragento\Models\CustomerEntity;

/**
 * The tokens of customers for the REST and GraphQL of Magento 2.4.4 and newer. A token from here is good there, and a token
 * from there is good here:
 *
 * $token = Tokens::make()->issue(Customers::make()->login($email, $password));
 * $customer = Tokens::make()->customer($token); // null when it is wrong, old or revoked
 *
 * They are signed with the key of the shop. DB::connectMagento() reads it from env.php; in a Laravel project give it once,
 * in a service provider: Tokens::make()->useKey(env('MAGENTO_CRYPT_KEY')). Whoever has this key can log in as any customer.
 */
class Tokens extends Module
{
    private const CUSTOMER = 3;
    private const HASHES = ['HS256' => 'sha256', 'HS384' => 'sha384', 'HS512' => 'sha512'];

    /** @var string[] */
    private static array $keys = [];

    /** @param string $key 'crypt' => 'key' of app/etc/env.php; after a change of the key there are several, the last one is used */
    public function useKey(#[\SensitiveParameter] string $key): void
    {
        static::$keys = preg_split('/\s+/', trim($key), -1, PREG_SPLIT_NO_EMPTY);
    }

    /** @return string[] from the oldest one, for Secrets */
    public function keys(): array
    {
        return static::$keys ?: throw new ModuleException('Give the key of the shop first: Tokens::make()->useKey()');
    }

    public function issue(CustomerEntity $customer): string
    {
        $algorithm = $this->algorithm();
        $now = time();
        $minutes = (int) Settings::make()->get('webapi/jwtauth/customer_expiration');
        $body = $this->encode(json_encode(['kid' => '1', 'alg' => $algorithm])).'.'.$this->encode(json_encode([
            'uid' => (int) $customer->entity_id, 'utypid' => self::CUSTOMER, 'iat' => $now, 'exp' => $now + $minutes * 60,
        ]));

        return $body.'.'.$this->encode($this->sign($body, $algorithm));
    }

    public function customer(?string $token): ?CustomerEntity
    {
        $parts = explode('.', (string) $token);
        if (count($parts) !== 3) {
            return null;
        }
        // the algorithm is of the shop, not the one that the token names
        $algorithm = $this->algorithm();
        $header = $this->decode($parts[0]);
        if (($header['alg'] ?? null) !== $algorithm
            || ! hash_equals($this->encode($this->sign("{$parts[0]}.{$parts[1]}", $algorithm)), $parts[2])
        ) {
            return null;
        }
        $claims = $this->decode($parts[1]) + ['uid' => 0, 'utypid' => 0, 'iat' => 0, 'exp' => 0];
        if ($claims['utypid'] !== self::CUSTOMER || $claims['exp'] <= time()) {
            return null;
        }
        $revoked = $this->table('jwt_auth_revoked')->where('user_type_id', self::CUSTOMER)->where('user_id', $claims['uid'])
            ->value('revoke_before');
        if ($revoked !== null && $claims['iat'] <= $revoked) {
            return null;
        }

        return CustomerEntity::where('is_active', 1)->find($claims['uid']);
    }

    /**
     * Log out everywhere: all tokens of the customer until now are not good any more, in Magento too
     *
     * @param int|null $before tokens made until this second are over; nothing is now
     */
    public function revoke(CustomerEntity $customer, ?int $before = null): void
    {
        $this->table('jwt_auth_revoked')->upsert(
            [['user_type_id' => self::CUSTOMER, 'user_id' => $customer->entity_id, 'revoke_before' => $before ?? time()]],
            ['user_type_id', 'user_id'], ['revoke_before']
        );
    }

    protected function algorithm(): string
    {
        $algorithm = (string) Settings::make()->get('webapi/jwtauth/jwt_alg');

        return isset(self::HASHES[$algorithm]) ? $algorithm
            : throw new ModuleException("Tokens with the algorithm {$algorithm} are only for Magento");
    }

    protected function sign(string $body, string $algorithm): string
    {
        $keys = $this->keys();

        // as Magento makes a short key longer
        return hash_hmac(self::HASHES[$algorithm], $body, str_pad(end($keys), 2048, '&', STR_PAD_BOTH), true);
    }

    protected function encode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    protected function decode(string $data): array
    {
        $values = json_decode((string) base64_decode(strtr($data, '-_', '+/')), true);

        return is_array($values) ? $values : [];
    }
}
