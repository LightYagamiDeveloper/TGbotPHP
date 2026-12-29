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

/**
 */
final class WebhookSecurityTest extends TestCase
{
    /** A webhook secret that satisfies the 16-256 character rule. */
    private const string IP_SECRET = 'ip-verification-secret';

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

    public function testSignatureValidationIgnoresHexCase(): void
    {
        self::assertTrue(WebhookValidator::validateSignature(
            'body',
            strtoupper(hash_hmac('sha256', 'body', 'key')),
            'key',
        ));
    }

    public function testIpRangesWithoutPrefixMatchOneAddress(): void
    {
        self::assertTrue(WebhookValidator::isTelegramIp('10.0.0.1', ['10.0.0.1']));
        self::assertFalse(WebhookValidator::isTelegramIp('10.0.0.2', ['10.0.0.1']));
        self::assertTrue(WebhookValidator::isTelegramIp('10.0.0.200', ['10.0.0.0/24']));
        self::assertFalse(WebhookValidator::isTelegramIp('10.0.0.1', ['not-a-range/24']));
    }

    public function testWebAppDataAgeLimitIsInclusive(): void
    {
        $authDate = (string) (time() - 60);
        $secret = hash_hmac('sha256', Updates::TOKEN, 'WebAppData', true);
        $initData = "auth_date=$authDate&hash=" . hash_hmac('sha256', "auth_date=$authDate", $secret);

        self::assertNotNull(WebhookValidator::validateWebAppData($initData, Updates::TOKEN, maxAge: 60));
        self::assertNull(WebhookValidator::validateWebAppData($initData, Updates::TOKEN, maxAge: 30));
    }

    public function testInvalidCidrPrefixesDoNotMatchEveryAddress(): void
    {
        self::assertFalse(WebhookValidator::isTelegramIp('8.8.8.8', ['10.0.0.0/abc']));
        self::assertFalse(WebhookValidator::isTelegramIp('10.0.0.1', ['10.0.0.0/33']));
        self::assertFalse(WebhookValidator::isTelegramIp('10.0.0.1', ['10.0.0.0/-1']));
        self::assertFalse(WebhookValidator::isTelegramIp('10.0.0.1', ['10.0.0.0/32']));
        self::assertTrue(WebhookValidator::isTelegramIp('10.0.0.1', ['10.0.0.1/32']));
        self::assertFalse(WebhookValidator::isTelegramIp('2001:db8::1'));
        self::assertFalse(WebhookValidator::isTelegramIp('::ffff:149.154.167.220'));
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

    public function testFutureAuthDateIsRejectedEvenWhenTheAgeCheckIsDisabled(): void
    {
        $authDate = (string) (time() + 3600);
        $secret = hash_hmac('sha256', Updates::TOKEN, 'WebAppData', true);
        $hash = hash_hmac('sha256', "auth_date=$authDate", $secret);
        $initData = "auth_date=$authDate&hash=$hash";

        self::assertNull(WebhookValidator::validateWebAppData($initData, Updates::TOKEN, 0));
        self::assertNull(WebhookValidator::validateWebAppData($initData, Updates::TOKEN, 86400));
        self::assertNull(WebhookValidator::validateWebAppData(
            'auth_date=0&hash=' . str_repeat('ab', 32),
            Updates::TOKEN,
            0,
        ));
        self::assertNull(WebhookValidator::validateWebAppData(
            'auth_date=1&auth_date=2&hash=' . str_repeat('ab', 32),
            Updates::TOKEN,
        ));
        self::assertNull(WebhookValidator::validateWebAppData('auth_date=%zz', Updates::TOKEN));
        self::assertNull(WebhookValidator::validateWebAppData(str_repeat('a', 65537), Updates::TOKEN));
        self::assertFalse(WebhookValidator::validateSignature('body', hash_hmac('sha256', 'body', 'key'), ''));
        self::assertFalse(WebhookValidator::validateSignature('body', 'not-hex', 'key'));
    }

    public function testLogRedactorKeepsChatIdsAndHidesTokens(): void
    {
        $token = '123456789:' . str_repeat('x', 35);
        $context = LogRedactor::context([
            'chat_id' => 42,
            'user_id' => 7,
            'text' => 'hello',
            'secret_token' => 'super-secret',
            'nested' => ['provider_token' => 'pay', 'caption' => 'kept'],
        ]);

        self::assertSame(42, $context['chat_id']);
        self::assertSame(7, $context['user_id']);
        self::assertSame('hello', $context['text']);
        self::assertSame('<redacted>', $context['secret_token']);
        self::assertIsArray($context['nested']);
        self::assertSame('<redacted>', $context['nested']['provider_token']);
        self::assertSame('kept', $context['nested']['caption']);
        self::assertStringNotContainsString($token, LogRedactor::text("bot $token sent it"));
        self::assertStringContainsString('<redacted>', LogRedactor::text('https://user:pass@example.com/hook'));
    }
}
