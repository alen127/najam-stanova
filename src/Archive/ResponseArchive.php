<?php

declare(strict_types=1);

namespace App\Archive;

use App\Entity\FetchResponse;
use App\Entity\FetchRun;
use App\Repository\FetchResponseRepository;
use App\Scraper\RawResponse;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The bodies hold names and phone numbers of advertisers. So the folder is for the owner of the process only,
 * it is never under public/, and purge() removes a body after $keepDays.
 */
final readonly class ResponseArchive
{
    public function __construct(
        private EntityManagerInterface $em,
        private FetchResponseRepository $responses,
        private Filesystem $filesystem,
        #[Autowire(param: 'app.archive.dir')]
        private string $dir,
        #[Autowire(param: 'app.archive.keep_days')]
        private int $keepDays,
    ) {
        if (str_contains($dir.'/', '/public/')) {
            throw new \InvalidArgumentException('The archive holds personal data and cannot be in a folder that the web server serves.');
        }
    }

    /** The file first, then the row, so a row always has its body. A file without a row is harmless. */
    public function store(FetchRun $run, RawResponse $raw, \DateTimeImmutable $now, ?string $detailOf = null): FetchResponse
    {
        // Set-Cookie is a session with the site (Index's `indexoglasi`, Njuškalo's `__uzm*`), not a fact about the response.
        $headers = array_filter($raw->headers, static fn (string $name): bool => 'set-cookie' !== strtolower($name), \ARRAY_FILTER_USE_KEY);
        $sha = hash('sha256', $raw->body);
        $response = new FetchResponse($run, $raw->url, $raw->status, $headers, $sha, $now, $detailOf);
        $path = $this->bodyPath($response);
        if (null === $this->verifiedBody($path, $sha)) {
            $this->filesystem->mkdir(\dirname($path), 0700);
            $this->filesystem->chmod([$this->dir, \dirname($path, 2), \dirname($path)], 0700);
            $this->filesystem->dumpFile($path, (string) gzencode($raw->body));
            $this->filesystem->chmod($path, 0600);
        }

        $this->em->persist($response);
        $this->em->flush();

        return $response;
    }

    /** @throws UnreadableBodyException */
    public function read(FetchResponse $response): RawResponse
    {
        if (null !== $response->purgedAt) {
            throw new UnreadableBodyException(\sprintf('The body of response %d was removed by retention.', $response->id));
        }
        $body = $this->verifiedBody($this->bodyPath($response), $response->bodySha256)
            ?? throw new UnreadableBodyException(\sprintf('The body of response %d is missing or damaged.', $response->id));

        return new RawResponse($response->url, $response->status, $response->headers, $body);
    }

    /**
     * Whole days, because the responses of a day can share a file. The rows stay: listings and prices refer to
     * them for their order.
     *
     * @return int how many responses lost their body
     */
    public function purge(\DateTimeImmutable $now): int
    {
        $before = new \DateTimeImmutable('@'.$now->getTimestamp())->setTime(0, 0)->modify(\sprintf('-%d days', $this->keepDays));

        $responses = $this->responses->findWithBodyFetchedBefore($before);
        foreach ($responses as $response) {
            $this->filesystem->remove($this->bodyPath($response));
            $response->markPurged($now);
        }
        $this->em->flush();

        return \count($responses);
    }

    private function verifiedBody(string $path, string $sha): ?string
    {
        $body = is_file($path) ? @gzdecode((string) file_get_contents($path)) : false;

        return false !== $body && hash('sha256', $body) === $sha ? $body : null;
    }

    private function bodyPath(FetchResponse $response): string
    {
        return \sprintf('%s/%s/%s/%s.gz', $this->dir, $response->run->place->source->value, $response->fetchedAt->format('Y-m-d'), $response->bodySha256);
    }
}
