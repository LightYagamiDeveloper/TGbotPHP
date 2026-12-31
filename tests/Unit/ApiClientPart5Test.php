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

final class ApiClientPart5Test extends TestCase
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

    public function testFetchUpdatesDecodesObjectsLikeWebhooks(): void
    {
        $this->transport->queueJson(
            '{"ok":true,"result":[{"update_id":7,"callback_query":{"id":"q","data":"x",'
            . '"message":{"reply_markup":{"inline_keyboard":[[{"text":"Play","callback_game":{}}]]}}}}]}',
        );

        $updates = $this->client->fetchUpdates();

        self::assertCount(1, $updates);
        self::assertSame(7, $updates[0]->update_id);
        self::assertInstanceOf(\stdClass::class, Value::path(
            $updates[0],
            'callback_query',
            'message',
            'reply_markup',
            'inline_keyboard',
            '0',
            '0',
            'callback_game',
        ));
    }

    public function testFetchUpdatesRejectsUnexpectedResults(): void
    {
        $this->transport->queueResult([1, 2]);

        $this->expectException(ApiException::class);

        $this->client->fetchUpdates();
    }

    public function testDatesAndEnumsAreEncoded(): void
    {
        [$fields] = ApiClient::prepareFields([
            'until_date' => new \DateTimeImmutable('@1900000000'),
            'nested' => ['expire_date' => new \DateTimeImmutable('@5'), 'mode' => ParseMode::Html],
            'parse_mode' => ParseMode::Html,
        ]);

        self::assertSame('1900000000', $fields['until_date']);
        self::assertSame('{"expire_date":5,"mode":"HTML"}', $fields['nested']);
        self::assertSame('HTML', $fields['parse_mode']);
    }

    public function testCommandNamesAreNormalized(): void
    {
        $this->client->setMyCommands(['/Start' => 'Start', '2024' => 'Numeric', 7 => ['command' => 'raw',
            'description' => 'Raw']]);

        self::assertSame(
            '[{"command":"start","description":"Start"},{"command":"2024","description":"Numeric"},'
            . '{"command":"raw","description":"Raw"}]',
            $this->transport->lastRequest()['fields']['commands'],
        );
    }

    public function testResponsesWithoutOkAreErrors(): void
    {
        $this->transport->queueJson(['result' => true]);

        $this->expectException(ApiException::class);

        $this->client->deleteMessage(1, 2);
    }

    public function testFetchUpdatesTreatsResponsesWithoutOkAsErrors(): void
    {
        $this->transport->queueJson(['result' => []]);

        $this->expectException(ApiException::class);

        $this->client->fetchUpdates();
    }

    public function testInvalidJsonResponsesAreReported(): void
    {
        $this->transport->queueJson('<html>Bad Gateway</html>', 502);

        try {
            $this->client->getMe();
            self::fail('Expected an ApiException');
        } catch (ApiException $e) {
            self::assertSame('Invalid JSON response from Telegram API (HTTP 502)', $e->getMessage());
            self::assertSame(502, $e->getCode());
        }

        $this->transport->queueJson('', 504);
        $this->expectExceptionMessage('Empty response from Telegram API (HTTP 504)');
        $this->client->getMe();
    }

    public function testFetchUpdatesRejectsObjectResults(): void
    {
        $this->transport->queueResult(['update_id' => 1]);

        $this->expectException(ApiException::class);

        $this->client->fetchUpdates();
    }

    public function testListResultsKeepEveryItem(): void
    {
        $this->transport->queueResult([['command' => 'a', 'description' => 'A'], ['command' => 'b',
            'description' => 'B']]);

        self::assertCount(2, $this->client->getMyCommands());
    }

    public function testDebugLogKeepsOneEntryPerLine(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'tgbotphp');
        self::assertIsString($log);

        try {
            $client = new ApiClient(
                new Config(Updates::TOKEN, debug: $log, retry: RetryPolicy::none()),
                $this->transport,
            );
            // A proxy error page: real line breaks that could forge log entries
            $this->transport->queueJson("<html>\n[2030-01-01 00:00:00] forged\n</html>", 502);

            try {
                $client->sendDocument(1, InputFile::fromContents('data', 'notes.txt'), 'caption');
            } catch (ApiException) {
                // expected: the body is not JSON
            }

            $lines = explode("\n", trim((string) file_get_contents($log)));
            self::assertCount(2, $lines);
            self::assertMatchesRegularExpression(
                '/^\[\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\] → sendDocument \{/',
                $lines[0],
            );
            self::assertStringContainsString('"document":"<file notes.txt>"', $lines[0]);
            $forged = "<html>\n[2030-01-01 00:00:00] forged\n</html>";
            self::assertStringEndsWith('← sendDocument [502] ' . strlen($forged) . ' bytes', $lines[1]);
            self::assertStringNotContainsString('forged', $lines[1]);
            self::assertStringNotContainsString('<html>', $lines[1]);
        } finally {
            unlink($log);
        }
    }
}
