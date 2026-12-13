<?php

declare(strict_types=1);

namespace App\Source;

use App\Doctrine\Managers;
use App\Entity\FetchResponse;
use App\Entity\FetchRun;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Keeps every response: the body as a gzip file under $dir, the rest as a FetchResponse row.
 * It never sees a request, so no request header and no token can end up in it.
 * The bodies hold names and phone numbers of advertisers. So the folder is for the owner of the process only,
 * it is never under public/, and purge() removes a body after $keepDays.
 */
final readonly class ResponseArchive
{
    public function __construct(
        private Managers $managers,
        private Filesystem $files,
        #[Autowire(param: 'app.archive.dir')]
        private string $dir,
        #[Autowire(param: 'app.archive.keep_days')]
        private int $keepDays,
    ) {
        if (str_contains($dir.'/', '/public/')) {
            throw new \InvalidArgumentException('The archive holds personal data and cannot be in a folder that the web server serves.');
        }
    }

    /**
     * The file first, then the row, so a row always has its body. A file without a row is harmless.
     * The name is the hash of the body: storing the same body twice on one day writes one file. A file that is
     * there but does not hold that body is written again.
     *
     * @return int the id of the response
     */
    public function store(int $runId, RawResponse $raw, \DateTimeImmutable $now): int
    {
        $run = $this->managers->current()->find(FetchRun::class, $runId) ?? throw new \LogicException("No run $runId.");
        // Set-Cookie is a session with the site (Index's `indexoglasi`, Njuškalo's `__uzm*`), not a fact about the response.
        $headers = array_filter($raw->headers, static fn (string $name): bool => 'set-cookie' !== strtolower($name), \ARRAY_FILTER_USE_KEY);
        $sha = hash('sha256', $raw->body);
        $path = $this->path(new FetchResponse($run, $raw->url, $raw->status, $headers, $sha, $now));
        if (null === $this->body($path, $sha)) {
            $this->files->mkdir(\dirname($path), 0700);
            $this->files->chmod([$this->dir, \dirname($path, 2), \dirname($path)], 0700);
            $this->files->dumpFile($path, (string) gzencode($raw->body)); // writes a temporary file and renames it
            $this->files->chmod($path, 0600);
        }

        return $this->managers->write(static function (EntityManagerInterface $em) use ($runId, $raw, $headers, $sha, $now): int {
            $em->persist($response = new FetchResponse($em->find(FetchRun::class, $runId) ?? throw new \LogicException("No run $runId."), $raw->url, $raw->status, $headers, $sha, $now));
            $em->flush();

            return $response->id ?? throw new \LogicException();
        });
    }

    /** @throws ArchiveUnreadable */
    public function read(FetchResponse $response): RawResponse
    {
        if (null !== $response->purgedAt) {
            throw new ArchiveUnreadable(\sprintf('The body of response %d was removed by retention.', $response->id));
        }
        $body = $this->body($this->path($response), $response->bodySha256)
            ?? throw new ArchiveUnreadable(\sprintf('The body of response %d is missing or damaged.', $response->id));

        return new RawResponse($response->url, $response->status, $response->headers, $body);
    }

    /**
     * Retention: removes the bodies of the days that ended more than $keepDays ago. Whole days, because the
     * responses of a day can share a file. The rows stay, marked: listings and prices refer to them for their order.
     *
     * @return int how many responses lost their body
     */
    public function purge(\DateTimeImmutable $now): int
    {
        $before = new \DateTimeImmutable('@'.$now->getTimestamp())->setTime(0, 0)->modify(\sprintf('-%d days', $this->keepDays));

        return $this->managers->write(function (EntityManagerInterface $em) use ($before, $now): int {
            $responses = $em->createQuery('SELECT r FROM '.FetchResponse::class.' r WHERE r.fetchedAt < :before AND r.purgedAt IS NULL')
                ->setParameter('before', $before)
                ->getResult();
            foreach ($responses as $response) {
                $this->files->remove($this->path($response));
                $response->purged($now);
            }

            return \count($responses);
        });
    }

    /** The body in a file, when the file is there and holds what its name says. */
    private function body(string $path, string $sha): ?string
    {
        $body = is_file($path) ? @gzdecode((string) file_get_contents($path)) : false;

        return false !== $body && hash('sha256', $body) === $sha ? $body : null;
    }

    private function path(FetchResponse $response): string
    {
        return \sprintf('%s/%s/%s/%s.gz', $this->dir, $response->run->place->source->value, $response->fetchedAt->format('Y-m-d'), $response->bodySha256);
    }
}
