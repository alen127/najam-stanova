<?php

declare(strict_types=1);

use App\Entity\Location;
use App\Entity\LocationKind;
use App\Source\MapPlacesByName;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A small part of what the import of locations will do, from the OpenStreetMap extracts in
 * prototype/out/locations/: the county (admin_level 4) and the city (admin_level 7) from osm-hr.json, the districts
 * of the city (admin_level 9: gradske četvrti and mjesni odbori) from the file of the city.
 * Neighbourhoods are left out: the extracts have their points but no outline of a district to put a point into.
 *
 * @return Location the city
 */
function seedCity(EntityManagerInterface $em, string $county, string $city, string $osm): Location
{
    $extracts = '/home/alen/najam-stanova/prototype/out/locations/';
    $read = static fn (string $file): array => json_decode((string) file_get_contents($extracts.$file), true, flags: JSON_THROW_ON_ERROR)['elements'];
    $ref = static fn (array $element): string => 'osm:'.$element['type'][0].$element['id'];
    // The file of Croatia also has a county of Serbia and two cities of its neighbours, from the edge of the query.
    $level = static fn (array $elements, string $level, array $names): ?array => array_find(
        $elements,
        static fn (array $e): bool => 'relation' === $e['type'] && $level === ($e['tags']['admin_level'] ?? null) && in_array($e['tags']['name'] ?? null, $names, true),
    );

    $croatia = $read('osm-hr.json');
    $cityFile = $read($osm);
    $em->persist($ourCounty = new Location(LocationKind::County, $county, $ref($level($croatia, '4', [$county]) ?? throw new LogicException("no county $county"))));
    // A city is a relation of admin_level 7, named "Grad Osijek". Zagreb has none: OpenStreetMap draws the City of
    // Zagreb once, as the county (admin_level 4). So the city of Zagreb is its place=city node.
    $ourCityInOsm = $level($croatia, '7', ["Grad $city", "Općina $city", $city])
        ?? array_find($cityFile, static fn (array $e): bool => 'node' === $e['type'] && 'city' === ($e['tags']['place'] ?? null) && $city === ($e['tags']['name'] ?? null))
        ?? throw new LogicException("no city $city");
    $em->persist($ourCity = new Location(LocationKind::City, $city, $ref($ourCityInOsm), $ourCounty));
    foreach ($cityFile as $element) {
        if ('relation' === $element['type'] && '9' === ($element['tags']['admin_level'] ?? null)) {
            // The name without "Gradska četvrt" or "Mjesni odbor": that is how people and the sites say it.
            $name = (string) preg_replace('/^(Gradska četvrt|Gradski kotar|Mjesni odbor) /u', '', $element['tags']['name']);
            assert(MapPlacesByName::key($name) === MapPlacesByName::key($element['tags']['name']));
            $em->persist(new Location(LocationKind::District, $name, $ref($element), $ourCity));
        }
    }

    return $ourCity;
}
