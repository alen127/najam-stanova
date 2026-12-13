# Model podataka

Ishod arene (Fable kao osnova, dodaci iz Opusa i Neona). `proto/` u ovom dokumentu je `prototype/model/proto/`; `./prototype/model/proto/verify.sh` pokreće sve provjere. Razlozi su u [model-rationale.md](model-rationale.md).


Goal: one model for the listings of Njuškalo, Index Oglasi and Oglasnik. The model is as small as the first slice
needs (a sortable table with one photo). The map, the per-user review, the collage, dedupe and fetch state arrive
later as new tables and new nullable columns.

## Synthesis

This is the design that won the arena, with six things grafted in from the other two candidates and two
corrections from the judge's checks. `proto/verify.sh` runs everything below and all of it passes.

| # | Graft | From | Where it is now |
|---|---|---|---|
| 1 | Every foreign key has a name, the schema editor API is on, and the diff right after creating the schema must be empty | candidate 2 (Opus) | `foreignKeyName` on every `JoinColumn`; `proto/bootstrap.php`; first check of `prove.php`; "What SQLite needs" |
| 2 | An attic keeps a floor number: potkrovlje 100, visoko potkrovlje 100.5, penthouse 101 | candidate 2 | `Labels::FLOORS`, with this design's `floor`/`floorTo` range. `proto/cities.php`: 16 labels in seven cities, none without a number |
| 3 | Dedupe as `flat` + `flat_listing`, the detail fetch as `listing_detail`, each with its own id and `UNIQUE (listing_id)` | candidate 2 | `proto/later/Entity/`; `proto/later.php` shows that all later features are 8 new tables and 5 plain columns, and that the diff after them is empty; "Later" |
| 4 | `Set-Cookie` is not archived; a request header or a token cannot be | candidate 3 (Neon) | `ResponseArchive::store()`; a check in `prove.php` |
| 5 | An earlier price of 1 or less is a placeholder, like a price | candidate 3 | `IndexAdapter`, and the constructor of `ListingData` refuses it |
| 6 | Every SQLite connection: foreign keys on, WAL, `synchronous = NORMAL`, `busy_timeout = 5000` | candidate 3 | `App\Doctrine\ConfigureSqlite`; a check in `prove.php` |
| c1 | Oglasnik's `publish` is never the first publication | judge | `OglasnikAdapter`: `publishedAt` is always null. Split has 15 of 100 ads where `publish` is some hours before `sort_date` |
| c2 | Index's response has `url` and `images` | judge | The adapter already read those two (section 6) |

Nothing of the list is rejected. Two grafts are adapted: the floor is always two numbers (`floorTo` equals `floor`
when the site gives one), and the SQLite setup is one middleware that also turns foreign keys on. Grafts 2 and 3
replace choices that I had defended (an attic as null, `listing.duplicate_of_id`). model-rationale.md says why I now agree.

The official location data has arrived since (`prototype/locations.php`, `prototype/out/locations/match.txt`). It
changed four things, all in "Locations" under "What the official data settled": `location.ref` names its source,
a city is a unit of local self-government, a neighbourhood has no outline, and the rule that maps places by name
is written down and is code. `prove.php` now builds its tree from the extracts of that data for Zagreb and Osijek.

One input is still on its way, and it has a seam:

- **The 24-hour series of Zagreb pages.** `proto/series.php` plays whatever rounds are in `prototype/out/series/`
  through the real fetch loop and reports what the stop rule and the hash of the body did. Two rounds exist now
  (`proto/var/series.out`), which is too few to conclude from.

## How it was verified

The "now" part of this document is code in `proto/`, set up as the app should be (`proto/bootstrap.php`).
`php proto/prove.php` creates the schema with the installed Doctrine ORM 3.8.0 and DBAL 4.6.0 on SQLite 3.55.0. It
then plays fifteen fetch runs over the saved responses of the three sites for Zagreb and Osijek (the Oglasnik HTML,
the Index turbo-stream pages, the Njuškalo JSON), maps places to locations, breaks and fixes a parser, and runs 52
checks. All of them pass (`proto/var/prove.out`). PHPStan at level max with phpstan-doctrine reports no errors
for `proto/src/` and `proto/later/`. That now includes the three adapters, which read the decoded responses through
a small typed reader (`App\Source\Node`).

The reasons for each choice, and what I rejected, are in [model-rationale.md](model-rationale.md).

Two earlier revisions changed the first design, and the table below marks what each one touched:

- **(archive)** Every response of a site is stored before it is parsed. See "Response archive".
- **(locations)** Locations are our own tree, and each site's places are mapped to it. See "Locations".

## 1. The draft: what stays and what changes

| Draft | Here | Why |
|---|---|---|
| `enum Source`, one adapter class per site | kept | |
| SQLite, Doctrine ORM, PHPStan max | kept | |
| `City`, and `CitySource(city, source, externalId)` as a table | `Location` and `SourcePlace` (locations) | A city is a `Location` of ours. The id a site searches it by is on that site's `SourcePlace`, with `watched = true`. Still a table, not JSON. |
| `?string $district`, `?string $neighbourhood` | `Listing::$place`, a `SourcePlace` (locations) | The listing keeps the narrowest place the site names. Our district is the location that the place is mapped to. |
| `CHECK` on the `source` column | dropped | DBAL 4.6 does not model `CHECK`. A generated migration that rebuilds the table removes it without a word (`proto/check.php`). The enum is enforced by Doctrine: it cannot write another value and it throws on reading one. |
| `ListingRaw` in its own table | removed (archive) | The archive holds every response whole, so a second copy per listing is not needed to get a field back. "Response archive" says what this costs after thinning. |
| Index identity is `code` | kept | |
| `rooms` float, `priceEur` int | kept | No list has a half room in the samples, but the float costs nothing. `5.0` means "5 or more" on all three sites. |
| `?string $floor` | `?float $floor` and `?float $floorTo`, on a scale (locations) | The column is sortable in the UI, and text sorts "10. kat" before "2. kat". Two numbers because Oglasnik gives ranges such as "6. - 10. kat". Every label of the sites has a number, the attics too. |
| `?bool $privateSeller` | `bool`, not null | All three lists give it for every listing, and it is the filter the README asks for. |
| `postedAt`: "the site's date (often the last renewal)" | `bumpedAt` and `publishedAt` | One column with two meanings makes every reader ask which site the row is from. |
| `firstSeenAt`, `lastSeenAt`, `previousPriceEur`, `priceChangedAt` | kept | |
| `fetchNewest(string $cityExternalId): list<ListingData>` | `fetchPage(SourcePlace, int $page): RawResponse` and a pure `parse(RawResponse, SourcePlace): ParsedPage` (archive) | Fetching and parsing are two steps with the archive between them. The rule for when to stop paging is the same for all sites and lives in one place. |
| `ListingStore::save(City, Source, ..., $now)` | `save(SourcePlace, ..., $at)` (archive, locations) | The searched place carries its site, so a city and a site that do not belong together cannot be passed. `$at` is when the response was fetched, so parsing it again later gives the same rows. |
| `source_status` later, for last fetch and backoff | not needed for those (archive) | `fetch_run` records every attempt and its outcome. Last fetch, backoff and the stop rule are queries on it. |
| Flat / dedupe: open | not now. Later: `flat` and `flat_listing`, two new tables | See "Later". |

## 2. Now: the types

### Enums

```php
// proto/src/Source/Source.php
namespace App\Source;

enum Source: string
{
    case Oglasnik = 'oglasnik';
    case Index = 'index';
    case Njuskalo = 'njuskalo';
}
```

```php
// proto/src/Entity/LocationKind.php
namespace App\Entity;

/**
 * County is a županija. City is a unit of local self-government (a grad or an općina), not a settlement.
 * A settlement inside a city (Sesvete in Zagreb, Stobreč in Split) is a district or a neighbourhood of it, so there
 * is no kind for settlements. A county, a city and a district have a boundary. A neighbourhood is a point.
 */
enum LocationKind: string
{
    case County = 'county';
    case City = 'city';
    case District = 'district';
    case Neighbourhood = 'neighbourhood';

    /** A parent is always of a broader kind than its child. Levels can be skipped. */
    public function isBroaderThan(self $other): bool
    {
        return array_search($this, self::cases(), true) < array_search($other, self::cases(), true);
    }
}
```

### Entities

Properties are `public private(set)` (PHP 8.4): Twig and the REST API read them, and only the entity changes them.
All times use `datetime_utc_immutable` (DBAL 4.6): stored in UTC as `Y-m-d H:i:s`, read back as UTC, whole seconds.

```php
// proto/src/Entity/Location.php
namespace App\Entity;

/**
 * A place in our own tree: county > city > district > neighbourhood. Imported from official data, never from a site.
 * Zagreb is a city here, whatever the sites make of it.
 */
#[ORM\Entity]
class Location
{
    /** Where a row comes from: DGU's local id, an OpenStreetMap relation or node, or a slug that a person chose. */
    private const string REF = '/^(dgu:[A-Z]+\.\d+|osm:[rn]\d+|manual:[a-z0-9]+(-[a-z0-9]+)*)$/';

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    public function __construct(
        #[ORM\Column(length: 16, enumType: LocationKind::class)]
        public private(set) LocationKind $kind,
        #[ORM\Column]
        public private(set) string $name,
        /** The key of the import: "dgu:JLS.0052000140", "osm:r3173895", "osm:n4749133276", "manual:zagreb-okolica". */
        #[ORM\Column(unique: true)]
        public private(set) string $ref,
        #[ORM\ManyToOne, ORM\JoinColumn(foreignKeyName: 'location_parent')]
        public private(set) ?self $parent = null,
    ) {
        if (1 !== preg_match(self::REF, $ref)) {
            throw new \InvalidArgumentException(\sprintf('"%s" does not say where the location comes from.', $ref));
        }
        if (null === $parent ? LocationKind::County !== $kind : !$parent->kind->isBroaderThan($kind)) {
            throw new \InvalidArgumentException('A county has no parent, and every other location has a broader one.');
        }
    }
}
```

