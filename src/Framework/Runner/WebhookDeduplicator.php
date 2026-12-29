<?php

declare(strict_types=1);

namespace TGbotPHP\Framework\Runner;

use TGbotPHP\Cache\CacheInterface;

/**
 * Remembers webhook update ids so a Telegram redelivery is not applied twice.
 */
final readonly class WebhookDeduplicator
{
    public function __construct(private ?CacheInterface $cache)
    {
        // Dependency promoted to property.
    }

    /** True when the update id was already claimed by an earlier delivery. */
    public function isDuplicate(?int $updateId): bool
    {
        return $this->cache !== null && $updateId !== null && !$this->claim($updateId);
    }

    /** Forget the update id so Telegram's retry is processed. */
    public function release(?int $updateId): void
    {
        if ($this->cache !== null && $updateId !== null) {
            $this->cache->forget(self::key($updateId));
        }
    }

    /**
     * Remember the update id atomically. A concurrent delivery sees the claim and skips the handlers.
     */
    private function claim(int $updateId): bool
    {
        $claimed = false;

        $this->cache?->update(self::key($updateId), static function (mixed $existing) use (&$claimed): array {
            if ($existing !== null) {
                return is_array($existing) ? $existing : ['seen' => true];
            }

            $claimed = true;

            return ['seen' => true];
        }, 86400);

        return $claimed;
    }

    private static function key(int $updateId): string
    {
        return 'webhook-update:' . $updateId;
    }
}
