<?php

declare(strict_types=1);

namespace App\Later\Entity;

use App\Entity\Location;
use App\Entity\LocationKind;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The map: the outline of a county, a city or a district, as GeoJSON. A neighbourhood has no outline in the
 * official data or in OpenStreetMap, only a point, so it has no row here. A table of its own keeps the large
 * text out of every query that reads a location.
 */
#[ORM\Entity]
class LocationBoundary
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    public function __construct(
        #[ORM\OneToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'location_boundary_location')]
        public private(set) Location $location,
        #[ORM\Column(type: Types::TEXT)]
        public private(set) string $geojson,
    ) {
        if (LocationKind::Neighbourhood === $location->kind) {
            throw new \InvalidArgumentException('A neighbourhood is a point.');
        }
    }
}
