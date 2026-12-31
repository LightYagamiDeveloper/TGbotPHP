<?php

declare(strict_types=1);

namespace TGbotPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use stdClass;
use TGbotPHP\Cache\ArrayCache;
use TGbotPHP\Core\Config;
use TGbotPHP\Core\RetryPolicy;
use TGbotPHP\Core\UpdateParser;
use TGbotPHP\Exceptions\ApiException;
use TGbotPHP\Exceptions\InvalidTokenException;
use TGbotPHP\Framework\Bot;
use TGbotPHP\Plugin\BotPluginInterface;
use TGbotPHP\Support\Value;
use TGbotPHP\Testing\FakeTransport;
use TGbotPHP\Tests\Support\HandlerFailure;
use TGbotPHP\Tests\Support\NullLogTrait;
use TGbotPHP\Tests\Support\Updates;
use TGbotPHP\Utilities\BotBuilder;

final class BotPart6Test extends TestCase
{
    use NullLogTrait;

    private FakeTransport $transport;
    private Bot $bot;

    #[\Override]
    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->bot = new Bot(Updates::TOKEN, transport: $this->transport);
    }

    #[\Override]
    protected function tearDown(): void
    {
        ini_restore('error_log');
        self::cleanNullLog();
    }

    public function testHandleSkipsARepeatedUpdateId(): void
    {
        $bot = new Bot(new Config(Updates::TOKEN)->withUnauthenticatedWebhook(true), transport: $this->transport);
        $bot->deduplicateUpdates(new ArrayCache());
        $calls = 0;
        $bot->command('start', static function () use (&$calls): void {
            $calls++;
        });
        $body = Updates::json(Updates::message('/start'));

        self::assertTrue($bot->handle($body, null));
        self::assertTrue($bot->handle($body, null));
        self::assertSame(1, $calls);
    }

    public function testFailedHandlerReleasesTheUpdateIdWhenTelegramWillRetry(): void
    {
        $bot = new Bot(new Config(
            Updates::TOKEN,
        )->withUnauthenticatedWebhook(true)->withHandlerErrorsAcknowledged(false), transport: $this->transport);
        $bot->deduplicateUpdates(new ArrayCache());
        $calls = 0;
        $bot->command('boom', static function () use (&$calls): void {
            $calls++;
            throw new HandlerFailure('boom');
        });
        $body = Updates::json(Updates::message('/boom'));
        $previous = ini_set('error_log', self::nullLog());

        try {
            self::assertFalse($bot->handle($body, null));
            self::assertFalse($bot->handle($body, null));
            self::assertSame(2, $calls);
        } finally {
            ini_set('error_log', (string) $previous);
            http_response_code(200);
        }
    }

    public function testWebhookHandlersDoNotBlockOnRetryAfter(): void
    {
        $transport = new FakeTransport();
        $bot = new Bot(new Config(
            Updates::TOKEN,
            retry: new RetryPolicy(maxRetries: 3, maxDelay: 30),
        )->withUnauthenticatedWebhook(true), $transport);
        $slept = [];
        $bot->setRetrySleeper(static function (int $seconds) use (&$slept): void {
            $slept[] = $seconds;
        });
        $bot->command('start', static function (stdClass $message, Bot $bot): void {
            $bot->sendMessage(1, 'hi');
        });
        $previous = ini_set('error_log', self::nullLog());

        try {
            $transport->queueJson('down', 503);
            self::assertTrue($bot->handle(Updates::json(Updates::message('/start')), null));
            $transport->queueError(429, 'Too Many Requests', ['retry_after' => 15]);
            self::assertTrue($bot->handle(Updates::json(Updates::message('/start')), null));
        } finally {
            ini_set('error_log', (string) $previous);
        }

        self::assertSame([], $slept);
        self::assertSame(['sendMessage', 'sendMessage'], $transport->methods());
    }

    public function testOptionalMiddlewareParameterDoesNotReceiveNext(): void
    {
        $sawNext = 'unset';
        $handled = false;
        $this->bot->middleware(function (stdClass $update, Bot $bot, ?callable $next = null) use (&$sawNext): bool {
            $sawNext = $next === null ? 'null' : 'set';

            return true;
        });
        $this->bot->command('start', static function () use (&$handled): void {
            $handled = true;
        });

        $this->bot->handleUpdate(Updates::message('/start'));

        self::assertSame('null', $sawNext);
        self::assertTrue($handled);
    }

    public function testUpdateIdMustBeANonNegativeInteger(): void
    {
        foreach (['"1"', '-1', '1.5', (string) PHP_INT_MAX] as $id) {
            try {
                UpdateParser::parse('{"update_id":' . $id . '}');
                self::fail("update_id $id accepted");
            } catch (\JsonException $e) {
                self::assertStringContainsString('update_id', $e->getMessage());
            }
        }
    }

    public function testHandledErrorsAreRethrownWhenNotAcknowledged(): void
    {
        $bot = new Bot((new Config(Updates::TOKEN))->withHandlerErrorsAcknowledged(false), new FakeTransport());
        $seen = 0;
        $bot->onError(function () use (&$seen): void {
            $seen++;
        });
        $bot->onUpdate('message', static function (): never {
            throw new \RuntimeException('boom');
        });

        try {
            $bot->handleUpdate(Updates::message('hi'));
            self::fail('The error was swallowed');
        } catch (\RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        self::assertSame(1, $seen);
    }
}
