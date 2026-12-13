# Rationale

What I considered for [model.md](model.md), what I rejected, and why. "Measured" means that a script in `proto/`
or a count over `prototype/out/` shows it. "Inferred" means that I reasoned it from what was measured.

## The grafts

Six things came from the other two candidates after the arena. I took all six. Two of them replace choices that I
had defended, and the evidence for both was already in this folder.

**Named foreign keys and the schema editor API** (candidate 2). My check "the diff after creating the schema is
empty" passed because the scripts ran with the option that ORM 3.8 deprecates. With the option on, as the app will
have it, `source_place` was rebuilt by every diff (measured, 8 statements,
[doctrine/dbal#7630](https://github.com/doctrine/dbal/issues/7630)). The check tested a setup that the app would
not have had. Every script now uses one `bootstrap.php` that is set up as the app should be.

**A number for an attic** (candidate 2). I had rejected a number above the real floors as a magic value and left
an attic as null. Against it: null also means "the site did not say", so "potkrovlje" and "no floor given" became
the same row, and the label that people look for when they want a top flat, or want to avoid one, was lost. For it: the numbers follow the order
of Njuškalo's own filter (25+, potkrovlje, visoko potkrovlje, penthouse), "at least the first floor" includes an
attic and "at most the fourth" excludes it, which is right both times, and one table (`Labels::FLOORS`) reads and
shows the names. I kept my two columns: `floorTo` always has a value, so a filter never needs a `COALESCE`.

**`flat`, `flat_listing` and `listing_detail` as tables** (candidate 2). I had proposed `listing.duplicate_of_id`
and a `fetch_response.listing_id`, and called both additive. My own `check.php` says otherwise: a column with a
foreign key rebuilds the table on SQLite. A rebuild of `listing` is avoidable risk, and a rebuild of
`fetch_response` copies the one table that nothing can restore. With tables of their own, `later.php` shows the
whole future as 8 new tables and 5 plain columns. The same rule now covers marks and photos. What I gave up: with
`duplicate_of_id` a flat was simply its first listing, and a mark on it needed no extra thought. With `flat_listing`
the review query has to treat the listings of one flat as one.

**No `Set-Cookie` in the archive** (candidate 3). I kept all headers because a block shows in them. A cookie is
not that: it is the session that the fetch holds with the site, and Njuškalo's are the anti-bot kind. The fetch
keeps them where it needs them (its cookie jar), and the archive has no use for them.

**An earlier price of 1** (candidate 3). The same placeholder as in the price. `ListingData` now refuses it, so an
adapter cannot forget.

**WAL, `synchronous = NORMAL`, `busy_timeout`** (candidate 3). The fetch writes while requests read, and without
WAL a reader waits for the writer. I made it one middleware with the foreign keys, so there is one place that
says how a connection is set up, and `prove.php` checks the four values.

Beyond the list, the three adapters in `proto/` now pass PHPStan at level max. They read the decoded response
through `Node`, a typed reader of about eighty lines. "PHPStan max" was a decision for the app, and a design whose
adapters could not pass it had a hole.

## The official location data

DGU's open data and OpenStreetMap were compared with the sites' names after the grafts
(`prototype/out/locations/match.txt`). Four things followed, and each had an alternative.

**A kind for settlements** (naselje), between city and district. DGU's tree is county, unit of local
self-government, settlement, so it would mirror the register. Rejected: the sites and the people who search do
not think in settlements. Sesvete is a district of Zagreb to them, Stobreč a part of Split. A fifth kind would
sit between "city" and "district" for some cities and be the city itself for others (Rijeka is one settlement,
Zagreb is 68). A settlement inside a city becomes a district or a neighbourhood, and its `ref` still says that it
is DGU's settlement.

**One key column without a source in it**, or a column per source. No source has the whole tree: DGU stops at
the settlement, OpenStreetMap has the districts and most neighbourhoods, and 7 to 35% of the sites' neighbourhood
names are in neither and will be rows that a person makes. A bare id could collide between sources, and a column
per source would be three nullable columns of which exactly one is set. One `ref` with its source in front is
unique by construction, and the constructor of `Location` checks its form.

**The outline as a column of `location`.** Only a county, a city and a district have one, so the column would be
null for most rows (the neighbourhoods), and it is a large text that every query for a location would carry.
It is a table of its own, later, and its entity refuses a neighbourhood.

**A wider automatic rule**: also the parts around "/", the text in parentheses, "sv." for "sveti", and spellings
one letter apart. The match report counts these, and they would map more: "Gornji grad / Centar" to "Gornji
grad", "Costabella" to "Kostabella". Rejected for the automatic rule: the same report has "Kozari" one letter
from "Komari", which is another place. A wrong mapping is silent, and an unmapped
place is one click on a list that is sorted by how many listings wait. The rule compares names without case,
diacritics, punctuation and the three words of the registers, and nothing more. In `prove.php` that maps all 38
district places of Zagreb, 16 of which are spelled differently from the location, and 15 of the 27 places of
Osijek.

## The rule behind the size

Store now what cannot be computed later. Leave out what the archive can give back.

- Cannot be computed later: a response of a site, and how a fetch run ended. These are the archive and `fetch_run`.
- Computed from the archive, and stored because the table reads them on every request: the columns of `listing`.
  When a response was fetched decides `firstSeenAt`, `lastSeenAt` and `priceChangedAt`, so parsing it again gives
  the same values.
- Not stored until a screen needs them: coordinates, the gallery, the year of construction, the description. A
  later column is filled by parsing the archive again. Measured: with two columns emptied, parsing the archive
  again restores every row and changes nothing else.
- Never computed from a site: where a place is. That is our own tree, and a mapping from each site's places to
  it. A listing keeps what the site said (its place), so a better mapping needs no second look at the response.

The archive was not in the first version of this design. It replaced `listing_raw`, which kept one object per
listing for the same purpose. Redesigned with the archive as the starting point, the model has one raw store, one
function that turns a response into rows, and one command that calls it again.

## Alternatives: the response archive

**Keeping `listing_raw` beside the archive, as the latest object per listing.** It would make thinning safe for
every listing, and a new column would take seconds instead of minutes. Rejected for now, for three reasons. It is
written by the parser, and the archive exists because the parser can be wrong. It is a second raw store with its
own replay path. And the archive can produce it on the day thinning needs it, so nothing is lost by waiting. The
cost is stated in model.md: after thinning, a listing not seen since the horizon gets no new columns.

**A pointer from `listing` to its last response.** Rejected: `listing.last_seen_at` is `fetch_response.fetched_at`
by construction, so the pointer repeats a fact, and a foreign key to a table that is thinned must be nullable or
block the thinning. A pointer also cannot keep a response alive cheaply. Inferred from the saved pages: Njuškalo's
30 newest listings span 96 minutes, so every hourly response is the last sighting of some listing that then drops
off page 1. Keeping "the last response of every listing" would keep nearly every response.

**The clock for `firstSeenAt` and `lastSeenAt`.** That was the first version: `save(..., $now)`. With an archive
it is wrong. A response that failed to parse on Monday and is parsed on Wednesday would make its listings "new on
Wednesday". The time of the response is the only value that is the same on every replay.

**Applying only responses newer than the row.** Simpler than the three cases of `observe()`, and wrong in two
places. A response that is parsed late would be dropped, although it may hold the true first sighting. And the
latest response, parsed again for a new column, would be ignored, because it is not newer than itself.

**Recording a price change from a late-parsed response.** It would need the order of all prices, which is a price
history table. Without one, a late response leaves the price pair alone, and the change is dated at the first
later response that was parsed. See "Price history" below: the archive now makes that table buildable afterwards,
within the thinning horizon.

**The stop rule from the listings** ("stop at a listing whose `bumpedAt` is already stored"). That was the first
version, and it forced one transaction per run. With the archive, a response can sit unparsed, so the listings no
longer say what was fetched. `fetch_run.newest_bumped_at` says it, and only for runs whose paging came to its end.
The transaction shrank to one response, and a run that dies in the middle keeps what it stored.

**A cursor column on the watched place** for the same purpose. It would be one value that every run updates. The
value on the run is written once and never changed, and "the newest of the runs that finished" is one `MAX()`.

**Strict parsing: one unreadable listing fails the response.** The archive makes this safe, because nothing is
lost. I still rejected it: a single odd ad would hide the other 99 listings of an Oglasnik page from the user
until someone fixes the parser. `parse()` skips the listing and records it in `parse_error`, and the response is
picked up by the same `--failed` replay.

**Archiving in the HTTP client, so that no request can escape.** It would also store Njuškalo's token response,
which is a credential and holds no listing, and Index's 202 answer that only names the next URL. The archive
stores what `parse()` reads. The fetch loop is the only caller of `fetchPage()`, and it stores before it parses.

**BLOBs in SQLite instead of files.** Measured in `proto/bench-archive.php`, 5 rounds: write 0.113 ms against
0.086 ms a body, read 0.018 against 0.017. No difference that matters. I chose files for operation, not speed:
the database stays a few MB, thinning is deleting folders, and a body can be read with `zcat`. BLOBs would be the
better choice if one file to back up mattered more than its size. With `auto_vacuum = INCREMENTAL` they also give
space back without a full `VACUUM` (0.36 s for 30 of 90 days), so nothing rules them out.

**zstd.** 19% smaller than gzip at level 3 on the saved responses, 0.4 GB a year for each city. Rejected for now
because it adds an extension to the image and to every machine that runs the tests, and gzip is in PHP. The codec
is the file extension, so this can change without touching old files.

**`body_path` and `body_bytes` as columns.** Both follow from other columns or from the file. A stored path can
disagree with the place the code computes.

**`fetch_run (source, city_id)` without a reference to the place that was searched.** Then a run could name a
pair that has no row, and a replay could not find the depth that `parse()` needs. `fetch_run.place_id` points
to the watched `source_place`.

## Alternatives: the listing model

**A `Flat` entity now, with `Listing` under it.** The mockup's model has one row per flat with `sources[]`. I
rejected it for now: without a matcher every flat has exactly one listing, so the table would only add a join and
a second insert. Later it is `flat` and `flat_listing` ("The grafts"), and only the listings that the matcher has
paired get a row.

**`listing.location_id`, resolved when the listing is saved** (the sketch). Then a mapping that is added later
reaches no existing listing until its response is parsed again, and it never reaches a listing whose response
was thinned. Mapping is slow hand work that goes on for as long as the sites invent names, so this would be the
common case. Keeping both `place_id` and `location_id` on the listing would fix it with an update at mapping time,
and would store one fact twice. With `listing.place_id` alone the location is one join away and cannot be stale.
The cost is that join in every query that filters or shows a location.

**A separate table for the unmapped names.** It would hold a site, a name or id, a parent and a count: the columns
of `source_place`. As rows of `source_place` with `mapped = false`, the unmapped places are also what the
listings point to, so the count is a join and mapping one is an update of the row that is already there.

**Unmapped places with a null location.** Truer than "the location of the parent", but every query for the
listings of a city would then have to climb the site's tree to the first mapped ancestor. Inheriting at creation
keeps the queries flat. The price is one rule, kept in `SourcePlace::mapTo()`: when a place moves, the unmapped
places below it move too.

**Keeping `level` as a column** on the watched places. It would repeat what the site's tree says: Zagreb's place
has no parent on any site, Osijek's has one. `depth()` reads that, and one concept (the enum) is gone. The cost is
one more seeded row per site and city, the county above it.

**The adapter resolves places itself.** Then `parse()` would read the database, and the same response could give
a different page tomorrow. `parse()` returns what the site says (`PlaceRef`), and the store does the lookup.

**A unique key on `(parent, name)` of a site's places.** It is the identity of a place that has no id, so it is
tempting. Measured: names are unique under their parent in the four lists of districts saved from Oglasnik. I left
the key out because a site that broke the rule once would stop the fetch, and the lookup does not need it.

**A path column or an ancestor table on `location`**, for "everything in Zagreb". Both repeat `parent_id` and must
be rebuilt when a node moves. The tree is a few thousand rows and is read-only between imports, so the subtree is
one recursive query, and the listing query takes its ids.

**One table per level** (county, city, district, neighbourhood). It would make "a district under a
neighbourhood" impossible by construction. Rejected because the levels are not regular: a small town has no
districts, and what the sites call a district of Split is sometimes a settlement of its own. One table with a
kind, and a check that a parent is of a broader kind, fits that.

**`slug`, `lat` and `lon` on `location` now** (the sketch). Nothing routes by a slug yet, and the points come with
the map. All three are filled by the same import that seeds the tree, so they can wait. `ref` cannot wait:
without it a second import cannot tell which row it is updating.

**`district` as a string or as its own entity** (the first two versions of this design). A string cannot be
filtered across sites. An entity that the fetch creates from the sites' names is what the four cities ruled out:
outside Zagreb, Oglasnik's names differ from the other two.

**`floor` as text, or as a kind plus a number.** Text cannot be sorted, and the UI sorts by floor. Kind plus number
(`basement`, `ground`, `raised`, `storey` n, `attic`) costs two columns that must agree and a `CASE` in every
`ORDER BY`. The float scale sorts and filters ("not the ground floor" is `floor >= 1`), and it follows the
convention already chosen for `rooms`. The mockup sorts by the same numbers.

**One number for a floor range.** Oglasnik's "6. - 10. kat" as 6 would show a floor that the ad does not claim,
and "not above the fourth floor" could not be asked honestly of a range. So a floor is two numbers that are
usually equal.

**One `postedAt`.** The draft says what is wrong with it: "often the last renewal". A reader of that column
has to know the source. `bumpedAt` always means "the time the site sorts by", and the stop rule of the fetch needs
exactly that. `publishedAt` always means "first publication", and it is null when unknown.

**Price history.** `previousPriceEur` and `priceChangedAt` are enough for the "pojeftinio" mark and for
"dropped since". A history table would also keep older prices, for a chart. I left it out: no planned screen shows
a chart. With the archive this is no longer a loss inside the thinning horizon: a `price_change` table can be
built later by parsing the archive in order.

**The `CHECK` on `source`.** Measured in `proto/check.php`: DBAL 4.6 has no model of `CHECK`. The constraint
survives an in-place `ADD COLUMN`. It is gone after the first generated migration that rebuilds the table (adding a
foreign-key column does that), whether it was written in the migration by hand or in `columnDefinition`. Nothing
reports the loss. Keeping it would need a test that reads `sqlite_master` after the migrations, and a hand-written
table rebuild for every new site. Doctrine already refuses the bad value in both directions (measured), and
Doctrine is the only writer.

**A `source` table with a foreign key.** It would give the integrity that the `CHECK` was for, in a form DBAL
does model. Rejected because it brings back what was decided against: sources as data.

**A primary key that is the foreign key** (`listing_id` as the key of a one-to-one table). The natural mapping.
Measured: DBAL reads a single `INTEGER PRIMARY KEY` back from SQLite as autoincrement and reports a difference on
every diff. Every table has its own `id`.

**`ON DELETE CASCADE`.** It looks harmless and it was in my first version. Measured in `proto/rebuild.php`: with
foreign keys on, a generated migration that rebuilds a table empties the tables that point to it and reports
success. The app deletes nothing but old responses, so a cascade buys nothing.

**A nullable `privateSeller`, or an enum.** Null would be a third state that no source produces. An enum with two
cases says the same as the bool. If a fourth site cannot tell, the column becomes nullable then.

**Storing the coordinates and the whole gallery now.** Index's list gives both for free. Left out because the
first slice shows neither and the archive keeps them.

**Doctrine embeddables for the point or the price pair.** An embeddable cannot be null as a whole in ORM 3, so
"no point" would be an object with three nulls. Plain nullable columns behind one method that sets them together
say it more directly.

**Value objects for ids.** `externalId` never travels without its `SourcePlace` or its `Listing`, so there is no
call where two bare strings could be swapped. `ListingData` checks its own values once, in the constructor.

## Choices that Alen may want to reverse

1. A listing points to the site's place, not to our location. The location is one join away.
2. `location` has no `slug`, `lat` or `lon` yet, and it has `ref`. The rule that maps by name does not guess: a
   near spelling waits for a person.
3. `listing_raw` is gone. It returns with thinning if old listings must still get new columns.
4. The archive holds names and phone numbers, against rule 6 of NOTES.md.
5. gzip, not zstd.
6. Token responses and Index's redirect answer are not archived.
7. An attic is a floor number of 100 or more. Everything that shows a floor has to go through `Labels::FLOORS`.
8. Only the last price change is a column.
9. No `CHECK` on `source`.
10. Njuškalo's `rooms` comes from the title until the detail is fetched: 13 of 30 are null, and a filter on rooms
    has to decide what to do with null.
11. `privateSeller` is not null.
12. Oglasnik has no `publishedAt` at all.

## What the saved responses could not show

- The neighbourhoods of our tree. `Seed.php` builds counties, cities and districts from the extracts and leaves
  the neighbourhoods out, because putting a point into its district needs the outlines. So the rule is measured
  on districts only.
- The stop rule over a day. `series.php` plays the hourly series through the fetch loop, and two rounds exist.
  In those two, Index's page 1 (24 promoted ads) came back byte-equal after 14 minutes, and Oglasnik's and
  Njuškalo's did not.
- A site that moves a place to another parent, or gives it a new id.
- The meaning of Index's floor number in the detail (`flatFloorPosition`).
- The times of the archive on the real volume. The benchmark ran on tmpfs.
- A listing whose price is hidden. None of the saved listings has one.
- A block page of any site. `parse()` in `proto/` treats every status other than 200 as a block, and a real
  adapter must also recognize a captcha that comes with status 200.
