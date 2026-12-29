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

final class BotPart5Test extends TestCase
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

    public function testConversationsMustBeEnabled(): void
    {
        $this->expectException(\LogicException::class);

        $this->bot->conversations();
    }

    public function testEditNeedsAMessage(): void
    {
        $callback = UpdateParser::fromArray(['update_id' => 1, 'callback_query' => ['id' => 'q', 'from' => ['id' => 1],
            'data' => 'x']])->callback_query;
        self::assertInstanceOf(stdClass::class, $callback);

        $this->expectException(\InvalidArgumentException::class);

        $this->bot->edit($callback, 'text');
    }

    public function testStopAndIsRunningBeforePolling(): void
    {
        $this->bot->stop();

        self::assertFalse($this->bot->isRunning());
    }

    public function testHandleUpdateAcceptsObjectsArraysAndJson(): void
    {
        $received = [];
        $this->bot->on('update.received', function (stdClass $update) use (&$received): void {
            $received[] = $update->update_id;
        });

        $this->bot->handleUpdate(UpdateParser::fromArray(['update_id' => 1] + Updates::message('a')));
        $this->bot->handleUpdate(['update_id' => 2] + Updates::message('b'));
        $this->bot->handleUpdate(Updates::json(['update_id' => 3] + Updates::message('c')));

        self::assertSame([1, 2, 3], $received);
    }

    public function testMalformedPayloadsAreIgnored(): void
    {
        $this->bot->fallback(fn() => self::fail('A malformed message reached a handler'));

        $this->bot->handleUpdate(['update_id' => 1, 'message' => 'not an object']);
        $this->bot->handleUpdate(['update_id' => 2]);

        self::assertSame([], $this->transport->requests());
    }

    public function testExactCallbackPatternsReceiveTheData(): void
    {
        $calls = [];
        $this->bot->callback('menu', function (stdClass $callback, Bot $bot, array $matches) use (&$calls): void {
            $calls[] = $matches;
        });

        $this->bot->handleUpdate(Updates::callback('menu'));

        self::assertCount(1, $calls);
        self::assertSame('menu', $calls[0][0] ?? null);
        self::assertCount(1, $calls[0]);
    }

    public function testHandleReadsTheSecretFromTheRequest(): void
    {
        $bot = new Bot(new Config(Updates::TOKEN, secretToken: 'top-secret-value'), transport: $this->transport);
        $body = Updates::json(Updates::message('/start'));

        $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] = 'top-secret-value';
        try {
            self::assertTrue($bot->handle($body));
            $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] = 'wrong';
            self::assertFalse($bot->handle($body));
        } finally {
            unset($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN']);
        }
    }

    public function testHandleRejectsNonPostAndOversizedBodies(): void
    {
        $bot = new Bot(new Config(
            Updates::TOKEN,
        )->withUnauthenticatedWebhook(true)->withWebhookBodyLimit(16), transport: $this->transport);
        $body = Updates::json(Updates::message('/start'));

        $_SERVER['REQUEST_METHOD'] = 'GET';

        try {
            self::assertFalse($bot->handle($body, null));
            self::assertSame(405, http_response_code());

            $_SERVER['REQUEST_METHOD'] = 'POST';
            self::assertFalse($bot->handle($body, null));
            self::assertSame(413, http_response_code());
        } finally {
            unset($_SERVER['REQUEST_METHOD']);
            http_response_code(200);
        }
    }

    public function testHandleRejectsEmptyInput(): void
    {
        $bot = new Bot(new Config(Updates::TOKEN)->withUnauthenticatedWebhook(true), transport: $this->transport);

        try {
            self::assertFalse($bot->handle(null, null));
            self::assertSame(400, http_response_code());
        } finally {
            http_response_code(200);
        }
    }

    public function testHandleCanAnswer500SoTelegramRetries(): void
    {
        $bot = new Bot(new Config(
            Updates::TOKEN,
        )->withUnauthenticatedWebhook(true)->withHandlerErrorsAcknowledged(false), transport: $this->transport);
        $bot->command('boom', static function (): void {
            throw new HandlerFailure('boom');
        });
        $previous = ini_set('error_log', self::nullLog());

        try {
            self::assertFalse($bot->handle(Updates::json(Updates::message('/boom')), null));
            self::assertSame(500, http_response_code());
        } finally {
            ini_set('error_log', (string) $previous);
            http_response_code(200);
        }
    }
}
