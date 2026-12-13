<?php

declare(strict_types=1);

namespace App\Source;

/** How a fetch run ended. A run without an outcome is still going, or its process died. */
enum RunOutcome: string
{
    /** Reached a listing older than the newest one of an earlier run. */
    case CaughtUp = 'caught_up';
    /** Reached the last page of the site's list: every listing the site has for the city was in this run. */
    case Exhausted = 'exhausted';
    /** Stopped at the page limit. Older listings may be unseen. */
    case Capped = 'capped';
    /** The site answered with a block or a captcha. */
    case Blocked = 'blocked';
    /** No answer: network, DNS, timeout. */
    case Failed = 'failed';
}
