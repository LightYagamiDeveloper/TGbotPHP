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

final class ApiClientPart3Test extends TestCase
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

    public function testMigrateToChatId(): void
    {
        $this->transport->queueError(400, 'Bad Request: group chat was upgraded', ['migrate_to_chat_id' => -1001234]);

        try {
            $this->client->sendMessage(1, 'x');
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(-1001234, $e->getMigrateToChatId());
        }
    }

    public function testRetriesAfterFloodControl(): void
    {
        $this->transport
            ->queueError(429, 'Too Many Requests: retry after 0', ['retry_after' => 0])
            ->queueResult(['message_id' => 3]);

        $result = $this->client->sendMessage(1, 'x');

        self::assertSame(3, $result['message_id']);
        self::assertCount(2, $this->transport->requests());
    }

    public function testGivesUpAfterMaxRetries(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->transport->queueError(429, 'Too Many Requests', ['retry_after' => 0]);
        }

        try {
            $this->client->sendMessage(1, 'x');
            self::fail('Expected TooManyRequestsException');
        } catch (TooManyRequestsException $e) {
            self::assertSame(0, $e->getRetryAfter());
            self::assertCount(3, $this->transport->requests());
        }
    }

    public function testDoesNotWaitLongerThanMaxRetryDelay(): void
    {
        $this->transport->queueError(429, 'Too Many Requests', ['retry_after' => 60]);

        $this->expectException(TooManyRequestsException::class);

        $this->client->sendMessage(1, 'x');
    }

    public function testInvalidJsonResponse(): void
    {
        $this->transport->queueJson('<html>502 Bad Gateway</html>', 502);

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(502);

        $this->client->getMe();
    }

    public function testCallGenericMethod(): void
    {
        $this->transport->queueResult(['ok' => 1]);

        $result = $this->client->call('someFutureMethod', ['chat_id' => 1, 'flag' => false]);

        self::assertSame(['ok' => 1], $result);
        self::assertSame('someFutureMethod', $this->transport->lastRequest()['method']);
        self::assertSame('false', $this->transport->lastRequest()['fields']['flag']);
    }

    public function testLongPollingTimeoutExtendsHttpTimeout(): void
    {
        $this->transport->queueResult([]);

        $this->client->getUpdates(timeout: 30);

        self::assertSame(40, $this->transport->lastRequest()['timeout']);
    }

    public function testSetMyCommandsAcceptsMapAndScopeType(): void
    {
        $this->client->setMyCommands(['/start' => 'Start the bot', 'help' => 'Help'], 'all_private_chats');

        $fields = $this->transport->lastRequest()['fields'];
        self::assertSame(
            '[{"command":"start","description":"Start the bot"},{"command":"help","description":"Help"}]',
            $fields['commands'],
        );
        self::assertSame('{"type":"all_private_chats"}', $fields['scope']);
    }

    public function testSetMySettingsSendsTheGivenSettings(): void
    {
        $this->transport->queueResult(true);

        self::assertTrue($this->client->setMySettings([
            'can_join_groups' => false,
            'callback_query_mode' => 'inline_message_id',
            'has_topic_sidebar' => true,
        ]));

        $request = $this->transport->lastRequest();
        self::assertSame('setMySettings', $request['method']);
        self::assertSame('false', $request['fields']['can_join_groups']);
        self::assertSame('inline_message_id', $request['fields']['callback_query_mode']);
        self::assertSame('true', $request['fields']['has_topic_sidebar']);
    }

    public function testStopMessageLiveLocationReturnsTheEditedMessage(): void
    {
        $this->transport->queueResult(['message_id' => 7, 'chat' => ['id' => 42]]);

        $result = $this->client->stopMessageLiveLocation(42, 7);

        self::assertIsArray($result);
        self::assertSame(7, $result['message_id']);
        self::assertSame('stopMessageLiveLocation', $this->transport->lastRequest()['method']);
    }
}
