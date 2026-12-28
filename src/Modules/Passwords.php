<?php

namespace Laragento\Modules;

/** Passwords as Magento keeps them, "hash:salt:version", also the old ones */
class Passwords
{
    private const MD5 = 0;
    private const SHA256 = 1;
    private const ARGON = 2;
    private const ARGON_WITH_NUMBERS = 3;

    public static function hash(string $password): string
    {
        static::needSodium();
        $salt = bin2hex(random_bytes(16));
        [$length, $operations, $memory] = [
            SODIUM_CRYPTO_SIGN_SEEDBYTES,
            SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
            SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
        ];

        return static::argon($password, $salt, $length, $operations, $memory)
            .":{$salt}:".implode('_', [self::ARGON_WITH_NUMBERS, $length, $operations, $memory]);
    }

    public static function check(string $password, ?string $hash): bool
    {
        $parts = explode(':', (string) $hash, 3);
        if ($password === '' || count($parts) !== 3 || $parts[0] === '') {
            return false;
        }
        [$expected, $salt, $versions] = $parts;
        // an old hash that was made stronger has several versions, and each was applied to the result of the one before
        foreach (explode(':', $versions) as $version) {
            $numbers = array_map('intval', explode('_', $version));
            $password = match ($numbers[0]) {
                self::MD5 => md5($salt.$password),
                self::SHA256 => hash('sha256', $salt.$password),
                self::ARGON => static::argon(
                    $password, $salt, 32, 2, 67108864
                ),
                self::ARGON_WITH_NUMBERS => count($numbers) === 4
                    ? static::argon($password, $salt, $numbers[1], $numbers[2], $numbers[3])
                    : '',
                default => '',
            };
            if ($password === '') {
                return false;
            }
        }

        return hash_equals($expected, $password);
    }

    private static function argon(string $password, string $salt, int $length, int $operations, int $memory): string
    {
        static::needSodium();
        $salt = substr(str_pad($salt, SODIUM_CRYPTO_PWHASH_SALTBYTES, $salt), 0, SODIUM_CRYPTO_PWHASH_SALTBYTES);

        return bin2hex(sodium_crypto_pwhash(
            $length, $password, $salt, $operations, $memory, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
        ));
    }

    private static function needSodium(): void
    {
        if (! function_exists('sodium_crypto_pwhash')) {
            throw new ModuleException('Passwords of Magento need the PHP extension sodium');
        }
    }
}
