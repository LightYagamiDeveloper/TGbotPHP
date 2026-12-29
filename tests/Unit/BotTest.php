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

final class BotTest extends TestCase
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

    public function testInvalidTokenThrows(): void
    {
        $this->expectException(InvalidTokenException::class);

        $bot = new Bot('invalid');
        self::fail('Accepted invalid token: ' . $bot->getToken());
    }

    public function testCommandRegisteredWithoutSlashMatches(): void
    {
        $received = [];
        $this->bot->command('start', function (stdClass $message, Bot $bot, string $args) use (&$received): void {
            $received = ['text' => $message->text, 'bot' => $bot, 'args' => $args];
        });

        $this->bot->handleUpdate(Updates::json(Updates::message('/start ref_42')));

        self::assertSame('/start ref_42', $received['text'] ?? null);
        self::assertSame($this->bot, $received['bot'] ?? null);
        self::assertSame('ref_42', $received['args'] ?? null);
    }

    public function testCommandsAreCaseInsensitiveAndAcceptMultilineArgs(): void
    {
        $args = null;
        $this->bot->command('/Echo', function (stdClass $message, Bot $bot, string $a) use (&$args): void {
            self::assertSame($this->bot, $bot);
            self::assertStringStartsWith('/ECHO', Value::string(Value::path($message, 'text')));
            $args = $a;
        });

        $this->bot->handleUpdate(Updates::message("/ECHO line one\nline two"));

        self::assertSame("line one\nline two", $args);
    }

    public function testCommandsAddressedToOtherBotsAreIgnored(): void
    {
        $calls = 0;
        $this->bot->setUsername('@My_Bot');
        $this->bot->command('help', function () use (&$calls): void {
            $calls++;
        });
        $this->bot->fallback(function () use (&$calls): void {
            $calls += 100;
        });

        $this->bot->handleUpdate(Updates::message('/help@my_bot'));
        $this->bot->handleUpdate(Updates::message('/help@other_bot'));

        self::assertSame(1, $calls);
    }

    public function testUnknownCommandHandler(): void
    {
        $unknown = null;
        $this->bot->onUnknownCommand(function (stdClass $message) use (&$unknown): void {
            $unknown = $message->text;
        });

        $known = 0;
        $this->bot->command('known', function () use (&$known): void {
            $known++;
        });

        $this->bot->handleUpdate(Updates::message('/nope'));
        self::assertSame('/nope', $unknown);

        // Registered commands never reach the unknown command handler
        $this->bot->handleUpdate(Updates::message('/known'));
        self::assertSame(1, $known);
    }

    public function testHearsWithRegexAndFallback(): void
    {
        $log = [];
        $this->bot->hears('/^my name is (\w+)$/i', function (
            stdClass $message,
            Bot $bot,
            array $matches,
        ) use (&$log): void {
            self::assertSame($this->bot, $bot);
            $log[] = 'name:' . Value::string($matches[1]) . ' in ' . Value::string(Value::path(
                $message,
                'chat',
                'type',
            ));
        });
        $this->bot->hears('hello', function () use (&$log): void {
            $log[] = 'hello';
        });
        $this->bot->fallback(function (stdClass $message) use (&$log): void {
            $log[] = 'fallback:' . Value::string(Value::path($message, 'text'));
        });

        $this->bot->handleUpdate(Updates::message('My name is Ada'));
        $this->bot->handleUpdate(Updates::message('hello'));
        $this->bot->handleUpdate(Updates::message('something else'));

        self::assertSame(['name:Ada in private', 'hello', 'fallback:something else'], $log);
    }

    public function testFallbackIgnoresMessagesWithoutText(): void
    {
        $called = false;
        $this->bot->fallback(function () use (&$called): void {
            $called = true;
        });

        $this->bot->handleUpdate(Updates::message('', extra: ['text' => null, 'photo' => [['file_id' => 'x']]]));

        self::assertFalse($called);
    }

    public function testCallbackExactWildcardAndRegex(): void
    {
        $log = [];
        $this->bot->callback('menu', function (stdClass $cb) use (&$log): void {
            $log[] = Value::string(Value::path($cb, 'data'));
        });
        $this->bot->callback('page:*', function (stdClass $cb, Bot $bot, array $m) use (&$log): void {
            self::assertSame($this->bot, $bot);
            self::assertSame('cbq-1', Value::path($cb, 'id'));
            $log[] = 'page ' . Value::string($m[1]);
        });
        $this->bot->callback('#^item:(\d+):(\w+)$#', function (stdClass $cb, Bot $bot, array $m) use (&$log): void {
            self::assertSame($this->bot, $bot);
            self::assertSame(Value::path($cb, 'data'), $m[0]);
            $log[] = 'item ' . Value::string($m[1]) . ' ' . Value::string($m[2]);
        });

        $this->bot->handleUpdate(Updates::callback('menu'));
        $this->bot->handleUpdate(Updates::callback('page:3'));
        $this->bot->handleUpdate(Updates::callback('item:7:buy'));
        $this->bot->handleUpdate(Updates::callback('unhandled'));

        self::assertSame(['menu', 'page 3', 'item 7 buy'], $log);
    }

    public function testNumericCallbackDataAndCommands(): void
    {
        // PHP turns numeric-string array keys into integers: routing must still work
        $log = [];
        $this->bot->callback('123', function () use (&$log): void {
            $log[] = 'callback';
        });
        $this->bot->command('2024', function () use (&$log): void {
            $log[] = 'command';
        });

        $this->bot->handleUpdate(Updates::callback('123'));
        $this->bot->handleUpdate(Updates::message('/2024'));

        self::assertSame(['callback', 'command'], $log);
    }

    public function testNumericCallbackDataThroughBuilder(): void
    {
        $log = [];
        $bot = (new BotBuilder(Updates::TOKEN))
            ->withTransport($this->transport)
            ->addCallback('42', function () use (&$log): void {
                $log[] = 'callback';
            })
            ->build();

        $bot->handleUpdate(Updates::callback('42'));

        self::assertSame(['callback'], $log);
    }
}
