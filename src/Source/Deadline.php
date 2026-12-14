<?php

declare(strict_types=1);

namespace App\Source;

use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\RateLimiter\Exception\MaxWaitDurationExceededException;
use Symfony\Component\RateLimiter\LimiterInterface;

/** The one place that bounds a request by a deadline: the limiter's wait and the request's duration. */
final class Deadline
{
    /**
     * Waits for the limiter, then gives the options that end the request by $deadline.
     *
     * @return array{max_duration?: float}
     *
     * @throws DeadlineReached before the wait or after it, when the request and its timeout do not fit
     */
    // @phpstan-ignore shipmonk.deadMethod (the detail adapters call it, units U5 and U6 of docs/plans/detail-plan.md)
    public static function wait(LimiterInterface $limiter, ClockInterface $clock, ?\DateTimeImmutable $deadline, int $timeout): array
    {
        if (null === $deadline) {
            $limiter->reserve()->wait();

            return [];
        }
        try {
            $limiter->reserve(maxTime: self::left($clock, $deadline) - $timeout)->wait();
        } catch (MaxWaitDurationExceededException $e) {
            throw new DeadlineReached('The limiter would wait past the deadline.', previous: $e);
        }
        $left = self::left($clock, $deadline);
        if ($left < $timeout) {
            throw new DeadlineReached(sprintf('%.0f s left, a request needs %d.', $left, $timeout));
        }

        return ['max_duration' => $left];
    }

    private static function left(ClockInterface $clock, \DateTimeImmutable $deadline): float
    {
        return (float) $deadline->format('U.u') - (float) $clock->now()->format('U.u');
    }
}
