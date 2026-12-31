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
use TGbotPHP\Utilities\InlineKeyboard;
use TGbotPHP\Utilities\Keyboard;
use TGbotPHP\Utilities\MessageParser;

final class FullCoveragePart2Test extends TestCase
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

    /**
     * @param callable(): Config $build
     */
    #[DataProvider('invalidLegacyOptions')]
    public function testInvalidLegacyOptionsAreRejected(callable $build): void
    {
        set_error_handler(static fn(): bool => true, E_USER_DEPRECATED);

        try {
            $this->expectException(\InvalidArgumentException::class);
            $build();
        } finally {
            restore_error_handler();
        }
    }

    public function testWebhookRejectsABodyLimitOfPhpIntMax(): void
    {
        $bot = new Bot(new Config(
            Updates::TOKEN,
        )->withUnauthenticatedWebhook(true)->withWebhookBodyLimit(PHP_INT_MAX), new FakeTransport());

        self::assertFalse($bot->handle('{}', null));
        self::assertSame(413, http_response_code());
        http_response_code(200);
    }

    public function testRateLimiterAllowsUpdatesWithoutAUser(): void
    {
        $allowed = (new \TGbotPHP\Rate\RateLimiter(new ArrayCache()))->middleware(1, 60);

        self::assertTrue($allowed(new stdClass()));
    }

    public function testFakeTransportDefaultResultAndMissingRequest(): void
    {
        $transport = new FakeTransport();
        $transport->defaultResult = ['message_id' => 9];
        $client = new ApiClient(new Config(Updates::TOKEN, retry: RetryPolicy::none()), $transport);

        self::assertSame(9, $client->sendMessage(1, 'x')['message_id']);

        $empty = new FakeTransport();
        $this->expectException(\LogicException::class);
        $empty->lastRequest();
    }

    public function testLogRedactorStopsAtNestedDepth(): void
    {
        $nested = 'leaf';
        for ($i = 0; $i < 8; $i++) {
            $nested = ['inner' => $nested];
        }

        $redacted = LogRedactor::context(['top' => $nested]);
        $cursor = $redacted['top'];
        $depth = 0;
        while (is_array($cursor)) {
            $cursor = $cursor['inner'];
            $depth++;
        }
        self::assertSame('<redacted>', $cursor);
        self::assertSame(8, $depth);
    }

    public function testWebAppFreshnessAndSignatureEdges(): void
    {
        $authDate = (string) time();
        $secret = hash_hmac('sha256', Updates::TOKEN, 'WebAppData', true);
        $hash = hash_hmac('sha256', 'auth_date=' . $authDate, $secret);

        self::assertNull(WebhookValidator::validateWebAppData(
            "auth_date=$authDate&hash=$hash",
            Updates::TOKEN,
            maxAge: -1,
        ));

        $publicKey = str_repeat('ab', 32);
        self::assertNull(WebhookValidator::validateWebAppSignature(
            "auth_date=$authDate&signature=A",
            1,
            publicKey: $publicKey,
        ));

        RuntimeControls::$hideSodium = true;
        try {
            WebhookValidator::validateWebAppSignature('auth_date=1&signature=A', 1);
            self::fail('Validated a signature without sodium');
        } catch (\LogicException $e) {
            self::assertStringContainsString('sodium', $e->getMessage());
        } finally {
            RuntimeControls::reset();
        }
    }

    public function testMessageParserEmptyExtractorsAndKeyboardShortcuts(): void
    {
        self::assertSame([], MessageParser::extractHashtags('no tags'));
        self::assertSame([], MessageParser::extractUrls('no links'));
        self::assertSame([], MessageParser::extractEmails('no mail'));
        $inline = Keyboard::inline(['Yes' => 'yes']);
        self::assertSame('yes', $inline['inline_keyboard'][0][0]['callback_data'] ?? null);
        $row = InlineKeyboard::make()->button('Yes', 'yes')->toArray()['inline_keyboard'][0] ?? null;
        self::assertSame([['text' => 'Yes', 'callback_data' => 'yes']], $row);
    }

    public function testDownloadFailuresAndLocalFileGuards(): void
    {
        $transport = new FakeTransport();
        $client = new ApiClient(new Config(Updates::TOKEN, retry: RetryPolicy::none()), $transport);

        $transport->queueResult(['file_id' => 'f']);
        try {
            $client->downloadFile('f');
            self::fail('Downloaded a file without a path');
        } catch (ApiException $e) {
            self::assertStringContainsString('not available', $e->getMessage());
        }

        $blocked = sys_get_temp_dir() . '/tgbotphp-block-' . bin2hex(random_bytes(2));
        mkdir($blocked);
        $transport->queueResult(['file_id' => 'f', 'file_path' => 'documents/a.pdf']);
        $transport->queueJson('pdf');
        try {
            $client->downloadFile('f', $blocked);
            self::fail('Renamed a download onto a directory');
        } catch (StorageException $e) {
            self::assertStringContainsString('Unable to write file', $e->getMessage());
        } finally {
            rmdir($blocked);
        }

        $root = sys_get_temp_dir() . '/tgbotphp-root-' . bin2hex(random_bytes(2));
        mkdir($root);
        $missing = $root . '/missing-' . bin2hex(random_bytes(2));
        $localTransport = new FakeTransport();
        $local = new ApiClient(new Config(
            Updates::TOKEN,
            apiBaseUrl: 'https://127.0.0.1:9',
            retry: RetryPolicy::none(),
        )->withLocalFileRoot($root), $localTransport);
        $localTransport->queueResult(['file_id' => 'f', 'file_path' => $missing]);

        try {
            $local->downloadFile('f');
            self::fail('Read a missing local file');
        } catch (\InvalidArgumentException) {
            // The path is not a local file, and an absolute path is not a URL either.
        }

        $source = $root . '/note.txt';
        file_put_contents($source, 'local');
        $directory = $root . '/dest';
        mkdir($directory);
        $localTransport->queueResult(['file_id' => 'f', 'file_path' => $source]);
        try {
            $local->downloadFile('f', $directory);
            self::fail('Copied a local file onto a directory');
        } catch (StorageException $e) {
            self::assertStringContainsString('Unable to write file', $e->getMessage());
        }

        $huge = $root . '/huge.bin';
        $handle = fopen($huge, 'wb');
        self::assertIsResource($handle);
        ftruncate($handle, ApiClient::MAX_MEMORY_DOWNLOAD + 1);
        fclose($handle);
        $localTransport->queueResult(['file_id' => 'f', 'file_path' => $huge]);
        try {
            $local->downloadFile('f');
            self::fail('Loaded a huge local file into memory');
        } catch (StorageException $e) {
            self::assertStringContainsString('in-memory', $e->getMessage());
        }

        $hidden = $root . '/hidden.txt';
        if (PHP_OS_FAMILY !== 'Windows') {
            file_put_contents($hidden, 'secret');
            chmod($hidden, 0000);
            $localTransport->queueResult(['file_id' => 'f', 'file_path' => $hidden]);
            try {
                $local->downloadFile('f');
                self::fail('Read an unreadable local file');
            } catch (StorageException $e) {
                self::assertStringContainsString('Unable to read file', $e->getMessage());
            } finally {
                chmod($hidden, 0600);
            }
        }

        $outside = new ReflectionMethod(ApiClient::class, 'copyLocalFile');
        try {
            $outside->invoke($local, '/etc/hosts', null);
            self::fail('Copied a file outside the root');
        } catch (StorageException $e) {
            self::assertStringContainsString('outside the local file root', $e->getMessage());
        } finally {
            @unlink($huge);
            @unlink($hidden);
            @unlink($source);
            rmdir($directory);
            rmdir($root);
        }
    }

    public function testGetChatShareThemeBackdropsReturnsAnObject(): void
    {
        $transport = new FakeTransport();
        $client = new ApiClient(new Config(Updates::TOKEN, retry: RetryPolicy::none()), $transport);
        $backdrops = ['backdrops' => [['name' => 'blue', 'photo' => ['file_id' => 'f']]]];
        $transport->queueResult($backdrops);

        self::assertSame($backdrops, $client->getChatShareThemeBackdrops());
        self::assertSame('getChatShareThemeBackdrops', $transport->lastRequest()['method']);
    }

    public function testGetChatShareThemeBackdropsRejectsAList(): void
    {
        $transport = new FakeTransport();
        $client = new ApiClient(new Config(Updates::TOKEN, retry: RetryPolicy::none()), $transport);
        $transport->queueResult([['name' => 'blue']]);

        try {
            $client->getChatShareThemeBackdrops();
            self::fail('getChatShareThemeBackdrops accepted a list');
        } catch (ApiException $e) {
            self::assertStringContainsString('expected an object', $e->getMessage());
        }
    }
}
