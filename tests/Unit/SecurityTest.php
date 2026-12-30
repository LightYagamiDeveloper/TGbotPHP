<?php

declare(strict_types=1);

namespace TGbotPHP\Tests\Unit;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use TGbotPHP\Core\Config;
use TGbotPHP\Framework\Bot;
use TGbotPHP\Framework\Runner\WebhookHandler;
use TGbotPHP\Security\LogRedactor;
use TGbotPHP\Security\WebhookValidator;
use TGbotPHP\Testing\FakeTransport;
use TGbotPHP\Tests\Support\Updates;

final class SecurityTest extends TestCase
{
    private const string IP_SECRET = 'ip-verification-secret';
    public function testSecretTokenValidation(): void
    {
        self::assertFalse(WebhookValidator::validate('', null));
        self::assertFalse(WebhookValidator::validate('', ''));
        self::assertFalse(WebhookValidator::validate('', 'secret'));
        self::assertFalse(WebhookValidator::validate('secret', null));
        self::assertFalse(WebhookValidator::validate('secret', ''));
        self::assertFalse(WebhookValidator::validate('secret', 'wrong'));
        self::assertTrue(WebhookValidator::validate('secret', 'secret'));
    }

    public function testSignatureValidation(): void
    {
        $signature = hash_hmac('sha256', 'body', 'key');

        self::assertTrue(WebhookValidator::validateSignature('body', $signature, 'key'));
        self::assertFalse(WebhookValidator::validateSignature('tampered', $signature, 'key'));
    }

    public function testTelegramIpRanges(): void
    {
        self::assertCount(2, WebhookValidator::telegramIpRanges());
        self::assertTrue(WebhookValidator::isTelegramIp('149.154.167.220'));
        self::assertTrue(WebhookValidator::isTelegramIp('91.108.6.1'));
        self::assertFalse(WebhookValidator::isTelegramIp('149.154.176.1'));
        self::assertFalse(WebhookValidator::isTelegramIp('8.8.8.8'));
        self::assertFalse(WebhookValidator::isTelegramIp('not-an-ip'));
    }

    public function testWebAppDataValidation(): void
    {
        $data = [
            'auth_date' => (string) time(),
            'query_id' => 'AAHdF6IQAAAAAN0XohDhrOrc',
            'user' => '{"id":279058397,"first_name":"Vladislav"}',
        ];
        ksort($data);
        $checkString = implode("\n", array_map(static fn($k, $v) => "$k=$v", array_keys($data), $data));
        $secret = hash_hmac('sha256', Updates::TOKEN, 'WebAppData', true);
        $hash = hash_hmac('sha256', $checkString, $secret);

        $initData = http_build_query($data + ['hash' => $hash]);

        $validated = WebhookValidator::validateWebAppData($initData, Updates::TOKEN);
        self::assertNotNull($validated);
        self::assertSame($data['user'], $validated['user']);

        self::assertNull(WebhookValidator::validateWebAppData($initData, '1:other'));
        self::assertNull(WebhookValidator::validateWebAppData(
            str_replace('Vladislav', 'Mallory', $initData),
            Updates::TOKEN,
        ));
        self::assertNull(WebhookValidator::validateWebAppData('auth_date=1', Updates::TOKEN));
    }

    public function testMalformedWebAppDataIsRejected(): void
    {
        $secret = hash_hmac('sha256', Updates::TOKEN, 'WebAppData', true);
        $hash = hash_hmac('sha256', 'auth_date=' . time(), $secret);

        self::assertNotNull(WebhookValidator::validateWebAppData(
            'auth_date=' . time() . "&hash=$hash",
            Updates::TOKEN,
        ));
        self::assertNull(WebhookValidator::validateWebAppData(
            'auth_date=' . time() . "&user[]=x&hash=$hash",
            Updates::TOKEN,
        ), 'Nested values');
        self::assertNull(WebhookValidator::validateWebAppData(
            'auth_date=' . time() . "&0=x&hash=$hash",
            Updates::TOKEN,
        ), 'Numeric keys');
        self::assertNull(
            WebhookValidator::validateWebAppData('auth_date=' . time() . '&hash=', Updates::TOKEN),
            'Empty hash',
        );
    }

