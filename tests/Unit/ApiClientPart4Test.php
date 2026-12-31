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

final class ApiClientPart4Test extends TestCase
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

    public function testChatIdMayBeOmittedForAnEphemeralReply(): void
    {
        $this->transport->queueResult(['message_id' => 1]);

        $this->client->sendMessage(
            null,
            'Only this user sees it',
            options: ['ephemeral_message_parameters' => ['callback_query_id' => 'abc']],
        );

        $fields = $this->transport->lastRequest()['fields'];
        self::assertArrayNotHasKey('chat_id', $fields);
        self::assertSame('{"callback_query_id":"abc"}', $fields['ephemeral_message_parameters']);
    }

    public function testReactionShortcut(): void
    {
        $this->client->setMessageReaction(1, 2, ['👍']);

        self::assertSame('[{"type":"emoji","emoji":"👍"}]', $this->transport->lastRequest()['fields']['reaction']);
    }

    public function testDeprecatedAliasesUseCurrentMethods(): void
    {
        $this->client->kickChatMember(1, 2);
        $this->client->pinMessage(1, 2);
        $this->client->unpinMessage(1);

        self::assertSame(['banChatMember', 'pinChatMessage', 'unpinChatMessage'], $this->transport->methods());
    }

    public function testSetWebhookRequiresHttps(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->client->setWebhook('http://example.com/hook');
    }

    public function testDownloadFile(): void
    {
        $this->transport->queueResult(['file_id' => 'f', 'file_path' => 'photos/file_1.jpg']);
        $this->transport->queueJson('binary-data');

        self::assertSame('binary-data', $this->client->downloadFile('f'));
        self::assertSame(
            'https://api.telegram.org/file/bot' . Updates::TOKEN . '/photos/file_1.jpg',
            $this->transport->lastRequest()['url'],
        );
    }

    public function testDownloadFileStreamsToDestination(): void
    {
        $destination = sys_get_temp_dir() . '/tgbotphp-download-' . bin2hex(random_bytes(4));
        $this->transport->queueResult(['file_id' => 'f', 'file_path' => 'documents/a.pdf',
            'file_size' => 50 * 1024 * 1024]);
        $this->transport->queueJson('pdf-data');

        try {
            self::assertSame($destination, $this->client->downloadFile('f', $destination));
            self::assertSame('pdf-data', file_get_contents($destination));
            self::assertSame([$destination], glob($destination . '*'));
            self::assertTrue(
                PlatformGuard::current()->isRestricted($destination),
                'Downloaded file must be owner-only on ' . PlatformGuard::current()->describe(),
            );
        } finally {
            @unlink($destination);
        }
    }

    public function testFailedDownloadLeavesNoFile(): void
    {
        $destination = sys_get_temp_dir() . '/tgbotphp-download-' . bin2hex(random_bytes(4));
        $this->transport->queueResult(['file_id' => 'f', 'file_path' => 'documents/a.pdf']);
        $this->transport->queueJson('Not Found', 404);

        try {
            $this->client->downloadFile('f', $destination);
            self::fail('Expected an ApiException');
        } catch (ApiException $e) {
            self::assertSame(404, $e->getCode());
        }

        self::assertSame([], glob($destination . '*'));
    }

    public function testRefusesToLoadLargeFilesInMemory(): void
    {
        $this->transport->queueResult(['file_id' => 'f', 'file_path' => 'videos/v.mp4',
            'file_size' => ApiClient::MAX_MEMORY_DOWNLOAD + 1]);

        $this->expectException(StorageException::class);

        $this->client->downloadFile('f');
    }

    public function testCopiesFilesFromLocalBotApiServer(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'tgbotphp');
        self::assertIsString($source);
        file_put_contents($source, 'local-data');

        $destination = $source . '.copy';
        $transport = new FakeTransport();
        $client = new ApiClient(new Config(
            Updates::TOKEN,
            apiBaseUrl: 'https://127.0.0.1:8081',
        )->withLocalFileRoot(dirname($source)), $transport);
        $transport->queueResult(['file_id' => 'f', 'file_path' => $source]);
        $transport->queueResult(['file_id' => 'f', 'file_path' => $source]);

        try {
            self::assertSame('local-data', $client->downloadFile('f'));
            self::assertSame($destination, $client->downloadFile('f', $destination));
            self::assertSame('local-data', (string) file_get_contents($destination));
            self::assertSame(['getFile', 'getFile'], $transport->methods());
        } finally {
            unlink($source);
            @unlink($destination);
        }
    }

    public function testListsWithGapsAreSentAsJsonArrays(): void
    {
        $row = array_filter([['text' => 'A', 'callback_data' => 'a'], null, ['text' => 'C', 'callback_data' => 'c']]);

        $this->client->sendMessage(1, 'x', replyMarkup: ['inline_keyboard' => [$row]]);
        $this->client->sendPoll(1, 'Q', array_filter(['Yes', '', 'No']));

        self::assertSame(
            '{"inline_keyboard":[[{"text":"A","callback_data":"a"},{"text":"C","callback_data":"c"}]]}',
            $this->transport->requests()[0]['fields']['reply_markup'],
        );
        self::assertSame('[{"text":"Yes"},{"text":"No"}]', $this->transport->requests()[1]['fields']['options']);

        [$fields] = ApiClient::prepareFields(['object' => ['a' => 1, 5 => 2]]);
        self::assertSame('{"a":1,"5":2}', $fields['object']);
    }
}
