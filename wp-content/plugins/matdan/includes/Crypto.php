<?php
namespace Matdan;

defined('ABSPATH') || exit;

/**
 * All keys derive from MATDAN_KEY (32 random bytes, base64), which lives in the
 * environment and never in the database.
 */
final class Crypto
{
    private static array $keys = [];

    public static function ready(): bool
    {
        return self::master() !== null;
    }

    private static function master(): ?string
    {
        $raw = defined('MATDAN_KEY') ? (string) constant('MATDAN_KEY') : (string) getenv('MATDAN_KEY');
        $key = base64_decode($raw, true);
        return $key !== false && strlen($key) === 32 ? $key : null;
    }

    private static function key(string $purpose): string
    {
        if (!isset(self::$keys[$purpose])) {
            $master = self::master() ?? throw new \RuntimeException('MATDAN_KEY is missing or is not 32 base64-encoded bytes.');
            self::$keys[$purpose] = hash_hkdf('sha256', $master, 32, 'matdan:' . $purpose);
        }
        return self::$keys[$purpose];
    }

    public static function encrypt(string $plain, string $purpose = 'data'): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return $nonce . sodium_crypto_secretbox($plain, $nonce, self::key($purpose));
    }

    public static function decrypt(string $box, string $purpose = 'data'): string
    {
        $n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        $plain = strlen($box) > $n ? sodium_crypto_secretbox_open(substr($box, $n), substr($box, 0, $n), self::key($purpose)) : false;
        if ($plain === false) {
            throw new \RuntimeException('Stored data could not be decrypted.');
        }
        return $plain;
    }

    public static function encryptText(string $plain): string
    {
        return base64_encode(self::encrypt($plain));
    }

    public static function decryptText(string $box): string
    {
        return self::decrypt((string) base64_decode($box, true));
    }

    /** Keyed hash: allows lookups by NID without a brute-forceable plain hash. */
    public static function mac(string $value, string $purpose): string
    {
        return hash_hmac('sha256', $value, self::key('mac:' . $purpose));
    }

    /** @return array{public:string,wrapped:string} election key pair, private half locked by a passphrase */
    public static function electionKeys(string $passphrase): array
    {
        $pair = sodium_crypto_box_keypair();
        $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = sodium_crypto_secretbox($pair, $nonce, self::passKey($passphrase, $salt));
        return ['public' => base64_encode(sodium_crypto_box_publickey($pair)), 'wrapped' => base64_encode($salt . $nonce . $box)];
    }

    public static function unlockElection(string $wrapped, string $passphrase): string
    {
        $raw = base64_decode($wrapped);
        $s = SODIUM_CRYPTO_PWHASH_SALTBYTES;
        $n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        $pair = sodium_crypto_secretbox_open(substr($raw, $s + $n), substr($raw, $s, $n), self::passKey($passphrase, substr($raw, 0, $s)));
        if ($pair === false) {
            throw new Problem('The counting passphrase is not correct.', 403, 'passphrase');
        }
        return $pair;
    }

    private static function passKey(string $passphrase, string $salt): string
    {
        return sodium_crypto_pwhash(
            SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $passphrase, $salt,
            SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE, 67108864, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
        );
    }
}
