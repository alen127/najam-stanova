<?php

declare(strict_types=1);

use App\Entity\SourcePlace;
use App\Source\ParsedPage;
use App\Source\RawResponse;
use App\Source\Source;
use App\Source\SourceAdapter;

/** A site for the test: serves the pages it is given for a place, and its parser can be broken or blocked. */
final class Site implements SourceAdapter
{
    /** @var array<string, list<string>> the bodies of page 1, 2, ... by the name of the searched place */
    public array $pages = [];
    public ?Throwable $broken = null;

    public function __construct(private readonly SourceAdapter $adapter)
    {
    }

    public function source(): Source
    {
        return $this->adapter->source();
    }

    public function fetchPage(SourcePlace $place, int $page): RawResponse
    {
        return new RawResponse('https://example.invalid/?page='.$page, 200, ['content-type' => ['x'], 'Set-Cookie' => ['session=secret']], $this->pages[$place->name][$page - 1]);
    }

    public function parse(RawResponse $response, SourcePlace $place): ParsedPage
    {
        return null === $this->broken ? $this->adapter->parse($response, $place) : throw $this->broken;
    }
}
