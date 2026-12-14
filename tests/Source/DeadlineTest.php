<?php

declare(strict_types=1);

namespace App\Tests\Source;

use App\Source\Deadline;
use App\Source\DeadlineReached;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\RateLimiter\Exception\MaxWaitDurationExceededException;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\Policy\NoLimiter;
use Symfony\Component\RateLimiter\RateLimit;

final class DeadlineTest extends TestCase
{
    /** A limiter that makes every request wait 29 s, and refuses a longer wait than maxTime as TokenBucketLimiter does. */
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

        self::assertSame([], Deadline::wait($this->limiter($clock), $clock, null, 30));
        self::assertEquals(new \DateTimeImmutable('2026-12-13 12:00:29 UTC'), $clock->now());
    }

    public function testTheRequestGetsTheTimeThatIsLeft(): void
    {
        $clock = new MockClock('2026-12-13 12:00:00 UTC');

        $options = Deadline::wait($this->limiter($clock), $clock, $clock->now()->modify('+100 seconds'), 30);

        self::assertEqualsWithDelta(71.0, $options['max_duration'] ?? null, 0.001);
    }

    public function testAWaitPastTheDeadlineIsRefusedWithoutWaiting(): void
    {
        $clock = new MockClock('2026-12-13 12:00:00 UTC');

        try {
            Deadline::wait($this->limiter($clock), $clock, $clock->now()->modify('+50 seconds'), 30);
            self::fail('The wait does not fit.');
        } catch (DeadlineReached) {
        }
        self::assertEquals(new \DateTimeImmutable('2026-12-13 12:00:00 UTC'), $clock->now());
    }

    public function testTooLittleTimeAfterAFreeTokenIsRefused(): void
    {
        $clock = new MockClock('2026-12-13 12:00:00 UTC');
        $free = $this->createStub(LimiterInterface::class);
        $free->method('reserve')->willReturn(new NoLimiter()->reserve());

        $this->expectException(DeadlineReached::class);
        Deadline::wait($free, $clock, $clock->now()->modify('+10 seconds'), 30);
    }
}