```php
// proto/src/Entity/SourcePlace.php
namespace App\Entity;

/**
 * A place as one site knows it, in that site's own tree, and the location of ours that it stands for.
 * A place that nobody has mapped yet has the location of its parent: the unmapped list is `mapped = false`.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['source', 'external_id'])]
class SourcePlace
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    /** The narrowest location of ours that contains this place. */
    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'source_place_location')]
    public private(set) Location $location;

    /** A person or a rule has decided where this place belongs. False: the location is inherited from the parent. */
    #[ORM\Column]
    public private(set) bool $mapped;

    /** @var Collection<int, self> */
    #[ORM\OneToMany(targetEntity: self::class, mappedBy: 'parent')]
    private Collection $children;

    public function __construct(
        #[ORM\Column(length: 16, enumType: Source::class)]
        public private(set) Source $source,
        /** The site's id. Null when the site's list gives a name only (Njuškalo). */
        #[ORM\Column(nullable: true)]
        public private(set) ?string $externalId,
        #[ORM\Column]
        public private(set) string $name,
        #[ORM\ManyToOne(inversedBy: 'children'), ORM\JoinColumn(foreignKeyName: 'source_place_parent')]
        public private(set) ?self $parent,
        Location $location,
        /** The fetch asks the site for the listings of this place. Set for the cities that this instance follows. */
        #[ORM\Column]
        public private(set) bool $watched = false,
    ) {
        $this->location = $location;
        $this->mapped = true;
        $this->children = new ArrayCollection();
    }

    /** A place that a listing names and we have not seen before. */
    public static function discovered(self $parent, PlaceRef $ref): self
    {
        $place = new self($parent->source, $ref->externalId, $ref->name, $parent, $parent->location);
        $place->mapped = false;
        $parent->children->add($place);

        return $place;
    }

    /** Every listing of this place, and of the unmapped places below it, is in $location from now on. */
    public function mapTo(Location $location): void
    {
        $this->mapped = true;
        $this->moveTo($location);
    }

    /** How deep the place sits in the site's tree. 0 is the site's county level. */
    public function depth(): int
    {
        return null === $this->parent ? 0 : 1 + $this->parent->depth();
    }

    private function moveTo(Location $location): void
    {
        $this->location = $location;
        foreach ($this->children as $child) {
            $child->mapped || $child->moveTo($location);
        }
    }
}
```

```php
// proto/src/Entity/Listing.php
namespace App\Entity;

/** One ad on one site. A renewed ad is the same Listing; the same flat on two sites is two Listings. */
#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['source', 'external_id'])]
class Listing
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\Column(length: 16, enumType: Source::class)]
    public private(set) Source $source;

    /** The site's identity of the listing, the same after a renewal. For Index this is `code`, the number in the URL. */
    #[ORM\Column]
    public private(set) string $externalId;

    /**
     * The narrowest place the site names for the listing: at least the place that was searched. Our location of
     * the listing is the location of that place, so mapping a place moves its listings without touching them.
     */
    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'listing_place')]
    public private(set) SourcePlace $place;

    #[ORM\Column(type: Types::TEXT)]
    public private(set) string $url;

    #[ORM\Column]
    public private(set) string $title;

    #[ORM\Column(nullable: true)]
    public private(set) ?int $priceEur;

    /** Set together with priceChangedAt when we see the price change. Set alone when the site reports an earlier price. */
    #[ORM\Column(nullable: true)]
    public private(set) ?int $previousPriceEur;

    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE, nullable: true)]
    public private(set) ?\DateTimeImmutable $priceChangedAt = null;

    #[ORM\Column(nullable: true)]
    public private(set) ?float $areaM2;

    #[ORM\Column(nullable: true)]
    public private(set) ?float $rooms;

    /** The lowest floor it can be, on the scale of Labels::FLOORS: -1 basement, 0 ground floor, n the n-th floor, 100 and above the attics. */
    #[ORM\Column(nullable: true)]
    public private(set) ?float $floor;

    /** The highest floor it can be. The same as $floor, except when the site gives a range such as "6. - 10. kat". */
    #[ORM\Column(nullable: true)]
    public private(set) ?float $floorTo;

    #[ORM\Column]
    public private(set) bool $privateSeller;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public private(set) ?string $photoUrl;

    /** The site's: first publication. Null when the list does not give it. */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE, nullable: true)]
    public private(set) ?\DateTimeImmutable $publishedAt;

    /** The site's: the time it sorts "newest" by. Moves on every renewal. */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE)]
    public private(set) \DateTimeImmutable $bumpedAt;

    /** Ours: when the first response with this listing was fetched. A renewal does not change it. */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE)]
    public private(set) \DateTimeImmutable $firstSeenAt;

    /** Ours: when the last response with this listing was fetched. The columns above describe that response. */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE)]
    public private(set) \DateTimeImmutable $lastSeenAt;

    /** The first response that has the listing. $at is when that response was fetched, not when it is parsed. */
    public function __construct(SourcePlace $place, ListingData $data, \DateTimeImmutable $at)
    {
        $this->source = $place->source;
        $this->externalId = $data->externalId;
        $this->priceEur = $data->priceEur;
        $this->previousPriceEur = $data->previousPriceEur === $data->priceEur ? null : $data->previousPriceEur;
        $this->publishedAt = $data->publishedAt;
        $this->firstSeenAt = $at;
        $this->describe($place, $data, $at);
    }

    /**
     * Any other response that has the listing, in any order and any number of times.
     * A response fetched after lastSeenAt is news: it can change the price. The response of lastSeenAt, parsed
     * again, only refreshes the columns. An older response can only move firstSeenAt and publishedAt back.
     */
    public function observe(SourcePlace $place, ListingData $data, \DateTimeImmutable $at): void
    {
        // Index gives the first publication only until the first renewal, so the earliest known date is kept.
        if (null !== $data->publishedAt && (null === $this->publishedAt || $data->publishedAt < $this->publishedAt)) {
            $this->publishedAt = $data->publishedAt;
        }
        if ($at < $this->firstSeenAt) {
            $this->firstSeenAt = $at;
        }
        if ($at < $this->lastSeenAt) {
            return;
        }
        if ($at > $this->lastSeenAt && null !== $this->priceEur && null !== $data->priceEur && $this->priceEur !== $data->priceEur) {
            $this->previousPriceEur = $this->priceEur;
            $this->priceChangedAt = $at;
        }
        $this->priceEur = $data->priceEur;
        $this->describe($place, $data, $at);
    }

    public function priceDropped(): bool
    {
        return null !== $this->priceEur && null !== $this->previousPriceEur && $this->priceEur < $this->previousPriceEur;
    }

    private function describe(SourcePlace $place, ListingData $data, \DateTimeImmutable $at): void
    {
        $this->place = $place;
        $this->url = $data->url;
        $this->title = $data->title;
        $this->areaM2 = $data->areaM2;
        $this->rooms = $data->rooms;
        $this->floor = $data->floor;
        $this->floorTo = $data->floorTo;
        $this->privateSeller = $data->privateSeller;
        $this->photoUrl = $data->photoUrl;
        $this->bumpedAt = $data->bumpedAt;
        $this->lastSeenAt = $at;
    }
}
```

"New" and "price dropped" are not stored. A listing is new when `firstSeenAt` is after the moment the reader
compares with. `priceDropped()` compares the two prices. `priceChangedAt` says whether the drop is news:
it is null for a drop that Index reported and we did not see happen. The price per m² is `priceEur / areaM2`, in
DQL for the sort (`ORDER BY l.priceEur / l.areaM2`).

`FetchRun` and `FetchResponse` are in "Response archive".

### The adapter contract

An adapter does two things and nothing between them: it fetches a response, and it reads a response.

```php
// proto/src/Source/RawResponse.php
namespace App\Source;

/** An HTTP response as it came from a site. What fetchPage() returns, what the archive keeps, what parse() reads. */
final readonly class RawResponse
{
    /** @param array<string, list<string>> $headers */
    public function __construct(
        public string $url,
        public int $status,
        public array $headers,
        public string $body,
    ) {
    }
}
```

```php
// proto/src/Source/PlaceRef.php
namespace App\Source;

/** How a site names a place in a listing: by its id when the list has one, and always by name. */
final readonly class PlaceRef
{
    public function __construct(
        public ?string $externalId,
        public string $name,
    ) {
        if ('' === $name || '' === $externalId) {
            throw new \InvalidArgumentException('A place needs a name, and an id is null or not empty.');
        }
    }
}
```

```php
// proto/src/Source/ListingData.php
namespace App\Source;

/**
 * One listing as a site shows it in its list, normalized. What a parsed page is made of.
 * The site is not here: it is the site of the place that was searched.
 */
final readonly class ListingData
{
    /**
     * @param string              $externalId       the site's identity of the listing, stable across renewals
     * @param list<PlaceRef>      $places           where the site puts the listing, below the place that was searched,
     *                                              from broad to narrow. Empty: the site names nothing narrower.
     * @param ?int                $previousPriceEur a price before the current one, when the site itself reports it
     * @param ?float              $rooms            0 is a studio, 5 means five or more
     * @param ?float              $floor            the lowest floor it can be, on the scale of Labels::FLOORS: -1 basement, 0 ground floor,
     *                                              0.5 raised ground floor, n the n-th floor, 100 and above the attics
     * @param ?float              $floorTo          the highest floor it can be: the same as $floor, unless the site gives a range
     * @param ?\DateTimeImmutable $publishedAt      first publication on the site, when the list gives it
     * @param \DateTimeImmutable  $bumpedAt         the time the site sorts "newest" by: the last renewal, or the publication
     * @param bool                $promoted         shown out of order because the seller paid; never ends the paging
     */
    public function __construct(
        public string $externalId,
        public string $url,
        public string $title,
        public array $places,
        public ?int $priceEur,
        public ?int $previousPriceEur,
        public ?float $areaM2,
        public ?float $rooms,
        public ?float $floor,
        public ?float $floorTo,
        public bool $privateSeller,
        public ?string $photoUrl,
        public ?\DateTimeImmutable $publishedAt,
        public \DateTimeImmutable $bumpedAt,
        public bool $promoted,
    ) {
        if ('' === $externalId || !str_starts_with($url, 'https://') || '' === $title) {
            throw new \InvalidArgumentException('A listing needs an id, an https URL and a title.');
        }
        // The sites use 0 and 1 where a seller left a required number empty.
        if (null !== $priceEur && $priceEur < 2 || null !== $previousPriceEur && $previousPriceEur < 2 || null !== $areaM2 && $areaM2 <= 1.0) {
            throw new \InvalidArgumentException('A placeholder price or area must be null.');
        }
        if (null !== $rooms && ($rooms < 0.0 || 0.0 !== fmod($rooms, 0.5))) {
            throw new \InvalidArgumentException('Rooms are off the scale.');
        }
        if ((null === $floor) !== (null === $floorTo) || null !== $floor && ($floor < -1.0 || $floorTo < $floor)) {
            throw new \InvalidArgumentException('A floor is a range: both ends or none, from -1 up.');
        }
    }
}
```

