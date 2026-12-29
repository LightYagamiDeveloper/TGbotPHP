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
final class FileCacheLockingTest extends TestCase
{
    private static string $directory;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::$directory = sys_get_temp_dir() . '/tgbotphp-test-lock-' . bin2hex(random_bytes(4));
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

    public function testFileCacheUpdatesAreAtomicAcrossProcesses(): void
    {
        $cache = new FileCache(self::$directory);
        $cache->forget('shared-counter');

        $worker = dirname(__DIR__, 2) . '/tests/Support/Scripts/cache_increment_worker.php';
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';

        $processes = [];
        for ($i = 0; $i < 4; $i++) {
            $process = proc_open([PHP_BINARY, $worker, $autoload, self::$directory], [], $pipes);
            self::assertIsResource($process);
            $processes[] = $process;
        }

        foreach ($processes as $process) {
            self::assertSame(0, proc_close($process));
        }

        self::assertSame(200, $cache->get('shared-counter'));
    }

    public function testExpiredReadDoesNotDeleteAValueReplacedUnderTheLock(): void
    {
        $cache = new FileCache(self::$directory);
        $cache->forget('race');
        $cache->put('race', 'old', 0);

        $ready = self::$directory . '/race-ready';
        @unlink($ready);

        // Hold the same stripe lock FileCache uses, then replace the expired
        // entry. get() must wait and re-read instead of unlinking the new value.
        $script = sprintf(
            '$dir = %s; $ready = %s; $hash = hash("sha256", "race");'
            . ' $lock = fopen($dir . "/" . substr($hash, 0, 2) . ".lock", "c");'
            . ' if ($lock === false || !flock($lock, LOCK_EX)) { exit(1); }'
            . ' file_put_contents($ready, "1"); sleep(1);'
            . ' file_put_contents($dir . "/$hash.cache",'
            . ' json_encode(["v" => 1, "expires" => time() + 60, "value" => "new"]));'
            . ' flock($lock, LOCK_UN); fclose($lock);',
            var_export(self::$directory, true),
            var_export($ready, true),
        );
        $process = proc_open([PHP_BINARY, '-r', $script], [], $pipes);
        self::assertIsResource($process);

        $deadline = time() + 5;
        while (!is_file($ready) && time() < $deadline) {
            usleep(20_000);
        }
        self::assertFileExists($ready);

        $seen = $cache->get('race');
        self::assertSame(0, proc_close($process));
        self::assertSame('new', $seen);
        @unlink($ready);
    }

    public function testFileCacheRejectsADirectoryThatIsNotWritable(): void
    {
        $directory = sys_get_temp_dir() . '/tgbotphp-ro-' . bin2hex(random_bytes(3));
        mkdir($directory, 0700);
        chmod($directory, 0555);

        try {
            $this->expectException(StorageException::class);
            $this->expectExceptionMessage('not writable');
            new FileCache($directory);
        } finally {
            chmod($directory, 0700);
            rmdir($directory);
        }
    }

    public function testFlushOnAMissingDirectoryListsNothing(): void
    {
        $directory = sys_get_temp_dir() . '/tgbotphp-gone-' . bin2hex(random_bytes(3));
        $cache = new FileCache($directory);
        $moved = $directory . '-moved';
        rename($directory, $moved);
        touch($directory);

        try {
            $cache->flush();
            self::assertFileExists($directory);
        } finally {
            unlink($directory);
            $left = scandir($moved);
            if (is_array($left)) {
                foreach ($left as $name) {
                    if ($name !== '.' && $name !== '..') {
                        unlink($moved . '/' . $name);
                    }
                }
            }
            rmdir($moved);
        }
    }

    public function testPutReportsADirectoryThatCannotCreateFiles(): void
    {
        $guard = PlatformGuard::current();
        $cache = new FileCache(self::$directory);
        $cache->put('locked-stripe', 'v');

        self::assertTrue($guard->makeReadOnly(self::$directory), $guard->describe());

        try {
            $cache->put('locked-stripe', 'next');
            self::fail('Wrote a cache entry into a read-only directory');
        } catch (StorageException $e) {
            self::assertStringContainsString('Unable to write cache entry', $e->getMessage());
        } finally {
            self::assertTrue($guard->restoreWritable(self::$directory));
        }
    }

