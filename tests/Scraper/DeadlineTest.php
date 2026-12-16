<?php

declare(strict_types=1);

namespace App\Tests\Scraper;

use App\Scraper\Deadline;
use App\Scraper\Exception\DeadlineReachedException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\RateLimiter\Exception\MaxWaitDurationExceededException;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\Policy\NoLimiter;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class DeadlineTest extends TestCase
{
    private function limiter(MockClock $clock): LimiterInterface
    {
        $limiter = $this->createStub(LimiterInterface::class);
        $limiter->method('reserve')->willReturnCallback(static function (int $tokens = 1, ?float $maxTime = null) use ($clock) {
            if (null !== $maxTime && 29 > $maxTime) {
                throw new MaxWaitDurationExceededException('wait', new RateLimit(0, $clock->now(), false, 1));
            }
            $clock->sleep(29);

            return new NoLimiter()->reserve();
        });

        return $limiter;
    }

    public function testWithoutADeadlineItWaitsAndGivesNoOption(): void
    {
        $clock = new MockClock('2026-12-13 12:00:00 UTC');

        self::assertSame([], Deadline::waitForLimiter($this->limiter($clock), $clock, null, 30));
        self::assertEquals(new \DateTimeImmutable('2026-12-13 12:00:29 UTC'), $clock->now());
    }

    public function testTheRequestGetsTheTimeThatIsLeft(): void
    {
        $clock = new MockClock('2026-12-13 12:00:00 UTC');

        $options = Deadline::waitForLimiter($this->limiter($clock), $clock, $clock->now()->modify('+100 seconds'), 30);

        self::assertEqualsWithDelta(71.0, $options['max_duration'] ?? null, 0.001);
    }

    public function testAWaitPastTheDeadlineIsRefusedWithoutWaiting(): void
    {
        $clock = new MockClock('2026-12-13 12:00:00 UTC');

        try {
            Deadline::waitForLimiter($this->limiter($clock), $clock, $clock->now()->modify('+50 seconds'), 30);
            self::fail('The wait does not fit.');
        } catch (DeadlineReachedException) {
        }
        self::assertEquals(new \DateTimeImmutable('2026-12-13 12:00:00 UTC'), $clock->now());
    }

    public function testTooLittleTimeAfterAFreeTokenIsRefused(): void
    {
        $clock = new MockClock('2026-12-13 12:00:00 UTC');
        $free = $this->createStub(LimiterInterface::class);
        $free->method('reserve')->willReturn(new NoLimiter()->reserve());

        $this->expectException(DeadlineReachedException::class);
        Deadline::waitForLimiter($free, $clock, $clock->now()->modify('+10 seconds'), 30);
    }

    public function testTooLittleTimeLeftKeepsTheToken(): void
    {
        $clock = new MockClock('2026-12-13 12:00:00 UTC');
        $limiter = new RateLimiterFactory(['id' => 'site', 'policy' => 'token_bucket', 'limit' => 1, 'rate' => ['interval' => '1 hour']], new InMemoryStorage())->create();

        try {
            Deadline::waitForLimiter($limiter, $clock, $clock->now()->modify('+10 seconds'), 30);
            self::fail('The request does not fit.');
        } catch (DeadlineReachedException) {
        }

        self::assertTrue($limiter->consume()->isAccepted(), 'The next request gets the token at once.');
    }
}
