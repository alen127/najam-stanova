<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\ListingRepository;
use App\Repository\ListingSort;
use App\Repository\SortDirection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;

final class ListingController extends AbstractController
{
    private const int PER_PAGE = 100;

    /** @param int<1, max> $page */
    #[Route('/', name: 'listings')]
    public function index(
        ListingRepository $repository,
        #[MapQueryParameter] ListingSort $sort = ListingSort::FirstSeen,
        #[MapQueryParameter] ?SortDirection $dir = null,
        #[MapQueryParameter(options: ['min_range' => 1])] int $page = 1,
    ): Response {
        $dir ??= $sort->defaultDirection();
        [$listings, $total] = $repository->findInCity('Zagreb', $sort, $dir, $page, self::PER_PAGE);

        return $this->render('listing/index.html.twig', [
            'listings' => $listings,
            'total' => $total,
            'sort' => $sort,
            'dir' => $dir,
            'page' => $page,
            'pages' => max(1, (int) ceil($total / self::PER_PAGE)),
        ]);
    }
}
