<?php

declare(strict_types=1);

namespace TGbotPHP\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Process\Process;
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

final class FileCacheLockingPart2Test extends TestCase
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
