<?php

namespace Laragento\Modules;

/** Texts encrypted with the key of the shop in the same way as in Magento, so each of them reads what the other one has written */
class Secrets extends Module
{
    /** ChaCha20-Poly1305, the only one that Magento writes now */
    private const CIPHER = 3;

    public static function encrypt(#[\SensitiveParameter] string $text): string
    {
        $keys = Tokens::keys();
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_CHACHA20POLY1305_IETF_NPUBBYTES);
        $version = array_key_last($keys);

        return "{$version}:".self::CIPHER.':'.base64_encode($nonce.sodium_crypto_aead_chacha20poly1305_ietf_encrypt($text, $nonce, $nonce, static::key($keys[$version])));
    }

    /** null when it is not encrypted like this, or with another key */
    public static function decrypt(string $secret): ?string
    {
        [$version, $cipher, $data] = explode(':', $secret, 3) + ['', '', ''];
        $key = Tokens::keys()[$version] ?? null;
        $data = (string) base64_decode($data);
        $size = SODIUM_CRYPTO_AEAD_CHACHA20POLY1305_IETF_NPUBBYTES;
        if ($key === null || (int) $cipher !== self::CIPHER || strlen($data) <= $size) {
            return null;
        }
        $nonce = substr($data, 0, $size);
        $text = sodium_crypto_aead_chacha20poly1305_ietf_decrypt(substr($data, $size), $nonce, $nonce, static::key($key));

        return $text === false ? null : $text;
    }

    private static function key(#[\SensitiveParameter] string $key): string
    {
        $key = str_starts_with($key, 'base64') ? (string) base64_decode(substr($key, 6)) : $key;

        return strlen($key) === SODIUM_CRYPTO_AEAD_CHACHA20POLY1305_IETF_KEYBYTES ? $key : throw new ModuleException('The key of the shop must have 32 characters');
    }
}
