<?php

declare(strict_types=1);

namespace App\Fetch;

use App\Archive\ArchiveUnreadable;
use App\Archive\ResponseArchive;
use App\Entity\FetchResponse;
use App\Source\ParsedPage;
use App\Source\ParserFailed;
use App\Source\Source;
use App\Source\SourceAdapter;
use App\Source\SourceBlocked;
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
        /** @var ServiceProviderInterface<SourceAdapter> by the value of their Source */
        #[AutowireLocator(SourceAdapter::class)]
        private ServiceProviderInterface $adapters,
    ) {
    }

    /**
     * @throws SourceBlocked     after recording it on the response
     * @throws ArchiveUnreadable when the body cannot be read: the response stays unparsed, and no parser is blamed
     */
    public function parse(FetchResponse $response, \DateTimeImmutable $now): ParsedPage|ParserFailed
    {
        $place = $response->run->place;
        $adapter = $this->adapters->get($place->source->value);
        $raw = $this->archive->read($response);
        try {
            $page = $adapter->parse($raw, $place);
        } catch (\Throwable $e) {
            $failed = new ParserFailed($e::class.': '.$e->getMessage());
            $response->parsed($now, $failed->error);
            $this->em->flush();

            if ($e instanceof SourceBlocked) {
                throw $e;
            }

            return $failed;
        }

        $skipped = [...$page->skipped, ...$this->store->save($response, $page)];
        $response->parsed($now, [] === $skipped ? null : implode("\n", $skipped));
        $this->em->flush();

        return new ParsedPage($page->items, $page->last, $skipped, $page->details);
    }
}
