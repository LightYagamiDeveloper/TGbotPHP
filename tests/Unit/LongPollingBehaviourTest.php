<?php

declare(strict_types=1);

namespace TGbotPHP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use stdClass;
use TGbotPHP\Core\Config;
use TGbotPHP\Core\RetryPolicy;
use TGbotPHP\Exceptions\ApiException;
use TGbotPHP\Exceptions\NetworkException;
use TGbotPHP\Framework\Bot;
use TGbotPHP\Framework\Runner\LongPolling;
use TGbotPHP\Support\Value;
use TGbotPHP\Testing\FakeTransport;
use TGbotPHP\Tests\Support\HandlerFailure;
use TGbotPHP\Tests\Support\NullLogTrait;
use TGbotPHP\Tests\Support\Updates;

/**
 */
final class LongPollingBehaviourTest extends TestCase
{
    use NullLogTrait;

    private FakeTransport $transport;
    private Bot $bot;
    private LongPolling $polling;

    /** @var list<int> Seconds the runner waited */
    private array $waits = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->bot = new Bot(new Config(Updates::TOKEN, retry: RetryPolicy::none()), $this->transport);
        $this->polling = new LongPolling($this->bot, function (int $seconds): void {
            $this->waits[] = $seconds;
        });
    }

    #[\Override]
    protected function tearDown(): void
    {
        ini_restore('error_log');
        self::cleanNullLog();
    }

    public function testSendsTimeoutLimitAndAllowedUpdates(): void
    {
        $this->transport->queueResult([]);

        $this->polling->run(timeout: 25, allowedUpdates: ['message'], limit: 10, maxIterations: 1);

        $request = $this->transport->requests()[0];
        self::assertSame('getUpdates', $request['method']);
        self::assertSame(['limit' => '10', 'timeout' => '25', 'allowed_updates' => '["message"]'], $request['fields']);
        self::assertSame(35, $request['timeout']);
    }

    public function testConfirmsProcessedUpdatesWithoutWaiting(): void
    {
        $this->transport->queueResult([Updates::message('a'), ['update_id' => 900] + Updates::message('b')]);

        $this->polling->run(timeout: 25, maxIterations: 1);

        self::assertSame(['getUpdates', 'getUpdates'], $this->transport->methods());
        // Stopping must not hold the process for another long poll
        self::assertSame(
            ['offset' => '901', 'limit' => '1', 'timeout' => '0'],
            $this->transport->lastRequest()['fields'],
        );
    }

    public function testNothingToConfirmWithoutUpdates(): void
    {
        $this->transport->queueResult([]);

        $this->polling->run(timeout: 0, maxIterations: 1);

        self::assertSame(['getUpdates'], $this->transport->methods());
    }

    public function testWaitsAtLeastOneSecondOnTooManyRequests(): void
    {
        $this->transport->queueError(429, 'Too Many Requests', ['retry_after' => 0])->queueResult([]);

        $this->polling->run(timeout: 0, maxIterations: 2);

        self::assertSame([1], $this->waits);
    }

    public function testInvalidUpdateIdsAreSkipped(): void
    {
        $this->transport->queueResult([
            ['update_id' => -1] + Updates::message('negative'),
            ['update_id' => PHP_INT_MAX] + Updates::message('max'),
        ]);
        $seen = 0;
        $this->bot->onUpdate('message', function () use (&$seen): void {
            $seen++;
        });

        $this->polling->run(timeout: 0, maxIterations: 1);

        self::assertSame(0, $seen);
    }

    public function testStartListenerFailuresStopThePolling(): void
    {
        $this->bot->on('polling.started', static function (): never {
            throw new \RuntimeException('start');
        });

        $this->expectExceptionMessage('start');
        $this->polling->run(timeout: 0, maxIterations: 1);
    }
}
