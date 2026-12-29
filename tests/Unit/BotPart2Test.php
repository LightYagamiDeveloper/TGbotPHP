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

final class BotPart2Test extends TestCase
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

    public function testEditMessageOfCallbackQuery(): void
    {
        $this->bot->callback('edit', fn(stdClass $callback, Bot $bot) => $bot->edit($callback, 'Edited', [
            'reply_markup' => ['inline_keyboard' => []],
        ]));

        $this->bot->handleUpdate(Updates::callback('edit', chatId: 99));

        $request = $this->transport->lastRequest();
        self::assertSame('editMessageText', $request['method']);
        self::assertSame('99', $request['fields']['chat_id'] ?? null);
        self::assertSame('5', $request['fields']['message_id'] ?? null);
        self::assertSame('Edited', $request['fields']['text'] ?? null);
        self::assertSame('{"inline_keyboard":[]}', $request['fields']['reply_markup'] ?? null);
    }

    public function testEditToTheSameContentIsNotAnError(): void
    {
        $this->transport->queueError(
            400,
            'Bad Request: message is not modified: specified new message content and reply markup are exactly the same',
        );
        $result = null;
        $this->bot->callback('same', function (stdClass $callback, Bot $bot) use (&$result): void {
            $result = $bot->edit($callback, 'Same text');
        });

        $this->bot->handleUpdate(Updates::callback('same'));

        self::assertFalse($result);
    }

    public function testEditErrorsOtherThanNotModifiedAreThrown(): void
    {
        $this->transport->queueError(400, 'Bad Request: message to edit not found');
        $this->bot->callback('gone', fn(stdClass $callback, Bot $bot) => $bot->edit($callback, 'Text'));

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('message to edit not found');

        $this->bot->handleUpdate(Updates::callback('gone'));
    }

    public function testEditInlineMessageOfCallbackQuery(): void
    {
        $this->transport->queueResult(true);
        $update = Updates::callback('edit');
        $callback = Value::map($update['callback_query']);
        unset($callback['message']);
        $callback['inline_message_id'] = 'inline-1';
        $update['callback_query'] = $callback;

        $this->bot->callback('edit', fn(stdClass $callback, Bot $bot) => $bot->edit($callback, 'Edited'));
        $this->bot->handleUpdate($update);

        $fields = $this->transport->lastRequest()['fields'];
        self::assertSame('inline-1', $fields['inline_message_id'] ?? null);
        self::assertArrayNotHasKey('chat_id', $fields);
        self::assertArrayNotHasKey('message_id', $fields);
    }

    public function testInlineQueryCatchAll(): void
    {
        $query = null;
        $this->bot->inlineQuery('*', function (stdClass $inline) use (&$query): void {
            $query = $inline->query;
        });

        $this->bot->handleUpdate(Updates::inlineQuery('cats'));

        self::assertSame('cats', $query);
    }

    public function testUpdateTypeHandlers(): void
    {
        /** @var \ArrayObject<string, mixed> $received */
        $received = new \ArrayObject();
        $this->bot->onUpdate('pre_checkout_query', function (
            stdClass $query,
            Bot $bot,
            stdClass $update,
        ) use ($received): void {
            self::assertSame($this->bot, $bot);
            $received['query'] = $query->id;
            $received['update'] = $update->update_id;
        });

        $this->bot->handleUpdate([
            'update_id' => 99,
            'pre_checkout_query' => ['id' => 'pcq', 'from' => ['id' => 1], 'currency' => 'XTR', 'total_amount' => 1,
                'invoice_payload' => 'p'],
        ]);

        self::assertSame(['query' => 'pcq', 'update' => 99], $received->getArrayCopy());
    }

    public function testMessageTypeHandlerRunsWhenNoRouteMatched(): void
    {
        $types = [];
        $this->bot->command('start', function () use (&$types): void {
            $types[] = 'command';
        });
        $this->bot->onUpdate('message', function (stdClass $message) use (&$types): void {
            $types[] = isset($message->sticker) ? 'sticker' : 'other';
        });

        $this->bot->handleUpdate(Updates::message('/start'));
        $this->bot->handleUpdate(Updates::message('', extra: ['text' => null, 'sticker' => ['file_id' => 's']]));

        self::assertSame(['command', 'sticker'], $types);
    }

    public function testSimpleMiddlewareCanStopProcessing(): void
    {
        /** @var \ArrayObject<int, string> $log */
        $log = new \ArrayObject();
        $this->bot->middleware(fn(stdClass $update) => Value::path($update, 'message', 'from', 'id') !== 666);
        $this->bot->command('start', function () use ($log): void {
            $log[] = 'handled';
        });
        $this->bot->on('update.processed', function () use ($log): void {
            $log[] = 'processed';
        });

        $this->bot->handleUpdate(Updates::message('/start', userId: 666));

        self::assertSame([], $log->getArrayCopy());

        $this->bot->handleUpdate(Updates::message('/start'));

        self::assertSame(['handled', 'processed'], $log->getArrayCopy());
    }

    public function testOnionMiddlewareWrapsHandlers(): void
    {
        $log = [];
        $this->bot->middleware(function (stdClass $update, Bot $bot, callable $next) use (&$log): void {
            self::assertSame($this->bot, $bot);
            $log[] = 'before ' . Value::string(Value::path($update, 'message', 'text'));
            $next();
            $log[] = 'after';
        });
        $this->bot->middleware(function () use (&$log): void {
            $log[] = 'simple';
        });
        $this->bot->command('start', function () use (&$log): void {
            $log[] = 'handler';
        });

        $this->bot->handleUpdate(Updates::message('/start'));

        self::assertSame(['before /start', 'simple', 'handler', 'after'], $log);
    }

    public function testErrorsAreRethrownWithoutListeners(): void
    {
        $this->bot->command('boom', function (): void {
            throw new HandlerFailure('boom');
        });

        $this->expectException(HandlerFailure::class);

        $this->bot->handleUpdate(Updates::message('/boom'));
    }
}
