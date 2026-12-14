# Data model

The result of the arena (Fable as the base, with grafts from Opus and Neon). `proto/` in this document is `prototype/model/proto/`; `./prototype/model/proto/verify.sh` runs every check. The reasons are in [model-rationale.md](model-rationale.md).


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

The locations come from OpenStreetMap only (Alen's decision). "Locations", under "Where the tree comes from", says
which OpenStreetMap object is which kind of location, what `location.ref` looks like, and what the committed
extracts lack. `prove.php` builds its tree for Zagreb and Osijek from those extracts (`proto/Seed.php`).

One input is still on its way, and it has a seam:

- **The 24-hour series of Zagreb pages.** `proto/series.php` plays whatever rounds are in `prototype/out/series/`
  through the real fetch loop and reports what the stop rule and the hash of the body did. Two rounds exist now
  (`proto/var/series.out`), which is too few to conclude from.

## The review

An independent review (GPT 6.3 Astra) broke the model in nine places, each with a probe script. All nine are
fixed, and each probe's scenario is now a check in `prove.php` under "review N".

| # | What failed | What changed | In the shape |
|---|---|---|---|
| 1 | A run that ended at its page limit moved the watermark, so listings on later pages were skipped for good | Only a run that reached the watermark or the last page moves it. The first run of a place is a `baseline`. Capped runs are counted, and the next run gets more pages | `fetch_run.outcome` has `baseline`; `newest_bumped_at` is null for a capped run |
| 2 | Responses parsed out of order turned a price rise into a drop, and a hidden price left a stale mark | The price pair is read off ordered price points. The contract is narrowed ("Response archive") | new table `price_point` |
| 3 | Newest-first runs never read an old listing again | Reconcile runs read pages whatever the watermark, from where the last one stopped | `fetch_run.mode`, `from_page`, `to_page` |
| 4 | A run that reached the last page with a skipped record made listings look gone, and one malformed id lost the page | Nothing infers that a listing is gone. An error message is built without reading the bad value again | none |
| 5 | A second writer made Doctrine close the entity manager, and the run could not even record its failure | A transaction takes the write lock when it begins. A busy database is tried again with a new manager. A failure is recorded by a new manager with the first error | none |
| 6 | The archive holds contacts, in files that others could read | Folders `0700`, bodies `0600`, never under `public/`, and a retention of 30 days by default | `fetch_response.purged_at` |
| 7 | Two responses of one second both counted as the latest, and a body stored after midnight was not found again | Responses are ordered by time and id, and the listing refers to its last response. Times are UTC before the path is made | `listing.last_response_id` |
| 8 | A place was mapped by name under an unmapped parent; `osm:w` was refused; a page of another city was taken as the searched one | The rule needs a mapped parent. Ways are accepted. A record outside the searched place is refused | `location.ref` accepts `osm:w<id>` |
| 9 | A damaged body file with the right name blocked its replacement, and an unreadable body was blamed on the parser | A file is checked before it is trusted. An unreadable body fails the run and leaves the response unparsed | none |

Also from the review and from the screenshots of the sites (docs/research/providers.md):

- A point outside Croatia, such as Index's (1, 1), is a placeholder and becomes null. `listing` has `lat`, `lon`
  and `location_precision` now, because the list of Index gives them.
- **`priceEur` is a rent for a month.** Index also has rents for a day ("80 €/dan", `rentPriceType`). All 222
  saved Index ads have the value 1, a month. An ad with another value gets no `priceEur`: a rent for a day
  among monthly rents would be the cheapest flat in the table. The period is not stored.
- **`rooms` is a lower bound.** Njuškalo's "Soba: 3-3.5" is 3 and "Soba: 4+" is 4, as "5-sobni i više" is 5.
  Oglasnik's field rounds a half room down where the title says "2,5s": that fits the same meaning.
- **A structured field wins over the title, always.** A title says 82,20 m² where the field says 69,66, and
  "peterosoban" where the field says four rooms. No adapter reads a title when the site gives the field. The one
  value that comes from a title is Njuškalo's `rooms`, because its list has no such field, and the detail
  replaces it ("Later", the enrichment stage).
- The pooling of list and detail is a view, `listing_effective`, not a merge when a response is saved ("Later").

Not fixed, and why: Njuškalo's list names a place as "settlement - district" in one string, and one settlement
of Zagreb has `" - "` in its own name ("Gate - Gmajna"). The split at the first `" - "` reads it wrong. The page
of the listing has the path with commas, so the enrichment stage reads it right. Until then such a listing has
an unmapped place that a person sees on the list, and the rule no longer maps anything below it by name.

## How it was verified

The "now" part of this document is code in `proto/`, set up as the app should be (`proto/bootstrap.php`).
`php proto/prove.php` creates the schema with the installed Doctrine ORM 3.8.0 and DBAL 4.6.0 on SQLite 3.55.0. It
then plays fifteen fetch runs over the saved responses of the three sites for Zagreb and Osijek (the Oglasnik HTML,
the Index turbo-stream pages, the Njuškalo JSON), maps places to locations, breaks and fixes a parser, replays the
scenarios of the review on databases of their own, and runs 83 checks. All of them pass (`proto/var/prove.out`). PHPStan at level max with phpstan-doctrine reports no errors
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
| `ListingRaw` in its own table | removed (archive) | The archive holds every response whole, so a second copy per listing is not needed to get a field back. "Response archive" says what this costs with retention. |
| Index identity is `code` | kept | |
| `rooms` float, `priceEur` int | kept | No list has a half room in the samples, but the float costs nothing. `5.0` means "5 or more" on all three sites. |
| `?string $floor` | `?float $floor` and `?float $floorTo`, on a scale (locations) | The column is sortable in the UI, and text sorts "10. kat" before "2. kat". Two numbers because Oglasnik gives ranges such as "6. - 10. kat". Every label of the sites has a number, the attics too. |
| `?bool $privateSeller` | `bool`, not null | All three lists give it for every listing, and it is the filter the README asks for. |
| `postedAt`: "the site's date (often the last renewal)" | `bumpedAt` and `publishedAt` | One column with two meanings makes every reader ask which site the row is from. |
| `firstSeenAt`, `lastSeenAt`, `previousPriceEur`, `priceChangedAt` | kept. The last two are read off the new `price_point` table (review) | Two columns cannot say what the price before was when responses arrive out of order or a price is hidden for a while. |
| `fetchNewest(string $cityExternalId): list<ListingData>` | `fetchPage(SourcePlace, int $page): RawResponse` and a pure `parse(RawResponse, SourcePlace): ParsedPage` (archive) | Fetching and parsing are two steps with the archive between them. The rule for when to stop paging is the same for all sites and lives in one place. |
| `ListingStore::save(City, Source, ..., $now)` | `save($em, FetchResponse, ...)` (archive, locations, review) | The searched place carries its site, so a city and a site that do not belong together cannot be passed. The response gives the place that was searched, the time and the place in the order of responses, so parsing it again gives the same rows. |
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
 * County is a županija (admin_level 4 in OpenStreetMap). City is a unit of local self-government, a grad or an
 * općina (admin_level 7), not a settlement. A settlement inside a city (admin_level 8: Sesvete in Zagreb, Stobreč
 * in Split) is a district or a neighbourhood of it, so there is no kind for settlements. A district is admin_level
 * 9. A county, a city and a district have a boundary. A neighbourhood is a point (place=*).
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
 * A place in our own tree: county > city > district > neighbourhood. Imported from OpenStreetMap, never from a site.
 * Zagreb is a city here, whatever the sites make of it.
 */
#[ORM\Entity]
class Location
{
    /**
     * Where a row comes from: an OpenStreetMap relation, way or node, or a slug that a person chose.
     * Another source would get a prefix of its own here.
     */
    private const string REF = '/^(osm:[rwn]\d+|manual:[a-z0-9]+(-[a-z0-9]+)*)$/';

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    public function __construct(
        #[ORM\Column(length: 16, enumType: LocationKind::class)]
        public private(set) LocationKind $kind,
        #[ORM\Column]
        public private(set) string $name,
        /** The key of the import: "osm:r3173895", "osm:w1070593462", "osm:n4749133276", "manual:zagreb-okolica". */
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

    /**
     * The price before the current one, and when we first saw the current one. Both are read off $prices and
     * kept here for the table, which marks and sorts by them. priceChangedAt is null when the earlier price
     * is only what the site reports, not what we saw.
     */
    #[ORM\Column(nullable: true)]
    public private(set) ?int $previousPriceEur = null;

    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE, nullable: true)]
    public private(set) ?\DateTimeImmutable $priceChangedAt = null;

    /**
     * Every price we saw, at the response that first had it after another price: the changes, not the sightings.
     *
     * @var Collection<int, PricePoint>
     */
    #[ORM\OneToMany(targetEntity: PricePoint::class, mappedBy: 'listing', cascade: ['persist'], orphanRemoval: true)]
    private Collection $prices;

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

    /** The point of the flat as the list gives it, with $lon and $locationPrecision or not at all. */
    #[ORM\Column(nullable: true)]
    public private(set) ?float $lat;

    #[ORM\Column(nullable: true)]
    public private(set) ?float $lon;

    #[ORM\Column(length: 16, nullable: true, enumType: LocationPrecision::class)]
    public private(set) ?LocationPrecision $locationPrecision;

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

    /** Ours: when the last response with this listing was fetched. */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE)]
    public private(set) \DateTimeImmutable $lastSeenAt;

    /**
     * The last response with this listing: the columns above describe it. Responses are ordered by fetchedAt and
     * then by id, so two responses of the same second are still one before the other.
     */
    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'listing_last_response')]
    public private(set) FetchResponse $lastResponse;

    /** The first response that has the listing. Its times are those of the response, not of the parsing. */
    public function __construct(SourcePlace $place, ListingData $data, FetchResponse $response)
    {
        $this->source = $place->source;
        $this->externalId = $data->externalId;
        $this->publishedAt = $data->publishedAt;
        $this->firstSeenAt = $response->fetchedAt;
        $this->lastResponse = $response;
        $this->prices = new ArrayCollection();
        if (null !== $data->previousPriceEur && $data->previousPriceEur !== $data->priceEur) {
            $this->prices->add(new PricePoint($this, $data->previousPriceEur, null));
        }
        $this->describe($place, $data, $response);
        $this->price($data->priceEur, $response);
    }

    /**
     * Any other response that has the listing. Applying the same response twice is the same as applying it once.
     * A response after $lastResponse is news. $lastResponse itself, parsed again, refreshes the columns.
     * An older response puts its price into the history and can move firstSeenAt and publishedAt back, no more.
     */
    public function observe(SourcePlace $place, ListingData $data, FetchResponse $response): void
    {
        // Index gives the first publication only until the first renewal, so the earliest known date is kept.
        if (null !== $data->publishedAt && (null === $this->publishedAt || $data->publishedAt < $this->publishedAt)) {
            $this->publishedAt = $data->publishedAt;
        }
        if ($response->fetchedAt < $this->firstSeenAt) {
            $this->firstSeenAt = $response->fetchedAt;
        }
        if (!$response->isBefore($this->lastResponse)) {
            $this->describe($place, $data, $response);
        }
        $this->price($data->priceEur, $response);
    }

    public function priceDropped(): bool
    {
        return null !== $this->priceEur && null !== $this->previousPriceEur && $this->priceEur < $this->previousPriceEur;
    }

    private function describe(SourcePlace $place, ListingData $data, FetchResponse $response): void
    {
        $this->place = $place;
        $this->url = $data->url;
        $this->title = $data->title;
        $this->priceEur = $data->priceEur;
        $this->areaM2 = $data->areaM2;
        $this->rooms = $data->rooms;
        $this->floor = $data->floor;
        $this->floorTo = $data->floorTo;
        $this->lat = $data->lat;
        $this->lon = $data->lon;
        $this->locationPrecision = $data->precision;
        $this->privateSeller = $data->privateSeller;
        $this->photoUrl = $data->photoUrl;
        $this->bumpedAt = $data->bumpedAt;
        $this->lastSeenAt = $response->fetchedAt;
        $this->lastResponse = $response;
    }

    /**
     * Puts what one response says about the price into $prices, wherever that response falls in the order, and
     * reads the pair for the table off the result. A hidden price (null) is not a price: it adds nothing.
     */
    private function price(?int $price, FetchResponse $response): void
    {
        $own = $this->prices->findFirst(static fn (int $i, PricePoint $point): bool => $point->response === $response);
        if ($own?->priceEur !== $price) {
            // A response says one thing. Parsed again with another result, what it said before goes.
            null === $own || $this->prices->removeElement($own);
            $points = $this->ordered();
            $before = $after = null;
            foreach ($points as $point) {
                $point->isBefore($response) ? $before = $point : $after ??= $point;
            }
            if (null !== $price && $before?->priceEur !== $price) {
                $this->prices->add(new PricePoint($this, $price, $response));
                if (null === $after && $response->isBefore($this->lastResponse) && null !== $this->priceEur && $this->priceEur !== $price) {
                    // A late response with a price between two sightings of the current one: the current price
                    // came back at a response we cannot name any more, so it is dated at the last one.
                    $this->prices->add(new PricePoint($this, $this->priceEur, $this->lastResponse));
                }
            }
            // Two points in a row with one price are one price: the later point goes.
            $last = null;
            foreach ($this->ordered() as $point) {
                $point->priceEur === $last?->priceEur ? $this->prices->removeElement($point) : $last = $point;
            }
        }
        $points = $this->ordered();
        [$previous, $current] = [$points[\count($points) - 2] ?? null, $points[\count($points) - 1] ?? null];
        $this->previousPriceEur = $previous?->priceEur;
        $this->priceChangedAt = null === $previous?->seenAt ? null : $current?->seenAt;
    }

    /** @return list<PricePoint> in the order of their responses; the site's own earlier price comes first */
    private function ordered(): array
    {
        $points = $this->prices->toArray();
        usort($points, static fn (PricePoint $a, PricePoint $b): int => null === $b->response ? 1 : ($a->isBefore($b->response) ? -1 : 1));

        return $points;
    }
}
```

"New" and "price dropped" are not stored. A listing is new when `firstSeenAt` is after the moment the reader
compares with. `priceDropped()` compares the two prices. `priceChangedAt` says whether the drop is news:
it is null for a drop that Index reported and we did not see happen. The price per m² is `priceEur / areaM2`, in
DQL for the sort (`ORDER BY l.priceEur / l.areaM2`).

`priceEur` is a rent for a month, `rooms` is a lower bound, and the point is null unless it is in Croatia ("The
review"). `FetchRun`, `FetchResponse` and `PricePoint` are in "Response archive".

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
     * @param ?float              $lat              the point of the flat, with $lon and $precision or not at all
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
        public ?float $lat,
        public ?float $lon,
        public ?LocationPrecision $precision,
        public bool $privateSeller,
        public ?string $photoUrl,
        public ?\DateTimeImmutable $publishedAt,
        public \DateTimeImmutable $bumpedAt,
        public bool $promoted,
    ) {
        if ((null === $lat) !== (null === $lon) || (null === $lat) !== (null === $precision) || null !== $lat && null !== $lon && !self::isInCroatia($lat, $lon)) {
            throw new \InvalidArgumentException('A point is a latitude, a longitude and a precision, in Croatia. A placeholder such as (1, 1) must be null.');
        }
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

    /** The box around Croatia. The sites put a point such as (1, 1) where the seller gave none. */
    public static function isInCroatia(float $lat, float $lon): bool
    {
        return $lat > 42.0 && $lat < 47.0 && $lon > 13.0 && $lon < 20.0;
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

The app's `OglasnikAdapter` does not use `Node`. Symfony JsonStreamer reads each ad into the classes of
`src/Source/Oglasnik/`, which list the fields of an ad that the adapter reads and their types. A field of another
type, or a missing one, skips the ad, and the skipped line names the class and the property, such as
`App\Source\Oglasnik\Location::$id`.

`NjuskaloAdapter` reads a whole ad-browse page into the classes of `src/Source/Njuskalo/` in one call. A field of
another type fails the page, not one ad: the response stays in the archive with the error, and the error names
the class and the property. A missing field still skips only its ad.

### The write path

```php
// proto/src/Source/ListingStore.php
namespace App\Source;

