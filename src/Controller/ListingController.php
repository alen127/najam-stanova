<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Location;
use App\Listing\ListingSort;
use App\Listing\SortDirection;
use App\Repository\ListingRepository;
use App\Repository\LocationRepository;
use App\Scraper\Source;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;

final class ListingController extends AbstractController
{
    private const int PER_PAGE = 100;

    /** @param int<1, max> $page */
    #[Route('/{city}', name: 'listings', requirements: ['city' => '[a-z]+(-[a-z]+)*'])]
    public function index(
        ListingRepository $repository,
        LocationRepository $locations,
        string $city = 'zagreb',
        #[MapQueryParameter] ListingSort $sort = ListingSort::FirstSeen,
        #[MapQueryParameter] ?SortDirection $dir = null,
        #[MapQueryParameter(options: ['min_range' => 1])] int $page = 1,
        #[MapQueryParameter('max_price', options: ['min_range' => 0], flags: \FILTER_NULL_ON_FAILURE)] ?int $maxPrice = null,
        #[MapQueryParameter(options: ['min_range' => 1], flags: \FILTER_NULL_ON_FAILURE)] ?int $rooms = null,
        #[MapQueryParameter] bool $private = false,
    ): Response {
        $dir ??= $sort->defaultDirection();
        $cities = $locations->findWatchedCities();
        $current = array_find($cities, static fn (Location $watched): bool => $watched->slug() === $city) ?? throw $this->createNotFoundException();

        return $this->render('listing/index.html.twig', [
            'cities' => $cities,
            'city' => $current,
            'listings' => $repository->findInCity($current->name, $sort, $dir, $page, self::PER_PAGE, $maxPrice, $rooms, $private),
            'sort' => $sort,
            'dir' => $dir,
            'maxPrice' => $maxPrice,
            'rooms' => $rooms,
            'private' => $private,
        ]);
    }

    #[Route('/oglas/{source}/{externalId}', name: 'listing')]
    public function show(ListingRepository $repository, Source $source, string $externalId): Response
    {
        $view = $repository->findView($source, $externalId) ?? throw $this->createNotFoundException();

        return $this->render('listing/show.html.twig', ['view' => $view]);
    }
}
