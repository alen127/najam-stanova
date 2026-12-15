# Design v2: the detail of a listing, and our own detail page

Goal: fetch the detail of each new Index and Njuškalo listing at most once, read Oglasnik's detail from its
archived list pages, keep it in `listing_detail`, and open our own page from a row of the table at `/` instead of
the source site. This file gives types, signatures, module boundaries and data shapes. It gives no
implementation.

It replaces `design.md` after the review in `review-response.md`. It is written against commit c19f837 plus the
refactor that lands in parallel with zero behavior change. The names of that refactor are used throughout:
`App\Doctrine\Managers` is gone, services take `EntityManagerInterface` and flush, entities are passed instead of
ids, `ListFetcher::fetchNewest()` (was `FetchList::newest()`), `ResponseParser::parse()` (was
`ApplyResponse::__invoke()`), `ReparseScope` (was `Reparse`), `SqliteMiddleware` (was `ConfigureSqlite`), and
services that are not controllers, commands or message handlers have named methods. The refactor branch at
299a2f5 already has the first part: `ApplyResponse::__invoke(FetchResponse $response, \DateTimeImmutable $now)`,
`ResponseArchive::store(FetchRun $run, RawResponse $raw, \DateTimeImmutable $now): FetchResponse`, and
`ListingStore::save(FetchResponse $response, array $items)` with the entity manager in its constructor and the
caller flushing. The signatures below match that branch. Where the renames land differently, the refactor's own
signatures win, and only the additions here are new.

## The shape in short

- A detail is a second kind of fact about a listing. `listing` stays what the list says. `listing_detail` is what
  the detail says. Each table is written only by its own kind of data, and the newest response wins in each.
- Every detail reaches the database the same way: `ParsedPage::$details` → `ListingStore::save()` →
  `ListingDetail`. An Oglasnik list page carries a detail for each of its ads. A detail response of Index or
  Njuškalo is a page with no items and one detail.
- **At most one request per listing.** Before the request for a listing is sent, a row of `detail_claim` with
  the unique key `(source, external_id)` is committed. A claim is never deleted. A crash, a network failure, a
  store failure or an answer that cannot be read leaves the claim, so the listing is never asked again.
- A detail response is recorded where every response is recorded: a `fetch_run` (mode `detail`) and a
  `fetch_response` whose plain column `detail_of` holds the external id of the listing. A claim without such a
  response is an unanswered claim.
- **Which listings are new** is decided by response ids, not by times. `listing.first_response_id` is the id of
  the first response that had the listing. A listing of a watched place is new when that id is above the
  place's boundary: the last response of the first list run that set the place's watermark. Listings that
  existed before the column have no first response id and are never new.
- The queue is not stored. It is a query: the new listings of a watched place without a claim, newest first.
- The hourly schedule sends the list runs of every watched place first, then one detail run for each place of a
  site with details. Each detail run gets an absolute deadline, one minute before the next batch. The deadline
  reaches every limiter wait and every request inside the adapters, so nothing runs past it.
- A detail run sends no request when any run of its site ended `blocked` in the last hour.
- Descriptions are stored as the site has them. The instance is private (the README: "Služi meni i
  prijateljima"), and `docs/pravno.md` rules out a public display only. Structured personal fields (phone
  lists, seller names, user ids, street and house number) get no column, because nothing needs them.
- Precedence is `App\Listing\EffectiveListingDql`, DQL constants, read by `ListingRepository::findView()` now and by the
  table later.

## 1. Data shapes

### 1.1 `App\Source\DetailData` (new)

What a site says about one listing beyond its list card, normalized. The adapter's output and the store's input.

```php
final readonly class DetailData
{
    /**
     * @param string              $externalId  the listing, as ListingData::$externalId
     * @param ?string             $description the site's text as it is, trimmed; null when empty
     * @param list<string>        $photos      https URLs in the site's order, the cover first
     * @param list<array{label: string, values: non-empty-list<string>}> $attributes the flat's attributes as the
     *                                         site states them, in the site's order, without the ones that a
     *                                         column shows (see 1.4)
     * @param ?float              $rooms       filled only where the detail is a better source than the list
     * @param ?float              $floor       the scale of ListingData; with $floorTo or not at all
     * @param ?float              $lat         with $lon and $precision or not at all, in Croatia
     * @param ?\DateTimeImmutable $publishedAt first publication, only when the detail really has it
     * @param bool                $gone        the site answered in a recognized way that the ad is not published
     */
    public function __construct(
        public string $externalId,
        public ?string $description = null,
        public array $photos = [],
        public array $attributes = [],
        public ?float $rooms = null,
        public ?float $floor = null,
        public ?float $floorTo = null,
        public ?float $lat = null,
        public ?float $lon = null,
        public ?LocationPrecision $precision = null,
        public ?\DateTimeImmutable $publishedAt = null,
        public bool $gone = false,
    );
}
```

The rooms, floor and point checks of `ListingData`'s constructor move into
`ListingData::checkFlat(?float $rooms, ?float $floor, ?float $floorTo, ?float $lat, ?float $lon,
?LocationPrecision $precision): void`, which both constructors call, so the rules stay in one place. Every photo
URL starts with `https://`.

An attribute is an array shape, not a class: with no text to clean, a class would hold no rule. PHPStan checks
the shape, and the `attributes` column stores it as it is.

### 1.2 `App\Source\ParsedPage` (changed)

```php
/** @param list<DetailData> $details the details that the response carries: of its items (Oglasnik), or of one listing (a detail response) */
public function __construct(public array $listings, public bool $isLastPage, public array $skipped = [], public array $details = []);
```

`ListingData` gains no field.

### 1.3 `App\Entity\ListingDetail` (new), table `listing_detail`

One row per listing at most. No inverse side on `Listing`: an inverse one-to-one is never lazy in Doctrine
(`prototype/effective/README.md`, variant B: 103 queries for one table page).

| Column | Type | Meaning |
|---|---|---|
| `id` | INTEGER PK | |
| `listing_id` | FK `listing_detail_listing` → `listing`, NOT NULL, UNIQUE | owning side of the one-to-one |
| `response_id` | FK `listing_detail_response` → `fetch_response`, NOT NULL | the response that the columns describe. Its `fetched_at` is the time of the detail |
| `rooms` | DOUBLE NULL | `ListingData` scale |
| `floor`, `floor_to` | DOUBLE NULL | `LabelParser::NAMED_FLOORS` scale, both or none |
| `lat`, `lon` | DOUBLE NULL | both or none |
| `location_precision` | VARCHAR(16) NULL | `LocationPrecision` |
| `published_at` | DATETIME NULL | first publication |
| `gone` | BOOLEAN NOT NULL | the detail response said the ad is not published |
| `description` | CLOB NULL | the site's text as it is |
| `photos` | JSON NOT NULL | `list<string>` |
| `attributes` | JSON NOT NULL | `list<array{label: string, values: list<string>}>` |

```php
#[ORM\Entity(repositoryClass: ListingDetailRepository::class)]
class ListingDetail
{
    // #[ORM\OneToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'listing_detail_listing')] Listing $listing
    // #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'listing_detail_response')] FetchResponse $response
    public function __construct(Listing $listing, DetailData $data, FetchResponse $response);

    /** A response that is not before $this->response replaces every column. An older one changes nothing. */
    public function observe(DetailData $data, FetchResponse $response): void;
}
```

