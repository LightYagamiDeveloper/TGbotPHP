<?php

declare(strict_types=1);

namespace TGbotPHP\Tests\Unit;

use CURLStringFile;
use PHPUnit\Framework\TestCase;
use TGbotPHP\Core\ApiClient;
use TGbotPHP\Core\Config;
use TGbotPHP\Core\RetryPolicy;
use TGbotPHP\Exceptions\ApiException;
use TGbotPHP\Exceptions\NetworkException;
use TGbotPHP\Exceptions\StorageException;
use TGbotPHP\Exceptions\TooManyRequestsException;
use TGbotPHP\Support\Platform\PlatformGuard;
use TGbotPHP\Support\Value;
use TGbotPHP\Testing\FakeTransport;
use TGbotPHP\Tests\Support\ParseMode;
use TGbotPHP\Tests\Support\Updates;
use TGbotPHP\Types\InputFile;
use TGbotPHP\Utilities\Keyboard;

final class ApiClientTest extends TestCase
{
    private FakeTransport $transport;
    private ApiClient $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->client = new ApiClient(new Config(Updates::TOKEN, retry: new RetryPolicy(
            maxRetries: 2,
            maxDelay: 0,
            transientRetries: 0,
        )), $this->transport);
    }

    public function testBuildsMethodUrl(): void
    {
        $this->transport->queueResult(['id' => 1, 'is_bot' => true, 'first_name' => 'Bot', 'username' => 'test_bot']);

        $me = $this->client->getMe();

        self::assertSame('test_bot', $me['username']);
        self::assertSame(
            'https://api.telegram.org/bot' . Updates::TOKEN . '/getMe',
            $this->transport->lastRequest()['url'],
        );
    }

    public function testDebugLogRedactsSecrets(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'tgbotphp');
        self::assertIsString($log);

        try {
            $client = new ApiClient(new Config(Updates::TOKEN, debug: $log), $this->transport);
            $client->setWebhook('https://example.com/hook', secretToken: 'super-secret-value');

            $contents = (string) file_get_contents($log);
            self::assertStringContainsString('setWebhook', $contents);
            self::assertStringContainsString('<redacted>', $contents);
            self::assertStringNotContainsString('super-secret-value', $contents);
            self::assertStringNotContainsString(Updates::TOKEN, $contents);
        } finally {
            unlink($log);
        }
    }

    public function testDebugLogIsCreatedPrivate(): void
    {
        $log = sys_get_temp_dir() . '/tgbotphp-debug-' . bin2hex(random_bytes(4)) . '.log';

        try {
            new ApiClient(new Config(Updates::TOKEN, debug: $log), $this->transport)->getMe();

            self::assertTrue(
                PlatformGuard::current()->isRestricted($log),
                'Debug log must be owner-only on every platform: ' . PlatformGuard::current()->describe(),
            );
        } finally {
            @unlink($log);
        }
    }

    public function testConfigIsImmutable(): void
    {
        foreach ((new \ReflectionClass(Config::class))->getProperties() as $property) {
            self::assertTrue($property->isReadOnly(), "Config::\${$property->getName()} must be readonly");
        }
    }

    public function testCustomApiServer(): void
    {
        // Plain HTTP is accepted here only because the base URL is a loopback
        // test server; production base URLs must use HTTPS.
        $client = new ApiClient(
            new Config(Updates::TOKEN, enforceHttps: false, apiBaseUrl: 'http://localhost:8081/'),
            $this->transport,
        );

        $client->getMe();

        self::assertSame(
            'http://localhost:8081/bot' . Updates::TOKEN . '/getMe',
            $this->transport->lastRequest()['url'],
        );
    }

    public function testRejectsPlainHttpApiServerByDefault(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $config = new Config(Updates::TOKEN, apiBaseUrl: 'http://localhost:8081');
        self::fail('Accepted plain HTTP API server: ' . $config->apiBaseUrl);
    }

    public function testRejectsMalformedToken(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $config = new Config('12345/../../evil:token');
        self::fail('Accepted malformed token: ' . $config->token);
    }

    public function testTokenAndSecretValidation(): void
    {
        self::assertTrue(Config::isValidToken('123456:ABC-def_1'));
        self::assertFalse(Config::isValidToken('x123456:ABC-def_1'), 'Garbage before the bot id');
        self::assertFalse(Config::isValidToken('123456:ABC def'), 'Space');
        self::assertFalse(Config::isValidToken("123456:ABC\n"), 'Trailing newline');
        self::assertFalse(Config::isValidToken('1:abcdefg'), 'Shorter than 10 characters');
        self::assertTrue(Config::isValidToken('1:abcdefgh'), 'Exactly 10 characters');

        foreach (
            [
                'bad secret!',
                "secret\n",
                '!!!' . str_repeat('a', 10),
                str_repeat('a', 15),
                str_repeat('a', 257),
            ] as $secret
        ) {
            try {
                new Config(Updates::TOKEN, secretToken: $secret);
                self::fail('Accepted secret token: ' . json_encode($secret));
            } catch (\InvalidArgumentException) {
                // expected
            }
        }

        self::assertSame(str_repeat('a', 256), new Config(Updates::TOKEN, secretToken: str_repeat(
            'a',
            256,
        ))->secretToken);
        self::assertSame(str_repeat('a', 16), new Config(Updates::TOKEN, secretToken: str_repeat(
            'a',
            16,
        ))->secretToken, 'Exactly 16 characters');
    }

    public function testConfigDefaults(): void
    {
        $config = new Config(Updates::TOKEN, timeout: 0, debug: '');

        self::assertSame(1, $config->timeout, 'At least one second');
        self::assertFalse($config->debug);
        self::assertFalse($config->debugFile);
        self::assertFalse(new Config(Updates::TOKEN)->debug);
        self::assertTrue(new Config(Updates::TOKEN, debug: true)->debug);
        self::assertFalse(new Config(Updates::TOKEN, debug: true)->debugFile);
        self::assertSame(1, new Config(Updates::TOKEN)->retry->maxRetries);
        self::assertSame(30, new Config(Updates::TOKEN)->retry->maxDelay);
        self::assertSame(1, new Config(Updates::TOKEN)->retry->transientRetries);
        self::assertSame(0, RetryPolicy::none()->transientRetries);
        self::assertFalse(new Config(Updates::TOKEN)->allowUnauthenticatedWebhook);
        self::assertTrue(new Config(Updates::TOKEN)->withUnauthenticatedWebhook(true)->allowUnauthenticatedWebhook);
        self::assertTrue(new Config(Updates::TOKEN)->acknowledgeHandlerErrors);
        self::assertSame(1024 * 1024, new Config(Updates::TOKEN)->maxWebhookBodyBytes);
        self::assertNull(new Config(Updates::TOKEN)->localFileRoot);
    }

    public function testPreparesFields(): void
    {
        $this->transport->queueResult(['message_id' => 10]);

        $this->client->sendMessage(
            42,
            'Hello',
            replyMarkup: Keyboard::inline(['Yes' => 'y']),
            disableWebPagePreview: true,
        );

        $request = $this->transport->lastRequest();
        self::assertSame('sendMessage', $request['method']);
        self::assertFalse($request['multipart']);
        self::assertSame('42', $request['fields']['chat_id']);
        self::assertSame('HTML', $request['fields']['parse_mode']);
        self::assertSame('{"is_disabled":true}', $request['fields']['link_preview_options']);
        self::assertSame(
            '{"inline_keyboard":[[{"text":"Yes","callback_data":"y"}]]}',
            $request['fields']['reply_markup'],
        );
        self::assertArrayNotHasKey('disable_notification', $request['fields']);
    }
}
