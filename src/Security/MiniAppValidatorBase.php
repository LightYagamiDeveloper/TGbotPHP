<?php

declare(strict_types=1);

namespace TGbotPHP\Security;

use LogicException;
use SodiumException;

/**
 * Validation of Telegram Mini App (Web App) init data.
 *
 * Mini Apps use HMAC (with the bot token) or Ed25519 (with Telegram's public
 * key), a different trust model from webhook requests. Keeping that logic here
 * leaves WebhookValidator focused on webhook security and both classes below
 * the method-count limit. WebhookValidator keeps delegating entry points.
*/
abstract class MiniAppValidatorBase
{
    /** Pattern of a lowercase or uppercase 64 character hex digest. */
    protected const string HEX_64 = '/^[a-fA-F0-9]{64}\z/';

    /** Ed25519 key Telegram signs Mini App data with (production). */
    public const string WEB_APP_PUBLIC_KEY = 'e7bf03a2fa4602af4580703d88dda5bb59f32ed8b02a56c187fe7d34caed242d';

    /** Ed25519 key Telegram signs Mini App data with (test environment). */
    public const string WEB_APP_TEST_PUBLIC_KEY = '40055058a4ee38156a06562e52eece92a771bcd8346a8c4615cb7376eddf72ec';
    /**
     * @return non-empty-string|null
     */
    protected static function decodePublicKey(string $publicKey): ?string
    {
        $key = preg_match(self::HEX_64, $publicKey) === 1 ? hex2bin($publicKey) : false;

        return is_string($key) && $key !== '' ? $key : null;
    }

    /**
     * Parse init data without parse_str, which rewrites names and keeps only
     * the last duplicate.
     *
     * @return array<string, string>|null Every field, or null when the data is malformed
     */
    protected static function parseInitData(string $initData): ?array
    {
        if ($initData === '' || strlen($initData) > 65536) {
            return null;
        }

        $fields = [];

        foreach (explode('&', $initData) as $pair) {
            if (!self::addInitDataField($pair, $fields)) {
                return null;
            }
        }

        return $fields;
    }

    /**
     * Parse one key=value pair, adding it to $fields; false when it is malformed.
     *
     * @param array<string, string> $fields
     */
    protected static function addInitDataField(string $pair, array &$fields): bool
    {
        $parts = self::splitPair($pair);

        if ($parts === null || array_key_exists($parts[0], $fields)) {
            return false;
        }

        $fields[$parts[0]] = $parts[1];

        return true;
    }

    /**
     * @return array{string, string}|null Decoded name and value, or null when the pair is malformed
     */
    protected static function splitPair(string $pair): ?array
    {
        if (!str_contains($pair, '=') || preg_match('/%(?![a-fA-F0-9]{2})/', $pair) === 1) {
            return null;
        }

        [$name, $value] = explode('=', $pair, 2);
        $name = urldecode($name);
        $value = urldecode($value);

        return self::isValidField($name, $value) ? [$name, $value] : null;
    }

    /** Whether a decoded field name and value can be part of signed data. */
    protected static function isValidField(string $name, string $value): bool
    {
        return preg_match('/^[A-Za-z_]\w*\z/', $name) === 1 && preg_match('/[\x00\r\n]/', $value) !== 1;
    }

    /**
     * A disabled age check (maxAge 0) still rejects a missing, non-numeric or future auth_date.
     *
     * @param array<string, string> $fields
     */
    protected static function isFresh(array $fields, int $maxAge): bool
    {
        $date = $fields['auth_date'] ?? '';

        if ($maxAge < 0 || preg_match('/^[1-9]\d*\z/', $date) !== 1) {
            return false;
        }

        return self::withinAge((int) filter_var($date, FILTER_VALIDATE_INT), $maxAge);
    }

    protected static function withinAge(int $timestamp, int $maxAge): bool
    {
        $now = time();

        return $timestamp > 0 && $timestamp <= $now && ($maxAge === 0 || $now - $timestamp <= $maxAge);
    }

    /**
     * @return non-empty-string|null
     */
    protected static function decodeSignature(string $signature): ?string
    {
        $binary = preg_match('/^[A-Za-z0-9_-]+\z/', $signature) === 1 ? self::base64Url($signature) : null;

        return $binary !== null && strlen($binary) === SODIUM_CRYPTO_SIGN_BYTES ? $binary : null;
    }

    /** Decode an unpadded URL-safe base64 signature, or null when malformed. */
    protected static function base64Url(string $signature): ?string
    {
        try {
            return sodium_base642bin($signature, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (SodiumException) {
            return null;
        }
    }

    /**
     * Fields sorted by key, one key=value per line.
     *
     * @param array<string, string> $fields
     */
    protected static function dataCheckString(array $fields): string
    {
        ksort($fields);

        $lines = [];
        foreach ($fields as $key => $value) {
            $lines[] = $key . '=' . $value;
        }

        return implode("\n", $lines);
    }
}
