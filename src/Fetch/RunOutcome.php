<?php

declare(strict_types=1);

namespace App\Fetch;

/** How a fetch run ended. A run without an outcome is still going, or its process died. */
enum RunOutcome: string
{
    /** The first run of a place: there was no watermark to reach, so its newest listing becomes the watermark. */
    case Baseline = 'baseline';
    /**
     * Reached a listing older than the watermark: everything newer than the watermark was in this run. A detail
     * run: no new listing is left without a claim.
     */
    case CaughtUp = 'caught_up';
    /** Reached the last page of the site's list. It says nothing about a listing that was not in the run. */
    case Exhausted = 'exhausted';
    /**
     * The page limit ended the run first. The watermark was not reached, and it stays where it was. A detail run:
     * the request limit or the deadline ended the run first.
     */
    case Capped = 'capped';
    /** The site answered with a block or a captcha. */
    case Blocked = 'blocked';
    /**
     * No answer from the site, or the response could not be stored, read back or saved. A detail run also fails on
     * an answer that the parser does not know, and stops there.
     */
    case Failed = 'failed';

    /** Only these say that nothing between the old watermark and the newest listing of the run was left out. */
    public function movesWatermark(): bool
    {
        return \in_array($this, [self::Baseline, self::CaughtUp, self::Exhausted], true);
    }
}
