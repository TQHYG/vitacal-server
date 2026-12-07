<?php

declare(strict_types=1);

namespace PsvCal\Support;

use RuntimeException;

/**
 * AES-256-GCM symmetric encryption for storing CalDAV passwords at rest.
 */
final class Crypto
{
    private const CIPHER = 'aes-256-gcm';
    private const IV_LENGTH = 12;
    private const TAG_LENGTH = 16;
    private const VERSION_PREFIX = 'v1:';

    private string $rawKeySpec;
    private ?string $key = null;

    public function __construct(string $rawKeySpec)
    {
        $this->rawKeySpec = $rawKeySpec;
    }

    private function resolveKey(): string
    {
        if ($this->key === null) {
            $this->key = self::parseKey($this->rawKeySpec);
        }
        return $this->key;
    }

    private static function parseKey(string $spec): string
    {
        $spec = trim($spec);
        if ($spec === '' || str_contains($spec, 'REPLACE_WITH_')) {
            throw new RuntimeException('APP_ENC_KEY is not configured.');
        }

        if (str_starts_with($spec, 'base64:')) {
            $decoded = base64_decode(substr($spec, 7), true);
            if ($decoded !== false && strlen($decoded) === 32) {
                return $decoded;
            }
            throw new RuntimeException('APP_ENC_KEY base64 value must decode to exactly 32 bytes.');
        }

        if (ctype_xdigit($spec) && strlen($spec) === 64) {
            $decoded = hex2bin($spec);
            if ($decoded !== false && strlen($decoded) === 32) {
                return $decoded;
            }
        }

        if (strlen($spec) === 32) {
            return $spec;
        }

        throw new RuntimeException('APP_ENC_KEY must be a 32-byte key (base64:<44 chars> or 64 hex chars).');
    }

    public function encrypt(string $plaintext): string
    {
        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $this->resolveKey(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::TAG_LENGTH
        );

        if ($ciphertext === false || strlen($tag) !== self::TAG_LENGTH) {
            throw new RuntimeException('AES-256-GCM encryption failed.');
        }

        return self::VERSION_PREFIX . base64_encode($iv . $tag . $ciphertext);
    }

    public function decrypt(string $payload): string
    {
        if (!str_starts_with($payload, self::VERSION_PREFIX)) {
            throw new RuntimeException('Unsupported encrypted payload format.');
        }

        $blob = base64_decode(substr($payload, strlen(self::VERSION_PREFIX)), true);
        if ($blob === false || strlen($blob) < self::IV_LENGTH + self::TAG_LENGTH) {
            throw new RuntimeException('Corrupted encrypted payload.');
        }

        $iv = substr($blob, 0, self::IV_LENGTH);
        $tag = substr($blob, self::IV_LENGTH, self::TAG_LENGTH);
        $ciphertext = substr($blob, self::IV_LENGTH + self::TAG_LENGTH);

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $this->resolveKey(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        if ($plaintext === false) {
            throw new RuntimeException('AES-256-GCM decryption failed or authentication tag mismatch.');
        }

        return $plaintext;
    }
}
