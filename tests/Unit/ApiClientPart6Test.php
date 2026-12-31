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

final class ApiClientPart6Test extends TestCase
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

    public function testGetFileUrlEncodesSegmentsAndRejectsTraversal(): void
    {
        self::assertSame(
            'https://api.telegram.org/file/bot' . Updates::TOKEN . '/photos/my%20file.jpg',
            $this->client->getFileUrl('photos/my file.jpg'),
        );

        foreach (['../etc/passwd', '/etc/passwd', 'a//b', 'a/./b', "a\nb", 'a\\b', ''] as $path) {
            try {
                $this->client->getFileUrl($path);
                self::fail('Accepted file path ' . $path);
            } catch (\InvalidArgumentException) {
                // expected
            }
        }
    }

    public function testRefusesAnUnboundedDownloadWhenFileSizeIsMissing(): void
    {
        $this->transport->queueResult(['file_id' => 'f', 'file_path' => 'videos/v.mp4']);
        $this->transport->queueJson(str_repeat('x', ApiClient::MAX_MEMORY_DOWNLOAD + 1));

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('in-memory download limit');

        $this->client->downloadFile('f');
    }

    public function testAbsolutePathsAreNotReadWithoutALocalFileRoot(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'tgbotphp');
        self::assertIsString($source);
        file_put_contents($source, 'secret');

        $transport = new FakeTransport();
        $client = new ApiClient(
            new Config(Updates::TOKEN, apiBaseUrl: 'https://127.0.0.1:8081'),
            $transport,
        );
        $transport->queueResult(['file_id' => 'f', 'file_path' => $source]);

        try {
            $client->downloadFile('f');
            self::fail('Read a local file without localFileRoot');
        } catch (\InvalidArgumentException) {
            self::assertSame('secret', (string) file_get_contents($source));
            self::assertSame(['getFile'], $transport->methods());
        } finally {
            unlink($source);
        }
    }

    public function testLocalFileRootRejectsPathsOutsideTheDirectory(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'tgbotphp');
        self::assertIsString($source);
        file_put_contents($source, 'secret');
        $root = sys_get_temp_dir() . '/tgbotphp-root-' . bin2hex(random_bytes(3));
        mkdir($root);

        $transport = new FakeTransport();
        $client = new ApiClient(new Config(
            Updates::TOKEN,
            apiBaseUrl: 'https://127.0.0.1:8081',
        )->withLocalFileRoot($root), $transport);
        $transport->queueResult(['file_id' => 'f', 'file_path' => $source]);

        try {
            $client->downloadFile('f');
            self::fail('Read a file outside localFileRoot');
        } catch (\InvalidArgumentException) {
            self::assertSame('secret', (string) file_get_contents($source));
        } finally {
            unlink($source);
            rmdir($root);
        }
    }

    public function testRetriesNetworkAndServerErrorsWithoutSleepingPastTheCap(): void
    {
        $slept = [];
        $client = new ApiClient(
            new Config(Updates::TOKEN, retry: new RetryPolicy(maxRetries: 0, maxDelay: 8, transientRetries: 2)),
            $this->transport,
        );
        $client->setRetrySleeper(static function (int $seconds) use (&$slept): void {
            $slept[] = $seconds;
        });
        $this->transport
            ->queueException(new NetworkException('down'))
            ->queueJson('nope', 502)
            ->queueResult(['id' => 1, 'is_bot' => true, 'first_name' => 'Bot', 'username' => 'retried']);

        $me = $client->getMe();

        self::assertSame('retried', $me['username']);
        self::assertSame([1, 2], $slept);
        self::assertCount(3, $this->transport->requests());
    }

    public function testRejectsApiUrlsWithCredentialsAndImpossibleLimits(): void
    {
        try {
            new Config(Updates::TOKEN, apiBaseUrl: 'https://user:pass@api.telegram.org');
            self::fail('Accepted credentials in the API URL');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('credentials', $e->getMessage());
        }

        try {
            new Config(Updates::TOKEN)->withWebhookBodyLimit(0);
            self::fail('Accepted a zero webhook body limit');
        } catch (\InvalidArgumentException) {
            // expected
        }

        try {
            new Config(Updates::TOKEN)->withLocalFileRoot(
                sys_get_temp_dir() . '/tgbotphp-missing-' . bin2hex(random_bytes(4)),
            );
            self::fail('Accepted a missing local file root');
        } catch (\InvalidArgumentException) {
            // expected
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->client->call('not a method');
    }

    public function testRetrySettingsCannotBeNegative(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RetryPolicy(transientRetries: -1);
    }
}
