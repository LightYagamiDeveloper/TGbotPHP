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

final class BotPart4Test extends TestCase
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

    public function testConfiguredSecretIsRequiredEvenWhenUnauthenticatedRequestsAreAllowed(): void
    {
        $bot = new Bot(
            new Config(Updates::TOKEN, secretToken: 'top-secret-value')->withUnauthenticatedWebhook(true),
            transport: $this->transport,
        );

        self::assertFalse($bot->handle(Updates::json(Updates::message('/start')), null));
        self::assertTrue($bot->handle(Updates::json(Updates::message('/start')), 'top-secret-value'));
    }

    public function testHandleValidatesSecretToken(): void
    {
        $bot = new Bot(new Config(Updates::TOKEN, secretToken: 'top-secret-value'), transport: $this->transport);
        $calls = 0;
        $bot->command('start', function () use (&$calls): void {
            $calls++;
        });
        $body = Updates::json(Updates::message('/start'));

        self::assertFalse($bot->handle($body, null));
        self::assertFalse($bot->handle($body, 'wrong'));
        self::assertTrue($bot->handle($body, 'top-secret-value'));
        self::assertSame(1, $calls);
    }

    public function testHandleRejectsInvalidJson(): void
    {
        $bot = new Bot(new Config(Updates::TOKEN)->withUnauthenticatedWebhook(true), transport: $this->transport);

        self::assertFalse($bot->handle('{not json', null));
        self::assertFalse($bot->handle('{"foo":1}', null));
    }

    public function testHandleSwallowsHandlerErrors(): void
    {
        $bot = new Bot(new Config(Updates::TOKEN)->withUnauthenticatedWebhook(true), transport: $this->transport);
        $bot->command('boom', function (): void {
            throw new HandlerFailure('boom');
        });

        $previous = ini_set('error_log', self::nullLog());
        try {
            self::assertTrue($bot->handle(Updates::json(Updates::message('/boom')), null));
        } finally {
            ini_set('error_log', (string) $previous);
        }
    }

    public function testPollingProcessesUpdatesAndAcknowledgesOffset(): void
    {
        $first = Updates::message('/start');
        $second = Updates::message('hello');

        $this->transport
            ->queueResult(['id' => 1, 'is_bot' => true, 'first_name' => 'B', 'username' => 'poll_bot'])
            ->queueResult([$first, $second])
            ->queueResult([]);

        $seen = [];
        $this->bot->command('start', function () use (&$seen): void {
            $seen[] = 'start';
        });
        $this->bot->fallback(function (stdClass $m) use (&$seen): void {
            $seen[] = $m->text;
        });

        $this->bot->poll(timeout: 0, maxIterations: 1);

        self::assertSame(['start', 'hello'], $seen);
        self::assertSame('poll_bot', $this->bot->getUsername());
        self::assertSame(['getMe', 'getUpdates', 'getUpdates'], $this->transport->methods());
        self::assertSame(
            (string) (Value::int($second['update_id']) + 1),
            $this->transport->lastRequest()['fields']['offset'],
        );
        self::assertFalse($this->bot->isRunning());
    }

    public function testPollingCanBeStoppedFromHandler(): void
    {
        $this->bot->setUsername('poll_bot');
        $this->transport->queueResult([Updates::message('/stop'), Updates::message('/stop')]);

        $count = 0;
        $this->bot->command('stop', function (stdClass $message, Bot $bot) use (&$count): void {
            self::assertSame('/stop', Value::path($message, 'text'));
            $count++;
            $bot->stop();
        });

        $this->bot->poll(timeout: 0);

        self::assertSame(1, $count);
    }

    public function testPollingStopsOnConflict(): void
    {
        $this->bot->setUsername('poll_bot');
        $this->transport->queueError(409, 'Conflict: can\'t use getUpdates method while webhook is active');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(409);

        $this->bot->poll(timeout: 0);
    }

    public function testPluginsAreBooted(): void
    {
        $plugin = new class implements BotPluginInterface {
            public bool $active = false;

            #[\Override]
            public function getName(): string
            {
                return 'ping';
            }

            #[\Override]
            public function getVersion(): string
            {
                return '1.0.0';
            }

            #[\Override]
            public function activate(): void
            {
                $this->active = true;
            }

            #[\Override]
            public function deactivate(): void
            {
                $this->active = false;
            }

            #[\Override]
            public function boot(Bot $bot): void
            {
                $bot->command('ping', fn(stdClass $message, Bot $bot) => $bot->reply($message, 'pong'));
            }
        };

        $this->bot->plugin($plugin);
        $this->bot->handleUpdate(Updates::message('/ping'));

        self::assertTrue($plugin->active);
        self::assertTrue($this->bot->getPlugins()->isActive('ping'));
        self::assertSame('pong', $this->transport->lastRequest()['fields']['text']);
    }

    public function testBuilderConfiguresBot(): void
    {
        $log = [];
        $bot = (new BotBuilder(Updates::TOKEN))
            ->withTransport($this->transport)
            ->withUsername('built_bot')
            ->addCommand('start', function () use (&$log): void {
                $log[] = 'start';
            })
            ->addCallback('a:*', function () use (&$log): void {
                $log[] = 'callback';
            })
            ->addText('/^hi$/', function () use (&$log): void {
                $log[] = 'text';
            })
            ->addMiddleware(function () use (&$log): void {
                $log[] = 'middleware';
            })
            ->addEventListener('update.processed', function () use (&$log): void {
                $log[] = 'processed';
            })
            ->build();

        $bot->handleUpdate(Updates::message('/start@built_bot'));
        $bot->handleUpdate(Updates::callback('a:1'));
        $bot->handleUpdate(Updates::message('hi'));

        self::assertSame('built_bot', $bot->getUsername());
        self::assertSame(
            ['middleware', 'start', 'processed', 'middleware', 'callback', 'processed', 'middleware', 'text',
                'processed'],
            $log,
        );
    }

    public function testConversationStatesArePerChatAndUser(): void
    {
        $this->bot->useConversations(new ArrayCache());

        $message = Value::object(UpdateParser::fromArray(Updates::message(
            'x',
            chatId: 1,
            userId: 23,
        ))->message ?? null);
        self::assertNotNull($message);
        $this->bot->setState($message, 'first');

        $manager = $this->bot->conversations();
        self::assertSame('first', $manager->getState(1, 23));
        self::assertNull($manager->getState(12, 3), 'chat 1 + user 23 is not chat 12 + user 3');
        self::assertNull($manager->getState(2, 23), 'Same user in another chat');
    }
}
