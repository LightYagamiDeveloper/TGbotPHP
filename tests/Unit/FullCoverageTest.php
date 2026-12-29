<?php

declare(strict_types=1);

namespace TGbotPHP\Tests\Unit;

use JsonSerializable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use stdClass;
use TGbotPHP\Cache\ArrayCache;
use TGbotPHP\Core\ApiClient;
use TGbotPHP\Core\Config;
use TGbotPHP\Core\RetryPolicy;
use TGbotPHP\Core\UpdateParser;
use TGbotPHP\Exceptions\ApiException;
use TGbotPHP\Exceptions\StorageException;
use TGbotPHP\Framework\Bot;
use TGbotPHP\Security\LogRedactor;
use TGbotPHP\Security\WebhookValidator;
use TGbotPHP\Support\Payload;
use TGbotPHP\Support\PrivateFile;
use TGbotPHP\Support\Value;
use TGbotPHP\Testing\FakeTransport;
use TGbotPHP\Testing\FakeUpdate;
use TGbotPHP\Tests\Support\RuntimeControls;
use TGbotPHP\Tests\Support\Updates;
use TGbotPHP\Utilities\Keyboard;
use TGbotPHP\Utilities\MessageParser;

final class FullCoverageTest extends TestCase
{


    /**
     * @return array<string, array{callable(): Config}>
     */
    public static function invalidLegacyOptions(): array
    {
        return [
            'unknown name' => [static fn(): Config => new Config(Updates::TOKEN, bogus: true)],
            'unknown position' => [static fn(): Config => new Config(
                Updates::TOKEN,
                false,
                Config::DEFAULT_API_URL,
                true,
                10,
                new RetryPolicy(),
                false,
                true,
                1,
                true,
                null,
                'extra',
            )],
            'zero limit' => [static fn(): Config => new Config(Updates::TOKEN, maxWebhookBodyBytes: 0)],
            'missing root' => [static fn(): Config => new Config(
                Updates::TOKEN,
                localFileRoot: '/no/such/directory/here',
            )],
        ];
    }

    /**
     * Every send* method whose chat_id became optional in Bot API 10.5, with
     * the arguments it needs beyond chat_id.
     *
     * @return array<string, array{string, list<mixed>}>
     */
    public static function ephemeralSendMethods(): array
    {
        return [
            'sendMessage' => ['sendMessage', [null, 'text']],
            'sendPhoto' => ['sendPhoto', [null, 'file-id']],
            'sendAudio' => ['sendAudio', [null, 'file-id']],
            'sendDocument' => ['sendDocument', [null, 'file-id']],
            'sendVideo' => ['sendVideo', [null, 'file-id']],
            'sendAnimation' => ['sendAnimation', [null, 'file-id']],
            'sendVoice' => ['sendVoice', [null, 'file-id']],
            'sendVideoNote' => ['sendVideoNote', [null, 'file-id']],
            'sendLivePhoto' => ['sendLivePhoto', [null, 'file-id', 'file-id']],
            'sendSticker' => ['sendSticker', [null, 'file-id']],
            'sendLocation' => ['sendLocation', [null, 1.0, 2.0]],
            'sendVenue' => ['sendVenue', [null, 1.0, 2.0, 'Venue', 'Address']],
            'sendContact' => ['sendContact', [null, '+1234567890', 'First']],
            'sendRichMessage' => ['sendRichMessage', [null, ['type' => 'text']]],
        ];
    }
    public function testStaticClassesCanBeConstructedOnlyForCoverageOfTheGuard(): void
    {
        foreach ([Value::class, Payload::class, PrivateFile::class, LogRedactor::class, FakeUpdate::class] as $class) {
            $reflection = new ReflectionClass($class);
            $instance = $reflection->newInstanceWithoutConstructor();
            $constructor = $reflection->getConstructor();
            self::assertNotNull($constructor);
            self::assertTrue($constructor->isPrivate());
            $constructor->invoke($instance);
        }
    }