Both foreign keys have a name: `SchemaTest::testEveryForeignKeyHasAName()` fails without one (doctrine/dbal#7630).
`observe()` uses `FetchResponse::isBefore()`, as `Listing::observe()` does. Applying a response twice is the same
as applying it once, and the order of parsing does not matter (`prototype/effective/ReplayTest.php`, variant C).

The typed columns are the seven that `EffectiveListingDql` reads. Every other fact of the flat is in `attributes`, as the
site's own Croatian label and text. They are shown, never filtered or sorted. A fact gets a typed column when a
filter or a sort needs it ("Rationale").

### 1.4 Which detail field fills which column

A detail fills a typed column only where it is the better source than the list. The detail is read once, and the
list is read again every hour while the ad stays on the newest pages. So where the two agree, the column stays
null and `EffectiveListingDql` keeps the fresher list value.

| Column | Index (detail request) | Njuškalo (detail request) | Oglasnik (list response) |
|---|---|---|---|
| `description` | `ad.description` | `text-display-element` `expandable-text-1`, its `label` | `ad.description`, with a `$<id>` reference resolved to its T-row |
| `photos` | `ad.images[]` below `/oglasi/api/image/direct/` | the gallery's `mediaItem.href`, in the order of `mediaItems` | `ad.media[].fullscreen` |
| `rooms` | null: `numberOfRooms` equals the list on 38 of 38 | "Broj soba:" through `LabelParser::parseRooms()`: the list is empty on 13 of 18 and a title guess on the rest | null: the list column is this same parameter |
| `floor`, `floor_to` | `flatFloorPosition`: 31 → -1, 1 → 0, 2 → 0.5, 3..27 → n - 2, 28 → 100, 29 → 100.5, 30 → 101 (the list has no floor) | null: "Kat:" equals the list's `abstract` floor on 16 of 18, and both are empty on the other 2 (`docs/sources/njuskalo.md`) | null: as rooms |
| `lat`, `lon`, `location_precision` | null: the list has the same point on 31 of 31 | `map-action.currentClassified`: `coordinates`, and `isApproximateLocationOnMap` for the precision; outside Croatia → none | null: the site has no point of the flat |
| `published_at` | `ad.postedTime` | null. "Oglas objavljen:" is the renewal and must not be written | null: no field has it |
| `gone` | true for HTTP 404 with `adNotFound`. All other columns are then empty | true for HTTP 200 with `data.attributes.state` `inactive`, `sold` or `deleted`, the states that the app's code knows (`docs/sources/njuskalo.md`). The other columns are read from what the response still has | false: the list shows live ads only |
| `attributes` | see "Attributes" below | see below | see below |

Any other answer is not "gone": 2.2 lists what each one is.

**Attributes.** Each site's attributes leave out what a column of the page shows (price, area, rooms, floor,
point), what identifies a person or an address, and counters. The values are text as the site writes it, with
these exceptions per site.

