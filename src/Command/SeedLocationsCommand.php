<?php

declare(strict_types=1);

namespace App\Command;

use App\Doctrine\Managers;
use App\Entity\Location;
use App\Entity\LocationKind;
use App\Entity\SourcePlace;
use App\Location\LocationFile;
use App\Location\OsmElement;
use App\Location\SitePlace;
use App\Repository\LocationRepository;
use App\Repository\SourcePlaceRepository;
use App\Source\Source;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\JsonStreamer\StreamReaderInterface;
use Symfony\Component\TypeInfo\Type;

#[AsCommand('app:locations:seed', 'Create the locations of data/locations/ and the places that the fetch watches')]
final readonly class SeedLocationsCommand
{
    public function __construct(
        private Managers $managers,
        private LocationRepository $locations,
        private SourcePlaceRepository $places,
        /** @var StreamReaderInterface<covariant array<string, mixed>> */
        private StreamReaderInterface $reader,
        #[Autowire('%kernel.project_dir%/data/locations')]
        private string $directory,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $created = $this->managers->write(function (EntityManagerInterface $em): int {
            $created = 0;
            foreach (glob($this->directory.'/*.json') ?: [] as $file) {
                $this->seed($em, $file);
                $created += \count($em->getUnitOfWork()->getScheduledEntityInsertions());
                // A later file can have the same county, and finds it by its ref.
                $em->flush();
            }

            return $created;
        });
        $io->success(\sprintf('%d rows created.', $created));

        return Command::SUCCESS;
    }

    private function seed(EntityManagerInterface $em, string $file): void
    {
        /** @var LocationFile $data */
        $data = $this->reader->read((string) file_get_contents($file), Type::object(LocationFile::class));
        $elements = $data->elements;

        $county = $this->location($em, LocationKind::County, self::one($file, $elements, LocationKind::County, static fn (OsmElement $e): bool => '4' === self::level($e)), null);
        // A city is a relation of admin_level 7, named "Grad Osijek". Zagreb has none: OpenStreetMap draws the City of
        // Zagreb once, as the county. So the city of Zagreb is its place=city node.
        $city = $this->location($em, LocationKind::City, self::one($file, $elements, LocationKind::City, static fn (OsmElement $e): bool => '7' === self::level($e) || ('node' === $e->type && 'city' === ($e->tags['place'] ?? null))), $county);
        foreach ($elements as $element) {
            if ('9' === self::level($element)) {
                $this->location($em, LocationKind::District, $element, $city);
            }
        }

        foreach ($data->sites as $source => $site) {
            $parent = null === $site->county ? null : $this->place($em, Source::from($source), $site->county, null, $county, false);
            $this->place($em, Source::from($source), $site->city, $parent, $city, $site->watched);
        }
    }

    private function place(EntityManagerInterface $em, Source $source, SitePlace $site, ?SourcePlace $parent, Location $location, bool $watched): SourcePlace
    {
        $place = $this->places->findOneBy(['source' => $source, 'externalId' => $site->id]);
        if (null === $place) {
            $em->persist($place = new SourcePlace($source, $site->id, $site->name, $parent, $location));
        }
        $place->watch($watched);

        return $place;
    }

    private function location(EntityManagerInterface $em, LocationKind $kind, OsmElement $element, ?Location $parent): Location
    {
        $ref = 'osm:'.$element->type[0].$element->id;
        $location = $this->locations->findOneBy(['ref' => $ref]);
        if (null === $location) {
            $name = LocationKind::County === $kind ? $element->tags['name'] : self::shortName($element->tags['name']);
            $em->persist($location = new Location($kind, $name, $ref, $parent));
        }

        return $location;
    }

    private static function shortName(string $name): string
    {
        return (string) preg_replace('/^(Grad|Općina|Gradska četvrt|Gradski kotar|Mjesni odbor) /u', '', $name);
    }

    private static function level(OsmElement $element): ?string
    {
        return 'relation' === $element->type ? $element->tags['admin_level'] ?? null : null;
    }

    /**
     * @param list<OsmElement>           $elements
     * @param callable(OsmElement): bool $match
     */
    private static function one(string $file, array $elements, LocationKind $kind, callable $match): OsmElement
    {
        $found = array_values(array_filter($elements, $match));
        if (1 !== \count($found)) {
            throw new \UnexpectedValueException(\sprintf('%s has %d elements of the kind %s, and should have one.', $file, \count($found), $kind->value));
        }

        return $found[0];
    }
}
