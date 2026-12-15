<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Location;
use App\Listing\ListingSort;
use App\Listing\SortDirection;
use App\Repository\ListingRepository;
use App\Repository\LocationRepository;
use App\Source\Source;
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
    ): Response {
        $dir ??= $sort->defaultDirection();
        $cities = $locations->findWatchedCities();
        $current = array_find($cities, static fn (Location $watched): bool => $watched->slug() === $city) ?? throw $this->createNotFoundException();
        [$listings, $total] = $repository->findInCity($current->name, $sort, $dir, $page, self::PER_PAGE);

        return $this->render('listing/index.html.twig', [
            'cities' => $cities,
            'city' => $current,
            'listings' => $listings,
            'total' => $total,
            'sort' => $sort,
            'dir' => $dir,
            'page' => $page,
            'pages' => max(1, (int) ceil($total / self::PER_PAGE)),
        ]);
    }

    #[Route('/oglas/{source}/{externalId}', name: 'listing')]
    public function show(ListingRepository $repository, Source $source, string $externalId): Response
    {
        $view = $repository->findView($source, $externalId) ?? throw $this->createNotFoundException();

        return $this->render('listing/show.html.twig', ['view' => $view]);
    }
}
