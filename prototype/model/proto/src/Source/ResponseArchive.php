<?php

declare(strict_types=1);

namespace App\Source;

use App\Entity\FetchResponse;
use App\Entity\FetchRun;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Keeps every response: the body as a gzip file under $dir, the rest as a FetchResponse row.
 * It never sees a request, so no request header and no token can end up in it.
 */
final readonly class ResponseArchive
{
    public function __construct(
        private EntityManagerInterface $em,
        private Filesystem $files,
        private string $dir,
    ) {
    }

    /**
     * The file first, then the row, so a row always has its body. A file without a row is harmless.
     * The name is the hash of the body: storing the same body twice on one day writes one file.
     */
    public function store(FetchRun $run, RawResponse $raw, \DateTimeImmutable $now): FetchResponse
    {
        // Set-Cookie is a session with the site (Index's `indexoglasi`, Njuškalo's `__uzm*`), not a fact about the response.
        $headers = array_filter($raw->headers, static fn (string $name): bool => 'set-cookie' !== strtolower($name), \ARRAY_FILTER_USE_KEY);
        $response = new FetchResponse($run, $raw->url, $raw->status, $headers, hash('sha256', $raw->body), $now);
        if (!is_file($path = $this->path($response))) {
            $this->files->dumpFile($path, (string) gzencode($raw->body)); // writes a temporary file and renames it
        }
        $this->em->persist($response);
        $this->em->flush();

        return $response;
    }

    public function read(FetchResponse $response): RawResponse
    {
        $body = gzdecode($this->files->readFile($this->path($response)));
        if (false === $body || hash('sha256', $body) !== $response->bodySha256) {
            throw new \RuntimeException(\sprintf('The body of response %d is damaged.', $response->id));
        }

        return new RawResponse($response->url, $response->status, $response->headers, $body);
    }

    private function path(FetchResponse $response): string
    {
        return \sprintf('%s/%s/%s/%s.gz', $this->dir, $response->run->place->source->value, $response->fetchedAt->format('Y-m-d'), $response->bodySha256);
    }
}