    public function testClientAccessorsAndTypedResultFailures(): void
    {
        $transport = new FakeTransport();
        $client = new ApiClient(new Config(Updates::TOKEN, retry: RetryPolicy::none()), $transport);

        self::assertSame('https://api.telegram.org/bot' . Updates::TOKEN, $client->getApiUrl());
        self::assertTrue($client->isValid());
        self::assertSame((int) strstr(Updates::TOKEN, ':', true), $client->getConfig()->getBotId());
        self::assertSame(0, RetryPolicy::none()->transientDelay(0));
        self::assertSame(0, (new RetryPolicy(maxDelay: 5))->transientDelay(-1));

        $transport->queueError(400, 'Bad Request: chat not found');

        try {
            $client->sendMessage(1, 'x');
            self::fail('Expected an API error');
        } catch (ApiException $e) {
            self::assertSame('Bad Request: chat not found', $e->getApiResponse()['description'] ?? null);
        }

        $transport->queueResult(true);
        try {
            $client->getMe();
            self::fail('getMe accepted a boolean');
        } catch (ApiException $e) {
            self::assertStringContainsString('expected an object', $e->getMessage());
        }

        $transport->queueResult('nope');
        try {
            $client->editMessageText(1, 2, 'hi');
            self::fail('editMessageText accepted a string');
        } catch (ApiException $e) {
            self::assertStringContainsString('expected an object or true', $e->getMessage());
        }

        $transport->queueResult(true);
        try {
            $client->getChatMemberCount(1);
            self::fail('getChatMemberCount accepted a boolean');
        } catch (ApiException $e) {
            self::assertStringContainsString('expected an integer', $e->getMessage());
        }

        $transport->queueResult(3);
        self::assertSame(3, $client->getChatMembersCount(1));

        $transport->queueResult(true);
        try {
            $client->exportChatInviteLink(1);
            self::fail('exportChatInviteLink accepted a boolean');
        } catch (ApiException $e) {
            self::assertStringContainsString('expected a string', $e->getMessage());
        }
    }

    public function testPrepareFieldsRejectsUnsupportedValuesAndEncodesJsonSerializable(): void
    {
        $markup = new class implements JsonSerializable {
            /**
             * @return array<string, mixed>
             */
            #[\Override]
            public function jsonSerialize(): array
            {
                return ['inline_keyboard' => []];
            }
        };

        [$fields] = ApiClient::prepareFields(['reply_markup' => $markup]);
        self::assertSame('{"inline_keyboard":[]}', $fields['reply_markup']);

        $this->expectException(\InvalidArgumentException::class);
        ApiClient::prepareFields(['weird' => new stdClass()]);
    }

    public function testDescribeFieldsKeepsNonStringValues(): void
    {
        $method = new ReflectionMethod(ApiClient::class, 'describeFields');
        $described = $method->invoke(null, ['n' => 7]);

        self::assertIsString($described);
        self::assertStringContainsString('7', $described);
    }

    public function testDebugTrueWritesToThePhpErrorLog(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'tgbotphp-err');
        self::assertIsString($log);
        $previous = ini_set('error_log', $log);
        $transport = new FakeTransport();

