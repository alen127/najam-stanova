<?php

declare(strict_types=1);

namespace App\Source;

use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\RateLimiter\Exception\MaxWaitDurationExceededException;
use Symfony\Component\RateLimiter\LimiterInterface;

final class Deadline
{
    /**
     * Waits for the limiter, then gives the options that end the request by $deadline.
     *
     * @return array{max_duration?: float}
     *
     * @throws DeadlineReachedException before the wait or after it, when the request and its timeout do not fit
     */
    public static function waitForLimiter(LimiterInterface $limiter, ClockInterface $clock, ?\DateTimeImmutable $deadline, int $timeout): array
    {
        if (null === $deadline) {
            $limiter->reserve()->wait();

            return [];
        }
        try {
            $limiter->reserve(maxTime: self::secondsLeft($clock, $deadline) - $timeout)->wait();
        } catch (MaxWaitDurationExceededException $e) {
            throw new DeadlineReachedException('The limiter would wait past the deadline.', previous: $e);
        }
        $left = self::secondsLeft($clock, $deadline);
        if ($left < $timeout) {
            throw new DeadlineReachedException(sprintf('%.0f s left, a request needs %d.', $left, $timeout));
        }

        return ['max_duration' => $left];
    }

    private static function secondsLeft(ClockInterface $clock, \DateTimeImmutable $deadline): float
    {
        return (float) $deadline->format('U.u') - (float) $clock->now()->format('U.u');
    }
}
