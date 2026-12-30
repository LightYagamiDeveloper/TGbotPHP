<?php

declare(strict_types=1);

namespace TGbotPHP\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use TGbotPHP\Cache\ArrayCache;
use TGbotPHP\Cache\CacheInterface;
use TGbotPHP\Cache\FileCache;
use TGbotPHP\Core\UpdateParser;
use TGbotPHP\Exceptions\StorageException;
use TGbotPHP\Rate\RateLimiter;
use TGbotPHP\Session\ConversationManager;
use TGbotPHP\Session\SessionManager;
use TGbotPHP\Support\Platform\PlatformGuard;
use TGbotPHP\Support\Value;
use TGbotPHP\Tests\Support\RuntimeControls;
use TGbotPHP\Tests\Support\Updates;

final class FileCacheTest extends TestCase
{
    private static string $directory;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::$directory = sys_get_temp_dir() . '/tgbotphp-test-file-' . bin2hex(random_bytes(4));
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        $files = glob(self::$directory . '/*');

        foreach ($files === false ? [] : $files as $file) {
            unlink($file);
        }
        @rmdir(self::$directory);
    }

    public function testFlushKeepsStripeLockFiles(): void
    {
        $key = 'flush-keeps-lock';
        $cache = new FileCache(self::$directory);
        $cache->put($key, 'value');
        $lock = self::$directory . '/' . substr(hash('sha256', $key), 0, 2) . '.lock';

        self::assertFileExists($lock);

        $cache->flush();

        self::assertFalse($cache->has($key));
        self::assertFileExists($lock);
    }

    public function testFileCachePersistsAcrossInstances(): void
    {
        (new FileCache(self::$directory))->put('shared', 'value', 60);

        self::assertSame('value', (new FileCache(self::$directory))->get('shared'));
    }

    public function testFileCachePrunesExpiredAndCorruptEntries(): void
    {
        $cache = new FileCache(self::$directory);
        $cache->flush();

        $cache->put('expired', 1, 0);
        $cache->put('fresh', 1, 60);
        $cache->put('corrupt', 1);
        file_put_contents(self::$directory . '/' . hash('sha256', 'corrupt') . '.cache', 'not serialized');

        self::assertSame(2, $cache->prune());
        self::assertTrue($cache->has('fresh'));
        self::assertNull($cache->get('corrupt'));
    }

    public function testFileCacheIgnoresUnexpectedContents(): void
    {
        $cache = new FileCache(self::$directory);
        file_put_contents(self::$directory . '/' . hash('sha256', 'scalar') . '.cache', json_encode('no envelope'));
        file_put_contents(self::$directory . '/' . hash('sha256', 'empty') . '.cache', '');

        self::assertFalse($cache->has('scalar'));
        self::assertFalse($cache->has('empty'));
        $cache->forget('missing');
    }

    public function testFileCacheRejectsUnusableDirectories(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'tgbotphp');
        self::assertIsString($file);

        try {
            $this->expectException(StorageException::class);
            $this->expectExceptionMessage('Unable to create cache directory');
            $cache = new FileCache($file . '/cache');
            self::fail('Created a cache under a file: ' . $cache::class);
        } finally {
            unlink($file);
        }
    }

    public function testFileCacheFilesAreOnlyReadableByTheOwner(): void
    {
        $directory = self::$directory . '-perm';
        @mkdir($directory);
        $cache = new FileCache($directory);

        $cache->put('secret', 'value');
        $cache->update('secret', static fn(mixed $value): mixed => $value);

        $files = glob("$directory/*");
        self::assertIsArray($files);
        self::assertNotEmpty($files);

        $guard = PlatformGuard::current();
        foreach ($files as $file) {
            if (str_ends_with($file, '.lock')) {
                continue; // lock files are handled by their own test
            }
            self::assertTrue(
                $guard->isRestricted($file),
                basename($file) . ' must be owner-only on ' . $guard->describe(),
            );
            unlink($file);
        }
        $locks = glob("$directory/*.lock");
        foreach ($locks === false ? [] : $locks as $lock) {
            unlink($lock);
        }
        rmdir($directory);
    }

    public function testFileCacheRestrictsAPreExistingDirectory(): void
    {
        $directory = sys_get_temp_dir() . '/tgbotphp-pre-' . bin2hex(random_bytes(3));
        mkdir($directory, 0777, true);
        chmod($directory, 0777);

        try {
            $cache = new FileCache($directory);
            $cache->put('key', 'value');
            self::assertSame('value', $cache->get('key'));

            $guard = PlatformGuard::current();

            if (PHP_OS_FAMILY === 'Windows') {
                self::assertTrue($guard->isRestricted($directory), $guard->describe());
            } else {
                $perms = fileperms($directory);
                self::assertIsInt($perms);
                self::assertSame('0700', substr(sprintf('%o', $perms), -4));
            }
        } finally {
            @chmod($directory, 0700);
            $files = glob($directory . '/*');

            foreach ($files === false ? [] : $files as $file) {
                @unlink($file);
            }
            rmdir($directory);
        }
    }

    public function testFileCacheDoesNotRestoreObjects(): void
    {
        $cache = new FileCache(self::$directory);
        $cache->put('object', new \ArrayObject([1]));

        $value = $cache->get('object');
        self::assertIsArray($value);
        self::assertSame([1], $value);
    }
}
