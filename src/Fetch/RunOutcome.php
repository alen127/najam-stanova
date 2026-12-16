<?php

declare(strict_types=1);

namespace App\Fetch;

/** A run without an outcome is still going, or its process died. */
enum RunOutcome: string
{
    /** The first run of a place: there was no watermark to reach, so its newest listing becomes the watermark. */
    case Baseline = 'baseline';
    /** Reached a listing older than the watermark: everything newer than the watermark was in this run. */
    case CaughtUp = 'caught_up';
    /** Reached the last page of the site's list. It says nothing about a listing that was not in the run. */
    case Exhausted = 'exhausted';
    /** The page limit ended the run first. The watermark was not reached, and it stays where it was. */
    case Capped = 'capped';
    /**
     * The page limit ended the run at the most pages that a run may read, before the watermark. No later run can
     * reach that watermark: the number of listings newer than it only grows. So the listings between the watermark
     * and the oldest listing of this run are left out, and the newest listing of this run becomes the watermark.
     */
    case GaveUp = 'gave_up';
    /** The site answered with a block or a captcha. */
    case Blocked = 'blocked';
    /** No answer from the site, or the response could not be stored, read back or saved. */
    case Failed = 'failed';

    /** The next run stops at the newest listing of a run with one of these outcomes. */
    public function movesWatermark(): bool
    {
        return \in_array($this, [self::Baseline, self::CaughtUp, self::Exhausted, self::GaveUp], true);
    }
}
