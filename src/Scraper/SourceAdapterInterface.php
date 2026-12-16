<?php

declare(strict_types=1);

namespace App\Scraper;

use App\Entity\SourcePlace;
use App\Scraper\Exception\SourceBlockedException;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/** An adapter is #[AsTaggedItem] with the value of its Source. */
#[AutoconfigureTag]
interface SourceAdapterInterface
{
    /**
     * I/O only. One page of the site's list for a place, newest first, as it came: any status, not parsed.
     * Pages start at 1. Throws only when there is no response at all.
     */
    public function fetchPage(SourcePlace $place, int $page): RawResponse;

    /**
     * Pure: no I/O, no clock, no database. The same response always gives the same page, today or in a year.
     * $place is the place that was searched: the page names the places of its listings below it.
     *
     * @throws SourceBlockedException when the response is a block or a captcha
     * @throws \Throwable             when the response cannot be read at all
     */
    public function parse(RawResponse $response, SourcePlace $place): ParsedPage;
}
