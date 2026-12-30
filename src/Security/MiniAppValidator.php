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
final class MiniAppValidator extends MiniAppValidatorBase
{

    /**
     * Validate Telegram Web App (Mini App) init data with the bot token.
     *
     * @param int $maxAge Maximum accepted age of auth_date in seconds (0 disables the check)
     * @return array<string, string>|null The parsed data (without hash and signature) when valid
     *
     * @see https://core.telegram.org/bots/webapps#validating-data-received-via-the-mini-app
     */
    public static function validateWebAppData(string $initData, string $botToken, int $maxAge = 86400): ?array
    {
        $fields = self::parseInitData($initData);

        if ($fields === null || $botToken === '') {
            return null;
        }

        $hash = $fields['hash'] ?? '';
        unset($fields['hash']);

        return self::hashMatches($fields, $hash, $botToken, $maxAge) ? self::withoutSignature($fields) : null;
    }

    /**
     * @param array<string, string> $fields
     */
    private static function hashMatches(array $fields, string $hash, string $botToken, int $maxAge): bool
    {
        return preg_match(MiniAppValidatorBase::HEX_64, $hash) === 1
            && hash_equals(self::initDataHash($fields, $botToken), strtolower($hash))
            && self::isFresh($fields, $maxAge);
    }

    /**
     * @param array<string, string> $fields
     * @return array<string, string>
     */
    private static function withoutSignature(array $fields): array
    {
        unset($fields['signature']);

        return $fields;
    }

    /**
     * Validate Mini App init data without the bot token, with Telegram's Ed25519 signature.
     *
     * For services that receive the data of a bot they do not own: they only
     * need the bot id. Requires the sodium extension.
     *
     * @param int $maxAge Maximum accepted age of auth_date in seconds (0 disables the check)
     * @param string $publicKey Telegram's key, hex encoded: WEB_APP_PUBLIC_KEY, or
     *     WEB_APP_TEST_PUBLIC_KEY for the test environment
     * @return array<string, string>|null The parsed data (without hash and signature) when valid
     *
     * @see https://core.telegram.org/bots/webapps#validating-data-for-third-party-use
     */
    public static function validateWebAppSignature(
        string $initData,
        int $botId,
        int $maxAge = 86400,
        string $publicKey = self::WEB_APP_PUBLIC_KEY,
    ): ?array {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            throw new LogicException('validateWebAppSignature() requires the sodium extension');
        }

        $fields = $botId > 0 ? self::parseInitData($initData) : null;
        $key = self::decodePublicKey($publicKey);
        $signature = $fields === null ? null : self::decodeSignature($fields['signature'] ?? '');

        if ($fields === null || $key === null || $signature === null) {
            return null;
        }

        unset($fields['hash'], $fields['signature']);

        return self::signatureMatches($fields, "$botId:WebAppData\n", [$signature, $key], $maxAge) ? $fields : null;
    }

    /**
     * @param array<string, string> $fields
     * @param array{non-empty-string, non-empty-string} $signatureAndKey
     */
    private static function signatureMatches(array $fields, string $prefix, array $signatureAndKey, int $maxAge): bool
    {
        [$signature, $key] = $signatureAndKey;

        return self::isFresh($fields, $maxAge)
            && sodium_crypto_sign_verify_detached($signature, $prefix . self::dataCheckString($fields), $key);
    }

    /**
     * @param array<string, string> $fields
     */
    private static function initDataHash(array $fields, string $botToken): string
    {
        $secretKey = hash_hmac('sha256', $botToken, 'WebAppData', true);

        return hash_hmac('sha256', self::dataCheckString($fields), $secretKey);
    }
}
