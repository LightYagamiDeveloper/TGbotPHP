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

final class ApiClientPart2Test extends TestCase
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

    public function testOptionsAreMergedAndOverrideDefaults(): void
    {
        $this->client->sendMessage(42, 'Hi', options: ['message_thread_id' => 3, 'parse_mode' => 'MarkdownV2',
            'protect_content' => true]);

        $fields = $this->transport->lastRequest()['fields'];
        self::assertSame('3', $fields['message_thread_id']);
        self::assertSame('MarkdownV2', $fields['parse_mode']);
        self::assertSame('true', $fields['protect_content']);
    }

    public function testBooleanMethodsReturnBool(): void
    {
        $this->transport->queueResult(true);

        self::assertTrue($this->client->deleteMessage(42, 1));
        self::assertTrue($this->client->answerCallbackQuery('abc', 'Done'));
    }

    public function testUnexpectedResultTypeThrows(): void
    {
        $this->transport->queueResult(['unexpected' => 'object']);

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('Unexpected result from deleteMessage: expected a boolean, got array');

        $this->client->deleteMessage(42, 1);
    }

    public function testListResultIsValidated(): void
    {
        $this->transport->queueResult(['not' => 'a list']);

        $this->expectException(ApiException::class);

        $this->client->getUpdates();
    }

    public function testIntegerResult(): void
    {
        $this->transport->queueResult(17);

        self::assertSame(17, $this->client->getChatMemberCount(-100123));
    }

    public function testFileIdIsSentAsString(): void
    {
        $this->client->sendPhoto(42, 'AgACAgIAAxkBAAIB', 'caption');

        $request = $this->transport->lastRequest();
        self::assertFalse($request['multipart']);
        self::assertSame('AgACAgIAAxkBAAIB', $request['fields']['photo']);
    }

    public function testInputFileIsUploadedAsMultipart(): void
    {
        $this->client->sendDocument(42, InputFile::fromContents('a,b', 'report.csv', 'text/csv'));

        $request = $this->transport->lastRequest();
        self::assertTrue($request['multipart']);
        self::assertInstanceOf(CURLStringFile::class, $request['fields']['document']);
        self::assertSame('report.csv', $request['fields']['document']->postname);
        self::assertArrayNotHasKey('parse_mode', $request['fields']);
    }

    public function testNestedInputFilesBecomeAttachments(): void
    {
        $this->transport->queueResult([]);

        $this->client->sendMediaGroup(42, [
            ['type' => 'photo', 'media' => InputFile::fromContents('png', 'a.png')],
            ['type' => 'photo', 'media' => 'https://example.com/b.png'],
        ]);

        $request = $this->transport->lastRequest();
        self::assertTrue($request['multipart']);
        self::assertSame(
            '[{"type":"photo","media":"attach://file0"},{"type":"photo","media":"https://example.com/b.png"}]',
            $request['fields']['media'],
        );
        self::assertInstanceOf(CURLStringFile::class, $request['fields']['file0']);
    }

    public function testInputFileFromMissingPathThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        InputFile::fromPath('/does/not/exist.png');
    }

    public function testApiErrorKeepsTelegramDescription(): void
    {
        $this->transport->queueError(400, 'Bad Request: chat not found');

        try {
            $this->client->sendMessage(1, 'x');
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame('Bad Request: chat not found', $e->getMessage());
            self::assertSame(400, $e->getCode());
            self::assertSame('sendMessage', $e->getApiMethod());
        }
    }
}