```php
// proto/src/Source/ParsedPage.php
namespace App\Source;

final readonly class ParsedPage
{
    /**
     * @param list<ListingData> $items   in the order of the page
     * @param bool              $last    the site has no page after this one
     * @param list<string>      $skipped one line for every listing of the page that could not be read
     */
    public function __construct(
        public array $items,
        public bool $last,
        public array $skipped = [],
    ) {
    }
}
```

```php
// proto/src/Source/SourceAdapter.php
namespace App\Source;

interface SourceAdapter
{
    public function source(): Source;

    /**
     * I/O only. One page of the site's list for a place, newest first, as it came: any status, not parsed.
     * Pages start at 1. Throws only when there is no response at all.
     */
    public function fetchPage(SourcePlace $place, int $page): RawResponse;

    /**
     * Pure: no I/O, no clock, no database. The same response always gives the same page, today or in a year.
     * $place is the place that was searched: the page names the places of its listings below it.
     *
     * @throws SourceBlocked when the response is a block or a captcha
     * @throws \Throwable    when the response cannot be read at all
     */
    public function parse(RawResponse $response, SourcePlace $place): ParsedPage;
}
```

`parse()` skips a listing that it cannot read and says so in `skipped`. One odd ad then does not hold back the
other 99 of the page, and the response keeps the error until a fixed parser reads it again.

The three adapters in `proto/` read a decoded response through `App\Source\Node`: `$ad->at('price', 'value')->number()`
gives a number or throws with the path of the field. That is what lets them pass PHPStan at level max, and it
is why a skipped listing says which field was wrong.

### The write path

```php
// proto/src/Source/ListingStore.php
namespace App\Source;

final readonly class ListingStore
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * Brings the listings up to date with one parsed response. $searched is the place the response was fetched
     * for, $at is when. Does not flush: the caller's transaction also records that the response was parsed.
     *
     * @param list<ListingData> $items
     *
     * @return list<Listing> the listings that did not exist before this call
     */
    public function save(SourcePlace $searched, array $items, \DateTimeImmutable $at): array
    {
        /** @var array<string, Listing> $known */
        $known = $this->em->createQuery('SELECT l FROM '.Listing::class.' l INDEX BY l.externalId WHERE l.source = :source AND l.externalId IN (:ids)')
            ->setParameter('source', $searched->source)
            ->setParameter('ids', array_map(static fn (ListingData $item): string => $item->externalId, $items))
            ->getResult();
        $places = $this->placesOf($searched->source);

        $new = [];
        foreach ($items as $item) {
            $place = $searched;
            foreach ($item->places as $ref) {
                $key = self::key($place, $ref);
                $place = $places[$key] ??= SourcePlace::discovered($place, $ref);
                $this->em->persist($place);
            }
            if (isset($known[$item->externalId])) {
                $known[$item->externalId]->observe($place, $item, $at);
            } else {
                // Kept in $known: offset paging repeats an item when a new listing arrives between two pages.
                $new[] = $known[$item->externalId] = new Listing($place, $item, $at);
                $this->em->persist($known[$item->externalId]);
            }
        }

        return $new;
    }

    /**
     * Every place of the site that we know, under the keys that a PlaceRef can have. A site has a few thousand at most.
     *
     * @return array<string, SourcePlace>
     */
    private function placesOf(Source $source): array
    {
        $places = [];
        foreach ($this->em->getRepository(SourcePlace::class)->findBy(['source' => $source]) as $place) {
            if (null !== $place->parent) {
                $places[self::key($place->parent, new PlaceRef(null, $place->name))] = $place;
            }
            if (null !== $place->externalId) {
                $places[self::key($place, new PlaceRef($place->externalId, $place->name))] = $place;
            }
        }

        return $places;
    }

    /** A site's id finds a place wherever it sits. A name finds it only under its parent. */
    private static function key(SourcePlace $parent, PlaceRef $ref): string
    {
        return null !== $ref->externalId ? 'id '.$ref->externalId : 'in '.spl_object_id($parent).' '.$ref->name;
    }
}
```

The key of a listing is `(source, externalId)`. The first response that has it creates the row. Every other one
goes through `Listing::observe()`, the only place that knows what a renewal and a price change are. Who calls
`save()`, and in which transaction, is in "Response archive".

## 3. Locations

There are two trees and one arrow between them.

```text
location          ours: county > city > district > neighbourhood. Seeded from the official register. The fetch never writes it.
   ^
   | location_id  "this place of theirs is in that location of ours"
   |
source_place      theirs: each site's own tree, as far as its listings have shown it. The fetch adds rows, unmapped.
   ^
   | place_id     the narrowest place the site names for the listing
   |
listing
```

`source_place` is the sketch's `location_source` with two additions: the rows form the site's tree (`parent_id`),
and a row exists for every place a site has named, mapped or not.

### How a listing gets its location, and what a new mapping does

A listing does not point to a location. It points to the site's place, and the place points to the location.
`ListingStore::save()` walks the `PlaceRef`s of a listing down from the searched place. It finds each one or adds
it with `SourcePlace::discovered()`: `mapped = false`, and the location of its parent. So a listing with an unknown
district is saved, it is in the city, and the unknown name is a row that waits for a decision.

Mapping a place is `SourcePlace::mapTo()`: one row changes, and the unmapped places below it follow. Every listing
of those places is in the new location from that moment. **No response is parsed again and no listing row is
written**, so it also works for listings whose responses were thinned. Measured in `prove.php` for Zagreb: the
first runs name 127 places (51 on Oglasnik, 47 on Index, 29 on Njuškalo) and all 178 listings are in Zagreb. A rule
then maps the 38 places that have the name of a district. After it, 176 listings are in a district, the 88
neighbourhood places have followed their districts, and the `listing` and `fetch_response` tables are byte for
byte what they were.

Parsing the archive again still resolves places, and it finds the same rows: the 09:00 run and the full replays
in `prove.php` add no place and lose no mapping. A replay changes a listing's place only when the parser reads the
location differently than before, through the "at `lastSeenAt`" case of `observe()`.

### How each site names a place

`parse()` gives the path below the searched place, from broad to narrow. It does not say what a name is (a
district, a neighbourhood): the mapping says that.

| Site | In the list | `PlaceRef` | Zagreb (searched at depth 0) | Osijek (searched at depth 1) |
|---|---|---|---|---|
| Oglasnik | `location[]`: the whole path, ids and names | id and name; found by id | 98 of 100 listings have two places, 1 has one, 1 has none | 46 of 54 have one, 8 have none |
| Index | `countyId`, `cityId`, `settlementId` and their names | id and name; found by id | 48 of 48 have two | 24 of 24 have one |
| Njuškalo | `location`, text: "settlement - city" | name only; found by name under its parent | 30 of 30 have two | 30 of 30 have one |

`proto/cities.php` runs the same on seven cities, from Split to Makarska: 706 listings, each with at most one
place below its city.

A site's id finds a place wherever it sits in the tree. A name finds it only under its parent, because "Centar"
is a place in several cities. The only unique key is `(source, external_id)`. There is none on `(parent, name)`: a
site that had two ids with one name under one parent would then stop the fetch.

### The unmapped list

It is not a table. It is `source_place WHERE mapped = false`, and joined with `listing` it says which place to map
first (in `prove.php` the busiest one has 25 listings). A place leaves the list when a person or a rule calls
`mapTo()`, also when the answer is "this is nothing narrower than the city": "Zagreb - Okolica" on Oglasnik is
mapped to Zagreb itself. Until then the UI can show the site's own name from `place.name`.

In a small town the only place below the town can have the town's name: all three sites name "Makarska" below
Makarska (`proto/cities.php`). A second rule can map a place with the name of its own location to that location.

A mapped place does not have to lie inside the location of its parent. Oglasnik lists Kostrena under Rijeka, and
in our tree Kostrena is its own municipality: the place is mapped there, and its listings leave Rijeka.

### The rule that maps by name

