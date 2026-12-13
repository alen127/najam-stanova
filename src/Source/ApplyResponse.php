<?php

declare(strict_types=1);

namespace App\Source;

use App\Doctrine\Managers;
use App\Entity\FetchResponse;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Parses one archived response and brings the listings up to date with it. The fetch calls this right after
 * storing a response. The reparse command calls it for the stored responses, in the order they were fetched.
 * Applying a response twice is the same as applying it once.
 */
final readonly class ApplyResponse
{
    /** @var array<string, SourceAdapter> by the value of their Source */
    private array $adapters;

    /** @param iterable<SourceAdapter> $adapters */
    public function __construct(
        private Managers $managers,
        private ResponseArchive $archive,
        private ListingStore $store,
        #[AutowireIterator(SourceAdapter::class)]
        iterable $adapters,
    ) {
        $bySource = [];
        foreach ($adapters as $adapter) {
            $bySource[$adapter->source()->value] = $adapter;
        }
        $this->adapters = $bySource;
    }

    /**
     * @return ?ParsedPage null when the parser could not read the response; the error is then on the response
     *
     * @throws SourceBlocked     after recording it on the response
     * @throws ArchiveUnreadable when the body cannot be read: the response stays unparsed, and no parser is blamed
     */
    public function __invoke(int $responseId, \DateTimeImmutable $now): ?ParsedPage
    {
        $response = $this->managers->current()->find(FetchResponse::class, $responseId) ?? throw new \LogicException("No response $responseId.");
        $place = $response->run->place;
        $adapter = $this->adapters[$place->source->value] ?? throw new \LogicException("No adapter for {$place->source->value}.");
        $raw = $this->archive->read($response);
        try {
            $page = $adapter->parse($raw, $place);
        } catch (\Throwable $e) {
            $this->managers->write(static fn (EntityManagerInterface $em) => $em->find(FetchResponse::class, $responseId)?->parsed($now, $e::class.': '.$e->getMessage()));

            return $e instanceof SourceBlocked ? throw $e : null;
        }

        // One transaction: the listings never hold half a response, and a response marked as parsed is in them.
        $this->managers->write(function (EntityManagerInterface $em) use ($responseId, $page, $now): void {
            $response = $em->find(FetchResponse::class, $responseId) ?? throw new \LogicException("No response $responseId.");
            $this->store->save($em, $response, $page->items);
            $response->parsed($now, [] === $page->skipped ? null : implode("\n", $page->skipped));
        });

        return $page;
    }
}