    public function testExpiredWebAppDataIsRejected(): void
    {
        $data = ['auth_date' => (string) (time() - 7200), 'query_id' => 'q'];
        $secret = hash_hmac('sha256', Updates::TOKEN, 'WebAppData', true);
        $hash = hash_hmac('sha256', "auth_date={$data['auth_date']}\nquery_id=q", $secret);

        $initData = http_build_query($data + ['hash' => $hash]);

        self::assertNull(WebhookValidator::validateWebAppData($initData, Updates::TOKEN, 3600));
        self::assertNotNull(WebhookValidator::validateWebAppData($initData, Updates::TOKEN, 0));
    }

    #[RequiresPhpExtension('sodium')]
    public function testWebAppSignatureForThirdParties(): void
    {
        $keyPair = sodium_crypto_sign_keypair();
        $publicKey = bin2hex(sodium_crypto_sign_publickey($keyPair));
        $fields = ['auth_date' => (string) time(), 'query_id' => 'AAH', 'user' => '{"id":7,"first_name":"Ada"}'];

        $signature = sodium_bin2base64(
            sodium_crypto_sign_detached(
                "12345678:WebAppData\nauth_date={$fields['auth_date']}\nquery_id=AAH\nuser={$fields['user']}",
                sodium_crypto_sign_secretkey($keyPair),
            ),
            SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING,
        );
        $initData = http_build_query($fields + ['signature' => $signature, 'hash' => 'ignored']);

        self::assertSame($fields, WebhookValidator::validateWebAppSignature(
            $initData,
            12345678,
            publicKey: $publicKey,
        ));

        self::assertNull(
            WebhookValidator::validateWebAppSignature($initData, 87654321, publicKey: $publicKey),
            'Other bot',
        );
        self::assertNull(WebhookValidator::validateWebAppSignature($initData, 12345678), 'Not signed by Telegram');
        self::assertNull(WebhookValidator::validateWebAppSignature(
            str_replace('Ada', 'Eve', $initData),
            12345678,
            publicKey: $publicKey,
        ), 'Tampered');
        self::assertNull(WebhookValidator::validateWebAppSignature(
            http_build_query($fields),
            12345678,
            publicKey: $publicKey,
        ), 'No signature');
        self::assertNull(WebhookValidator::validateWebAppSignature(
            http_build_query($fields + ['signature' => '!!']),
            12345678,
            publicKey: $publicKey,
        ), 'Invalid base64');
        self::assertNull(
            WebhookValidator::validateWebAppSignature($initData, 12345678, publicKey: 'abcd'),
            'Invalid key',
        );
    }

    #[RequiresPhpExtension('sodium')]
    public function testExpiredWebAppSignatureIsRejected(): void
    {
        $keyPair = sodium_crypto_sign_keypair();
        $authDate = (string) (time() - 7200);
        $signature = sodium_bin2base64(
            sodium_crypto_sign_detached("1:WebAppData\nauth_date=$authDate", sodium_crypto_sign_secretkey($keyPair)),
            SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING,
        );
        $initData = "auth_date=$authDate&signature=$signature";
        $publicKey = bin2hex(sodium_crypto_sign_publickey($keyPair));

        self::assertNull(WebhookValidator::validateWebAppSignature($initData, 1, 3600, $publicKey));
        self::assertSame(['auth_date' => $authDate], WebhookValidator::validateWebAppSignature(
            $initData,
            1,
            0,
            $publicKey,
        ));
    }

    #[RequiresPhpExtension('sodium')]
    public function testTelegramPublicKeysAreWellFormed(): void
    {
        foreach ([WebhookValidator::WEB_APP_PUBLIC_KEY, WebhookValidator::WEB_APP_TEST_PUBLIC_KEY] as $key) {
            self::assertSame(SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES, strlen((string) hex2bin($key)));
        }
    }

