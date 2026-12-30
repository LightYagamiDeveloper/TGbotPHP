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

final class CachePart2Test extends TestCase
{
    private static string $directory;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::$directory = sys_get_temp_dir() . '/tgbotphp-test-cache-' . bin2hex(random_bytes(4));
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

    /**
     * @return array<string, array{0: callable(): CacheInterface}>
     */
    public static function caches(): array
    {
        return [
            'array' => [static fn(): CacheInterface => new ArrayCache()],
            'file' => [static function (): CacheInterface {
                $cache = new FileCache(self::$directory);
                $cache->flush();
                return $cache;
            }],
        ];
    }

    public function testSessionIdentityIsReserved(): void
    {
        $sessions = new SessionManager(new ArrayCache());
        $id = $sessions->startSession(7);

        $this->expectException(\InvalidArgumentException::class);
        $sessions->setSessionData($id, 'user_id', 8);
    }
}