    public function testPruneSkipsAFileRemovedWhileWaitingForTheLock(): void
    {
        $directory = sys_get_temp_dir() . '/tgbotphp-prune-' . bin2hex(random_bytes(3));
        $cache = new FileCache($directory);
        $cache->put('prune-race', 'v', 60);
        $hash = hash('sha256', 'prune-race');
        $file = $directory . '/' . $hash . '.cache';
        $ready = $directory . '/prune-ready';
        @unlink($ready);

        $script = sprintf(
            '$lock = fopen(%s, "c"); if ($lock === false || !flock($lock, LOCK_EX)) { exit(1); }'
            . ' file_put_contents(%s, "1"); sleep(1); unlink(%s); flock($lock, LOCK_UN); fclose($lock);',
            var_export($directory . '/' . substr($hash, 0, 2) . '.lock', true),
            var_export($ready, true),
            var_export($file, true),
        );
        $process = proc_open([PHP_BINARY, '-r', $script], [], $pipes);
        self::assertIsResource($process);
        $deadline = time() + 5;
        while (!is_file($ready) && time() < $deadline) {
            usleep(20_000);
        }
        self::assertFileExists($ready);

        try {
            self::assertSame(0, $cache->prune());
            self::assertSame(0, proc_close($process));
        } finally {
            @unlink($ready);
            $cache->flush();
            @rmdir($directory);
        }
    }

    public function testReadOfADeletedExpiredEntryReturnsNull(): void
    {
        $directory = sys_get_temp_dir() . '/tgbotphp-expire-' . bin2hex(random_bytes(3));
        $cache = new FileCache($directory);
        $cache->put('expire-race', 'old', 0);
        $hash = hash('sha256', 'expire-race');
        $file = $directory . '/' . $hash . '.cache';
        $ready = $directory . '/expire-ready';
        @unlink($ready);

        $script = sprintf(
            '$lock = fopen(%s, "c"); if ($lock === false || !flock($lock, LOCK_EX)) { exit(1); }'
            . ' file_put_contents(%s, "1"); sleep(1); unlink(%s); flock($lock, LOCK_UN); fclose($lock);',
            var_export($directory . '/' . substr($hash, 0, 2) . '.lock', true),
            var_export($ready, true),
            var_export($file, true),
        );
        $process = proc_open([PHP_BINARY, '-r', $script], [], $pipes);
        self::assertIsResource($process);
        $deadline = time() + 5;
        while (!is_file($ready) && time() < $deadline) {
            usleep(20_000);
        }
        self::assertFileExists($ready);

        try {
            self::assertNull($cache->get('expire-race'));
            self::assertSame(0, proc_close($process));
        } finally {
            @unlink($ready);
            $cache->flush();
            @rmdir($directory);
        }
    }

    public function testUnlockOfAStripeThatIsNotHeldDoesNothing(): void
    {
        $cache = new FileCache(self::$directory);
        $unlock = new ReflectionMethod(FileCache::class, 'unlock');
        $unlock->invoke($cache, 'not-held');

        self::assertFalse($cache->has('not-held'));
    }

    public function testOpeningALockInAReadOnlyDirectoryIsReported(): void
    {
        $guard = PlatformGuard::current();
        $directory = sys_get_temp_dir() . '/tgbotphp-lockro-' . bin2hex(random_bytes(3));
        $cache = new FileCache($directory);

        self::assertTrue($guard->makeReadOnly($directory), $guard->describe());

        try {
            $cache->put('new-key', 'v');
            self::fail('Opened a lock file in a read-only directory');
        } catch (StorageException $e) {
            self::assertStringContainsString('Unable to open cache lock', $e->getMessage());
        } finally {
            self::assertTrue($guard->restoreWritable($directory));
            $cache->flush();
            rmdir($directory);
        }
    }

    public function testLockFailureIsReported(): void
    {
        $cache = new FileCache(self::$directory);
        RuntimeControls::$failFlock = true;

        try {
            $cache->put('no-lock', 'v');
            self::fail('Locked a stripe whose flock() failed');
        } catch (StorageException $e) {
            self::assertStringContainsString('Unable to lock cache stripe', $e->getMessage());
        } finally {
            RuntimeControls::reset();
        }
    }
}
