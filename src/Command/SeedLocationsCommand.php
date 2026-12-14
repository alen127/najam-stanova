<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Location;
use App\Entity\LocationKind;
use App\Entity\SourcePlace;
use App\Repository\LocationRepository;
use App\Repository\SourcePlaceRepository;
use App\Source\Source;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand('app:locations:seed', 'Create the locations of data/locations/ and the places that the fetch watches')]
final readonly class SeedLocationsCommand
{
    /** Zagreb is at the county level of every site. */
    private const array WATCHED_PLACES_BY_CITY_REF = [
        'osm:n1551865419' => [
            ['source' => Source::Oglasnik, 'externalId' => '7442', 'name' => 'Grad Zagreb'],
            ['source' => Source::Njuskalo, 'externalId' => '1153', 'name' => 'Grad Zagreb'],
            ['source' => Source::Index, 'externalId' => '056b6c84-e6f1-433f-8bdc-9b8dbb86d6fb', 'name' => 'Grad Zagreb'],
        ],
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private LocationRepository $locations,
        private SourcePlaceRepository $places,
        #[Autowire('%kernel.project_dir%/data/locations')]
        private string $directory,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $created = $this->em->wrapInTransaction(function (): int {
            $created = 0;
            foreach (glob($this->directory.'/*.json') ?: [] as $file) {
                $this->seed($file);
                $created += \count($this->em->getUnitOfWork()->getScheduledEntityInsertions());
                // A later file can have the same county, and finds it by its ref.
                $this->em->flush();
            }

            return $created;
        });
        $io->success(\sprintf('%d rows created.', $created));

        return Command::SUCCESS;
    }

    private function seed(string $file): void
    {
        /** @var array{elements: list<array{type: string, id: int, tags: array<string, string>}>} $osm */
        $osm = json_decode((string) file_get_contents($file), true, flags: \JSON_THROW_ON_ERROR);
        $elements = $osm['elements'];

        $county = $this->location(LocationKind::County, self::one($file, $elements, LocationKind::County, static fn (array $e): bool => '4' === self::level($e)), null);
        // A city is a relation of admin_level 7, named "Grad Osijek". Zagreb has none: OpenStreetMap draws the City of
        // Zagreb once, as the county. So the city of Zagreb is its place=city node.
        $city = $this->location(LocationKind::City, self::one($file, $elements, LocationKind::City, static fn (array $e): bool => '7' === self::level($e) || ('node' === $e['type'] && 'city' === ($e['tags']['place'] ?? null))), $county);
        foreach ($elements as $element) {
            if ('9' === self::level($element)) {
                $this->location(LocationKind::District, $element, $city);
            }
        }

        foreach (self::WATCHED_PLACES_BY_CITY_REF[$city->ref] ?? [] as ['source' => $source, 'externalId' => $externalId, 'name' => $name]) {
            if (null === $this->places->findOneBy(['source' => $source, 'externalId' => $externalId])) {
                $this->em->persist(new SourcePlace($source, $externalId, $name, null, $city, watched: true));
            }
        }
    }

    /** @param array{type: string, id: int, tags: array<string, string>} $element */
    private function location(LocationKind $kind, array $element, ?Location $parent): Location
    {
        $ref = 'osm:'.$element['type'][0].$element['id'];
        $location = $this->locations->findOneBy(['ref' => $ref]);
        if (null === $location) {
            $name = LocationKind::County === $kind ? $element['tags']['name'] : self::shortName($element['tags']['name']);
            $this->em->persist($location = new Location($kind, $name, $ref, $parent));
        }

        return $location;
    }

    private static function shortName(string $name): string
    {
        return (string) preg_replace('/^(Grad|Općina|Gradska četvrt|Gradski kotar|Mjesni odbor) /u', '', $name);
    }

    /** @param array{type: string, id: int, tags: array<string, string>} $element */
    private static function level(array $element): ?string
    {
        return 'relation' === $element['type'] ? $element['tags']['admin_level'] ?? null : null;
    }

    /**
     * @param list<array{type: string, id: int, tags: array<string, string>}>           $elements
     * @param callable(array{type: string, id: int, tags: array<string, string>}): bool $match
     *
     * @return array{type: string, id: int, tags: array<string, string>}
     */
    private static function one(string $file, array $elements, LocationKind $kind, callable $match): array
    {
        $found = array_values(array_filter($elements, $match));
        if (1 !== \count($found)) {
            throw new \UnexpectedValueException(\sprintf('%s has %d elements of the kind %s, and should have one.', $file, \count($found), $kind->value));
        }

        return $found[0];
    }
}