    public function testWebAppDataInTelegramsOrderAndCase(): void
    {
        // Telegram does not sort the fields: the check string must be sorted by the validator
        $fields = ['user' => '{"id":1}', 'query_id' => 'Q', 'auth_date' => (string) time()];
        $secret = hash_hmac('sha256', Updates::TOKEN, 'WebAppData', true);
        $hash = hash_hmac('sha256', "auth_date={$fields['auth_date']}\nquery_id=Q\nuser={\"id\":1}", $secret);

        self::assertNotNull(WebhookValidator::validateWebAppData(
            http_build_query($fields + ['hash' => $hash]),
            Updates::TOKEN,
        ));
        $query = http_build_query($fields + ['hash' => strtoupper($hash)]);
        self::assertNotNull(WebhookValidator::validateWebAppData($query, Updates::TOKEN));
        self::assertNull(WebhookValidator::validateWebAppData(
            http_build_query($fields + ['hash' => '']),
            Updates::TOKEN,
        ));
    }

    public function testWebhookIpVerificationAcceptsTelegramRange(): void
    {
        $bot = new Bot(
            new Config(Updates::TOKEN, secretToken: self::IP_SECRET)->withTelegramIpVerification(),
            transport: new FakeTransport(),
        );
        $calls = 0;
        $bot->command('start', function () use (&$calls): void {
            $calls++;
        });

        $previous = self::withRemoteAddr('149.154.167.220');
        try {
            self::assertTrue($bot->handle(Updates::json(Updates::message('/start')), self::IP_SECRET));
            self::assertSame(1, $calls);
        } finally {
            self::restoreRemoteAddr($previous);
        }
    }

    public function testWebhookIpVerificationRejectsOtherAddresses(): void
    {
        $bot = new Bot(
            new Config(Updates::TOKEN, secretToken: self::IP_SECRET)->withTelegramIpVerification(),
            transport: new FakeTransport(),
        );
        $calls = 0;
        $bot->command('start', function () use (&$calls): void {
            $calls++;
        });
        $body = Updates::json(Updates::message('/start'));

        foreach (['8.8.8.8', '149.154.176.1'] as $address) {
            $previous = self::withRemoteAddr($address);
            try {
                self::assertFalse($bot->handle($body, self::IP_SECRET), $address);
                self::assertSame(0, $calls, $address);

                $rejection = new ReflectionMethod(WebhookHandler::class, 'rejection');
                self::assertSame(403, $rejection->invoke(new WebhookHandler($bot), self::IP_SECRET), $address);
            } finally {
                self::restoreRemoteAddr($previous);
            }
        }
    }

    public function testWebhookIpVerificationIsOffByDefault(): void
    {
        $bot = new Bot(new Config(Updates::TOKEN, secretToken: self::IP_SECRET), transport: new FakeTransport());
        $calls = 0;
        $bot->command('start', function () use (&$calls): void {
            $calls++;
        });

        $previous = self::withRemoteAddr('8.8.8.8');
        try {
            self::assertTrue($bot->handle(Updates::json(Updates::message('/start')), self::IP_SECRET));
            self::assertSame(1, $calls);
        } finally {
            self::restoreRemoteAddr($previous);
        }
    }

    public function testWebhookIpVerificationRefusesRequestsWithoutRemoteAddr(): void
    {
        $bot = new Bot(
            new Config(Updates::TOKEN, secretToken: self::IP_SECRET)->withTelegramIpVerification(),
            transport: new FakeTransport(),
        );

        $previous = self::withRemoteAddr('8.8.8.8');
        unset($_SERVER['REMOTE_ADDR']);

        try {
            self::assertFalse($bot->handle(Updates::json(Updates::message('/start')), self::IP_SECRET));
        } finally {
            self::restoreRemoteAddr($previous);
        }
    }

    /**
     * @return string|null The previous REMOTE_ADDR, or null when there was none
     */
    private static function withRemoteAddr(string $ip): ?string
    {
        $previous = $_SERVER['REMOTE_ADDR'] ?? null;
        $_SERVER['REMOTE_ADDR'] = $ip;

        return is_string($previous) ? $previous : null;
    }

    private static function restoreRemoteAddr(?string $previous): void
    {
        if ($previous === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $previous;
        }
    }
}
