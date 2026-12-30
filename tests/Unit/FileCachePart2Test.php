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

final class FileCachePart2Test extends TestCase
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

    public function testPutReportsValuesThatCannotBeEncoded(): void
    {
        $cyclic = new \stdClass();
        $cyclic->self = $cyclic;
        $cache = new FileCache(self::$directory);

        $this->expectException(StorageException::class);
        $cache->put('cyclic', $cyclic);
    }

    public function testFlushRemovesCacheEntriesAndKeepsLockFiles(): void
    {
        $cache = new FileCache(self::$directory);
        $cache->put('flush-me', 'v');
        $cache->update('flush-me', static fn(mixed $value): mixed => $value);
        $cache->flush();

        $entries = scandir(self::$directory);
        $entries = $entries === false ? [] : array_values(array_diff($entries, ['.', '..']));
        $cacheFiles = array_values(array_filter(
            $entries,
            static fn(string $name): bool => str_ends_with($name, '.cache'),
        ));
        $lockFiles = array_values(array_filter(
            $entries,
            static fn(string $name): bool => str_ends_with($name, '.lock'),
        ));

        self::assertSame([], $cacheFiles);
        self::assertNotSame([], $lockFiles);
    }

    public function testFileCacheWorksWhenTheDirectoryNameContainsGlobMetacharacters(): void
    {
        $directory = sys_get_temp_dir() . '/tgbotphp-[cache]-' . bin2hex(random_bytes(3));
        mkdir($directory);

        try {
            $cache = new FileCache($directory);
            $cache->put('fresh', 'yes', 60);
            $cache->put('expired', 'no', 0);

            self::assertSame(1, $cache->prune());
            self::assertSame('yes', $cache->get('fresh'));

            $cache->update('fresh', static fn(mixed $value): mixed => $value);
            $cache->flush();
            $entries = scandir($directory);
            $entries = $entries === false ? [] : array_values(array_diff($entries, ['.', '..']));
            $cacheFiles = array_values(array_filter(
                $entries,
                static fn(string $name): bool => str_ends_with($name, '.cache'),
            ));
            self::assertSame([], $cacheFiles);
        } finally {
            $left = scandir($directory);
            if (is_array($left)) {
                foreach ($left as $name) {
                    if ($name !== '.' && $name !== '..') {
                        unlink($directory . '/' . $name);
                    }
                }
            }
            rmdir($directory);
        }
    }

    public function testPruneIgnoresCacheFilesWhoseNameIsNotAHash(): void
    {
        $cache = new FileCache(self::$directory);
        file_put_contents(self::$directory . '/x.cache', 'short');

        self::assertSame(0, $cache->prune());
        self::assertFileExists(self::$directory . '/x.cache');
        unlink(self::$directory . '/x.cache');
    }
}
