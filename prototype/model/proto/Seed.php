<?php

declare(strict_types=1);

use App\Entity\Location;
use App\Entity\LocationKind;
use App\Source\MapPlacesByName;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A small part of what the import of locations will do, from the extracts in prototype/out/locations/:
 * the county and the city from DGU's Upravne jedinice, the districts of the city from OpenStreetMap
 * (admin_level 9: gradske četvrti and mjesni odbori). Neighbourhoods are left out: the extracts have their
 * points, and putting a point into its district needs the outlines.
 *
 * @return Location the city
 */
function seedCity(EntityManagerInterface $em, string $county, string $city, string $osm): Location
{
    $extracts = '/home/alen/najam-stanova/prototype/out/locations/';
    $units = [];
    foreach (array_slice(file($extracts.'dgu-au.csv', FILE_IGNORE_NEW_LINES) ?: [], 1) as $line) {
        [, $localId, , $level, $name, , $parent] = str_getcsv($line, escape: '');
        $units["$level|$name|$parent"] = $localId;
    }
    $em->persist($ourCounty = new Location(LocationKind::County, $county, 'dgu:'.($units["Županija|$county|Republika Hrvatska"] ?? throw new LogicException("no county $county"))));
    // A city is the unit of local self-government. DGU calls Zagreb's "Grad Zagreb", like its county.
    $em->persist($ourCity = new Location(LocationKind::City, $city, 'dgu:'.($units["Jedinica lokalne samouprave|$city|$county"] ?? $units["Jedinica lokalne samouprave|Grad $city|$county"] ?? throw new LogicException("no city $city")), $ourCounty));
    foreach (json_decode((string) file_get_contents($extracts.$osm), true, flags: JSON_THROW_ON_ERROR)['elements'] as $element) {
        if ('relation' === $element['type'] && '9' === ($element['tags']['admin_level'] ?? null)) {
            // The name without "Gradska četvrt" or "Mjesni odbor": that is how people and the sites say it.
            $name = (string) preg_replace('/^(Gradska četvrt|Gradski kotar|Mjesni odbor) /u', '', $element['tags']['name']);
            assert(MapPlacesByName::key($name) === MapPlacesByName::key($element['tags']['name']));
            $em->persist(new Location(LocationKind::District, $name, 'osm:r'.$element['id'], $ourCity));
        }
    }

    return $ourCity;
}
