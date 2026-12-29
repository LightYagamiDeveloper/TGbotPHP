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

final class FullCoveragePart3Test extends TestCase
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

    public function testStopMessageLiveLocationReturnsTrueForInlineMessages(): void
    {
        $transport = new FakeTransport();
        $client = new ApiClient(new Config(Updates::TOKEN, retry: RetryPolicy::none()), $transport);
        $transport->queueResult(true);

        $result = $client->stopMessageLiveLocation(null, null, options: ['inline_message_id' => 'im-1']);

        self::assertTrue($result);
        $fields = $transport->lastRequest()['fields'];
        self::assertSame('stopMessageLiveLocation', $transport->lastRequest()['method']);
        self::assertSame('im-1', $fields['inline_message_id']);
        self::assertArrayNotHasKey('chat_id', $fields);
        self::assertArrayNotHasKey('message_id', $fields);
    }

    /**
     * A null chat_id marks an ephemeral reply: it is dropped from the request.
     *
     * @param list<mixed> $arguments
     */
    #[DataProvider('ephemeralSendMethods')]
    public function testSendMethodsWithoutChatIdOmitIt(string $method, array $arguments): void
    {
        $transport = new FakeTransport();
        $client = new ApiClient(new Config(Updates::TOKEN, retry: RetryPolicy::none()), $transport);
        $transport->queueResult(['message_id' => 1]);

        (new ReflectionMethod($client, $method))->invokeArgs($client, $arguments);

        $request = $transport->lastRequest();
        self::assertSame($method, $request['method']);
        self::assertArrayNotHasKey('chat_id', $request['fields']);
    }
}