final readonly class ListingStore
{
    /**
     * Brings the listings up to date with one parsed response, for the place the response was fetched for.
     * It works in the caller's transaction, which also records that the response was parsed.
     *
     * @param list<ListingData> $items
     *
     * @return list<Listing> the listings that did not exist before this call
     */
    public function save(EntityManagerInterface $em, FetchResponse $response, array $items): array
    {
        $searched = $response->run->place;
        /** @var array<string, Listing> $known */
        $known = $em->createQuery('SELECT l FROM '.Listing::class.' l INDEX BY l.externalId WHERE l.source = :source AND l.externalId IN (:ids)')
            ->setParameter('source', $searched->source)
            ->setParameter('ids', array_map(static fn (ListingData $item): string => $item->externalId, $items))
            ->getResult();
        $places = $this->placesOf($em, $searched->source);

        $new = [];
        foreach ($items as $item) {
            $place = $searched;
            foreach ($item->places as $ref) {
                $key = self::key($place, $ref);
                $place = $places[$key] ??= SourcePlace::discovered($place, $ref);
                $em->persist($place);
            }
            if (isset($known[$item->externalId])) {
                $known[$item->externalId]->observe($place, $item, $response);
            } else {
                // Kept in $known: offset paging repeats an item when a new listing arrives between two pages.
                $new[] = $known[$item->externalId] = new Listing($place, $item, $response);
                $em->persist($known[$item->externalId]);
            }
        }

        return $new;
    }

    /**
     * Every place of the site that we know, under the keys that a PlaceRef can have. A site has a few thousand at most.
     *
     * @return array<string, SourcePlace>
     */
    private function placesOf(EntityManagerInterface $em, Source $source): array
    {
        $places = [];
        foreach ($em->getRepository(SourcePlace::class)->findBy(['source' => $source]) as $place) {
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
location          ours: county > city > district > neighbourhood. Seeded from OpenStreetMap. The fetch never writes it.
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
written**, so it also works for listings whose bodies retention has removed. Measured in `prove.php` for Zagreb: the
first runs name 127 places (51 on Oglasnik, 47 on Index, 29 on Njuškalo) and all 178 listings are in Zagreb. A rule
then maps the 38 places that have the name of a district. After it, 176 listings are in a district, the 88
neighbourhood places have followed their districts, and the `listing` and `fetch_response` tables are byte for
byte what they were.

Parsing the archive again still resolves places, and it finds the same rows: the 09:00 run and the full replays
in `prove.php` add no place and lose no mapping. A replay changes a listing's place only when the parser reads the
location differently than before, through the "`lastResponse` itself" case of `observe()`.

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

A record that is not in the searched place is refused and named in `parse_error`: Oglasnik's page of Osijek,
parsed as if Zagreb had been searched, gives no listing (`prove.php`, review 8). Oglasnik and Index are checked
by the id in the record's path, Njuškalo by the name of the city when a city was searched.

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
 * The rule that maps places without a person: an unmapped place whose parent is mapped gets the one location
 * directly below its own that has the same name. Names are compared without case, diacritics and punctuation, and without the words
 * that OpenStreetMap puts in front of a name. A near spelling ("Kostabella", "Gornji grad / Centar") is left to a person.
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
            if (false === $place->parent?->mapped) {
                // Its location is only inherited, from higher up than its parent. A name found there says nothing about it.
                continue;
            }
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

A place is mapped without a person when its parent is mapped and exactly one location directly below its own
has the same name. An unmapped parent means that the place has its location only by inheritance, from higher up,
and a name found there says nothing: "Maksimir" below an unknown district is not the district Maksimir. Names are
compared without case, diacritics and punctuation, and without the words "Gradska četvrt", "Gradski kotar" and
"Mjesni odbor" that OpenStreetMap has in front of a name. A near spelling stays on the unmapped list for a person: "Kostabella" for "Costabella",
"Gornji grad / Centar" for "Gornji grad". A wrong automatic mapping puts listings into the wrong district without
anyone noticing, and a place left on the list costs one click.

Measured in `prove.php` against the real names. Zagreb: the rule maps all 38 district places of the three sites,
and only 22 of them are spelled as the location is ("Trešnjevka - Jug" on the sites, "Trešnjevka - jug" in
OpenStreetMap). Osijek: it maps 15 of the 27 places. Of the three names for one district it maps Oglasnik's
"Gornji grad" and leaves "Gornji grad / Centar" of Index and Njuškalo. Mapped by hand, the location has the 44
listings of all three sites. Index and Njuškalo share a list of names, so a mapping of one can be offered for the
other.

### Where the tree comes from

OpenStreetMap, and no other source. One source means one licence, one kind of key and one import.

| Kind | In OpenStreetMap | In the committed extracts (`prototype/out/locations/`) |
|---|---|---|
| county | a relation with `admin_level=4` | `osm-hr.json`: all 21. It also has one county of Serbia, from the edge of the query: the import keeps those with `ISO3166-2` starting with `HR-`. |
| city | a relation with `admin_level=7`, named "Grad Osijek" or "Općina Erdut" | `osm-hr.json`: 555, which is every city and municipality but Zagreb (and one city each of Serbia and Slovenia). **Zagreb has no relation at this level**: OpenStreetMap draws the City of Zagreb once, as the county. The city of Zagreb is seeded from its `place=city` node. |
| district | a relation with `admin_level=9`: gradska četvrt, gradski kotar, mjesni odbor. A settlement inside a city (`admin_level=8`, a naselje) only where the sites name it and no district stands for it. | `osm-<city>.json` for five cities. Zagreb has 17 relations at level 9 and 68 at level 8, Osijek 15 and 11. |
| neighbourhood | an object with `place=suburb`, `quarter` or `neighbourhood`: mostly a node, sometimes a way or a relation. A point, not an area. | The same files: Zagreb has 218 such nodes, Osijek 46. They have no parent in the extract. |

What follows for the model:

1. **`location.ref` says which OpenStreetMap object a row is**: `osm:r<id>` for a relation, `osm:w<id>` for a way,
   `osm:n<id>` for a node, and `manual:<slug>` for a row that a person made. It is not null and unique, and
   `Location` refuses anything else. OpenStreetMap has 59 to 95% of the sites' neighbourhood names, by city and
   site (`match.txt`). The rest are rows that a person makes, or places that stay mapped to their district.
   The prefix is also where another source would come in: DGU's registers have official ids and outlines for
   counties, cities and settlements, and a row from them would be `dgu:<id>`. Nothing uses that now.
2. **A city is a unit of local self-government** (a grad or an općina), not a settlement. The city of Zagreb
   contains 68 settlements and Split 8. A settlement inside a city (Sesvete, Stobreč) is a district or a
   neighbourhood of it, as the sites treat it. So `LocationKind` keeps its four cases.
3. **A county, a city and a district have an outline. A neighbourhood is a point.** For the model this is a
   matter of the map: the point is two columns on `location`, the outline a table of its own that refuses a
   neighbourhood ("Later").
4. **The rule above.** The sites agree with each other more than with OpenStreetMap (Index's and Njuškalo's
   lists are nearly the same, Oglasnik's Zagreb list shares 289 of 291 neighbourhood names with Index's), so the
   tree follows OpenStreetMap and the mapping absorbs the differences.

**Attribution.** OpenStreetMap data is under the ODbL. Every screen that shows a location name or a map carries
"© OpenStreetMap contributors" with a link to https://www.openstreetmap.org/copyright. A database made from the
data and given to others is under the ODbL too. That is the `location` tables, if an instance ever shares them.

**What the extracts lack.** Three things, none of them a level that OpenStreetMap has and the files do not:

- The city level for Zagreb, as said above. It is not in OpenStreetMap at all.
- Outlines. The files have the tags and the centre of every object. So a neighbourhood point cannot be put into
  its district, and `proto/Seed.php` leaves the neighbourhoods out. The import needs the geometry of levels 7 and 9.
- Which county a city is in. A relation of level 7 does not name its county, so `Seed.php` is told the pair. The
  import finds it with the outlines.

`proto/Seed.php` is a small part of that import, for the test: the county, the city, and the 17 districts of
Zagreb and 15 of Osijek, named without "Gradska četvrt" and "Mjesni odbor".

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
| `location (id, parent_id, kind, name, slug, lat, lon)` | `location (id, parent_id, kind, name, ref)` | `ref` is the OpenStreetMap object of the row (`osm:r`, `osm:w`, `osm:n`) or `manual:`, so an import can run again and update rows. `slug` follows from the name and nothing routes by it yet. `lat` and `lon` come with the map, from the same import. |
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
- `SourceAdapter`, the fetch and `FetchRun` take a `SourcePlace` where they took a `CitySource`.
- A replay now also finds or adds places, and stays idempotent.
- The map (in "Later") gets the point of a district from `location`, not from what Oglasnik says.
- Dedupe (in "Later") can compare locations across sites, which names could not do outside Zagreb.

## 4. Response archive

Every response that `parse()` reads is stored before anyone parses it, with any status, whether the parser can
read it or not. The listings are then a view of the archive, with this contract and no more:

- **Applying a response is idempotent.** Parsing a stored response a second time changes nothing.
- **A rebuild is deterministic.** The responses that are kept, applied in the order they were fetched, always give
  the same rows.
- **A response that is applied late** (it failed or waited while later ones were parsed) puts its price into the
  price history at its place in the order and can move `firstSeenAt` and `publishedAt` back. It does not change
  what the listing shows now.

```text
fetchPage() ──> store: body file, then fetch_response row ──> parse() ──> listings and "parsed" mark, one transaction
                (committed here: nothing after this point can lose the response)
```

### The tables

```php
// proto/src/Source/FetchMode.php
namespace App\Source;

enum FetchMode: string
{
    /** From page 1 down to the watermark. Only this mode moves the watermark. */
    case Newest = 'newest';
    /**
     * A number of pages from where the last reconcile run stopped, whatever is known already. It is the only way an
     * old listing is read again: a price that changes without a renewal never comes back to page 1.
     */
    case Reconcile = 'reconcile';
}
```

```php
// proto/src/Source/RunOutcome.php
namespace App\Source;

/** How a fetch run ended. A run without an outcome is still going, or its process died. */
enum RunOutcome: string
{
    /** The first run of a place: there was no watermark to reach, so its newest listing becomes the watermark. */
    case Baseline = 'baseline';
    /** Reached a listing older than the watermark: everything newer than the watermark was in this run. */
    case CaughtUp = 'caught_up';
    /** Reached the last page of the site's list. It says nothing about a listing that was not in the run. */
    case Exhausted = 'exhausted';
    /** The page limit ended the run first. In the Newest mode the watermark was not reached, and it stays where it was. */
    case Capped = 'capped';
    /** The site answered with a block or a captcha. */
    case Blocked = 'blocked';
    /** No answer from the site, or the response could not be stored, read back or saved. */
    case Failed = 'failed';

    /** Only these say that nothing between the old watermark and the newest listing of the run was left out. */
    public function movesWatermark(): bool
    {
        return \in_array($this, [self::Baseline, self::CaughtUp, self::Exhausted], true);
    }
}
```

```php
// proto/src/Entity/FetchRun.php
namespace App\Entity;

/** One attempt to fetch pages of one place from one site. Rows are never changed after finish(). */
#[ORM\Entity]
class FetchRun
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    /** The last page that was fetched. Null: none. The next reconcile run goes on from here. */
    #[ORM\Column(nullable: true)]
    public private(set) ?int $toPage = null;

    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE, nullable: true)]
    public private(set) ?\DateTimeImmutable $finishedAt = null;

    #[ORM\Column(length: 16, nullable: true, enumType: RunOutcome::class)]
    public private(set) ?RunOutcome $outcome = null;

    /** Why the run is Blocked or Failed: the first thing that went wrong, as it was thrown. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public private(set) ?string $error = null;

    /**
     * The watermark: the newest bumpedAt among the listings of this run that are not promoted. Null unless the
     * run was in the Newest mode and its outcome says that nothing between the old watermark and that listing
     * was left out (RunOutcome::movesWatermark()). The next run stops at a listing older than the newest
     * watermark of its place.
     */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE, nullable: true)]
    public private(set) ?\DateTimeImmutable $newestBumpedAt = null;

    public function __construct(
        /** The watched place whose listings the run asked for. */
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'fetch_run_place')]
        public private(set) SourcePlace $place,
        #[ORM\Column(length: 16, enumType: FetchMode::class)]
        public private(set) FetchMode $mode,
        /** The first page of the run: 1 in the Newest mode. */
        #[ORM\Column]
        public private(set) int $fromPage,
        #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE)]
        public private(set) \DateTimeImmutable $startedAt,
    ) {
    }

    public function finish(RunOutcome $outcome, \DateTimeImmutable $now, ?int $toPage, ?\DateTimeImmutable $newestBumpedAt = null, ?string $error = null): void
    {
        $this->outcome = $outcome;
        $this->finishedAt = $now;
        $this->toPage = $toPage;
        $this->newestBumpedAt = FetchMode::Newest === $this->mode && $outcome->movesWatermark() ? $newestBumpedAt : null;
        $this->error = $error;
    }
}
```

```php
// proto/src/Entity/FetchResponse.php
namespace App\Entity;

/**
 * One HTTP response of a run, stored before anyone parses it. The body is a file that ResponseArchive finds by
 * the site, the day of fetchedAt and bodySha256. The row stays when the body is purged.
 */
#[ORM\Entity]
class FetchResponse
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    /** The time the listings in this response were seen, in UTC and whole seconds, as the database keeps it. */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE)]
    public private(set) \DateTimeImmutable $fetchedAt;

    /** Null until a parser has tried, also after a crash between storing and parsing. */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE, nullable: true)]
    public private(set) ?\DateTimeImmutable $parsedAt = null;

    /** Null when the last try read every listing. Otherwise what failed: the whole response, or some of its listings. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public private(set) ?string $parseError = null;

    /** When retention removed the body. The response can then not be parsed again. */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE, nullable: true)]
    public private(set) ?\DateTimeImmutable $purgedAt = null;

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
        // UTC first: the day in the path of the body must be the same before the row is saved and after it is read.
        $this->fetchedAt = new \DateTimeImmutable('@'.$fetchedAt->getTimestamp());
    }

    /**
     * Was this response fetched before the other? Two responses of one second are told apart by their ids,
     * which the database gives in the order of storing.
     */
    public function isBefore(self $other): bool
    {
        return [$this->fetchedAt->getTimestamp(), $this->id] < [$other->fetchedAt->getTimestamp(), $other->id];
    }

    public function parsed(\DateTimeImmutable $now, ?string $error): void
    {
        $this->parsedAt = $now;
        $this->parseError = $error;
    }

    public function purged(\DateTimeImmutable $now): void
    {
        $this->purgedAt = $now;
    }
}
```

```php
// proto/src/Entity/PricePoint.php
namespace App\Entity;

/**
 * A price of a listing, at the first response in which we saw it after another price. A listing has one row
 * for every change, not for every sighting. Listing::price() is the only writer.
 */
#[ORM\Entity]
class PricePoint
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public private(set) ?int $id = null;

    /** Null for the one point that is not ours: an earlier price that the site itself reports (Index). */
    #[ORM\Column(type: Types::DATETIME_UTC_IMMUTABLE, nullable: true)]
    public private(set) ?\DateTimeImmutable $seenAt;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'prices'), ORM\JoinColumn(nullable: false, foreignKeyName: 'price_point_listing')]
        public private(set) Listing $listing,
        #[ORM\Column]
        public private(set) int $priceEur,
        #[ORM\ManyToOne, ORM\JoinColumn(foreignKeyName: 'price_point_response')]
        public private(set) ?FetchResponse $response,
    ) {
        $this->seenAt = $response?->fetchedAt;
    }

    /** Does this point come before that response, in the order the responses were fetched? */
    public function isBefore(FetchResponse $response): bool
    {
        return null === $this->response || $this->response->isBefore($response);
    }
}
```

Against the sketch:

| Sketch | Here | Why |
|---|---|---|
| `fetch_run (source, city_id)` | `fetch_run (place_id)`, a reference to the watched `source_place` | The place has the site, the id the site is asked for, and the depth that `parse()` needs. The reference says that it exists. |
| | `mode`, `from_page`, `to_page` on the run | A reconcile run reads pages that the watermark would skip, and the next one goes on where it stopped. |
| `outcome` | six cases, null while running | Each case is read by something: the watermark (`baseline`, `caught_up`, `exhausted`), the page limit of the next run (`capped`), backoff (`blocked`, `failed`). |
| | `newest_bumped_at` on the run | The watermark. Only a run that left nothing out has one. See "Fetch state". |
| | `fetched_at` on the response, in UTC | It is the time the listings in the response were seen. With the id it is the order of the responses. |
| | `purged_at` on the response | Retention removes the body and keeps the row, because listings and price points refer to it for their order. |
| `body_path` | left out | It follows from the site, the UTC day of `fetched_at` and `body_sha256`. A stored path would be a second copy of the three. |
| `body_bytes` | left out | The file has its size. |
| `headers` | kept, without `Set-Cookie` | A block shows in the headers, and they cannot be fetched again. A cookie is a session with the site (Index's `indexoglasi`, Njuškalo's `__uzm*`): the fetch needs it for the next request, the archive does not. |
| zstd | gzip | See "gzip or zstd". |
| `parsed_at`, `parse_error` | kept | `parse_error` also holds the listings that were skipped, so "everything that needs a fixed parser" is one condition. |
| | `price_point` | The price before the current one cannot be told from two columns when responses are applied out of order or a price is hidden for a while. It is read off the ordered points. |

### Store, then parse

```php
// proto/src/Source/ResponseArchive.php
namespace App\Source;

/**
 * Keeps every response: the body as a gzip file under $dir, the rest as a FetchResponse row.
 * It never sees a request, so no request header and no token can end up in it.
 * The bodies hold names and phone numbers of advertisers. So the folder is for the owner of the process only,
 * it is never under public/, and purge() removes a body after $keepDays.
 */
final readonly class ResponseArchive
{
    public function __construct(
        private Managers $managers,
        private Filesystem $files,
        private string $dir,
        private int $keepDays = 30,
    ) {
        if (str_contains($dir.'/', '/public/')) {
            throw new \InvalidArgumentException('The archive holds personal data and cannot be in a folder that the web server serves.');
        }
    }

    /**
     * The file first, then the row, so a row always has its body. A file without a row is harmless.
     * The name is the hash of the body: storing the same body twice on one day writes one file. A file that is
     * there but does not hold that body is written again.
     *
     * @return int the id of the response
     */
    public function store(int $runId, RawResponse $raw, \DateTimeImmutable $now): int
    {
        $run = $this->managers->current()->find(FetchRun::class, $runId) ?? throw new \LogicException("No run $runId.");
        // Set-Cookie is a session with the site (Index's `indexoglasi`, Njuškalo's `__uzm*`), not a fact about the response.
        $headers = array_filter($raw->headers, static fn (string $name): bool => 'set-cookie' !== strtolower($name), \ARRAY_FILTER_USE_KEY);
        $sha = hash('sha256', $raw->body);
        $path = $this->path(new FetchResponse($run, $raw->url, $raw->status, $headers, $sha, $now));
        if (null === $this->body($path, $sha)) {
            $this->files->mkdir(\dirname($path), 0700);
            $this->files->chmod([$this->dir, \dirname($path, 2), \dirname($path)], 0700);
            $this->files->dumpFile($path, (string) gzencode($raw->body)); // writes a temporary file and renames it
            $this->files->chmod($path, 0600);
        }

        return $this->managers->write(static function (EntityManagerInterface $em) use ($runId, $raw, $headers, $sha, $now): int {
            $em->persist($response = new FetchResponse($em->find(FetchRun::class, $runId) ?? throw new \LogicException("No run $runId."), $raw->url, $raw->status, $headers, $sha, $now));
            $em->flush();

            return $response->id ?? throw new \LogicException();
        });
    }

    /** @throws ArchiveUnreadable */
    public function read(FetchResponse $response): RawResponse
    {
        if (null !== $response->purgedAt) {
            throw new ArchiveUnreadable(\sprintf('The body of response %d was removed by retention.', $response->id));
        }
        $body = $this->body($this->path($response), $response->bodySha256)
            ?? throw new ArchiveUnreadable(\sprintf('The body of response %d is missing or damaged.', $response->id));

        return new RawResponse($response->url, $response->status, $response->headers, $body);
    }

    /**
     * Retention: removes the bodies of the days that ended more than $keepDays ago. Whole days, because the
     * responses of a day can share a file. The rows stay, marked: listings and prices refer to them for their order.
     *
     * @return int how many responses lost their body
     */
    public function purge(\DateTimeImmutable $now): int
    {
        $before = new \DateTimeImmutable('@'.$now->getTimestamp())->setTime(0, 0)->modify(\sprintf('-%d days', $this->keepDays));

        return $this->managers->write(function (EntityManagerInterface $em) use ($before, $now): int {
            $responses = $em->createQuery('SELECT r FROM '.FetchResponse::class.' r WHERE r.fetchedAt < :before AND r.purgedAt IS NULL')
                ->setParameter('before', $before)
                ->getResult();
            foreach ($responses as $response) {
                $this->files->remove($this->path($response));
                $response->purged($now);
            }

            return \count($responses);
        });
    }

    /** The body in a file, when the file is there and holds what its name says. */
    private function body(string $path, string $sha): ?string
    {
        $body = is_file($path) ? @gzdecode((string) file_get_contents($path)) : false;

        return false !== $body && hash('sha256', $body) === $sha ? $body : null;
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
 * storing a response. The reparse command calls it for the stored responses, in the order they were fetched.
 * Applying a response twice is the same as applying it once.
 */
final readonly class ApplyResponse
{
    /** @param array<string, SourceAdapter> $adapters by the value of their Source */
    public function __construct(
        private Managers $managers,
        private ResponseArchive $archive,
        private ListingStore $store,
        private array $adapters,
    ) {
    }

    /**
     * @return ?ParsedPage null when the parser could not read the response; the error is then on the response
     *
     * @throws SourceBlocked     after recording it on the response
     * @throws ArchiveUnreadable when the body cannot be read: the response stays unparsed, and no parser is blamed
     */
    public function __invoke(int $responseId, \DateTimeImmutable $now): ?ParsedPage
    {
        $response = $this->managers->current()->find(FetchResponse::class, $responseId) ?? throw new \LogicException("No response $responseId.");
        $place = $response->run->place;
        $raw = $this->archive->read($response);
        try {
            $page = $this->adapters[$place->source->value]->parse($raw, $place);
        } catch (\Throwable $e) {
            $this->managers->write(static fn (EntityManagerInterface $em) => $em->find(FetchResponse::class, $responseId)?->parsed($now, $e::class.': '.$e->getMessage()));

            return $e instanceof SourceBlocked ? throw $e : null;
        }

        // One transaction: the listings never hold half a response, and a response marked as parsed is in them.
        $this->managers->write(function (EntityManagerInterface $em) use ($responseId, $page, $now): void {
            $response = $em->find(FetchResponse::class, $responseId) ?? throw new \LogicException("No response $responseId.");
            $this->store->save($em, $response, $page->items);
            $response->parsed($now, [] === $page->skipped ? null : implode("\n", $page->skipped));
        });

        return $page;
    }
}
```

```php
// proto/src/Source/FetchHistory.php
namespace App\Source;

/** The state of the fetch. All of it is read from fetch_run: no row is ever updated to hold state. */
final readonly class FetchHistory
{
    public function __construct(private Managers $managers)
    {
    }

    /** The watermark of a place: where a run in the Newest mode may stop. Null before the first run that set one. */
    public function watermark(SourcePlace $place): ?\DateTimeImmutable
    {
        $newest = $this->managers->current()
            ->createQuery('SELECT MAX(r.newestBumpedAt) FROM '.FetchRun::class.' r WHERE r.place = :place')
            ->setParameter('place', $place)
            ->getSingleScalarResult();

        return null === $newest ? null : new \DateTimeImmutable((string) $newest, new \DateTimeZone('UTC'));
    }

    /**
     * How many runs in the Newest mode have ended at the page limit since the watermark last moved. Each of them
     * left the listings between the limit and the watermark unread. More than one in a row means that the limit
     * is too low for what the site publishes between two runs.
     */
    public function cappedInARow(SourcePlace $place): int
    {
        $outcomes = $this->managers->current()
            ->createQuery('SELECT r.outcome FROM '.FetchRun::class.' r WHERE r.place = :place AND r.mode = :mode AND r.outcome IS NOT NULL ORDER BY r.id DESC')
            ->setParameter('place', $place)
            ->setParameter('mode', FetchMode::Newest)
            ->setMaxResults(100)
            ->getSingleColumnResult();
        $capped = 0;
        foreach ($outcomes as $outcome) {
            // Doctrine gives the column as the enum or as its text, by the kind of query.
            $outcome = $outcome instanceof RunOutcome ? $outcome : RunOutcome::from(\is_string($outcome) ? $outcome : '');
            if (RunOutcome::Capped === $outcome) {
                ++$capped;
            } elseif ($outcome->movesWatermark()) {
                break;
            }
        }

        return $capped;
    }

    /** The page limit for the next run in the Newest mode: one more $base for every capped run, so that it gets there. */
    public function pagesFor(SourcePlace $place, int $base, int $most): int
    {
        return min($most, $base * (1 + $this->cappedInARow($place)));
    }

    /**
     * The page where the next reconcile run starts: the last page of the run before it, read once more, because
     * listings move down a page when new ones arrive and up when one is removed. Page 1 after the last page.
     */
    public function reconcileFrom(SourcePlace $place): int
    {
        $last = $this->managers->current()
            ->createQuery('SELECT r FROM '.FetchRun::class.' r WHERE r.place = :place AND r.mode = :mode AND r.toPage IS NOT NULL ORDER BY r.id DESC')
            ->setParameter('place', $place)
            ->setParameter('mode', FetchMode::Reconcile)
            ->setMaxResults(1)
            ->getOneOrNullResult();

        return $last instanceof FetchRun && RunOutcome::Exhausted !== $last->outcome ? $last->toPage ?? 1 : 1;
    }
}
```

```php
// proto/src/Source/FetchList.php
namespace App\Source;

/** Fetches pages of the list of one watched place. Every page is stored before it is parsed. */
final readonly class FetchList
{
    /** @param array<string, SourceAdapter> $adapters by the value of their Source */
    public function __construct(
        private Managers $managers,
        private ResponseArchive $archive,
        private ApplyResponse $apply,
        private FetchHistory $history,
        private array $adapters,
    ) {
    }

    /**
     * From page 1 down to the watermark, $pages at most. The watermark moves only when the run reached it or the
     * last page. The first run of a place has none to reach and sets it.
     *
     * @param callable(): \DateTimeImmutable $clock
     */
    public function newest(SourcePlace $place, int $pages, callable $clock): FetchRun
    {
        return $this->run($place, FetchMode::Newest, 1, $pages, $this->history->watermark($place), $clock);
    }

    /**
     * $pages pages from where the last reconcile run stopped, whatever the watermark. It never moves the watermark.
     *
     * @param callable(): \DateTimeImmutable $clock
     */
    public function reconcile(SourcePlace $place, int $pages, callable $clock): FetchRun
    {
        return $this->run($place, FetchMode::Reconcile, $this->history->reconcileFrom($place), $pages, null, $clock);
    }

    /** @param callable(): \DateTimeImmutable $clock */
    private function run(SourcePlace $place, FetchMode $mode, int $from, int $pages, ?\DateTimeImmutable $watermark, callable $clock): FetchRun
    {
        $placeId = $place->id ?? throw new \LogicException('The place is not saved.');
        $runId = $this->managers->write(static function (EntityManagerInterface $em) use ($placeId, $mode, $from, $clock): int {
            $em->persist($run = new FetchRun($em->find(SourcePlace::class, $placeId) ?? throw new \LogicException("No place $placeId."), $mode, $from, $clock()));
            $em->flush();

            return $run->id ?? throw new \LogicException();
        });

        $adapter = $this->adapters[$place->source->value];
        // With no watermark there is nothing to reach: the first run of a place sets it.
        $outcome = FetchMode::Newest === $mode && null === $watermark ? RunOutcome::Baseline : RunOutcome::Capped;
        $newest = $to = $error = null;
        try {
            for ($page = $from; $page < $from + $pages; ++$page) {
                $responseId = $this->archive->store($runId, $adapter->fetchPage($place, $page), $clock());
                $to = $page;
                $parsed = ($this->apply)($responseId, $clock());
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
                if (null !== $watermark && [] !== $bumped && min($bumped) < $watermark) {
                    $outcome = RunOutcome::CaughtUp;
                    break;
                }
            }
        } catch (SourceBlocked $e) {
            [$outcome, $error] = [RunOutcome::Blocked, $e->getMessage()];
        } catch (\Throwable $e) {
            // Whatever failed, Managers::write() has left an open manager, so the run can say what it was.
            [$outcome, $error] = [RunOutcome::Failed, $e::class.': '.$e->getMessage()];
        }

        return $this->managers->write(static function (EntityManagerInterface $em) use ($runId, $outcome, $clock, $to, $newest, $error): FetchRun {
            $run = $em->find(FetchRun::class, $runId) ?? throw new \LogicException("No run $runId.");
            $run->finish($outcome, $clock(), $to, $newest, $error);

            return $run;
        });
    }
}
```

What is left behind when something goes wrong, and what happens next:

| What goes wrong | Left behind | Next |
|---|---|---|
| the process dies while writing the body | a temporary file | Nothing points to it. Retention removes it with its day. |
| it dies after the body, before the row | a body file without a row | The same. A later response with the same body reuses the file. |
| it dies after the row, before parsing | a response with `parsed_at` null | The reparse command reads it (`prove.php`: "a crash between storing a response and parsing it"). |
| a body file is there but damaged | a file with the right name and the wrong content | The next response with that body writes the file again (`prove.php`, review 9). |
| the body cannot be read back | `ArchiveUnreadable`, the response unparsed, no `parse_error` | The run is `failed` with that error. A parser is never blamed for the archive. |
| the parser cannot read one record | the other records saved, the record named in `parse_error` | A fixed parser reads the response again. |
| another process holds the database | nothing | The write is tried again with a new manager, three times ("What SQLite needs"). |
| a write fails for another reason | the response unparsed, the run `failed` with the first error | The reparse command, after the cause is fixed. |
| the process dies anywhere in a run | a run with `outcome` null | It has no watermark, so the next run does not stop early because of it. |

One run per site at a time (Symfony Lock around the run): that is what the sites' rate limits ask for. It is not
what keeps the data right. Two runs can no longer damage each other, because every write is one short
transaction that takes the database's write lock when it begins.

### What a response may change in a listing

`ListingStore::save()` gets the response, and `Listing::observe()` compares it with `lastResponse`. Responses are
ordered by `fetched_at` and then by id, so two responses of the same second are still one before the other.

| The response is | When it happens | `firstSeenAt` | `lastSeenAt`, `lastResponse` | The columns | `price_point` |
|---|---|---|---|---|---|
| after `lastResponse` | every fetch; a replay in order | stays | move to the response | taken from the response | a point when the price differs from the point before |
| `lastResponse` itself | the latest response of a listing, parsed again: a fixed parser, a new column | stays | stay | taken from the response | the response's own point is corrected, if the parser now reads another price |
| before `lastResponse` | a response that failed or waited, parsed after later ones | moves back to the response, if earlier | stay | stay | a point at its place in the order, when the price differs from the point before it |
| (no row yet) | the first response with the listing | the response | the response | taken from the response | the first point, and before it the site's own earlier price, without a date |

`publishedAt` takes the earliest known value in every case.

`previous_price_eur` and `price_changed_at` on `listing` are not facts of their own. They are the last two points,
read off after every change and kept on the row because the table marks and sorts by them. A hidden price is no
point: after 900, 800, hidden, 850 the price before 850 is 800. Measured in `prove.php` (review 2): 900, 800 and
850, parsed in the orders 1-2-3, 1-3-2 and 3-2-1, give the same three points and the same pair each time, and
parsing all three again changes nothing.

One case is dated late on purpose. A late response with a price that is neither the one before nor the one after
it, between two sightings of the current price, means that the price went away and came back. The response in
which it came back cannot be named any more, so the return is dated at the last sighting.

### The reparse command

One command, `app:responses:parse`, that calls `ApplyResponse` for stored responses in the order
`(fetched_at, id)`: `--pending` (`parsed_at IS NULL`), `--failed` (`parse_error IS NOT NULL`) or `--all` (a new
column). It is `ApplyResponse` and nothing else, so the fetch and the replay cannot drift apart. A response whose
body retention has removed is skipped and counted. The command lists the responses that failed, including those
with some listings skipped, and then exits with an error. Index's 202 redirect is parsed as a page without listings.
Between two responses the command resets the services, as `messenger:consume` does between messages. Without that
reset, every flush checks all the listings loaded so far, and the debug mode keeps every query.

Measured on a copy of the live database: `--all` over 396 responses (127 Oglasnik, 168 Index, 101 Njuškalo) takes
10 to 11 s and 70 MB, about 25 ms a response. Parsing alone takes 32 ms for an Oglasnik page, 1.5 ms for Index and
0.7 ms for Njuškalo (`prove.php`). A year of one city is about 35,000 responses, so `--all` over a whole year would
take about 15 minutes (an estimate from 25 ms, on this machine). With the default retention it is a month.

### Does `listing_raw` stay?

No.

- **Not as a cache.** Its job was to give a field back later. The archive does that for everything a site sent,
  not only for what an adapter chose to keep, and it does it when the parser was the broken part. A second raw
  store would have to be written by the same parser that the archive protects against.
- **The listing points to its last response**, `listing.last_response_id`. That is not a way to the raw object:
  it is the listing's place in the order of responses, which a time in whole seconds cannot give. The row of a
  response outlives its body for that reason.
- **What this costs.** After retention has removed a body, a listing that was last seen in it keeps its columns,
  but a column added later stays null for it until the listing is seen again. With the default of 30 days that
  is a listing that has not been on any fetched page for a month. If that is not acceptable, `listing_raw` comes
  back as a new table, filled from the archive.

### Fetch state

All of it is read from `fetch_run` (`FetchRunRepository`). No row is ever updated to hold state.

- **The watermark** (where a run in the Newest mode may stop): `MAX(newest_bumped_at)` over the runs of the
  watched place. A run has a value only when nothing between the old watermark and its newest listing was left
  out: it reached a listing older than the watermark (`caught_up`), or the last page (`exhausted`), or it was the
  first run of the place (`baseline`). The run stops at a listing that is *older* than the watermark. Bulk
  renewals do not fool it: 87 of the 100 newest Oglasnik ads were renewed within nine seconds, and a rule of "a
  page with no new listing" would stop in front of a new private ad behind them.
- **The baseline.** The first run of a place has no watermark to reach. It reads its page limit, and its newest
  listing becomes the watermark. What was on the site before that is not "missed": it comes in through
  reconcile runs, like every old listing.
- **A capped run** ended at its page limit before the watermark. It moves nothing, so the next run pages from
  the top again and past the point where this one stopped. `FetchRunRepository::cappedInARow()` counts such runs since
  the watermark last moved, and `pagesFor()` gives the next run one more base limit for each of them. Before,
  a capped run moved the watermark, and the listings behind its last page were skipped for good: in the review's
  probe, 30 listings, 16 of them private (`prove.php`, review 1). More than a few capped runs in a row are a
  sign for a person: the base limit is too low for what the site publishes between two runs.
- **Reconcile runs** (`FetchMode::Reconcile`) read a number of pages from where the last one stopped, whatever
  the watermark, and start at page 1 again after the last page. They never move the watermark. They are the only
  way an old listing is read again: a price that changes without a renewal never comes back to page 1
  (`prove.php`, review 3). How many pages and how often is configuration. Zagreb on Njuškalo is about 130 pages.
- **Backoff**: the last runs of the site, newest first. A `blocked` or `failed` run and its `finished_at` say when
  not to try again, and the number of such runs in a row says for how long.
- **Gone is not inferred.** The first version does not say that a listing has left a site. A run that reached
  the last page proves it only if every page between the first and the last was read without one skipped
  record, in a time short enough that nothing moved between pages, and no run records that. `exhausted` means
  "reached the last page" and nothing about a listing that was not in the run. `last_seen_at` is what a reader
  gets.
- **Enabled**: the one thing a person sets. It is `source_status (source, enabled)`, later.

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
- Retention is deleting files. With BLOBs the file does not shrink until a vacuum, and `auto_vacuum` has to be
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

Archived: every response that `parse()` reads, with any status, so also a block page and Index's 202 answer that
only names the next URL. Not archived: Njuškalo's token response (a credential and no listing), `Set-Cookie`
headers, and anything of a request. `ResponseArchive` is given a response and nothing else, so a request header or
a token cannot reach it.

The archive holds what the sites sent, so it holds names and phone numbers: 551 of the 559 Oglasnik ads in the
saved list pages carry a contact. That is within docs/pravno.md (nothing is shown or published), and it overrides
rule 6 of NOTES.md ("do not store phone numbers or seller names by default"). So:

- The folder is `var/data/responses/`, never under `public/`: `ResponseArchive` refuses such a path.
- Folders are `0700` and bodies `0600`: only the user of the app reads them.
- **Retention is on from the first day.** `ResponseArchive::purge()` removes the bodies of days that ended more
  than `keepDays` ago, and marks the rows. The period is configuration with a default of 30 days. That is long
  enough to notice a broken parser, fix it and parse again, and short for personal data. How long is right is
  Alen's decision.
- A body that becomes a test fixture is scrubbed first.

At 220 KB a run, 30 days of one city are about 160 MB.

### What the archive changed elsewhere

- `listing_raw`, `ListingData::$raw` and the two rules about raw (self-contained, no contact data) are gone.
  Adapters no longer cut anything out of what they store.
- `Listing` and `ListingStore` take the response. No clock is read on the way from a response to a row.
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
    ref       VARCHAR(255) NOT NULL              -- where it comes from: osm:r<id>, osm:w<id>, osm:n<id>, manual:<slug>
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
    price_eur          INTEGER      DEFAULT NULL,        -- a rent for a month
    previous_price_eur INTEGER      DEFAULT NULL,        -- read off price_point
    price_changed_at   DATETIME     DEFAULT NULL,        -- read off price_point
    area_m2            DOUBLE PRECISION DEFAULT NULL,
    rooms              DOUBLE PRECISION DEFAULT NULL,    -- a lower bound
    floor              DOUBLE PRECISION DEFAULT NULL,
    floor_to           DOUBLE PRECISION DEFAULT NULL,
    lat                DOUBLE PRECISION DEFAULT NULL,    -- with lon and location_precision, or none of the three
    lon                DOUBLE PRECISION DEFAULT NULL,
    location_precision VARCHAR(16)  DEFAULT NULL,        -- LocationPrecision
    private_seller     BOOLEAN      NOT NULL,
    photo_url          CLOB         DEFAULT NULL,
    published_at       DATETIME     DEFAULT NULL,
    bumped_at          DATETIME     NOT NULL,
    first_seen_at      DATETIME     NOT NULL,
    last_seen_at       DATETIME     NOT NULL,
    last_response_id   INTEGER      NOT NULL REFERENCES fetch_response (id)   -- the place in the order of responses
);
CREATE UNIQUE INDEX ON listing (source, external_id);   -- the identity; also serves the lookup of the write path

CREATE TABLE price_point (
    id          INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
    listing_id  INTEGER  NOT NULL REFERENCES listing (id),
    price_eur   INTEGER  NOT NULL,
    response_id INTEGER  DEFAULT NULL REFERENCES fetch_response (id),   -- the first response with this price after another
    seen_at     DATETIME DEFAULT NULL                                   -- its fetched_at; null with response_id: the site's own earlier price
);

CREATE TABLE fetch_run (
    id               INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
    place_id         INTEGER     NOT NULL REFERENCES source_place (id),
    mode             VARCHAR(16) NOT NULL,               -- FetchMode: newest or reconcile
    from_page        INTEGER     NOT NULL,
    to_page          INTEGER     DEFAULT NULL,           -- the last page that was fetched
    started_at       DATETIME    NOT NULL,
    finished_at      DATETIME    DEFAULT NULL,
    outcome          VARCHAR(16) DEFAULT NULL,           -- RunOutcome; null: running, or the process died
    error            CLOB        DEFAULT NULL,
    newest_bumped_at DATETIME    DEFAULT NULL            -- the watermark, when this run moved it
);

CREATE TABLE fetch_response (
    id          INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
    run_id      INTEGER     NOT NULL REFERENCES fetch_run (id),
    url         CLOB        NOT NULL,
    status      INTEGER     NOT NULL,
    headers     CLOB        NOT NULL,                    -- JSON, without Set-Cookie
    body_sha256 VARCHAR(64) NOT NULL,
    fetched_at  DATETIME    NOT NULL,                    -- UTC; with id, the order of the responses
    parsed_at   DATETIME    DEFAULT NULL,
    parse_error CLOB        DEFAULT NULL,
    purged_at   DATETIME    DEFAULT NULL                 -- retention removed the body
);
```

All times are UTC. `price_point` has no unique key on `(listing_id, response_id)`: Doctrine writes new rows
before it deletes old ones, and a corrected point of one response is both in one flush.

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
 * The transaction mode is an attribute of PHP's SQLite driver. The PHP 8.6 of the image has it.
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
                // A transaction takes the write lock when it begins, not at its first write. A second writer then
                // waits for the busy timeout. Without this it reads first and fails at once when it comes to write.
                $native = $connection->getNativeConnection();
                \assert($native instanceof \PDO);
                $native->setAttribute(\Pdo\Sqlite::ATTR_TRANSACTION_MODE, \Pdo\Sqlite::TRANSACTION_MODE_IMMEDIATE);

                return $connection;
            }
        };
    }
}
```

```php
// proto/src/Doctrine/Managers.php
namespace App\Doctrine;

/**
 * The entity manager in use, and the one way to write with it. In the app this is Doctrine's ManagerRegistry
 * (getManager() and resetManager()).
 *
 * Doctrine closes an entity manager when a transaction fails. So nothing keeps an entity across write(): a
 * service takes ids and finds the entities again inside.
 */
final class Managers
{
    private const int ATTEMPTS = 3;

    private EntityManagerInterface $current;

    /** @param \Closure(): EntityManagerInterface $open */
    public function __construct(private readonly \Closure $open)
    {
        $this->current = $open();
    }

    public function current(): EntityManagerInterface
    {
        return $this->current;
    }

    /**
     * One write transaction. SQLite has one writer at a time: when another process holds the database, the
     * transaction is tried again with a new manager. Any other failure is thrown as it is, and the manager
     * that current() gives after it is open, so the caller can still record what went wrong.
     *
     * @template T
     *
     * @param callable(EntityManagerInterface): T $write
     *
     * @return T
     */
    public function write(callable $write): mixed
    {
        for ($attempt = 1;; ++$attempt) {
            $em = $this->current;
            try {
                return $em->wrapInTransaction(static fn (): mixed => $write($em));
            } catch (\Throwable $e) {
                $em->close();
                $this->current = ($this->open)();
                if (!$e instanceof RetryableException || self::ATTEMPTS === $attempt) {
                    throw $e;
                }
            }
        }
    }
}
```

1. **One middleware sets up every connection.** SQLite checks foreign keys only when the connection asks, and the
   other three pragmas let the fetch write while requests read. DoctrineBundle tags a DBAL middleware by
   autoconfiguration (read in the bundle's source, not run in the app). WAL keeps two more files beside the
   database, in the same volume: a backup copies all three, or checkpoints first.
   **Writers take turns.** SQLite has one writer at a time. With the transaction mode `IMMEDIATE` a transaction
   takes the write lock when it begins and a second writer waits for it, up to the busy timeout. Without it a
   transaction that reads first fails at once when it comes to write behind another, whatever the timeout
   (the review's probe). This is one lock for every writer, of every site and of the reparse command, and it is
   held for a transaction, never for a request to a site. The attribute is in the PHP 8.6 of the image;
   `composer.json` still allows 8.4, which should be raised with it.
   **A failed transaction closes Doctrine's entity manager.** `Managers::write()` is the one way to write: it
   tries a busy database again with a new manager, and after any other failure it leaves an open manager, so the
   run can record what went wrong. No service keeps an entity across it. In the app this is `ManagerRegistry`.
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
| `priceEur` | `price.value`. 0 and 1 are placeholders: null. | `price`, when `rentPriceType` is 1 (a month; all 222 saved ads). Another period, or the placeholder 1: null. | `price`. Null when 1, or when `isPriceOnRequest` or `hidePrice` (never seen in 155). |
| `previousPriceEur` | none | `previousPrice` (7 of 48). 1 is a placeholder here too: null. | none |
| `areaM2` | parameter `re_total_area` (100). 1 is a placeholder: null. | `summary.area` (48) | highlight `livingArea`, label `"66.5 m²"` (30) |
| `rooms` | parameter `re_flat_room_number`: `garsonijera`, `2-sobni`, `5-sobni i više` (100). The title is not read, also where it says more ("2,5s" beside `2-sobni`). | `summary.numberOfRooms`, an integer 0 to 5 (48) | highlight `roomCount`, "Soba: 2-2.5" or "Soba: 4+", on the cards of some agencies (2 of 295): the lower end. Else from the title when it names them (17 of 30), a guess. Else null. The detail has "Broj soba". |
| `floor`, `floorTo` | parameter `re_floor_number` (79 of 100), also a range: "6. - 10. kat" | **not in the list** (0). The detail has a number whose meaning is not known yet. | the `abstract[]` entry that reads as a floor (30), also "Potkrovlje" and "Penthouse" |
| `lat`, `lon`, `precision` | none | `latitude`, `longitude`, and `isPreciseLocation` for exact or approximate. A point outside Croatia is a placeholder ((1, 1) was seen): null. | none in the list. The detail has an approximate point. |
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

**Rooms and floor scales.** `rooms`: 0 is a studio, halves are allowed, and the number is a lower bound: 5 means
"5 or more", a range gives its lower end. `floor` and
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

**Price changes.** Every price of a listing is a row of `price_point`, at the first response that had it after
another price. `previousPriceEur` and `priceChangedAt` are the last two points. A hidden price is no point, so a
price that disappears and comes back is compared with the price before the gap. Index also reports a drop that
happened before we saw the listing. That is a point without a date, before the first of ours, and
`priceChangedAt` stays null for it.

**Njuškalo's website** (the fallback) gives the same `ListingData` with less: `priceFormatted` is text, there is no
first publication, and `promotedListings[]` are promoted. Its responses are HTML, so `parse()` tells the two kinds
apart by the URL of the response.

## 7. Later, without reshaping

The rule that decides what waits: **a value that the archive can give back is not stored until a screen needs
it.** Adding it later is a nullable column plus `app:responses:parse --all` ("Response archive"). With retention
this holds for the listings seen since the bodies that are kept. A value that only exists at the moment we look (`firstSeenAt`,
`lastSeenAt`, a price change, the outcome of a run) is stored from the first day.

The rule for the shape of a later feature: **a plain column goes on the table it describes, and anything with a
reference gets a table of its own.** A column with a foreign key would rebuild `listing` on SQLite, and
`fetch_response` is the one table that must never be at risk. The later features are written as entities in
`proto/later/Entity/`, and `proto/later.php` asks Doctrine for the migration from today's schema to all of them at
once:

```text
8 new tables      user, listing_mark, listing_photo, flat, flat_listing, listing_detail, source_status,
                  location_boundary
11 indexes        all on the new tables
2 plain columns   location.lat, location.lon
1 view            listing_effective
0 other           no table is dropped, copied or rebuilt
```

It runs in a transaction with foreign keys on and no pragma, the rows of today's tables are unchanged, and the
diff after it is empty (`proto/var/later.out`).

**Map.** The point of a listing is on `listing` already (`lat`, `lon`, `location_precision`). The map adds two
columns on `location` for the bubble, filled by the import that seeds the tree. The outline of a county, a city or a district is
`location_boundary (id, location_id, geojson)` with `UNIQUE (location_id)`: a table of its own, so that no query
for a location reads the large text. A neighbourhood has no row there. Index's list has a point for 69 of 72
ads, 5 of them exact. Oglasnik has
no point for the flat, only the centre of each level of `location[]`, which the map does not need. Njuškalo has
the point in the detail only (approximate, radius 500 m). A listing without a point is counted in the bubble of
its location.

**The enrichment stage: `listing_detail` and the view `listing_effective`.** The first release reads lists only.
Later the page of a listing is fetched once for every new listing that is worth it, with a request budget of
its own. A detail run never moves the watermark: only a run in the Newest mode can.

`listing` stays what the list says and `listing_detail` (one row per listing, its own `id`, `UNIQUE (listing_id)`)
is what the detail says. Each is written by its own kind of response and neither by the other, so both replay
the same way, and each keeps its own order of responses (`listing.last_response_id`,
`listing_detail.response_id`). Which of the two a reader gets is decided in one place, a view:

```sql
-- proto/later/listing_effective.sql
-- The golden layer: one row per listing with the value a reader gets for every field.
-- This view is the only place that says who wins. Nothing is merged when a response is saved.
--   The list owns what changes while a listing lives: price, renewal, seller type, title, photo, place, sightings.
--   The detail wins where it is the site's structured value and the list may be a guess: rooms, floor, point.
--   A floor and a point are taken whole from one side, never half from each.
--   The first publication is the earliest date that either side has.
CREATE VIEW listing_effective AS
SELECT
    l.id AS listing_id,
    l.source, l.external_id, l.place_id, l.url, l.title, l.photo_url,
    l.price_eur, l.previous_price_eur, l.price_changed_at,
    l.private_seller, l.bumped_at, l.first_seen_at, l.last_seen_at,
    l.area_m2,
    COALESCE(d.rooms, l.rooms) AS rooms,
    CASE WHEN d.floor IS NOT NULL THEN d.floor ELSE l.floor END AS floor,
    CASE WHEN d.floor IS NOT NULL THEN d.floor_to ELSE l.floor_to END AS floor_to,
    CASE WHEN d.lat IS NOT NULL THEN d.lat ELSE l.lat END AS lat,
    CASE WHEN d.lat IS NOT NULL THEN d.lon ELSE l.lon END AS lon,
    CASE WHEN d.lat IS NOT NULL THEN d.location_precision ELSE l.location_precision END AS location_precision,
    CASE
        WHEN d.published_at IS NULL THEN l.published_at
        WHEN l.published_at IS NULL THEN d.published_at
        ELSE MIN(l.published_at, d.published_at)
    END AS published_at,
    d.id IS NOT NULL AS has_detail
FROM listing l
LEFT JOIN listing_detail d ON d.listing_id = l.id
```

The table, the filters and the sort read the view. Nothing is merged when a response is saved, so a change of
the precedence is a change of the view and needs no data to be rewritten. `later.php` checks the view: the
detail's rooms, floor and point win over the list's, the earliest first publication is kept, and the price and
the seller type stay the list's when a detail exists.

A detail parser fills a column only where the detail is the better source. Index's detail has the same
`numberOfRooms` as its list (0 for a studio); only the label that the site shows for 0 is "1".
A detail response is archived like a list page, and `parse()` knows it by its URL, so `fetch_response` gets no
column. The adapters that have a detail get a second, optional interface.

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
| `proto/src/Entity/`, `proto/src/Source/`, `proto/src/Doctrine/` | the types of this document. The app keeps the fetch in `App\Fetch` and the archive in `App\Archive`, which the prototype has in `App\Source` |
| `proto/later/Entity/` | the entities of the later features |
| `proto/bootstrap.php` | the entity manager of every script: schema editor API on, the SQLite middleware |
| `proto/Pipeline.php` | the services of the fetch, wired as the app would wire them, for the scripts |
| `proto/later/listing_effective.sql` | the view that pools list and detail |
| `proto/Seed.php` | the locations of a city from the OpenStreetMap extracts in `prototype/out/locations/`: a small part of the import |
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
