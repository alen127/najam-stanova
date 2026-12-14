<?php

declare(strict_types=1);

namespace App\Source;

/** A second interface of a SourceAdapter whose site gives the detail of a listing on a request of its own. */
interface DetailAdapter
{
    /**
     * I/O only. The detail of one listing as it came: any status, not parsed. Paces each request with the
     * limiter of the site, as fetchPage() does. Follows the site's own redirect once and gives the first answer
     * in RawResponse::$redirectedFrom.
     *
     * @param string $url Listing::$url
     *
     * @throws DeadlineReached           before a request, the token's included, that cannot end by $deadline
     * @throws \UnexpectedValueException when the followed request redirects again, as fetchPage() does
     * @throws \Throwable                when there is no response at all
     */
    // @phpstan-ignore shipmonk.deadMethod (DetailFetcher calls it, unit U4 of docs/plans/detail-plan.md)
    public function fetchDetail(string $externalId, string $url, \DateTimeImmutable $deadline): RawResponse;

    /**
     * Pure: no I/O, no clock, no database. A recognized "gone" answer is a DetailData with $gone.
     *
     * @return ?DetailData null when the response is the site's redirect to another address
     *
     * @throws SourceBlocked when the response is a block or a captcha
     * @throws \Throwable    when the response cannot be read, is an answer that the parser does not know, or is
     *                       the detail of another listing
     */
    // @phpstan-ignore shipmonk.deadMethod (ResponseParser calls it, unit U4 of docs/plans/detail-plan.md)
    public function parseDetail(RawResponse $response, string $externalId): ?DetailData;
}
