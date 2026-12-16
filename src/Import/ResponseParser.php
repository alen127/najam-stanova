<?php

declare(strict_types=1);

namespace App\Import;

use App\Archive\ResponseArchive;
use App\Archive\UnreadableBodyException;
use App\Entity\FetchResponse;
use App\Scraper\DetailAdapterInterface;
use App\Scraper\Exception\SourceBlockedException;
use App\Scraper\ParsedPage;
use App\Scraper\Source;
use App\Scraper\SourceAdapterInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Contracts\Service\ServiceProviderInterface;

/** Parsing a response twice is the same as parsing it once. */
final readonly class ResponseParser
{
    public function __construct(
        private EntityManagerInterface $em,
        private ResponseArchive $archive,
        private ListingStore $store,
        /** @var ServiceProviderInterface<SourceAdapterInterface> by the value of their Source */
        #[AutowireLocator(SourceAdapterInterface::class)]
        private ServiceProviderInterface $adapters,
    ) {
    }

    /**
     * @throws SourceBlockedException  after recording it on the response
     * @throws UnreadableBodyException when the body cannot be read: the response stays unparsed, and no parser is blamed
     */
    public function parse(FetchResponse $response, \DateTimeImmutable $now): ParsedPage|ParseFailure
    {
        $place = $response->run->place;
        $adapter = $this->adapters->get($place->source->value);
        $raw = $this->archive->read($response);
        $detailOf = $response->detailOf;
        if (null !== $detailOf && !$adapter instanceof DetailAdapterInterface) {
            throw new \LogicException(\sprintf('Response %d is a detail, and %s gives no details.', $response->id, $place->source->value));
        }
        try {
            if (null === $detailOf) {
                $page = $adapter->parse($raw, $place);
            } else {
                $detail = $adapter->parseDetail($raw, $detailOf);
                $page = new ParsedPage([], false, details: null === $detail ? [] : [$detail]);
            }
        } catch (\Throwable $e) {
            $failed = new ParseFailure($e::class.': '.$e->getMessage());
            $response->markParsed($now, $failed->error);
            $this->em->flush();

            if ($e instanceof SourceBlockedException) {
                throw $e;
            }

            return $failed;
        }

        $skipped = [...$page->skipped, ...$this->store->save($response, $page)];
        $response->markParsed($now, [] === $skipped ? null : implode("\n", $skipped));
        $this->em->flush();

        return new ParsedPage($page->listings, $page->isLastPage, $skipped, $page->details);
    }
}