```php
// proto/src/Source/MapPlacesByName.php
namespace App\Source;

/**
 * The rule that maps places without a person: an unmapped place gets the one location directly below its own
 * that has the same name. Names are compared without case, diacritics and punctuation, and without the words
 * that the registers put in front of a name. A near spelling ("Kostabella", "Gornji grad / Centar") is left to a person.
 */
final readonly class MapPlacesByName
{
    private const array PREFIXES = ['gradska cetvrt ', 'gradski kotar ', 'mjesni odbor '];

    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** @return int how many places it mapped */
    public function __invoke(): int
    {
        $mapped = 0;
        $below = [];
        // By id: a place is older than the places below it, so a district is mapped before its neighbourhoods are tried.
        foreach ($this->em->getRepository(SourcePlace::class)->findBy(['mapped' => false], ['id' => 'ASC']) as $place) {
            $in = $place->location;
            $below[spl_object_id($in)] ??= $this->em->getRepository(Location::class)->findBy(['parent' => $in]);
            $same = array_filter($below[spl_object_id($in)], static fn (Location $location): bool => self::key($location->name) === self::key($place->name));
            if (1 === \count($same)) {
                $place->mapTo(current($same));
                ++$mapped;
            }
        }

        return $mapped;
    }

    /** "Gradska četvrt Trešnjevka – jug" and "Trešnjevka - Jug" both give "tresnjevka jug". */
    public static function key(string $name): string
    {
        $name = strtr(mb_strtolower($name), ['č' => 'c', 'ć' => 'c', 'đ' => 'd', 'š' => 's', 'ž' => 'z']);
        $name = trim((string) preg_replace('/[^a-z0-9]+/', ' ', $name));
        foreach (self::PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return substr($name, \strlen($prefix));
            }
        }

        return $name;
    }
}
```

A place is mapped without a person when exactly one location directly below its own has the same name. Names are
compared without case, diacritics and punctuation, and without the words "Gradska četvrt", "Gradski kotar" and
"Mjesni odbor" in front. A near spelling stays on the unmapped list for a person: "Kostabella" for "Costabella",
"Gornji grad / Centar" for "Gornji grad". A wrong automatic mapping puts listings into the wrong district without
anyone noticing, and a place left on the list costs one click.

Measured in `prove.php` against the real names. Zagreb: the rule maps all 38 district places of the three sites,
and only 22 of them are spelled as the location is ("Trešnjevka - Jug" on the sites, "Trešnjevka - jug" in
OpenStreetMap). Osijek: it maps 15 of the 27 places. Of the three names for one district it maps Oglasnik's
"Gornji grad" and leaves "Gornji grad / Centar" of Index and Njuškalo. Mapped by hand, the location has the 44
listings of all three sites. Index and Njuškalo share a list of names, so a mapping of one can be offered for the
other.

### What the official data settled

`prototype/out/locations/match.txt` compares every place name of the sites with DGU's open data and with
OpenStreetMap, for five cities.

1. **`location.ref` says where a row comes from**: `dgu:<local id>` (`dgu:JLS.0052000140`), `osm:r<id>` for a
   relation and `osm:n<id>` for a node, `manual:<slug>` for a row that a person made. It is not null and unique,
   and `Location` refuses anything else. No single source has the whole tree: DGU's open data stops at the
   settlement, so the districts come from OpenStreetMap, and some names of the sites are in neither (7 to 35% of
   the neighbourhood names, by city and site). The prefix keeps the three kinds of key apart, and an import of one source
   updates only its own rows.
