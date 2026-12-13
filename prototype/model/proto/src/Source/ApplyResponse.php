<?php

declare(strict_types=1);

namespace App\Source;

use App\Entity\FetchResponse;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Parses one archived response and brings the listings up to date with it. The fetch calls this right after
 * storing a response. The reparse command calls it for any stored response, in the order they were fetched.
 */
final readonly class ApplyResponse
{
    /** @param array<string, SourceAdapter> $adapters by the value of their Source */
    public function __construct(
        private EntityManagerInterface $em,
        private ResponseArchive $archive,
        private ListingStore $store,
        private array $adapters,
    ) {
    }

    /**
     * @return ?ParsedPage null when the parser could not read the response; the error is then on the response
     *
     * @throws SourceBlocked after recording it on the response
     */
    public function __invoke(FetchResponse $response, \DateTimeImmutable $now): ?ParsedPage
    {
        $place = $response->run->place;
        try {
            $page = $this->adapters[$place->source->value]->parse($this->archive->read($response), $place);
        } catch (\Throwable $e) {
            $response->parsed($now, $e::class.': '.$e->getMessage());
            $this->em->flush();

            return $e instanceof SourceBlocked ? throw $e : null;
        }

        // One transaction: the listings never hold half a response, and a response marked as parsed is in them.
        $this->em->wrapInTransaction(function () use ($response, $place, $page, $now): void {
            $this->store->save($place, $page->items, $response->fetchedAt);
            $response->parsed($now, [] === $page->skipped ? null : implode("\n", $page->skipped));
        });

        return $page;
    }
}
