<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\SourcePlace;
use App\Source\Source;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<SourcePlace> */
final class SourcePlaceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SourcePlace::class);
    }

    /** The watched place of a site for a city, by the city's name in any case. */
    public function findWatched(Source $source, string $city): ?SourcePlace
    {
        foreach ($this->findBy(['source' => $source, 'watched' => true]) as $place) {
            if (mb_strtolower($place->location->name) === mb_strtolower($city)) {
                return $place;
            }
        }

        return null;
    }
}