        try {
            $client = new ApiClient(new Config(Updates::TOKEN, debug: true, retry: RetryPolicy::none()), $transport);
            $client->getMe();
            self::assertStringContainsString('getMe', (string) file_get_contents($log));
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
            @unlink($log);
        }
    }

    public function testRetryAfterSleepsWhenNoSleeperIsInstalled(): void
    {
        $transport = new FakeTransport();
        $client = new ApiClient(
            new Config(Updates::TOKEN, retry: new RetryPolicy(maxRetries: 1, maxDelay: 1)),
            $transport,
        );
        $transport
            ->queueError(429, 'Too Many Requests', ['retry_after' => 1])
            ->queueResult(['message_id' => 1]);

        $started = microtime(true);
        $sent = $client->sendMessage(1, 'x');

        self::assertSame(1, $sent['message_id']);
        self::assertGreaterThanOrEqual(1.0, microtime(true) - $started);
        self::assertCount(2, $transport->requests());
    }

    public function testBotAccessorsConversationsAndWebhookFinishers(): void
    {
        $transport = new FakeTransport();
        $bot = new Bot(new Config(Updates::TOKEN)->withUnauthenticatedWebhook(true), $transport);

        self::assertNull($bot->getUpdate());
        $bot->command('start', static function (): void {
            // Nessun effetto: verifica solo la registrazione.
        });
        self::assertSame(['start'], $bot->getRouter()->getCommands());
        self::assertSame([], $bot->getMiddleware()->getMiddleware());

        $update = UpdateParser::fromArray(Updates::message('/start'));
        $bot->handleUpdate($update);
        self::assertSame($update->update_id, $bot->getUpdate()->update_id ?? null);

        $reached = false;
        $bot->getMiddleware()->add(static function () use (&$reached): bool {
            $reached = true;

            return true;
        });
        self::assertTrue($bot->getMiddleware()->execute(UpdateParser::fromArray(Updates::message('hi'))));
        self::assertTrue($reached);

        $bot->useConversations(new ArrayCache());
        $message = UpdateParser::fromArray(Updates::message('Ada'))->message;
        self::assertInstanceOf(stdClass::class, $message);
        $chat = $message->chat ?? null;
        $from = $message->from ?? null;
        self::assertInstanceOf(stdClass::class, $chat);
        self::assertInstanceOf(stdClass::class, $from);
        $chatId = $chat->id ?? null;
        $userId = $from->id ?? null;
        if ((!is_int($chatId) && !is_string($chatId)) || (!is_int($userId) && !is_string($userId))) {
            self::fail('The message did not carry a chat id and a user id');
        }
        $bot->setState($message, 'ask_name', ['a' => 1]);
        $bot->updateStateData($message, ['b' => 2]);
        self::assertSame(['a' => 1, 'b' => 2], $bot->conversations()->getData($chatId, $userId));
        self::assertSame($chatId, $bot->chatId($message));

        $this->expectException(\InvalidArgumentException::class);
        $bot->answer(new stdClass());
    }

    public function testWebhookCanFinishTheRequestOnFastcgiAndLitespeed(): void
    {
        $bot = new Bot(new Config(Updates::TOKEN)->withUnauthenticatedWebhook(true), new FakeTransport());
        $body = Updates::json(Updates::message('/start'));

        RuntimeControls::$fastcgi = true;
        try {
            self::assertTrue($bot->handle($body, null, respondFirst: true));
            self::assertSame(['fastcgi'], RuntimeControls::$finished);
        } finally {
            RuntimeControls::reset();
        }

        RuntimeControls::$fastcgi = false;
        RuntimeControls::$litespeed = true;
        try {
            self::assertTrue($bot->handle($body, null, respondFirst: true));
            self::assertSame(['litespeed'], RuntimeControls::$finished);
        } finally {
            RuntimeControls::reset();
        }
    }

    public function testLegacyNamedOptionsStillWorkAndAreDeprecated(): void
    {
        $deprecations = 0;
        set_error_handler(static function () use (&$deprecations): bool {
            $deprecations++;

            return true;
        }, E_USER_DEPRECATED);

        try {
            $config = new Config(
                Updates::TOKEN,
                maxWebhookBodyBytes: 10,
                allowUnauthenticatedWebhook: true,
                acknowledgeHandlerErrors: false,
                localFileRoot: sys_get_temp_dir(),
            );
        } finally {
            restore_error_handler();
        }

        self::assertSame(1, $deprecations);
        self::assertTrue($config->allowUnauthenticatedWebhook);
        self::assertSame(10, $config->maxWebhookBodyBytes);
        self::assertFalse($config->acknowledgeHandlerErrors);
        self::assertSame(realpath(sys_get_temp_dir()), $config->localFileRoot);
    }

    public function testLegacyPositionalOptionsStillWork(): void
    {
        set_error_handler(static fn(): bool => true, E_USER_DEPRECATED);

        try {
            $config = new Config(
                Updates::TOKEN,
                false,
                Config::DEFAULT_API_URL,
                true,
                10,
                new RetryPolicy(),
                false,
                true,
                20,
                false,
                null,
            );
        } finally {
            restore_error_handler();
        }

        self::assertTrue($config->allowUnauthenticatedWebhook);
        self::assertSame(20, $config->maxWebhookBodyBytes);
        self::assertNull($config->localFileRoot);
    }
}