2. **A city is a unit of local self-government** (a grad or an općina, DGU's "jedinica lokalne samouprave"), not
   a settlement. The city of Zagreb contains 68 settlements and Split 8. A settlement inside a city (Sesvete,
   Stobreč) is a district or a neighbourhood of it, as the sites treat it. So `LocationKind` keeps its four cases.
3. **A county, a city and a district have an outline. A neighbourhood is a point.** DGU has the outlines of
   counties, cities and settlements, OpenStreetMap those of city districts, and neither has one for a neighbourhood.
   For the model this is a matter of the map: the point is two columns on `location`, the outline a table of its
   own that refuses a neighbourhood ("Later").
4. **The rule above.** The sites agree with each other more than with any register (Index's and Njuškalo's lists
   are nearly the same, Oglasnik's Zagreb list shares 289 of 291 neighbourhood names with Index's), so the tree follows the
   registers and the mapping absorbs the differences.

`proto/Seed.php` is a small part of that import, for the test: the county and the city from DGU, and the 17
districts of Zagreb and 15 of Osijek from OpenStreetMap (`admin_level` 9), named without "Gradska četvrt" and
"Mjesni odbor". It leaves neighbourhoods out, because putting a point into its district needs the outlines.

### What became of `city_source`, `level` and the split of Njuškalo's text

- **`city_source`** is the `source_place` rows with `watched = true`: one per site for every city this instance
  follows. A run is for one of them (`fetch_run.place_id`), and its `external_id` is what the site is asked for.
- **`level`** is gone, and with it the enum. It said that Zagreb is a county on the sites. Now the site's tree says
  it: `SourcePlace::depth()` is 0 for a place at the site's county level. The Zagreb place of each site has depth
  0 and is mapped to our city Zagreb. Osijek's has depth 1, under the site's county. Index's adapter picks
  `includeCountyIds` or `includeCityIds` from the depth, and Index's and Njuškalo's parsers drop that many names
  from the top of the path. Oglasnik's parser finds the searched id in the path and needs no depth.
- **The split of Njuškalo's text** at the first `" - "` stays, as the way to read two names out of one string. The
  rule that turned them into "district" and "neighbourhood" is gone.

The seed for a city is therefore: our locations, and per site the county place and the city place (two rows, the
second watched). For Zagreb it is one place per site. cities.md has these ids for five cities.

### Queries

"Listings in a city" and "listings in a district" are the same query: the ids of the location's subtree, then
`place.location IN (ids)`. The subtree is one recursive query on `location` (a few thousand rows, read-only). No
path column and no ancestor table repeat what `parent_id` says. The filter lists are `location` rows: the cities
are the locations of the watched places, the districts are their children.

### Against the sketch

| Sketch | Here | Why |
|---|---|---|
| `location (id, parent_id, kind, name, slug, lat, lon)` | `location (id, parent_id, kind, name, ref)` | `ref` is the key of the import, with its source in front (`dgu:`, `osm:r`, `osm:n`, `manual:`), so an import can run again and update rows. `slug` follows from the name and nothing routes by it yet. `lat` and `lon` come with the map, from the same import. |
| `location_source (location_id, source, external_id, name)` | `source_place`, the same plus `parent_id`, `mapped`, `watched` | The parent gives the depth and the scope of a name. `mapped` is the unmapped list. `watched` says which places are fetched. |
| `listing.location_id`, the narrowest location known | `listing.place_id`; the location is `place.location` | A mapping added later reaches every listing at once, without the archive. One fact is stored once. |
| an unmapped list | no table | The rows that wait are in `source_place` already. |
| adapters look up `location_source` | adapters return `PlaceRef`s, the store looks them up | `parse()` stays free of the database, so it gives the same page on every replay. |

### Also from the four cities

- **Floor ranges.** Oglasnik has "6. - 10. kat", "11. - 15. kat" and "16. - 20. kat": 11 of the 326 floors in the
  saved pages, none in Zagreb. A floor is therefore a range, `floor` to `floorTo`, and the two are equal when the
  site gives one number. Sorting and "not below the first floor" read `floor`. "Not above the fourth" reads
  `floorTo`. The attics have numbers above every floor (potkrovlje 100, visoko potkrovlje 100.5, penthouse 101), in
  the order of Njuškalo's own filter, so no label of the sites is stored as null.
- **Placeholders.** A price of 1 is null on all three sites (the adapters already did this). An area of 1 m² and
  an earlier price of 1 are now null too.
- **Paid ads on Oglasnik.** The five "premium" ads of the nationwide page lead it, out of date order. The adapter
  marks them `promoted`, so they do not confuse the stop rule. Before, it marked none.
- **Nothing to change:** Njuškalo's list has no rooms (already read from the title), Index's rooms are 0 to 5,
  Oglasnik's third seller type "tvrtka" is not private, and cross-posting is a matter for dedupe.

### What this changed elsewhere

- `City`, `CitySource`, `District` and `LocationLevel` are gone. `Location`, `LocationKind`, `SourcePlace` and
  `PlaceRef` are new.
- `Listing` lost `city`, `district` and `neighbourhood` and got `place` and `floorTo`. The index on
  `(city_id, first_seen_at)` went with the column.
- `ListingData` has `places` where it had `district` and `neighbourhood`.
- `SourceAdapter`, `ListingStore`, `FetchNewest` and `FetchRun` take a `SourcePlace` where they took a `CitySource`.
- A replay now also finds or adds places, and stays idempotent.
- The map (in "Later") gets the point of a district from `location`, not from what Oglasnik says.
- Dedupe (in "Later") can compare locations across sites, which names could not do outside Zagreb.

## 4. Response archive

Every response that `parse()` reads is stored before anyone parses it, with any status, whether the parser can
read it or not. The listings are then a view of the archive: any stored response can be parsed again, at any time
and in any order, and the rows come out the same.

```text
fetchPage() ──> store: body file, then fetch_response row ──> parse() ──> listings and "parsed" mark, one transaction
                (committed here: nothing after this point can lose the response)
```

### The two tables

```php
// proto/src/Source/RunOutcome.php
namespace App\Source;

/** How a fetch run ended. A run without an outcome is still going, or its process died. */
enum RunOutcome: string
{
    /** Reached a listing older than the newest one of an earlier run. */
    case CaughtUp = 'caught_up';
    /** Reached the last page of the site's list: every listing the site has for the city was in this run. */
    case Exhausted = 'exhausted';
    /** Stopped at the page limit. Older listings may be unseen. */
    case Capped = 'capped';
    /** The site answered with a block or a captcha. */
    case Blocked = 'blocked';
    /** No answer: network, DNS, timeout. */
    case Failed = 'failed';
}
```

```php
// proto/src/Entity/FetchRun.php
namespace App\Entity;

/** One attempt to fetch the newest listings of one place from one site. Rows are never changed after finish(). */
#[ORM\Entity]
class FetchRun
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE, nullable: true)]
    public private(set) ?\DateTimeImmutable $finishedAt = null;

    #[ORM\Column(length: 16, nullable: true, enumType: RunOutcome::class)]
    public private(set) ?RunOutcome $outcome = null;

    /** Why the run is Blocked or Failed. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public private(set) ?string $error = null;

    /**
     * The newest bumpedAt among the listings of this run that are not promoted. Set only when the paging came to
     * its end (CaughtUp, Exhausted, Capped). The next run stops when it reaches a listing older than this.
     */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE, nullable: true)]
    public private(set) ?\DateTimeImmutable $newestBumpedAt = null;

    public function __construct(
        /** The watched place whose listings the run asked for. */
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'fetch_run_place')]
        public private(set) SourcePlace $place,
        #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE)]
        public private(set) \DateTimeImmutable $startedAt,
    ) {
    }

    public function finish(RunOutcome $outcome, \DateTimeImmutable $now, ?\DateTimeImmutable $newestBumpedAt = null, ?string $error = null): void
    {
        $this->outcome = $outcome;
        $this->finishedAt = $now;
        $this->newestBumpedAt = $newestBumpedAt;
        $this->error = $error;
    }
}
```

```php
// proto/src/Entity/FetchResponse.php
namespace App\Entity;

/**
 * One HTTP response of a run, stored before anyone parses it. The body is a file that ResponseArchive finds by
 * the site, the day of fetchedAt and bodySha256.
 */
#[ORM\Entity]
class FetchResponse
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    /** The time the listings in this response were seen. Whole seconds, because Listing compares with it. */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE)]
    public private(set) \DateTimeImmutable $fetchedAt;

    /** Null until a parser has tried, also after a crash between storing and parsing. */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE, nullable: true)]
    public private(set) ?\DateTimeImmutable $parsedAt = null;

    /** Null when the last try read every listing. Otherwise what failed: the whole response, or some of its listings. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public private(set) ?string $parseError = null;

    /** @param array<string, list<string>> $headers */
    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'fetch_response_run')]
        public private(set) FetchRun $run,
        #[ORM\Column(type: Types::TEXT)]
        public private(set) string $url,
        #[ORM\Column]
        public private(set) int $status,
        #[ORM\Column(type: Types::JSON)]
        public private(set) array $headers,
        #[ORM\Column(length: 64)]
        public private(set) string $bodySha256,
        \DateTimeImmutable $fetchedAt,
    ) {
        $this->fetchedAt = $fetchedAt->setTime((int) $fetchedAt->format('G'), (int) $fetchedAt->format('i'), (int) $fetchedAt->format('s'));
    }

    public function parsed(\DateTimeImmutable $now, ?string $error): void
    {
        $this->parsedAt = $now;
        $this->parseError = $error;
    }
}
```

Against the sketch:

| Sketch | Here | Why |
|---|---|---|
| `fetch_run (source, city_id)` | `fetch_run (place_id)`, a reference to the watched `source_place` | The place has the site, the id the site is asked for, and the depth that `parse()` needs. The reference says that it exists. |
| `outcome` | five cases, null while running | Each case is read by something: the stop rule (the three that end the paging), "gone" (`exhausted`), backoff (`blocked`, `failed`). |
| | `newest_bumped_at` on the run | The stop rule of the next run. See "Fetch state". |
| | `fetched_at` on the response | It is the time the listings in the response were seen. See "What a response may change". |
| `body_path` | left out | It follows from the site, the day of `fetched_at` and `body_sha256`. A stored path would be a second copy of the three. |
| `body_bytes` | left out | The file has its size. |
| `headers` | kept, without `Set-Cookie` | A block shows in the headers, and they cannot be fetched again. A cookie is a session with the site (Index's `indexoglasi`, Njuškalo's `__uzm*`): the fetch needs it for the next request, the archive does not. |
| zstd | gzip | See "gzip or zstd". |
| `parsed_at`, `parse_error` | kept | `parse_error` also holds the listings that were skipped, so "everything that needs a fixed parser" is one condition. |

### Store, then parse

```php
// proto/src/Source/ResponseArchive.php
namespace App\Source;

/**
 * Keeps every response: the body as a gzip file under $dir, the rest as a FetchResponse row.
 * It never sees a request, so no request header and no token can end up in it.
 */
final readonly class ResponseArchive
{
    public function __construct(
        private EntityManagerInterface $em,
        private Filesystem $files,
        private string $dir,
    ) {
    }

    /**
     * The file first, then the row, so a row always has its body. A file without a row is harmless.
     * The name is the hash of the body: storing the same body twice on one day writes one file.
     */
    public function store(FetchRun $run, RawResponse $raw, \DateTimeImmutable $now): FetchResponse
    {
        // Set-Cookie is a session with the site (Index's `indexoglasi`, Njuškalo's `__uzm*`), not a fact about the response.
        $headers = array_filter($raw->headers, static fn (string $name): bool => 'set-cookie' !== strtolower($name), \ARRAY_FILTER_USE_KEY);
        $response = new FetchResponse($run, $raw->url, $raw->status, $headers, hash('sha256', $raw->body), $now);
        if (!is_file($path = $this->path($response))) {
            $this->files->dumpFile($path, (string) gzencode($raw->body)); // writes a temporary file and renames it
        }
        $this->em->persist($response);
        $this->em->flush();

        return $response;
    }

    public function read(FetchResponse $response): RawResponse
    {
        $body = gzdecode($this->files->readFile($this->path($response)));
        if (false === $body || hash('sha256', $body) !== $response->bodySha256) {
            throw new \RuntimeException(\sprintf('The body of response %d is damaged.', $response->id));
        }

        return new RawResponse($response->url, $response->status, $response->headers, $body);
    }

    private function path(FetchResponse $response): string
    {
        return \sprintf('%s/%s/%s/%s.gz', $this->dir, $response->run->place->source->value, $response->fetchedAt->format('Y-m-d'), $response->bodySha256);
    }
}
```

```php
// proto/src/Source/ApplyResponse.php
namespace App\Source;

/**
 * Parses one archived response and brings the listings up to date with it. The fetch calls this right after
 * storing a response. The reparse command calls it for any stored response, in the order they were fetched.
 */
final readonly class ApplyResponse
{
    /** @param array<string, SourceAdapter> $adapters by the value of their Source */
    public function __construct(
        private EntityManagerInterface $em,
        private ResponseArchive $archive,
        private ListingStore $store,
        private array $adapters,
    ) {
    }

    /**
     * @return ?ParsedPage null when the parser could not read the response; the error is then on the response
     *
     * @throws SourceBlocked after recording it on the response
     */
    public function __invoke(FetchResponse $response, \DateTimeImmutable $now): ?ParsedPage
    {
        $place = $response->run->place;
        try {
            $page = $this->adapters[$place->source->value]->parse($this->archive->read($response), $place);
        } catch (\Throwable $e) {
            $response->parsed($now, $e::class.': '.$e->getMessage());
            $this->em->flush();

            return $e instanceof SourceBlocked ? throw $e : null;
        }

        // One transaction: the listings never hold half a response, and a response marked as parsed is in them.
        $this->em->wrapInTransaction(function () use ($response, $place, $page, $now): void {
            $this->store->save($place, $page->items, $response->fetchedAt);
            $response->parsed($now, [] === $page->skipped ? null : implode("\n", $page->skipped));
        });

        return $page;
    }
}
```

```php
// proto/src/Source/FetchNewest.php
namespace App\Source;

/** One run: fetches the pages of one watched place until it reaches what an earlier run has seen. */
final readonly class FetchNewest
{
    /** @param array<string, SourceAdapter> $adapters by the value of their Source */
    public function __construct(
        private EntityManagerInterface $em,
        private ResponseArchive $archive,
        private ApplyResponse $apply,
        private array $adapters,
    ) {
    }

    /** @param callable(): \DateTimeImmutable $clock */
    public function __invoke(SourcePlace $place, int $maxPages, callable $clock): FetchRun
    {
        // The newest listing of the last run whose paging came to its end. A run that died or was blocked
        // has none, so the next run pages past the point where that run stopped.
        $since = $this->em->createQuery('SELECT MAX(r.newestBumpedAt) FROM '.FetchRun::class.' r WHERE r.place = :place')
            ->setParameter('place', $place)
            ->getSingleScalarResult();
        $since = null === $since ? null : new \DateTimeImmutable((string) $since, new \DateTimeZone('UTC'));

        $run = new FetchRun($place, $clock());
        $this->em->persist($run);
        $this->em->flush();

        $adapter = $this->adapters[$place->source->value];
        $outcome = RunOutcome::Capped;
        $newest = null;
        try {
            for ($page = 1; $page <= $maxPages; ++$page) {
                $response = $this->archive->store($run, $adapter->fetchPage($place, $page), $clock());
                $parsed = ($this->apply)($response, $clock());
                if (null === $parsed) {
                    continue; // The parser is broken, so the place in the list is unknown. Keep archiving up to the limit.
                }
                $bumped = array_map(
                    static fn (ListingData $item): \DateTimeImmutable => $item->bumpedAt,
                    array_filter($parsed->items, static fn (ListingData $item): bool => !$item->promoted),
                );
                if ([] !== $bumped && (null === $newest || max($bumped) > $newest)) {
                    $newest = max($bumped);
                }
                if ($parsed->last) {
                    $outcome = RunOutcome::Exhausted;
                    break;
                }
                if (null !== $since && [] !== $bumped && min($bumped) < $since) {
                    $outcome = RunOutcome::CaughtUp;
                    break;
                }
            }
            $run->finish($outcome, $clock(), $newest);
        } catch (SourceBlocked $e) {
            $run->finish(RunOutcome::Blocked, $clock(), error: $e->getMessage());
        } catch (\Throwable $e) {
            $run->finish(RunOutcome::Failed, $clock(), error: $e::class.': '.$e->getMessage());
        }
        $this->em->flush();

        return $run;
    }
}
```

What is left behind when the process dies, and what the next run makes of it:

| Dies | Left behind | Next |
|---|---|---|
| while writing the body | a temporary file | Nothing points to it. Thinning removes it with its day. |
| after the body, before the row | a body file without a row | The same. A later response with the same body reuses the file. |
| after the row, before parsing | a response with `parsed_at` null | The reparse command reads it (`prove.php`: "a crash between storing a response and parsing it"). |
| while saving listings | nothing: the transaction rolls back | The response still has `parsed_at` null. |
| anywhere in a run | a run with `outcome` null | It has no `newest_bumped_at`, so the next run does not stop early because of it. |

One run per site at a time (Symfony Lock): two parallel runs of one site could add the same place or the same
listing twice, and a unique index would fail one of them. It is also what the sites' rate limits ask for.

### What a response may change in a listing

`save()` gets the time the response was fetched, never the time of parsing. `Listing::observe()` compares it with
`lastSeenAt`, and that comparison is the whole rule:

| The response was fetched | When it happens | `firstSeenAt` | `lastSeenAt` | Other columns | `previousPriceEur`, `priceChangedAt` |
|---|---|---|---|---|---|
| after `lastSeenAt` | every fetch; a replay that catches up in order | stays | moves to the response | taken from the response | set when the price differs, dated at the response |
| at `lastSeenAt` | the latest response of a listing, parsed again: a fixed parser, a new column | stays | stays | taken from the response | stay |
| before `lastSeenAt` | a response that failed or was pending, parsed after later ones | moves back to the response, if earlier | stays | stay | stay |
| (no row yet) | the first response with the listing, live or replayed | the response | the response | taken from the response | the site's own earlier price, no date |

`publishedAt` takes the earliest known value in every case.

So a replay never invents a sighting at the time of the replay, never brings an old state back, and never dates a
price change at the time of parsing. `prove.php` shows each line: a response that failed at 10:00 and is parsed at
10:30 gives a listing first seen at 10:00 and a price change dated 10:00. A response that failed at 11:00 and is
parsed after the 12:00 fetch only moves `firstSeenAt` back to 11:00. Parsing all responses again, in order or in
reverse, changes nothing. Emptying two columns and parsing all responses again fills them and changes nothing else.

Two things the rule does not do. A price change that a late-parsed response would have shown is dated at the first
later response that was parsed, not at the true hour (the 12:00 case in `prove.php`). And a parser fix that changes
how a price is read corrects `priceEur` from the latest response, but not a `previousPriceEur` that the old parser
got wrong.

### The reparse command

One command, `app:responses:parse`, that calls `ApplyResponse` for stored responses in the order of their ids:
`--pending` (`parsed_at IS NULL`), `--failed` (`parse_error IS NOT NULL`) or `--all` (a new column). It is
`ApplyResponse` and nothing else, so the fetch and the replay cannot drift apart. Measured: 12 to 16 ms a response over
the 11 responses of `prove.php` (three runs), of which parsing takes 32 ms for an Oglasnik page, 1.5 ms for Index
and 0.7 ms for Njuškalo. A year of one city is about 35,000 responses, so `--all` takes about 8 minutes (an
estimate from 14 ms, on this machine).

### Does `listing_raw` stay?

No, and no pointer replaces it.

- **Not as a cache.** Its job was to give a field back later. The archive does that for everything a site sent,
  not only for what an adapter chose to keep, and it does it when the parser was the broken part. A second raw
  store would have to be written by the same parser that the archive protects against.
- **Not a pointer either.** "The response a listing was last seen in" is `fetch_response.fetched_at =
  listing.last_seen_at` for the listing's site. A foreign key from `listing` to `fetch_response` would say
  the same thing twice, and it would stand in the way of deleting old responses.
- **What this costs.** After thinning, a listing that was last seen before the horizon keeps its columns, but a
  column added later stays null for it: its response is gone. Such a listing has not been on the first pages of
  its site for that long. If that is not acceptable, `listing_raw` comes back as a new table, filled from the
  archive before the first thinning. Until thinning exists, nothing is lost.

### Fetch state

All of it is read from `fetch_run`. No row is ever updated to hold state.

- **since** (where the next run may stop): `MAX(newest_bumped_at)` over the runs of the watched place. Only a run
  whose paging came to its end has a value, so a run that died or was blocked after page 1 cannot hide page 2.
  This replaces the earlier rule that looked for a known listing with the same `bumpedAt`: that rule needed the
  listings to be saved, and now a response can wait unparsed. The run stops at a listing that is *older* than
  since. Bulk renewals do not fool it: 87 of the 100 newest Oglasnik ads were renewed within nine seconds, and a
  rule of "a page with no new listing" would stop in front of a new private ad behind them.
- **backoff**: the last runs of the site, newest first. A `blocked` or `failed` run and its `finished_at` say when
  not to try again, and the number of such runs in a row says for how long.
- **gone**: a run with outcome `exhausted` saw every listing the site has for the place. A listing of that site,
  in a place below the searched one, with `last_seen_at` before that run's `started_at` is gone. The newest-first runs never prove this, so
  it needs a full run now and then. No column until a screen needs it.
- **enabled**: the one thing a person sets. It is `source_status (source, enabled)`, later.

### Files or a BLOB in SQLite

Files, in `var/data/responses/<source>/<day>/<sha256>.gz`, inside the same Docker volume as the database.

Measured with `proto/bench-archive.php`: 90 days of one city (8,640 bodies with the real gzip sizes, 464 MiB),
5 rounds, the order of the sides alternated, load average 3.4 on 4 cores.

| | write, ms a body | read, ms a body | after deleting the oldest 30 days | to give the space back |
|---|---|---|---|---|
| files | 0.086 (0.085 to 0.087) | 0.017 | 309 MiB | nothing to do |
| BLOB | 0.113 (0.110 to 0.115) | 0.018 | still 456 MiB | `VACUUM`, 1.07 s, rewrites the whole file |
| BLOB, `auto_vacuum = INCREMENTAL` | 0.114 (0.114 to 0.116) | 0.018 | still 456 MiB | `PRAGMA incremental_vacuum`, 0.36 s |

Speed does not decide it: both are a thousand times faster than anything the app would notice at about 100
responses a day. The folder is on tmpfs, so these times are CPU and system calls and say nothing about the disk
of the real volume (ZFS, not measured). What decides it is operation:

- The database stays small (the listings of Zagreb are a few MB), so copying it, opening it with `sqlite3` and
  DBAL's table rebuilds stay fast. With BLOBs it grows by 1.9 GB a year for each city.
- Thinning is deleting day folders. With BLOBs the file does not shrink until a vacuum, and `auto_vacuum` has to be
  chosen before the first table exists.
- A body can be read with `zcat`, and a test can take one as its fixture.

The price of files is that a row and its file are not one transaction. The order "file, then row" and the hash in
the name cover it (the table of crashes above).

### gzip or zstd

gzip, level 6, for now. Measured on one saved response per site:

| Response | raw | gzip -6 | zstd -3 | zstd -19 |
|---|---|---|---|---|
| Oglasnik page | 1,780 KB | 166 KB | 126 KB | 107 KB |
| Index page | 69 KB | 23 KB | 23 KB | 20 KB |
| Njuškalo page | 131 KB | 8 KB | 7 KB | 6 KB |
| one run: 1 + 2 + 1 pages | 2,050 KB | 220 KB | 178 KB | 153 KB |
| one city, hourly, a year | | 1.9 GB | 1.6 GB | 1.3 GB |

zstd saves 19% at level 3. It needs `ext-zstd`, which is not in the Docker image and not in the PHP on this
machine (`php -m`). zlib is in both. The file name ends in the codec, so a later switch touches only new files.
The Oglasnik page is three quarters of the archive.

Hourly pages of one site mostly repeat each other, but a body is rarely byte-equal to an earlier one, so the hash
saves little space. It is kept for what else it gives: a file name that needs no id, a write that can be repeated,
and a check on read. The first pairs that could be compared: Oglasnik's Zagreb page, fetched twice 29 minutes
apart, has 98 of its 100 listings in common and is not byte-equal. Index's page 1, which is all promoted ads, came
back byte-equal after 14 minutes. `proto/series.php` will count this over the 24-hour series.

### What is archived, and personal data

Archived: every response that `parse()` reads, with any status, so also a block page. Not archived: Njuškalo's
token response (a credential and no listing), Index's 202 answer that only names the next URL, `Set-Cookie`
headers, and anything of a request. `ResponseArchive` is given a response and nothing else, so a request header or
a token cannot reach it.

The archive holds what the sites sent, so it holds names and phone numbers. That is within docs/pravno.md (nothing
is shown or published), and it overrides rule 6 of NOTES.md ("do not store phone numbers or seller names by
default"). Alen should confirm this. The bodies stay in `var/data`, and a body that becomes a test fixture is
scrubbed first. Thinning also limits how long they are kept.

### Thinning, later

Delete the `fetch_response` rows older than N days and their day folders. `fetch_run` rows stay: they are small and
they are the fetch history. Nothing points to a response, so nothing else changes. At 220 KB a run, 90 days of one
city are about 0.5 GB.

### What the archive changed elsewhere

- `listing_raw`, `ListingData::$raw` and the two rules about raw (self-contained, no contact data) are gone.
  Adapters no longer cut anything out of what they store.
- `Listing` and `ListingStore` take `$at`, the time of the response. No clock is read on the way from a response
  to a row.
- `ListingStore::caughtUp()` is gone. The stop rule reads `fetch_run`. A response is one transaction. Before, a
  whole run was one, to protect the old stop rule.
- `SourceAdapter::fetchPage()` returns the response unparsed, and `parse()` reads a response instead of one item.
- `source_status` shrinks to `enabled`.
- The rule of "Later" ("what waits") now names the archive instead of the payload.
- The detail fetch of "Later" stores its responses in the same archive instead of a `listing_raw.detail` column.
  `parse()` knows a detail response by its URL, so `fetch_response` needs no column for it.

## 5. Now: the schema

This is what Doctrine generates for the mapping above (`proto/var/schema.sql`, shortened: the foreign keys are
written inline here, without their names and without `NOT DEFERRABLE INITIALLY IMMEDIATE`). Doctrine also adds an
index per foreign key.

```sql
CREATE TABLE location (
    id        INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
    parent_id INTEGER      DEFAULT NULL REFERENCES location (id),
    kind      VARCHAR(16)  NOT NULL,             -- LocationKind
    name      VARCHAR(255) NOT NULL,
    ref       VARCHAR(255) NOT NULL              -- where it comes from: dgu:<local id>, osm:r<id>, osm:n<id>, manual:<slug>
);
CREATE UNIQUE INDEX ON location (ref);

CREATE TABLE source_place (
    id          INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
    source      VARCHAR(16)  NOT NULL,           -- Source
    external_id VARCHAR(255) DEFAULT NULL,       -- the site's id; null when the site's list gives a name only
    name        VARCHAR(255) NOT NULL,
    parent_id   INTEGER      DEFAULT NULL REFERENCES source_place (id),
    location_id INTEGER      NOT NULL REFERENCES location (id),
    mapped      BOOLEAN      NOT NULL,           -- false: the unmapped list
    watched     BOOLEAN      NOT NULL            -- true: the fetch asks the site for this place
);
CREATE UNIQUE INDEX ON source_place (source, external_id);

CREATE TABLE listing (
    id                 INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
    source             VARCHAR(16)  NOT NULL,
    external_id        VARCHAR(255) NOT NULL,
    place_id           INTEGER      NOT NULL REFERENCES source_place (id),
    url                CLOB         NOT NULL,
    title              VARCHAR(255) NOT NULL,
    price_eur          INTEGER      DEFAULT NULL,
    previous_price_eur INTEGER      DEFAULT NULL,
    price_changed_at   DATETIME     DEFAULT NULL,
    area_m2            DOUBLE PRECISION DEFAULT NULL,
    rooms              DOUBLE PRECISION DEFAULT NULL,
    floor              DOUBLE PRECISION DEFAULT NULL,
    floor_to           DOUBLE PRECISION DEFAULT NULL,
    private_seller     BOOLEAN      NOT NULL,
    photo_url          CLOB         DEFAULT NULL,
    published_at       DATETIME     DEFAULT NULL,
    bumped_at          DATETIME     NOT NULL,
    first_seen_at      DATETIME     NOT NULL,
    last_seen_at       DATETIME     NOT NULL
);
CREATE UNIQUE INDEX ON listing (source, external_id);   -- the identity; also serves the lookup of the write path

CREATE TABLE fetch_run (
    id               INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
    place_id         INTEGER     NOT NULL REFERENCES source_place (id),
    started_at       DATETIME    NOT NULL,
    finished_at      DATETIME    DEFAULT NULL,
    outcome          VARCHAR(16) DEFAULT NULL,           -- RunOutcome
    error            CLOB        DEFAULT NULL,
    newest_bumped_at DATETIME    DEFAULT NULL
);

CREATE TABLE fetch_response (
    id          INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
    run_id      INTEGER     NOT NULL REFERENCES fetch_run (id),
    url         CLOB        NOT NULL,
    status      INTEGER     NOT NULL,
    headers     CLOB        NOT NULL,                    -- JSON
    body_sha256 VARCHAR(64) NOT NULL,
    fetched_at  DATETIME    NOT NULL,
    parsed_at   DATETIME    DEFAULT NULL,
    parse_error CLOB        DEFAULT NULL
);
```

`listing.source` repeats `place.source`. It stays because the identity of a listing is `(source, external_id)`,
and a unique index cannot reach into another table. `Listing` sets it from the place and never changes it.

No index on price, rooms, area or `first_seen_at`, and none on `fetch_response.fetched_at`: Zagreb has about 3,950
listings on Njuškalo and 2,900 on Index, a year of one city is about 35,000 responses, and a scan is fast at these
sizes. Add one when a measured query needs it.

The seed of the sites' side for Zagreb and one more city. Zagreb is at the county level of every site, the other
cities are one below:

| source | external_id | name | parent | location (ours) | watched |
|---|---|---|---|---|---|
| oglasnik | `7442` | Grad Zagreb | | city Zagreb | yes |
| index | `056b6c84-e6f1-433f-8bdc-9b8dbb86d6fb` | Grad Zagreb | | city Zagreb | yes |
| njuskalo | `1153` | Grad Zagreb | | city Zagreb | yes |
| oglasnik | `3920` | Osječko-baranjska | | county | no |
| oglasnik | `4122` | Osijek | `3920` | city Osijek | yes |
| njuskalo | `1160` | Osječko-baranjska | | county | no |
| njuskalo | `1451` | Osijek | `1160` | city Osijek | yes |

Index has the same two rows for Osijek, with the GUIDs of its `lokacije.json`.

### What SQLite needs from the app (measured in `proto/`)

```php
// proto/src/Doctrine/ConfigureSqlite.php
namespace App\Doctrine;

/**
 * What every connection to the SQLite file needs. The fetch writes while requests read:
 * WAL lets them, NORMAL is the durability that WAL is meant to run with, and a writer waits for a lock for
 * five seconds before it fails. SQLite checks foreign keys only when a connection asks for it.
 */
final class ConfigureSqlite implements Middleware
{
    public function wrap(Driver $driver): Driver
    {
        return new class($driver) extends AbstractDriverMiddleware {
            public function connect(#[\SensitiveParameter] array $params): Connection
            {
                $connection = parent::connect($params);
                $connection->exec('PRAGMA foreign_keys = ON');
                $connection->exec('PRAGMA journal_mode = WAL');
                $connection->exec('PRAGMA synchronous = NORMAL');
                $connection->exec('PRAGMA busy_timeout = 5000');

                return $connection;
            }
        };
    }
}
```

1. **One middleware sets up every connection.** SQLite checks foreign keys only when the connection asks, and the
   other three pragmas let the fetch write while requests read. DoctrineBundle tags a DBAL middleware by
   autoconfiguration (read in the bundle's source, not run in the app). WAL keeps two more files beside the
   database, in the same volume: a backup copies all three, or checkpoints first.
2. **Every foreign key has a name, and `doctrine.orm.use_schema_editor_api` is `true`.** ORM 3.8 asks for the
   option with a deprecation, and ORM 4 has nothing else. With it the ORM creates foreign keys without names, and
   DBAL 4.6 then reports a table with two of them as changed on every diff
   ([doctrine/dbal#7630](https://github.com/doctrine/dbal/issues/7630)). Measured: `source_place` was rebuilt by
   an 8-statement diff right after `createSchema()`, and with `foreignKeyName` on every `JoinColumn` the diff is
   empty. `prove.php` checks this first. In the app it belongs in a test, so that a new association without a name
   fails the build.
3. **No `ON DELETE CASCADE` in this schema.** DBAL changes a SQLite table by rebuilding it: copy, `DROP TABLE`,
   create, copy back. With foreign keys on, `DROP TABLE fetch_run` would delete every `fetch_response` row through
   a cascade, and the migration reports success (`proto/rebuild.php`). Without the cascade the same migration
   fails instead, which is the safe outcome.
4. **Later features do not rebuild a table.** Adding a plain nullable column is an in-place `ALTER TABLE`. Adding
   a column with a foreign key, or changing a column, is a rebuild (`proto/check.php`). So a later feature that
   needs a reference gets a table of its own that points to the old one ("Later"). If a rebuild of a referenced
   table is ever needed, the migration starts with `PRAGMA defer_foreign_keys = ON`, which makes it pass and
   keeps the rows (`proto/rebuild.php`, [doctrine/dbal#7647](https://github.com/doctrine/dbal/issues/7647)).
5. **Every table has its own `id`.** SQLite reads a primary key that is a single integer foreign key back as
   autoincrement, so every `doctrine:migrations:diff` wants to rebuild the table. A table that belongs to one
   listing has an `id` and `UNIQUE (listing_id)`.

## 6. How each source maps

"n of m" counts are from the Zagreb responses that `prove.php` parses: 100 Oglasnik ads (one page), 48 Index ads
(pages 1 and 2) and 30 Njuškalo ads (the app's API). A count "of 72" is from `prototype/out/index.json`, the
decoded first three pages of Index. Counts over all five cities are from `php prototype/inventory.php`.

| Field | Oglasnik: `ad` in the list page | Index: item of `ads` | Njuškalo: `ad` of `ad-browse` |
|---|---|---|---|
| `externalId` | `id` | `code`. The GUID `id` stays in the archive. | `id` |
| `url` | `https://oglasnik.hr` + the `<a href>` of the listing in the HTML. The object has none. | `https://www.index.hr/oglasi` + `url` | `webUrl` |
| `title` | `title` | `title` | `title` |
| `places` | the entries of `location[]` after the searched place, each with `id` and `name` | `cityId`/`cityName` and `settlementId`/`settlementName`, without the levels at and above the searched place | `location` split at the first `" - "` and reversed, without the city when the city was searched. Names only. |
| `priceEur` | `price.value`. 0 and 1 are placeholders: null. | `price`. 1 is a placeholder: null. | `price`. Null when 1, or when `isPriceOnRequest` or `hidePrice` (never seen in 155). |
| `previousPriceEur` | none | `previousPrice` (7 of 48). 1 is a placeholder here too: null. | none |
| `areaM2` | parameter `re_total_area` (100). 1 is a placeholder: null. | `summary.area` (48) | highlight `livingArea`, label `"66.5 m²"` (30) |
| `rooms` | parameter `re_flat_room_number`: `garsonijera`, `2-sobni`, `5-sobni i više` (100) | `summary.numberOfRooms`, an integer 0 to 5 (48) | **not in the list.** From the title when it names them (17 of 30), else null. The detail has "Broj soba". |
| `floor`, `floorTo` | parameter `re_floor_number` (79 of 100), also a range: "6. - 10. kat" | **not in the list** (0). The detail has a number whose meaning is not known yet. | the `abstract[]` entry that reads as a floor (30), also "Potkrovlje" and "Penthouse" |
| `privateSeller` | `user.type` is `privatni korisnik` (1 of 100). `trgovina` and `tvrtka` are not. | not `legalEntity` (33 of 48) | included `ad-user`: `isAdOwnerResidentialSeller` (15 of 30) |
| `photoUrl` | `media[0].listing` | `…/oglasi/api/image/direct/` + `images[0]` | `mainImage` → `browseVariation` → `url` |
| `publishedAt` | never: `publish` is not the first publication (see below) | `postedTime`, unless it equals `renewalTime` (31 of 48) | `firstCreatedAt` (30) |
| `bumpedAt` | `sort_date` | `renewalTime`, or `postedTime` when it is null | `createdAt` |
| `promoted` | `product` is not `osnovni` (0 of 100 for Zagreb, 5 of 100 nationwide) | `isPromoted` (27 of 48) | false. The API list has none: 30 of 30 are in order. |
| `ParsedPage::$last` | this page number times 100 reaches `"total"` | `listing.nextPage` is null | `links.next` is null |

**Places.** See "Locations". All three sites keep a county > city > settlement tree and put Zagreb at the county
level, with its districts as "cities" and a third level below them. For any other city the districts are the
leaves. Njuškalo's `location` is "settlement - level above", and names of the level above contain `" - "`
themselves ("Vrbani - Trešnjevka - Jug"), so the adapter splits at the first one. None of the 294 settlement
names that Njuškalo has for Split, Rijeka, Osijek and Zadar contains `" - "`.

**Rooms and floor scales.** `rooms`: 0 is a studio, halves are allowed, 5 means "5 or more". `floor` and
`floorTo`: -1 suteren, 0 prizemlje, 0.5 visoko prizemlje, n for the n-th floor (1 to 99), 100 potkrovlje, 100.5
visoko potkrovlje, 101 penthouse, and two different numbers for a range. `Labels::FLOORS` is the one table of
the named floors, for reading a label and for showing one. `Labels` maps the sites' words to both scales.

**Renewals.** A renewed ad keeps its id on all three sites, so it stays the same `Listing`: `bumpedAt` moves and
`firstSeenAt` does not. The first publication is another matter:

- Njuškalo's API always gives it (`firstCreatedAt`).
- Index gives it in the list only until the first renewal. After that, `postedTime` is the renewal (33 of 33 renewed
  ads that are not promoted, of 72). Promoted ads keep the real `postedTime` (12 of 12). `observe()` therefore
  never clears a known `publishedAt`.
- Oglasnik never gives it. `publish` equals `sort_date` on most ads and is some hours before it on the rest (15 of
  100 in Split, 3 of 60 in Zadar, 1 of 18 in Velika Gorica; 2 of 100 in Zagreb are 20 days before), also on ads
  with old ids. It is the time of an earlier renewal, so `publishedAt` stays null for Oglasnik.

**Promoted listings.** Index puts them first even when sorted by newest (24 on page 1, 3 on page 2), with old
dates, and Oglasnik does the same with its "premium" ads. They are stored like any other listing: the key makes
that idempotent. `promoted` is not a column. It only keeps them out of the stop rule, because they are not in date
order. A promoted ad that we have never seen gets
`firstSeenAt` = the time of that response, although it can be a year old. `bumpedAt` and `publishedAt` let the UI
tell "new on the site" from "new to us".

**Price changes.** When a later response has another price, `observe()` moves the old price to `previousPriceEur`
and sets `priceChangedAt` to the time of that response. Both prices must be known: a price that disappears or
appears is not a change. Index also reports a drop that happened before we saw the listing. That fills
`previousPriceEur` on the first sighting, and `priceChangedAt` stays null. Only the last change is kept
(model-rationale.md, "Price history").

**Njuškalo's website** (the fallback) gives the same `ListingData` with less: `priceFormatted` is text, there is no
first publication, and `promotedListings[]` are promoted. Its responses are HTML, so `parse()` tells the two kinds
apart by the URL of the response.

## 7. Later, without reshaping

The rule that decides what waits: **a value that the archive can give back is not stored until a screen needs
it.** Adding it later is a nullable column plus `app:responses:parse --all` ("Response archive"). After thinning
this holds for the listings seen since the horizon. A value that only exists at the moment we look (`firstSeenAt`,
`lastSeenAt`, a price change, the outcome of a run) is stored from the first day.

The rule for the shape of a later feature: **a plain column goes on the table it describes, and anything with a
reference gets a table of its own.** A column with a foreign key would rebuild `listing` on SQLite, and
`fetch_response` is the one table that must never be at risk. The later features are written as entities in
`proto/later/Entity/`, and `proto/later.php` asks Doctrine for the migration from today's schema to all of them at
once:

```text
8 new tables      user, listing_mark, listing_photo, flat, flat_listing, listing_detail, source_status,
                  location_boundary
10 indexes        all on the new tables
5 plain columns   listing.lat, listing.lon, listing.location_precision, location.lat, location.lon
0 other           no table is dropped, copied or rebuilt
```

It runs in a transaction with foreign keys on and no pragma, the rows of today's tables are unchanged, and the
diff after it is empty (`proto/var/later.out`).

**Map.** Three nullable columns on `listing`, set together or not at all by one method, and two on `location` for
the bubble, filled by the import that seeds the tree. The outline of a county, a city or a district is
`location_boundary (id, location_id, geojson)` with `UNIQUE (location_id)`: a table of its own, so that no query
for a location reads the large text. A neighbourhood has no row there. Index's list has `latitude`, `longitude` and
`isPreciseLocation` (69 of 72 have a point, 5 are exact), so parsing the archive again fills them. Oglasnik has
no point for the flat, only the centre of each level of `location[]`, which the map does not need. Njuškalo has
the point in the detail only (approximate, radius 500 m). A listing without a point is counted in the bubble of
its location.

**Detail fetch** (Njuškalo's rooms, point and gallery; Index's floor): `listing_detail`, one row per listing with
its own `id` and `UNIQUE (listing_id)`. `listing` holds what the list says and `listing_detail` what the detail
says, each a view of its own kind of response, so neither overwrites the other and both replay the same way. A
screen that wants the best value takes `COALESCE(listing.rooms, listing_detail.rooms)`. A detail response is
archived like a list page, and `parse()` knows it by its URL, so `fetch_response` gets no column. The adapters
that have a detail get a second, optional interface.

**"Novo za pregled".** `user` (Symfony Security) and `listing_mark (id, user_id, listing_id, mark, marked_at)` with
`UNIQUE (user_id, listing_id)`. `Mark` is `saved`, `hidden` or `later` (Z, N, K), and no row means unseen. The
review queue is: no row, or `later`, or `saved` with `listing.priceChangedAt` after `markedAt`. The shortlist is
`saved`.

**Photo collage.** `listing_photo (id, listing_id, position, url)` with `UNIQUE (listing_id, position)`, and
`ListingData::$photoUrl` becomes a list. `listing.photo_url` stays the cover, so the table view needs no join.
Oglasnik's list has 6 to 30 photos per ad and Index's 1 to 20, both already in the archive. Njuškalo's list has
one, and the rest is in the detail.

**Dedupe.** `flat (id)` and `flat_listing (id, flat_id, listing_id)` with `UNIQUE (listing_id)`: a listing is in one
flat at most, and a listing with no row is a flat of its own, so nothing is written until the matcher finds a
pair. The table view shows one row per flat, with its other listings as extra links. A flat is new when its
earliest `firstSeenAt` is, so a re-post under a new id is not new, and a mark on one listing of a flat counts for
the flat. The matcher is future work. Its inputs are in the model (location, area, rooms, floor, price, seller
type), in later columns (point, a hash per photo in `listing_photo`) and in the archive (seller id, description).
It must also match within one site: in the 100 Oglasnik ads of `oglasnik.json`, three groups share title, price
and area under different ids.

**Per-source fetch state.** "Response archive", "Fetch state": it is `fetch_run` already. The one switch a person
sets is `source_status (source, enabled)`. Njuškalo's token and cookies last six hours and belong in Symfony
Cache. Its fingerprint must be stable per installation, so it can be derived from `APP_SECRET`.

**A fourth site.** A case in `Source`, an adapter class and its watched `source_place` rows. No migration, because
no `CHECK` names the sites.

## Files

| File | What it is |
|---|---|
| `proto/verify.sh` | runs everything below and says which passed |
| `proto/src/Entity/`, `proto/src/Source/`, `proto/src/Doctrine/` | the types of this document, in the app's namespaces |
| `proto/later/Entity/` | the entities of the later features |
| `proto/bootstrap.php` | the entity manager of every script: schema editor API on, the SQLite middleware |
| `proto/Seed.php` | the locations of a city from the extracts in `prototype/out/locations/`: a small part of the import |
| `proto/doc.php` | keeps the code blocks of this document equal to the files; `verify.sh` runs it with `--check` |
| `proto/prove.php` | schema and its empty diff, parsing of the saved responses, fetch runs through the archive, mapping of places, replays, constraints. Output: `proto/var/prove.out` |
| `proto/later.php` | the migration from today's schema to all later features. Output: `proto/var/later.out` |
| `proto/cities.php` | places one level below the county, and every floor label, on seven cities. Output: `proto/var/cities.out` |
| `proto/series.php` | the hourly series through the fetch loop, on the rounds that exist. Output: `proto/var/series.out` |
| `proto/bench-archive.php` | bodies as files or BLOBs. Output: `proto/var/bench-archive.out` |
| `proto/check.php` | what happens to a `CHECK` constraint, and what adding a foreign-key column does. Output: `proto/var/check.out` |
| `proto/rebuild.php` | what a table rebuild does to referencing rows. Output: `proto/var/rebuild.out` |
| `proto/var/schema.sql` | the schema exactly as Doctrine writes it |

The scripts load `/home/alen/najam-stanova/vendor` and read `prototype/out/`. They write only into `proto/var/`,
print counts, floor labels and place names of the sites and never listing text, and they delete their databases
and archives when they end.