- **Index.** The form schema `data.category.groups[]` gives the labels and the meaning of the values.
  - A `ValueWithTitle` group gives one attribute per field that has a value in `ad` (not null, not an empty
    list), labelled with the field's `title`. A field with `options` takes the titles of the options whose
    `value` equals the ad's value, one per element for a list (`MultiOptions`). This holds for flags too: the
    schema says what a `true` means. `canNegotiate: true` is "Fiksna cijena: Ne", and `noCommission: true` is
    "Agencijska provizija: Ne naplaćuje se". A value that no option matches gives no attribute: the schema does
    not say what it means. A field without options gives its number with its `unit`, its text, or for a date
    (an ISO time such as `2000-05-31T22:00:00Z`) its year in Europe/Zagreb.
  - A `ValueOnly` group gives one attribute per `attributeGroups[]` entry: label its `name`, values the titles of
    its fields that are `true`. A `false` field is not shown (`viewViaVideoCall` is `false` on 2 of 38).
  - `yearBuilt` is not in the schema and is in 20 of 38 ads. It is mapped by hand: "Godina izgradnje", the year
    in Europe/Zagreb. Other fields outside the schema are left out (`numberOfParkingSpaces`, 1 of 38).
  - `TextArea` groups are skipped. Left out: `price`, `area`, `numberOfRooms`, `flatFloorPosition`,
    `floorPosition`, the point, `numberOfFloors` (1 on 9 of 10 imported ads, one of them on the 7th floor: not
    the height of the building) and `propertyCode` (the agency's own code).
  - Measured with this rule on the 30 saved samples (`indexattrs.php` beside this file): "Fiksna cijena: Ne" 3
    times, "Agencijska provizija: Ne naplaćuje se" 8, "Kućni ljubimci dobrodošli: Da" 4, every value a matched
    title, no flag without options.
- **Njuškalo.** Every `key-value-display-element`, label the key's text without ":". `contentMode: full` gives
  one attribute with the value's text. `contentMode: vertical` gives one attribute per "• " line: "• Name: value"
  becomes (Name, value), and "• Name" adds Name to one attribute labelled with the group's label. Two groups are
  labelled "Grijanje:" and the second holds the bathrooms, so a line is labelled by its own name where it has
  one: "• Broj kupaonica s WC-om: 1" is (Broj kupaonica s WC-om, 1), not a second "Grijanje". Left out by label:
  "Lokacija:", "Broj soba:", "Kat:", "Stambena površina:", "Iznos mjesečnog najma:", "Ulica:", "Šifra oglasa:",
  "Šifra objekta:", "Oglas objavljen:", "Do isteka još:", "Oglas prikazan:", "Oglas spremljen:".
- **Oglasnik.** Every `details[].params[]` whose `slug` starts with `re_`: label `name`, value
  `formattedText ?? value`. A repeated slug (a CHECKBOXGROUP such as `re_flat_extra`) is one attribute with
  several values. A CHECKBOX value `1` is `Da`. An energy class (`a`, `a_plus`) is written `A`, `A+`. A DATE
  (`re_available_from`, `Y-m-d`) is written `d.m.Y.`. A value with a leading "," (`,1`, `,none`, 16 of 152
  parking values) loses the comma, and `none` is dropped. The text `[object Object]` (188 of 254
  `re_energy_certificate`) is dropped. Left out: `re_flat_room_number`, `re_total_area`, `re_floor_number`, and
  `parameter_4` (street) and `parameter_5` (house number) by the prefix.

Stays only in the archive, for 30 days:

- Index: `seller.*`, `ad.creatorId`, the ad's UUID, `favoriteCount`, promotion and status fields,
  `expirationPeriod`, `seo`, the settlement centre, `floorPlans`, and the values listed as left out above.
- Njuškalo: `dial-phone-number-action`, `contact-info-display-element`, every seller and profile action,
  `classifiedsNearby`, `meta.tracking`, and the labels listed as left out above.
- Oglasnik: `user.*`, `phones[]`, `parameter_4`, `parameter_5`, `publish`, `expire`, `product_tier`, the
  moderation fields, `searchable`, the place centres.

Structured personal fields stay out by structure: a JsonStreamer DTO has no property for them, so the reader
never builds them. Index's attributes come from the form schema, which has no seller field. Oglasnik's come from
the `re_` prefix. Njuškalo's left-out labels are the one hand-kept list. The description is the seller's own
text and is kept as it is, with whatever names or numbers the seller wrote in it.

### 1.5 The archive, the claims and the boundary

**`fetch_response.detail_of`** (new, plain, nullable, no index):

```php
/** The external id of the listing whose detail was asked for. Null: a list page. */
#[ORM\Column(nullable: true)]
public private(set) ?string $detailOf;      // last constructor argument, default null
```

It holds the site's id, not `listing.id`: the archive must not point at a projection that a rebuild renumbers.
No query looks a response up by it: the queue reads claims (3.2), and `ResponseParser` reads it off the response
it parses. So it needs no index, and the column is an in-place `ADD COLUMN` (7).

**`detail_claim`** (new):

```php
/** A listing whose detail is asked for at most once. Written before the request, never deleted. */
#[ORM\Entity(repositoryClass: DetailClaimRepository::class)]
#[ORM\UniqueConstraint(columns: ['source', 'external_id'])]
class DetailClaim
{
    // id INTEGER PK
    // #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, foreignKeyName: 'detail_claim_run')] FetchRun $run
    // #[ORM\Column(length: 16, enumType: Source::class)] Source $source
    // #[ORM\Column] string $externalId
}

// DetailClaimRepository
/**
 * Takes the claim in its own statement, committed before it returns: INSERT ... ON CONFLICT DO NOTHING.
 *
 * @return bool false when the listing was already claimed, by this run or any other
 */
public function claim(FetchRun $run, Source $source, string $externalId): bool;
```

The claim is a DBAL statement in the repository, not a `persist()` and `flush()`: a unique violation in a flush
closes the entity manager, and `ON CONFLICT DO NOTHING` reports the conflict as 0 rows instead (measured:
`v2-QueueTest.php::testClaimIsAtomic`, 1 then 0).

A claim and the responses of its listing are joined by `claim.run_id = response.run_id AND
claim.external_id = response.detail_of`. A claim with no such response is an unanswered claim: the process died,
the network failed, the archive could not store the answer, or the deadline came inside the adapter (3.1).

**`listing.first_response_id`** (new, plain, nullable):

```php
/**
 * The id of the first response that had this listing, without a foreign key: a key would rebuild listing
 * (docs/architecture.md, SQLite). Null for a listing that existed before the column, which the detail queue
 * never takes.
 */
#[ORM\Column(nullable: true)]
public private(set) ?int $firstResponseId = null;
```

The constructor sets it to `$response->id`. `observe()` moves it back with `firstSeenAt`, to a response that sorts
before the first one by `FetchResponse::sortKey()`, and never fills a null. So `app:responses:parse --all` after
the deploy keeps every older listing out of the queue.

**The boundary of a place** is the largest response id of the first run of the place that set a watermark
(`newestBumpedAt` not null). Before that run the place has no boundary, and nothing of it is new. The listings of
that run are held, and every listing first seen in a later response is new. Response ids are given in the order
of storing and are never rebuilt, so two responses of one second are told apart, as `FetchResponse::sortKey()`
already does.

**`FetchMode::Detail`** (`'detail'`): "The details of the new listings of a place, at most one request per
listing. Never moves the watermark." A detail run is a `FetchRun` of the watched place with `fromPage` 0 and
`toPage` null. `fetch_run` needs no migration (`mode` is `VARCHAR(16)`).

**`FetchRunRepository::countCappedInARow()`** gets its `r.mode = :newest` condition back. Since commit 8065bfc it reads
the runs of a place in every mode. A detail run ends `capped` or `caught_up` too, so without the condition a
capped detail run would raise `pageLimitFor()`, and a detail run that caught up would end the chain of capped list
runs. `findWatermark()` needs none: a detail run passes no `newestBumpedAt`.

**`RunOutcome`** gets no case. Its docblocks say what each means in the `Detail` mode: `CaughtUp`, no new listing
is left without a claim. `Capped`, the request limit or the deadline ended the run first. `Blocked`, as today.
`Failed`, as today, and also an answer that the parser does not know (2.2), which stops the run. `Baseline` and
`Exhausted` do not occur.

## 2. Adapter side

### 2.1 `App\Source\DetailAdapterInterface` (new)

A second interface on the same service. `IndexAdapter` and `NjuskaloAdapter` implement it. `OglasnikAdapter`
does not: it fills `ParsedPage::$details` in `parse()`.

```php
interface DetailAdapterInterface
{
    /**
     * I/O only. The detail of one listing as it came: any status, not parsed. Paces each request with the
     * limiter of the site, as fetchPage() does. Follows the site's own redirect once and gives the first answer
     * in RawResponse::$redirectedFrom.
     *
     * @param string $url Listing::$url
     *
     * @throws DeadlineReachedException          before a request, the token's included, that cannot end by $deadline
     * @throws \UnexpectedValueException when the followed request redirects again, as fetchPage() does
     * @throws \Throwable               when there is no response at all
     */
    public function fetchDetail(string $externalId, string $url, \DateTimeImmutable $deadline): RawResponse;

    /**
     * Pure: no I/O, no clock, no database. A recognized "gone" answer is a DetailData with $gone.
     *
     * @return ?DetailData null when the response is the site's redirect to another address
     *
     * @throws SourceBlockedException when the response is a block or a captcha
     * @throws \Throwable    when the response cannot be read, is an answer that the parser does not know, or is
     *                       the detail of another listing
     */
    public function parseDetail(RawResponse $response, string $externalId): ?DetailData;
}
```

The callers find it through the existing `#[AutowireLocator(SourceAdapterInterface::class)]` and `instanceof
DetailAdapterInterface`. There is no second tag and no second locator.

**The deadline inside the adapter.** `App\Source\Deadline::waitForLimiter(LimiterInterface $limiter, ClockInterface $clock,
?\DateTimeImmutable $deadline, int $timeout): array` (new, one static method, `v2-Deadline.php` beside this
file) is the one place that bounds a request:

- no deadline: `reserve()->wait()` and no options, so `fetchPage()` behaves as today;
- else `reserve(maxTime: <seconds left> - $timeout)->wait()`. The limiter refuses a longer wait with
  `MaxWaitDurationExceededException` without taking a token (`TokenBucketLimiter::reserve()`), and that becomes
  `DeadlineReachedException`;
- after the wait, fewer than `$timeout` seconds left is `DeadlineReachedException`. The check is needed because the
  limiter does not compare `maxTime` when a token is free;
- it returns `['max_duration' => <seconds left>]` for the request.

The private `IndexAdapter::get()` and `NjuskaloAdapter::send()` take `?\DateTimeImmutable $deadline = null`, call
`Deadline::waitForLimiter()` instead of `reserve()->wait()`, and add its options to the request's. `NjuskaloAdapter::accessToken()`
passes the deadline on to `send()`, so a cold token is bounded too. Both adapters take `ClockInterface`, which the
`app.clock` rule requires for any read of the time. `$timeout` is each adapter's existing request timeout, 30 s.
`DeadlineReachedException extends \RuntimeException` is new in `App\Source`.

### 2.2 Per site

`parseDetail()` does not reuse `parse()`'s test "not HTTP 200 means blocked". A list page never answers 404, but
the detail of a removed ad does. It does not treat every 404 as gone either: only an answer that is recognized
as gone is gone. An answer that is neither recognized nor a block throws, which records it on the response as a
parse error and stops the run (3.1). The body stays in the archive, so a parser that learns the answer later
reads it with `app:responses:parse --failed`.

- **Index.** `Listing::$url` is `IndexAdapter::BASE` and the path, and the private `get()` prepends `BASE`
  itself. So `fetchDetail()` checks that `$url` starts with `BASE.'/'` (else `InvalidArgumentException`) and
  asks `get(substr($url, strlen(BASE)).'.data', deadline: $deadline)`, paced by `index_request` (6 s). A 202
  `SingleFetchRedirect` (a stale slug) is followed once with the same deadline, as `fetchPage()` does, and a
  second redirect throws `UnexpectedValueException`, as `fetchPage()` does. `parseDetail()`, in this order:
  1. 202 `SingleFetchRedirect` → null (the first answer of a followed redirect);
  2. HTTP 403 or 429 → `SourceBlockedException`, whatever the body. The site's own app can refuse with a turbo-stream
     body, which starts with `[` like a detail;
  3. a body that does not start with `[` (Cloudflare's HTML) → `SourceBlockedException`;
  4. HTTP 404 whose `routes/ad-detail.error` holds `adNotFound` → gone;
  5. any other status than 200 → `UnexpectedValueException` (not a known answer);
  6. else the DTO `Index\Json\DetailAd` (`code`, `description`, `images`, `flatFloorPosition`, `postedTime`,
     `yearBuilt`) and the schema DTOs `Index\FormGroup`, `Index\FormAttribute`, `Index\FormOption`. The
     attribute values are looked up in the decoded `ad` by the schema's `field` names, as `parse()` walks the
     decoded data with `at()`. `ad.code` must equal `$externalId`.
- **Njuškalo.** `fetchDetail()` asks `API.'/v2/classified-page/'.$externalId.'?include=360View'` through the
  private `send()` with the headers of `fetchPage()` and the deadline. So the token, the cookies and
  `njuskalo_request` (30 s) are the ones the list uses. A 401 drops the cached token, as in `fetchPage()`.
  `parseDetail()`, in this order:
  1. a content type without `json`, or `captcha` or `perfdrive` in the body → `SourceBlockedException`;
  2. HTTP 401, 403 or 429 → `SourceBlockedException`;
  3. any other status than 200, 404 and 410 included → `UnexpectedValueException`. No sample has a 404
     (`docs/sources/njuskalo.md`), so no 404 body is known yet;
  4. else the DTOs `Njuskalo\Json\DetailDocument`, `DetailResource`, `DetailResourceAttributes` (`label`, `contentMode`, `href`,
     `coordinates`, `isApproximateLocationOnMap`, `state` and nothing of a person). `data.id` must equal
     `$externalId`. `state` `active` → the detail; `inactive`, `sold`, `deleted` → gone, with what the response
     still has; any other state → `UnexpectedValueException`.
- **Oglasnik.** `Oglasnik\Json\Ad` gains `description`, `Media` gains `fullscreen`, `Param` gains `name`,
  `formattedText` and `typeId`. `parse()` returns one `DetailData` beside each `ListingData`. No request is
  added.

## 3. Fetching: trigger, schedule, pace, record

### 3.1 `App\Fetch\DetailFetcher` (new, beside `ListFetcher`)

```php
final readonly class DetailFetcher
{
    /** How long a block of any run of a site stops the detail requests of all its places. */
    private const string COOLDOWN = '-1 hour';

    /**
     * The longest one detail can take: two requests, each with up to 30 s of limiter wait and its 30 s timeout.
     * Njuškalo's cold token and the detail, or Index's 202 and the followed request.
     */
    private const int SECONDS_PER_DETAIL = 120;

    /**
     * Asks for the detail of the new listings of a watched place that have no claim, the newest first, $limit
     * requests at most, each ending before $until. Every response is stored before it is parsed.
     *
     * @return ?FetchRun null when no request can be due: the adapter of the site does not implement DetailAdapterInterface, a run of the site ended
     *                   Blocked within the cooldown, or the place has no boundary yet. No run row is written then.
     */
    public function fetchForNewListings(SourcePlace $place, int $limit, \DateTimeImmutable $until): ?FetchRun;
}
```

Dependencies: `EntityManagerInterface`, `ResponseArchive`, `ResponseParser`, `FetchRunRepository`,
`FetchResponseRepository`, `ListingRepository`, `DetailClaimRepository`, `ClockInterface`, the adapter locator,
`LoggerInterface`. No rate limiter: both detail adapters pace each request themselves, and `source_page` paces
list pages only.

What one call does:

1. The adapter does not implement `DetailAdapterInterface`: return null.
2. `FetchRunRepository::hasBlockedRunSince($place->source, $now->modify(self::COOLDOWN))` is true: log it and return
   null. No run row is written, because a row would be a new block and extend the cooldown forever.
3. `$boundary = FetchResponseRepository::detailBoundary($place)` is null: return null.
4. Create the `FetchRun` in the `Detail` mode and flush.
5. Read `ListingRepository::findDetailQueue($place, $boundary, $limit + 1)`.
6. For each of the first `$limit`, in order:
   1. now plus `SECONDS_PER_DETAIL` is after `$until`: stop with `Capped`. No claim is taken, so the listing
      stays in the queue for the next run.
   2. `DetailClaimRepository::claim($run, $place->source, $externalId)` is false: go to the next listing.
   3. `fetchDetail($externalId, $url, $until)`.
   4. `ResponseArchive::store($run, $raw, $now, $externalId)`, the redirect's first answer first when there is
      one, each followed by `ResponseParser::parse()`.
   5. `parse()` gives `ParseFailure`: stop with `Failed` and the error "response <id>: <parse error>".
7. Finish: `CaughtUp`, or `Capped` when step 5 returned `$limit + 1` rows. `DeadlineReachedException` ends the run with
   `Capped` and its message as the error. `SourceBlockedException` ends it with `Blocked`, any other throwable with
   `Failed` and a logged trace, as in `ListFetcher`.

Step 6.1 is why the adapter's deadline is a backstop. With 120 s left at the claim, the two requests fit even
with full limiter waits and full timeouts. `DeadlineReachedException` inside the adapter then means that a limiter waited
longer than its interval, for example because another process used the site's limiter. The claim of that
listing stays unanswered, and the listing loses its detail: at most once wins over a retry.

The run bookkeeping (create, catch, finish) repeats about 20 lines of `ListFetcher::fetchNewest()`. They stay two
plain methods: a shared runner would need a callback and hide which outcome each loop sets.

### 3.2 The queue is a query

```php
// ListingRepository
/**
 * The listings last seen in a list run of $watched, first seen in a response after $boundary, that have no
 * claim. The newest first, by first_response_id.
 *
 * @return list<array{externalId: string, url: string}>
 */
public function findDetailQueue(SourcePlace $watched, int $boundary, int $limit): array;

// FetchResponseRepository
/** The largest response id of the first run of the place that set a watermark. Null before that run. */
public function detailBoundary(SourcePlace $place): ?int;

// FetchRunRepository
/** Whether a run of any place of the site ended Blocked at or after $since. */
public function hasBlockedRunSince(Source $source, \DateTimeImmutable $since): bool;
```

The queue in DQL, with explicit joins (a path such as `l.lastResponse.run.place` is not valid DQL):

```sql
SELECT l.externalId, l.url FROM App\Entity\Listing l
JOIN l.lastResponse lr JOIN lr.run lrun
WHERE lrun.place = :watched AND l.firstResponseId > :boundary
  AND NOT EXISTS (SELECT c.id FROM App\Entity\DetailClaim c WHERE c.source = l.source AND c.externalId = l.externalId)
ORDER BY l.firstResponseId DESC
```

```sql
SELECT MAX(f.id) FROM App\Entity\FetchResponse f
WHERE f.run = (SELECT MIN(w.id) FROM App\Entity\FetchRun w WHERE w.place = :place AND w.newestBumpedAt IS NOT NULL)
```

`hasBlockedRunSince()` joins `r.place p` and compares `p.source`. All three queries ran in `v2-QueueTest.php`.

`lrun.place = :watched` finds the listings of a watched place without walking the place tree: a listing is
written only by list pages, and a list page belongs to a run of the place that was searched. The claim's key is
the site and the listing's id, so "asked for" holds per site, whichever place asked.

This gives the decided strategy without stored state:

- **At most once.** The claim is committed before the request, and the queue skips a claimed listing.
- **Only new listings, no catch-up.** Listings that existed before the column have no first response id.
  Listings of a newly watched place's first list run that set the watermark are at or below its boundary. A
  blocked or failed first run sets no watermark, so the boundary waits for the run that does. None of this
  depends on a detail run having run, or on the cooldown.
- **Newest first.** When more arrive than the limit or the deadline allows, the freshest listings get their
  detail first and the rest wait for a quiet hour.

What each case leaves behind:

| The request | Claim | Archived | Asked again | The run |
|---|---|---|---|---|
| answered and parsed, also as gone | yes | yes | no | goes on |
| answered with an answer the parser does not know, or the parser fails | yes | yes, with `parse_error` | no. Fix the parser, then `app:responses:parse --failed` | ends `Failed` |
| block or captcha | yes | yes | no. That one listing stays without a detail | ends `Blocked`; the site's detail runs pause for an hour |
| no response (network), a second redirect, or the archive fails to store | yes, unanswered | no | no | ends `Failed` |
| the process dies after the claim | yes, unanswered or answered | as far as it got; `parsed_at` null when it died before parsing | no. `app:responses:parse --pending` parses what was stored | no outcome |
| the deadline came inside the adapter | yes, unanswered | no | no | ends `Capped` |
| not claimed: under 120 s left before the deadline | no | no | yes, by the next run | ends `Capped` |
| not claimed: a run of the site was blocked in the last hour | no | no | yes, by a later run | no run row |

No case asks a listing twice. An Index listing with a stale slug costs two requests (the 202 and the followed
one), and Njuškalo's token costs one more request when the cache is cold. Both are inside the one claim.

### 3.3 Trigger, schedule, cooldown

New command `app:fetch:details <source> <city> [--limit=N] [--until=<time>]` (`--limit` default 1, so a manual
run asks for one detail unless told; `--until` any date that `DateTimeImmutable` reads, default `+1 hour`). It
finds the watched place as `app:fetch` does, takes the same lock `app:fetch:<place id>` without waiting (another
run of the place makes it fail, as `app:fetch` does), and calls `DetailFetcher::fetchForNewListings()`. It prints one
summary line, or "no detail request due" for null, and fails when the run ended `Blocked` or `Failed`.
`app:fetch` does not change.

`FetchSchedule` changes in one method. Its callback takes the `MessageContext`, logs one info line with
`triggeredAt`, the current time and `nextTriggerAt`, and returns, for the watched places in id order:

1. `app:fetch <source> <city> --pages=5` for every place, as today;
2. then `app:fetch:details <source> <city> --limit=30 --until=<$context->nextTriggerAt - 1 minute>` for every
   place whose adapter implements `DetailAdapterInterface` (`FetchSchedule` takes the adapter locator).

`MessageGenerator::getMessages()` computes `nextTriggerAt` with the trigger's own `getNextRunDate()` before it
yields the batch, so it is the jittered time of the next hourly batch, 40 to 80 minutes later. The callback runs
when the worker polls the schedule, and `triggeredAt` is the time the batch was due. So the log line gives how
late each batch started, the number that shows whether a detail run delayed the lists. The minute before
`nextTriggerAt` covers parsing the last response and writing the run's outcome: no request can run past
`--until` (3.1, 2.1).

Why this is the smallest mechanism that keeps every list run on time:

- The one worker handles the messages of a batch one after another, in the order of the callback. With the
  lists first, no list run of a batch waits behind a detail request of the same batch.
- With `--until` passed down to every limiter wait and request, no detail run of a batch reaches into the next
  batch. A fixed limit alone does not: at 30 a place, the two Njuškalo places take up to 30 minutes and the six
  Index places 18, beside the list pages, and the next batch can come 40 minutes after this one.
- A list run and a detail run of one place never overlap: the worker runs one message at a time, and a manual run
  of either command meets the same lock.
- It adds no transport and no second consumer. A detail run cut by the deadline ends `Capped`, and the next hour
  goes on, newest first.

In a burst hour with a short gap, the places at the end of the batch (Index Varaždin and Zadar, after Njuškalo
Varaždin) can get no detail before the deadline. Their listings wait for the next hour.

**Cooldown.** Step 2 of 3.1 makes the detail runs of a site send nothing for an hour after any run of that site,
list or detail, of any place, ended `Blocked`. The list runs keep their schedule, as today. A `Failed` run does
not pause the details: it means no answer, an unknown answer or a local failure, not a refusal by the site.

`DETAILS = 30`. Measured on a copy of the live database (one day, 19 list runs of each place after its first):
the new listings of a list run were 0 to 127 on Njuškalo Zagreb (47 on average over the 16 runs with any), 0 to 2
on Njuškalo Varaždin, and 0 to 21 on an Index place. The day is the app's first, so every renewed ad was new to
it: the steady rate is lower (inferred). At 30 a place, Njuškalo's two places take at most 60 requests and 30
minutes of each hour, under the 120 requests that a 30 s limiter allows. `Capped` detail runs in a row are the
sign to raise it. Njuškalo has answered 10 detail requests 65 s apart from the home IP, never 30 at 30 s, so the
live check (8) starts lower.

## 4. `ResponseParser`, `ListingStore` and re-parse

`ResponseParser::parse()` keeps its signature and return type (`ParsedPage|ParseFailure`). Two things change
inside:

```php
// a list page, as today
$page = $adapter->parse($raw, $place);
// a response with detailOf: a page with no items, and one detail unless parseDetail() gave null
$detail = $adapter->parseDetail($raw, $response->detailOf);
$page = new ParsedPage([], false, [], null === $detail ? [] : [$detail]);
// for both, before the flush that records the parse
$unknown = $this->store->save($response, $page);   // was: $page->listings
```

The existing `try` covers both parse calls, so a blocked or unreadable detail response is recorded and
reported as a list page is. A response with `detailOf` whose adapter does not implement `DetailAdapterInterface` is a `LogicException`.
The lines of `$unknown` join `$page->skipped` in `parse_error` and in the returned page, so
`ParseResponsesCommand` counts them with no change.

```php
// ListingStore
/**
 * Saves the items, then the details. The caller flushes, with the record that the response was parsed.
 *
 * @return list<string> one line for each detail whose listing is not in the database
 */
public function save(FetchResponse $response, ParsedPage $page): array;
```

1. `findByExternalIds()` with the external ids of the items and of the details together. A detail response has
   no item, so its listing is found only this way.
2. When there are details, `ListingDetailRepository::findByListings(list<Listing>): array<string, ListingDetail>`
   loads the detail rows of the listings found in 1, by the listing's external id, in one query.
3. The items, as today. A listing that an item creates is added to the known listings, so a detail of the same
   Oglasnik page finds it. It has no detail row yet. Its `firstResponseId` is the response's id.
4. Each detail: its listing among the known ones, then `observe()` on its row or `new ListingDetail(...)`. No
   listing: one line (a detail replayed after retention removed the list page that had the listing).

The return type was `list<Listing>`, which no caller reads; it becomes the lines of step 4.

`app:responses:parse` and `FetchResponseRepository::findToReparse(ReparseScope)` do not change. They replay in the
order `(fetched_at, id)`, so the list page that created a listing is applied before its detail response. `--all`
on deploy fills `listing_detail` for every Oglasnik listing in the kept list pages, with no request, and leaves
`first_response_id` null on every listing that had it null. `ListFetcher` does not change. `ResponseArchive::store()`
gets a fourth argument, `?string $detailOf = null`, passed to the `FetchResponse` it creates.
`ResponseArchive::purge()` does not change: a detail body is a response body, so it goes after 30 days.

## 5. Precedence: `App\Listing\EffectiveListingDql` (new)

```php
/**
 * The one place that says whether a reader gets the list's or the detail's value: DQL over a listing "l"
 * LEFT JOINed with its ListingDetail "d". The detail wins for rooms, floor and point. A floor and a point are
 * taken whole from one side. The first publication is the earlier of the two. Everything else is the list's.
 *
 * An expression has no column affinity in SQLite and DBAL binds a float as text. Compare an expression with
 * ":param + 0", never with ":param": "rooms = 2" matches nothing otherwise (prototype/effective/README.md).
 * An expression has no Doctrine type either: a date comes back as text and an enum as its value.
 */
final class EffectiveListingDql
{
    public const string ROOMS = 'COALESCE(d.rooms, l.rooms)';
    public const string FLOOR = 'CASE WHEN d.floor IS NOT NULL THEN d.floor ELSE l.floor END';
    public const string FLOOR_TO = 'CASE WHEN d.floor IS NOT NULL THEN d.floorTo ELSE l.floorTo END';
    public const string LAT = 'CASE WHEN d.lat IS NOT NULL THEN d.lat ELSE l.lat END';
    public const string LON = 'CASE WHEN d.lat IS NOT NULL THEN d.lon ELSE l.lon END';
    public const string LOCATION_PRECISION = 'CASE WHEN d.lat IS NOT NULL THEN d.locationPrecision ELSE l.locationPrecision END';
    public const string PUBLISHED_AT = 'CASE WHEN d.publishedAt IS NULL THEN l.publishedAt WHEN l.publishedAt IS NULL OR d.publishedAt < l.publishedAt THEN d.publishedAt ELSE l.publishedAt END';
}
```

The precedence rules apply to whatever the detail fills. With 1.4, a Njuškalo floor always comes from the list,
and an Index point too.

```php
// App\Listing\ListingView (new)
/** What the page of one listing gets: the list's row, the detail's row when there is one, the values of EffectiveListingDql, and the price history. */
final readonly class ListingView
{
    /** @param list<PricePoint> $prices oldest first, as PricePoint::sortKey() orders them */
    public function __construct(
        public Listing $listing,
        public ?ListingDetail $detail,
        public ?float $rooms,
        public ?float $floor,
        public ?float $floorTo,
        public ?float $lat,
        public ?float $lon,
        public ?LocationPrecision $locationPrecision,
        public ?\DateTimeImmutable $publishedAt,
        public array $prices,
    );
}

// ListingRepository
public function findView(Source $source, string $externalId): ?ListingView;

// PricePointRepository
/** @return list<PricePoint> oldest first: the site's own earlier price (seenAt null) before every price we saw */
public function findForListing(Listing $listing): array;
```

`findView()` runs three queries. The first selects `l`, its place and the seven constants as scalars, with
`leftJoin(ListingDetail::class, 'd', 'WITH', 'd.listing = l')`, `WHERE l.source = :source AND l.externalId =
:externalId` (plain columns, so the cast trap does not apply here). It turns the text of `PUBLISHED_AT` into a
UTC `DateTimeImmutable` and the text of `LOCATION_PRECISION` into the enum. The second is
`ListingDetailRepository::findOneBy(['listing' => $listing])`: a second root entity in an arbitrary join makes
Doctrine return a mixed result. The third is `PricePointRepository::findForListing()`, because
`Listing::$prices` is private. It orders by `seenAt`, then by the response's id: SQLite sorts a null first in
ascending order, which puts the site's own earlier price first, as `PricePoint::sortKey()` does.
`ListingRepository` takes both repositories in its constructor, as it takes `LocationRepository`.

The table does not change now: `findInCity()` and `ListingSort::dql()` still read `l.rooms` and `l.floor`.
Until the table is enriched, a Njuškalo row can show the title's guess where the page shows the detail's room
count. The later change is `prototype/effective/variants/C.patch`.

## 6. The detail page

```php
// ListingController
#[Route('/oglas/{source}/{externalId}', name: 'listing')]
public function show(ListingRepository $repository, Source $source, string $externalId): Response;
// 404 when findView() gives null. BackedEnumValueResolver answers 404 when {source} is no Source.
// Renders listing/show.html.twig with ['view' => ListingView].
```

The address uses the site and the site's id, the unique key of `listing`. It stays the same after the
projections are rebuilt, and `listing.id` does not.

`App\Twig\LabelExtension` gets `#[AsTwigFilter('source_label')] public function sourceLabel(Source $source): string`:
Oglasnik, Index oglasi, Njuškalo. The row's inline map moves into it, so the row and the page share one map.

`templates/components/ListingRow.html.twig`: the title links to
`path('listing', {source: listing.source.value, externalId: listing.externalId})`, and the site cell reads
`listing.source|source_label`.

`templates/listing/show.html.twig`, plain, Croatian, everything escaped. What it reads from `view`:

| On the page | From |
|---|---|
| title, "Otvori na <izvor>" (`rel="noreferrer"`) | `listing.title`, `listing.url`, `listing.source\|source_label` |
| "Oglas više nije objavljen na izvoru (stanje od ...)" | `detail.gone`, `detail.response.fetchedAt` |
| "Detalji ovog oglasa nisu dohvaćeni." | `detail` is null |
| Cijena, prijašnja cijena, površina, €/m² | `listing.priceEur`, `previousPriceEur` when `priceDropped()`, `areaM2` |
| "Povijest cijene": date and price, when there is more than one point | `view.prices`: `seenAt` (null: "prije, prema izvoru"), `priceEur` |
| Sobe, Kat | `view.rooms\|rooms_label`, `view.floor\|floor_label(view.floorTo)` |
| Kvart, Oglašivač, Izvor | `listing.place`, `listing.privateSeller`, `listing.source\|source_label` |
| Lokacija: "točna" or "približna", with the point | `view.locationPrecision`, `view.lat`, `view.lon` |
| Objavljen, Obnovljen, Prvi put viđen, Zadnji put viđen | `view.publishedAt`, `listing.bumpedAt`, `firstSeenAt`, `lastSeenAt` |
| "Podaci s oglasa": a `<dl>` of label and values | `detail.attributes` |
| Opis | `detail.description\|nl2br` |
| Slike | `detail.photos`, each `<img loading="lazy" referrerpolicy="no-referrer">`; without a detail, `listing.photoUrl` |
| "Detalji dohvaćeni ..." | `detail.response.fetchedAt` |

The page shows no phone list, seller name, user id or street: no column has them. The description is shown as
the seller wrote it, so it can hold a name or a number that the seller put there.

## 7. Migration

One file, generated by `doctrine:migrations:diff` and kept as generated (`v2-migration.php` beside this file):

- `CREATE TABLE detail_claim` with the foreign key `detail_claim_run`, the unique index on `(source,
  external_id)` and the index on `run_id`;
- `CREATE TABLE listing_detail` with `listing_detail_listing` and `listing_detail_response`, the unique index on
  `listing_id` and the index on `response_id`;
- `ALTER TABLE fetch_response ADD COLUMN detail_of VARCHAR(255) DEFAULT NULL`;
- `ALTER TABLE listing ADD COLUMN first_response_id INTEGER DEFAULT NULL`.

No table is rebuilt. `detail_of` has no index, and an added index is what makes DBAL rebuild a SQLite table
(`SQLitePlatform::getSimpleAlterTableSQL()`). `first_response_id` has no foreign key for the same reason.
Measured on a copy of the live database (`/tmp/najam-live.db`, 2,556 listings, 396 responses, 2,639 price
points): the migration keeps every row count, `PRAGMA foreign_key_check` is empty, `doctrine:schema:validate` is
in sync, a second diff finds no change, and all 2,556 listings have `first_response_id` null.
`down()` drops both tables and both columns, as generated.

## 8. Verification, in the order of building

Each unit ends in its own check. `composer check` passes after each. Fixtures keep their real descriptions. Their
structured personal fields are replaced by made-up values that the tests look for.

| Unit | Tests | Live check |
|---|---|---|
| 1. `DetailData`, `ListingData::checkFlat()`, `ParsedPage::$details`, `ListingDetail`, `ListingStore`, the migration's `listing_detail` | `DetailDataTest`: a half floor range or a point outside Croatia throws. `ResponseParserTest` with `JsonAdapter` giving details: one page creates a listing and its detail (the lookup of items and details together); a detail response with no item finds a listing created by an earlier response; twice is once; two responses in both orders leave the later one's values; a detail of an unknown listing is a line in `parse_error` and no row. `SchemaTest` stays green, with every foreign key named | On a copy of the live database: migrate, `doctrine:schema:validate`, `doctrine:migrations:diff` reports no change, row counts kept, `PRAGMA foreign_key_check` empty |
| 2. Oglasnik fills details | `OglasnikAdapterTest` on the saved page: a description behind a `$<id>` reference, all photos, `re_flat_extra` as one attribute with several values; no attribute labelled "Broj soba", "Površina" or "Kat"; no value `[object Object]`, `1` (a CHECKBOX) or `,none`; no `parameter_4` or `parameter_5`; the made-up `phones[]` numbers, user name and street of the fixture are in no attribute label or value | `docker compose exec app bin/console app:responses:parse --all`, then `SELECT COUNT(*) FROM listing_detail d JOIN listing l ...` equals the Oglasnik listings in kept pages, and `SELECT COUNT(*) FROM listing WHERE first_response_id IS NOT NULL` is 0. No request is sent |
| 3. `EffectiveListingDql`, `findView()`, `findForListing()`, route, template, `source_label`, row link | `ListingRepositoryTest`: detail rooms win; a floor comes whole from one side; the list's point when the detail has none; the earlier publication; the scalars are `float`, `LocationPrecision`, `DateTimeImmutable`; the prices come oldest first with the site's own earlier price before ours. `ListingControllerTest`: the row links to `/oglas/<source>/<id>` and shows the site's label; the page shows description, attributes, photos, the effective rooms and the price history; a listing without a detail shows the notice; an unknown id or site is 404 | Open an Oglasnik listing from `/` in the browser |
| 4. `detail_of`, `first_response_id`, `detail_claim`, `FetchMode::Detail`, `countCappedInARow()` by mode, `DetailAdapterInterface`, `Deadline`, the `ResponseParser` branch, `DetailFetcher`, the queue, `app:fetch:details` | **Boundary** (`v2-QueueTest.php` holds the first three): a listing first seen in the boundary response and one first seen in a later response of the same second: only the later one is queued; a listing with `first_response_id` null is never queued, also after `app:responses:parse --all`; a place whose first run is Blocked has no boundary and sends 0 requests, its next run sets the watermark and its listings are held, and the listings of the run after are queued; all of this with no detail run in between; a Blocked run of the site within the hour makes the detail run send 0 requests and write no run row, and after the hour the listings first seen during it are queued. **Claims and requests**, with `MockHttpClient` counting every request, token and redirect included, as `FetchCommandTest` does: a listing first seen after the boundary gets 1 request, a claim, a response with `detail_of` and a detail row; the next run sends 0, also after a parser failure, a block, a network error from `MockResponse`, an archive that fails to store (a trigger on `fetch_response`, as in the review's test) and a second redirect; a cold Njuškalo token adds exactly 1 request for the run; an Index 202 adds exactly 1; a listing claimed by another place of the site is not asked again; `claim()` twice gives true, then false. **Unknown answers**: a Njuškalo JSON 404, a Njuškalo 200 with an unknown `state` and an Index 500 turbo-stream are archived with `parse_error`, end the run `Failed`, and the next queued listing gets no request in that run; an Index 403 or 429 with a turbo-stream body is `Blocked`. **Deadline**: an `--until` under 120 s away sends 0 requests, takes no claim and ends `capped`; with a stub limiter that waits 29 s on a `MockClock` (`v2-DeadlineTest.php`), a deadline 1 s away sends nothing, a deadline 80 s away sends the cold token and not the detail, a deadline 120 s away sends both, and the clock never passes the deadline; `max_duration` of each request is the time left. **Mode**: a capped detail run does not raise `pageLimitFor()`, and a detail run that caught up does not end a chain of capped list runs. Oglasnik writes no detail run | The migration on a copy of the live database, as in unit 1 |
| 5. `IndexAdapter` detail | `IndexAdapterTest` on fixtures from `prototype/out/details/index/`: `fetchDetail()` requests `https://www.index.hr/oglasi/nekretnine/najam-stanova/oglas/<slug>/<code>.data` (one `/oglasi`); 200 (floor from `flatFloorPosition`, `postedTime`, attributes with matched option titles: "Fiksna cijena: Ne", "Agencijska provizija: Ne naplaćuje se", a `ValueOnly` group with only its `true` fields, "Godina izgradnje" from `yearBuilt`; no rooms, area, floor or `numberOfFloors` attribute); 404 `adNotFound` (`gone/7727451.data`) → gone, not `SourceBlockedException`; 202 → null; an HTML page → `SourceBlockedException`; another listing's code → throws; the made-up `seller.username` is in no attribute | Alen runs `app:fetch:details index zagreb --limit=2` after a list run that brought a new listing: at most 2 requests, 6 s apart in `fetched_at`, `caught_up`, the page shows the detail |
| 6. `NjuskaloAdapter` detail | `NjuskaloAdapterTest` on fixtures from `prototype/out/details/njuskalo/`: rooms, point and precision; floor and `published_at` null; the second "Grijanje:" gives (Broj kupaonica s WC-om, 1) and no "Grijanje" attribute holds a bathroom line; "Troškovi:" gives (Iznos pologa, 850 EUR); no "Ulica", "Šifra oglasa", "Kat" or "Broj soba" attribute; "Dostupno od: 01.12.2026." stays; `inactive` → gone with its data; a captcha body → `SourceBlockedException`; the made-up street and contact name of the fixture are in no attribute | In the app's container (the home IP of the worker): `app:fetch:details njuskalo zagreb --limit=2` twice as above: HTTP 200, 30 s apart, then the next hourly list run is not blocked |
| 7. `FetchSchedule` sends detail runs | `FetchScheduleTest`: each hour, every `app:fetch` message comes before every `app:fetch:details` message; detail messages go to Index and Njuškalo places only; each has `--limit=30` and `--until` one minute before the next batch's `triggeredAt`; the callback logs `triggeredAt` and `nextTriggerAt` | After a day, the queries below |

The live queries of unit 7, on the `data` volume's database:

```sql
-- outcomes of the detail runs
SELECT outcome, COUNT(*) FROM fetch_run WHERE mode = 'detail' GROUP BY 1;
-- at most one answer per claimed listing, not counting Index's 202: must be empty
SELECT c.source, c.external_id FROM detail_claim c
JOIN fetch_response f ON f.run_id = c.run_id AND f.detail_of = c.external_id
GROUP BY c.id HAVING SUM(f.status <> 202) > 1;
-- every detail response has its claim: must be empty
SELECT f.id FROM fetch_response f WHERE f.detail_of IS NOT NULL
AND NOT EXISTS (SELECT 1 FROM detail_claim c WHERE c.run_id = f.run_id AND c.external_id = f.detail_of);
-- unanswered claims, with the outcome of their run
SELECT c.source, c.external_id, r.outcome, r.error FROM detail_claim c JOIN fetch_run r ON r.id = c.run_id
WHERE NOT EXISTS (SELECT 1 FROM fetch_response f WHERE f.run_id = c.run_id AND f.detail_of = c.external_id);
```

Lateness: from the schedule's log lines in `var/data/log/`, the current time minus `triggeredAt` of each batch,
and the `started_at` of the batch's first list run minus `triggeredAt`. Both stay within the time of the list runs
before it in the batch, and no batch waits for a detail run of the batch before.

## 9. Left open, not built

- **Catch-up of held listings:** a second selection for `DetailFetcher` (for example a lower boundary). The rule
  "one claim per listing" stays.
- **Re-fetch after an edit, a retry of an unanswered claim, confirming gone:** each needs a claim that can be
  taken again, for example a claim per listing and reason. `observe()` already lets the newer response win. A
  re-fetch that finds a gone ad would need `observe()` to keep the content of the older response.
- **A full rebuild of `listing`** (delete the rows, then `app:responses:parse --all`) fills `first_response_id`
  from the oldest kept response. For a listing whose first responses retention removed, that can be above the
  boundary, so it enters the queue once if it has no claim. The listings that existed before the column are
  affected the same way. Before such a rebuild, keep a copy of `first_response_id` or accept one request for
  each such listing.
- **Detail fields in the table:** `C.patch`, section 5.
- **Which side won:** `ListingView` is where a per-field source would go.

**Docs to change with the build:**

- `docs/architecture.md`: "List and detail" (the claim, `detail_of`, `first_response_id` and the boundary, the
  schedule order, the deadline and the cooldown), "Not built yet", and the paragraph that ends "nothing is shown
  or published": personal data is now also in `listing_detail.description`, shown to the instance's users, and
  kept after the bodies are purged.
- `docs/pravno.md`, "Osobni podaci": the database keeps the descriptions as the sellers wrote them, with the
  names and phone numbers they put there, for as long as the listing row exists. The instance is for its owner
  and friends and is not reachable from the public internet. A public instance would need the descriptions
  stripped or dropped. No database copy is given to others. New text in English, as `AGENTS.md` says.
- `docs/prije-objave.md`: the detail fixtures in `tests/fixtures/` hold real descriptions with phone numbers
  and names, so they are replaced with made-up text before the repository goes public, and no database copy
  goes with it.
- The three `docs/sources/` files where they say the app does not read the detail.

## Rationale: the alternatives considered and rejected

**Chosen shape:** a claim before every request, a queue derived from tables, a response-id boundary, the detail
response marked by one column, and all details through one store path. Each fact has one owner: `detail_claim`
says that a listing was asked for, `detail_of` says what a response is, `first_response_id` and the first
watermark run say what is new, `EffectiveListingDql` says who wins, and the schedule's message order says that lists come
first.

**The response row as the record of the request (design v1).** The row exists only after the answer is stored,
so a failure between the request and the commit, or no answer at all, asked the listing again. The review's test
`testFailureBetweenGetAndCommit` sent 2 requests. The claim is committed before the request.

**A unique key on `fetch_response` instead of a claim table.** `fetch_response` has no source column, an added
index rebuilds it, and a response exists only after the answer.

**Releasing a claim when the deadline comes before the request.** It would give the listing back to the queue,
but the adapter cannot always tell which request was cut (the token, the 202 or the followed one), and a release
path is a second writer of claims. Checking for 120 s before the claim makes the case rare, and a claim that is
never deleted is easy to audit.

**A time boundary: the first detail run's start against `first_seen_at` (design v1).** Both are whole seconds,
so a listing held at 12:00:00.100 counted as new against a boundary at 12:00:00.900 (the review's test). The
boundary also waited for the first detail run, which the cooldown could delay while list runs added listings that
were then held. Response ids order responses of one second, and the first watermark run does not depend on any
detail run.

**Claims inserted for every existing listing at rollout.** It holds them, but `first_response_id` null does the
same with no write, and it would put rows that record no request into the request ledger.

**`listing.first_response` as a foreign key.** A column with a foreign key rebuilds `listing`, which
`price_point` and now `listing_detail` reference. The plain id is ordered and never rebuilt; the row it names is
never deleted (purge keeps the rows).

**Detail runs inline in `app:fetch`, after the list of the same place, under its lock.** It gives the order and
the exclusion for one place, but the one worker then runs the details of Njuškalo Zagreb (up to 15 minutes)
before the lists of the 12 places after it.

**A separate recurring message for the details, at a fixed minute.** A second schedule entry must guess a minute
that the jitter (0 to 20 minutes) and a slow list batch do not cross. The callback's own `nextTriggerAt` gives the
exact time, and the order of one callback needs no guess.

**Fetch inline in `ListFetcher`, right after the page that brought a new listing.** Up to 127 new Njuškalo
listings in one list run means up to 63 minutes of requests inside it, and a block of a detail would read as a
block of the list and stop its watermark.

**A Messenger queue of one message per new listing (candidate 3).** It needs a transport table, a second receiver
and a dispatch that a crash after the commit can lose, and its retries can ask one listing up to three times.

**A deadline checked only between listings (design v1).** A limiter wait (30 s), a cold token and a slow answer
come after the check, so a run could end 73 s after its deadline (the review's test: 13 s past the next batch).
The deadline now reaches each wait and each request.

**Every 404 or 410 of Njuškalo as gone (design v1).** No sample has one. A JSON 404 of a moved route would have
marked every listing gone. Now only the states that the app's code knows are gone, and an unknown answer stops the
run.

**Removing phone numbers and e-mail addresses from descriptions (design v1).** Alen's decision: the instance is
private, and `docs/pravno.md` rules out a public display only. The review also found numbers that the rule
missed. With the rule gone, `PersonalData`, the stripping in `DetailData` and the `DetailAttribute` class go too.

**Mark the response by its URL, or by the run's mode.** The URL changes with Index's slug. The mode says what a
run is but not which listing a response belongs to: Index's 404 names the ad by UUID, not by code.

**One hand-written migration with an index on `detail_of` (design v1).** No query reads by `detail_of` now, so the
index and the hand-written file go, and the generated migration adds columns in place.

**Typed columns for deposit, utilities, furnishing, pets, heating, parking and the rest (candidate 3).** About
20 columns and their enums, normalized three ways, for a page whose look comes later. `attributes` shows all of
it and keeps the facts after the body is purged.

**`ListingData::$detail` for Oglasnik (candidates 2 and 3).** A second way into the store beside the detail
responses. `ParsedPage::$details` is one way for both.

**A `listing_photo` table.** `docs/architecture.md` plans it for a hash per photo. Until dedupe needs that, a
JSON list is one column.

**Detail columns on `listing` (variant D), a view (A), merge on write (B).** Decided against in
`prototype/effective/README.md`. This design is variant C.

**`/oglas/{id}`.** Shorter, but the id changes when the listings are rebuilt from the archive.

**A shared runner for `ListFetcher` and `DetailFetcher`, a nullable `fetch_run.from_page`, a new `RunOutcome`
case.** The runner adds a callback layer for 20 lines, the nullable column rebuilds a table that `fetch_response`
references, and the existing outcomes describe a detail run.

## What grew and what shrank against design v1

Grew, each for a finding of the review: the `detail_claim` table and `DetailClaimRepository::claim()` (B2),
`listing.first_response_id` and `detailBoundary()` (B4), `Deadline::waitForLimiter()`, `DeadlineReachedException`, a clock in two
adapters and the 120 s check (B3), the recognized-answer orders of 2.2 (S6, S7), the matched-title rule and
`yearBuilt` (S8), one log line in the schedule (S9).

Shrank: `PersonalData` and the stripping, the `DetailAttribute` class, the detail Baseline run and
`detailBaseline()`, the index on `detail_of`, the hand-written second migration, and the `NOT EXISTS` through
`fetch_response`, `fetch_run` and `source_place` (the claim carries the source).
