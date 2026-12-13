<?php

declare(strict_types=1);

use App\Doctrine\Managers;
use App\Entity\FetchResponse;
use App\Entity\FetchRun;
use App\Entity\SourcePlace;
use App\Source\ApplyResponse;
use App\Source\FetchHistory;
use App\Source\FetchList;
use App\Source\FetchMode;
use App\Source\ListingStore;
use App\Source\ParsedPage;
use App\Source\RawResponse;
use App\Source\ResponseArchive;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Filesystem\Filesystem;

/** The services of the fetch, wired as the app would wire them, with entities in and out for the scripts here. */
final readonly class Pipeline
{
    public ResponseArchive $archive;
    public FetchHistory $history;
    public FetchList $list;
    private ApplyResponse $apply;

    /** @param array<string, Site> $sites */
    public function __construct(public Managers $managers, Filesystem $files, string $bodies, array $sites)
    {
        $this->archive = new ResponseArchive($managers, $files, $bodies);
        $this->history = new FetchHistory($managers);
        $this->apply = new ApplyResponse($managers, $this->archive, new ListingStore(), $sites);
        $this->list = new FetchList($managers, $this->archive, $this->apply, $this->history, $sites);
    }

    public function em(): EntityManagerInterface
    {
        return $this->managers->current();
    }

    /** A run made by hand, for a response that a test stores itself. */
    public function run(SourcePlace $place, DateTimeImmutable $at): FetchRun
    {
        $this->em()->persist($run = new FetchRun($place, FetchMode::Newest, 1, $at));
        $this->em()->flush();

        return $run;
    }

    public function store(FetchRun $run, RawResponse $raw, DateTimeImmutable $now): FetchResponse
    {
        return $this->em()->find(FetchResponse::class, $this->archive->store($run->id ?? throw new LogicException(), $raw, $now)) ?? throw new LogicException();
    }

    public function apply(FetchResponse $response, DateTimeImmutable $now): ?ParsedPage
    {
        return ($this->apply)($response->id ?? throw new LogicException(), $now);
    }
}
