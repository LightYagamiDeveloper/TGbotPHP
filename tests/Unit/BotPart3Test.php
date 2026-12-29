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

final class BotPart3Test extends TestCase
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

    public function testErrorsGoToErrorListeners(): void
    {
        $this->transport->queueError(403, 'Forbidden: bot was blocked by the user');
        $errors = [];
        $this->bot->command('start', fn(stdClass $message, Bot $bot) => $bot->reply($message, 'hi'));
        $this->bot->on('error.api', function (ApiException $e) use (&$errors): void {
            $errors[] = 'api ' . $e->getCode();
        });
        $this->bot->onError(function (\Throwable $e, ?stdClass $update, Bot $bot) use (&$errors): void {
            self::assertSame($this->bot, $bot);
            $errors[] = $e->getMessage() . ' #' . Value::int(Value::path($update, 'update_id'));
        });

        $update = Updates::message('/start');
        $this->bot->handleUpdate($update);

        self::assertSame(
            ['api 403', 'Forbidden: bot was blocked by the user #' . Value::int($update['update_id'])],
            $errors,
        );
    }

    public function testReplySendsToSameChatAndTopic(): void
    {
        $this->bot->command('start', fn(stdClass $message, Bot $bot) => $bot->reply($message, '<b>Hi</b>', [
            'reply_markup' => ['remove_keyboard' => true],
        ]));

        $this->bot->handleUpdate(Updates::message('/start', chatId: -100500, extra: ['is_topic_message' => true,
            'message_thread_id' => 12]));

        $fields = $this->transport->lastRequest()['fields'];
        self::assertSame('sendMessage', $this->transport->lastRequest()['method']);
        self::assertSame('-100500', $fields['chat_id']);
        self::assertSame('12', $fields['message_thread_id']);
        self::assertSame('HTML', $fields['parse_mode']);
        self::assertSame('{"remove_keyboard":true}', $fields['reply_markup']);
    }

    public function testReplyToBusinessMessageUsesTheConnection(): void
    {
        $this->bot->onUpdate('business_message', fn(stdClass $message, Bot $bot) => $bot->reply($message, 'Hi'));

        $message = Value::map(Updates::message('hello', chatId: 55)['message']);
        $this->bot->handleUpdate(['update_id' => 3,
            'business_message' => ['business_connection_id' => 'bc-1'] + $message]);

        $fields = $this->transport->lastRequest()['fields'];
        self::assertSame('55', $fields['chat_id']);
        self::assertSame('bc-1', $fields['business_connection_id']);
        self::assertArrayNotHasKey('message_thread_id', $fields);
    }

    public function testReplyInChannelDirectMessagesUsesTheTopic(): void
    {
        $this->bot->fallback(fn(stdClass $message, Bot $bot) => $bot->reply(
            $message,
            'Hi',
            ['direct_messages_topic_id' => 1],
        ));
        $this->bot->hears('topic', fn(stdClass $message, Bot $bot) => $bot->reply($message, 'Hi'));

        $this->bot->handleUpdate(Updates::message(
            'topic',
            chatId: -100600,
            extra: ['direct_messages_topic' => ['topic_id' => 9]],
        ));
        self::assertSame('9', $this->transport->lastRequest()['fields']['direct_messages_topic_id']);

        // Explicit options win
        $this->bot->handleUpdate(Updates::message(
            'other',
            chatId: -100600,
            extra: ['direct_messages_topic' => ['topic_id' => 9]],
        ));
        self::assertSame('1', $this->transport->lastRequest()['fields']['direct_messages_topic_id']);
    }

    public function testReplyAndAnswerFromCallbackQuery(): void
    {
        $this->bot->callback('ok', function (stdClass $cb, Bot $bot): void {
            $bot->answer($cb, 'Saved');
            $bot->reply($cb, 'Done');
        });

        $this->bot->handleUpdate(Updates::callback('ok', chatId: 77));

        self::assertSame(['answerCallbackQuery', 'sendMessage'], $this->transport->methods());
        self::assertSame('cbq-1', $this->transport->requests()[0]['fields']['callback_query_id']);
        self::assertSame('77', $this->transport->requests()[1]['fields']['chat_id']);
    }

    public function testConversationStates(): void
    {
        $this->bot->useConversations(new ArrayCache());
        $log = [];

        $this->bot->command('register', function (stdClass $message, Bot $bot): void {
            $bot->setState($message, 'ask_name');
        });
        $this->bot->command('cancel', function (stdClass $message, Bot $bot) use (&$log): void {
            $bot->clearState($message);
            $log[] = 'cancelled';
        });
        $this->bot->state('ask_name', function (stdClass $message, Bot $bot, array $data): void {
            self::assertSame([], $data);
            $bot->setState($message, 'ask_age', ['name' => $message->text]);
        });
        $this->bot->state('ask_age', function (stdClass $message, Bot $bot, array $data) use (&$log): void {
            $log[] = Value::string($data['name'] ?? null) . ' is ' . Value::string(Value::path($message, 'text'));
            $bot->clearState($message);
        });
        $this->bot->fallback(function (stdClass $message) use (&$log): void {
            $log[] = 'fallback:' . Value::string(Value::path($message, 'text'));
        });

        $this->bot->handleUpdate(Updates::message('/register'));
        $this->bot->handleUpdate(Updates::message('Ada'));
        $this->bot->handleUpdate(Updates::message('36'));
        $this->bot->handleUpdate(Updates::message('after'));

        $this->bot->handleUpdate(Updates::message('/register'));
        $this->bot->handleUpdate(Updates::message('/cancel'));
        $this->bot->handleUpdate(Updates::message('free text'));

        self::assertSame(['Ada is 36', 'fallback:after', 'cancelled', 'fallback:free text'], $log);
    }

    public function testConversationsAreScopedPerUser(): void
    {
        $this->bot->useConversations(new ArrayCache());
        $states = [];
        $this->bot->command('go', fn(stdClass $m, Bot $bot) => $bot->setState($m, 'waiting'));
        $this->bot->state('waiting', function (stdClass $m) use (&$states): void {
            $states[] = Value::path($m, 'from', 'id');
        });
        $this->bot->fallback(function (stdClass $m) use (&$states): void {
            $states[] = 'fallback:' . Value::int(Value::path($m, 'from', 'id'));
        });

        $this->bot->handleUpdate(Updates::message('/go', chatId: 1, userId: 10));
        $this->bot->handleUpdate(Updates::message('hi', chatId: 1, userId: 20));
        $this->bot->handleUpdate(Updates::message('hi', chatId: 1, userId: 10));

        self::assertSame(['fallback:20', 10], $states);
    }

    public function testHandleCanRespondBeforeRunningHandlers(): void
    {
        $handled = false;

        // Outside PHP-FPM there is no response to finish: the update is still processed.
        // This test is not about the secret, so it opts into requests with no secret.
        $bot = new Bot(new Config(Updates::TOKEN)->withUnauthenticatedWebhook(true), transport: $this->transport);
        $bot->command('start', function () use (&$handled): void {
            $handled = true;
        });

        self::assertTrue($bot->handle(Updates::json(Updates::message('/start')), respondFirst: true));
        self::assertTrue($handled);
    }

    public function testHandleRejectsRequestsWhenNoSecretIsConfigured(): void
    {
        $calls = 0;
        $this->bot->command('start', function () use (&$calls): void {
            $calls++;
        });

        self::assertFalse($this->bot->getConfig()->allowUnauthenticatedWebhook);
        self::assertFalse($this->bot->handle(Updates::json(Updates::message('/start')), 'anything'));
        self::assertSame(0, $calls);
    }

    public function testHandleCanAllowRequestsWithNoSecret(): void
    {
        $bot = new Bot(new Config(Updates::TOKEN)->withUnauthenticatedWebhook(true), transport: $this->transport);
        $calls = 0;
        $bot->command('start', function () use (&$calls): void {
            $calls++;
        });

        self::assertTrue($bot->handle(Updates::json(Updates::message('/start')), null));
        self::assertSame(1, $calls);
    }
}
