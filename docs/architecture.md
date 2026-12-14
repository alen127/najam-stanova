# Architecture

This document keeps the reasons and the constraints that the code cannot show. The code says what each class
does.

## The archive comes first, and listings are a projection

`FetchList` stores every response that an adapter's `parse()` reads before it parses it: list pages, block pages
and Index's 202 redirect. `ApplyResponse` then turns one stored response into rows. `app:responses:parse` calls
the same `ApplyResponse` for stored responses in the order `(fetched_at, id)`, so the fetch and a replay cannot
drift apart. The `listing` and `price_point` tables can be rebuilt from the archive at any time.

- A broken parser loses nothing. The response stays in the archive with its `parse_error`, and
  `app:responses:parse --failed` applies it again after the fix.
- A new column of `listing` is a nullable column plus `app:responses:parse --all`. So a value that the archive
  can give back is not stored until a screen needs it. A value that exists only at the moment of the fetch (the
  time of a response, the outcome of a run, a price change) is stored from the first day.
- Every time in a row comes from the response (`fetched_at`), never from the clock at parse time. A response
  that failed on Monday and is parsed on Wednesday does not make its listings new on Wednesday.
- `parse()` skips an ad that it cannot read and names it in `parse_error`. One odd ad does not hide the other
  99 of an Oglasnik page.
- Nothing infers that a listing has left a site. A run that reached the last page proves it only if no page
  was skipped and nothing moved between pages, and no run records that. `last_seen_at` is what a reader gets.

Not archived: Njuškalo's token response (a credential, no listing), `Set-Cookie` headers, and anything of a
request. `ResponseArchive` receives a response and nothing else, so a request header or a token cannot reach it.

## The watermark and the run outcomes

A run in the `Newest` mode reads from page 1 until it reaches a listing that is older than the watermark of its
place. The watermark is `MAX(newest_bumped_at)` over the runs of the place, and a run sets `newest_bumped_at`
only when nothing between the old watermark and its own newest listing was left out.

| Outcome | Moves the watermark | Meaning |
| --- | --- | --- |
| `baseline` | yes | The first run of a place. It had no watermark to reach. |
| `caught_up` | yes | It reached a listing older than the watermark. |
| `exhausted` | yes | It reached the last page. It says nothing about a listing that was not in the run. |
| `capped` | no | The page limit ended it first. The next run reads more pages (`FetchRunRepository::pagesFor()`). |
| `blocked` | no | The site answered with a block or a captcha. |
| `failed` | no | No answer, or the response could not be stored, read back or saved. |

- The stop rule is "a listing older than the watermark", not "a page with no new listing", because sites renew
  ads in bulk: on the Zagreb page in `tests/fixtures/oglasnik/zagreb.html`, 87 of the 100 ads have a
  `sort_date` within the same 9 seconds.
- Promoted ads do not count for the stop rule, because the sites show them out of date order.
- A capped run that moved the watermark would skip the listings behind its last page for good. That is why only
  the first three outcomes move it.
- What was on a site before the baseline, and a price that changes without a renewal, never come back to page 1.
  Reconcile runs are meant for that (see "Not built yet").

## Locations

There are two trees. `location` is ours: county, city, district, seeded from OpenStreetMap by
`app:locations:seed` (`data/locations/README.md` says which object is which). `source_place` is each site's own
tree, as far as its listings have shown it. A listing points to the site's place, and the place points to one
of our locations.

- The fetch never writes `location`. It adds every place that a site names to `source_place`, unmapped, with
  the location of its parent. A listing with an unknown district is still in its city.
- Mapping a place is not built yet. A mapping is meant to change one row, and the unmapped places below it
  follow. No response is parsed again and no listing row is written, so a mapping also reaches listings whose
  bodies retention has removed.
- A site's id finds its place anywhere in the tree. A name (Njuškalo's list has names only) finds it only under
  its parent, because "Centar" is a place in several cities. So the only unique key is `(source, external_id)`.
- A mapped place does not have to lie inside the location of its parent. Oglasnik lists Kostrena under Rijeka,
  and in our tree Kostrena is its own municipality.
- OpenStreetMap is the only source of locations: one licence, one kind of key, one import. DGU's open registers
  stop at the settlement, and the districts and neighbourhoods that people filter by are only in OpenStreetMap.
- A city is a unit of local self-government (a grad or an općina), not a settlement. The sites treat a settlement
  inside a city (Sesvete, Stobreč) as a part of it.
- `location.ref` is `osm:r<id>`, `osm:w<id>` or `osm:n<id>`, or `manual:<slug>` for a row that a person made.
  A relation, a way and a node can have the same number, and a later import updates rows by `ref`.
- OpenStreetMap data is under the ODbL. A screen that shows a location name or a map credits "© OpenStreetMap
  contributors", and a copy of the `location` table given to others is under the ODbL too.

## How each site maps to a listing

| Field | Oglasnik: `ad` in the list page | Index: an item of `ads` | Njuškalo: `ad` of `ad-browse` |
| --- | --- | --- | --- |
| `externalId` | `id` | `code`, the number in the URL | `id` |
| `places` | `location[]` after the searched place, ids and names | the levels below the searched one, ids and names | `location` text, split at the first `" - "`, names only |
| `priceEur` | `price.value` | `price` when `rentPriceType` is 1 (a month) | `price`, unless `isPriceOnRequest` or `hidePrice` |
| `previousPriceEur` | none | `previousPrice` | none |
| `areaM2` | `re_total_area` | `summary.area` | highlight `livingArea` |
| `rooms` | `re_flat_room_number` | `summary.numberOfRooms` | highlight `roomCount`, else a guess from the title |
| `floor`, `floorTo` | `re_floor_number`, also a range | none in the list | the `abstract` line that reads as a floor |
| `lat`, `lon`, precision | none | `latitude`, `longitude`, `isPreciseLocation` | none in the list |
| `privateSeller` | `user.type` is `privatni korisnik` | not `legalEntity` | `ad-user.isAdOwnerResidentialSeller` |
| `publishedAt` | never | `postedTime`, unless it equals `renewalTime` | `firstCreatedAt` |
| `bumpedAt` | `sort_date` | `renewalTime ?? postedTime` | `createdAt` |
| `promoted` | `product` is not `osnovni` | `isPromoted` | never: the API sorts by `createdAt` |

- A price, an earlier price or an area of 1 or less is a placeholder and becomes null.
- `priceEur` is a rent for a month. Index also has rents for a day ("80 €/dan"), which would be the cheapest flats
  in the table.
- `rooms` is a lower bound: 5 is "5 or more", and a range gives its lower end. A structured field always wins
  over the title. Njuškalo's list rarely has a room count, so its `rooms` is a guess until the detail is read.
- Index gives the first publication only until the first renewal, so `Listing::observe()` keeps the earliest
  known `publishedAt`. Oglasnik's `publish` is an earlier renewal, not the first publication.

## SQLite

- `ConfigureSqlite` sets WAL on every connection. WAL keeps two more files beside the database, so a backup copies
  all three or checkpoints first.
- Every foreign key has a name (`foreignKeyName` on every `JoinColumn`), and `use_schema_editor_api` is on. With
  two unnamed foreign keys, DBAL 4.6 reports a table as changed on every diff
  ([doctrine/dbal#7630](https://github.com/doctrine/dbal/issues/7630), fixed by
  [#7631](https://github.com/doctrine/dbal/pull/7631), not in 4.6.0). `SchemaTest` fails when the diff right
  after creating the schema is not empty.
- DBAL changes a SQLite table by rebuilding it: copy, `DROP TABLE`, create, copy back. A plain nullable column is
  an in-place `ADD COLUMN`. A column with a foreign key, or a changed column, is a rebuild. So a later feature
  that needs a reference gets a table of its own that points to the old one.
- No foreign key has `ON DELETE CASCADE`. With foreign keys on, `DROP TABLE` deletes the rows first and runs
  their foreign key actions ([SQLite, foreign keys](https://www.sqlite.org/foreignkeys.html#fk_schemacommands)),
  so the rebuild of a referenced table would empty the referencing table, and the migration would report
  success. Without the cascade the rebuild fails instead. A migration that must rebuild a referenced table
  starts with `PRAGMA defer_foreign_keys = ON`.
- DBAL drops tables in the order of their names, which fails with foreign keys on
  ([doctrine/dbal#7647](https://github.com/doctrine/dbal/issues/7647)). The test reset works around it in
  `tests/Doctrine/ForeignKeysOffDuringReset.php`.
- No `CHECK` constraint on `source`. DBAL does not model `CHECK`, so a rebuild would drop it without a word. The
  enum mapping refuses another value.
- `Managers::write()` is the one way to write, because Doctrine closes the entity manager when a transaction
  fails. Its comments link the DBAL issue that it works around.

## Response bodies: files, gzip, retention

Bodies are files, `var/data/responses/<source>/<day>/<sha256>.gz`, in the same volume as the database, not BLOBs
in SQLite. Speed did not decide it: both write and read a body in a fraction of a millisecond (a benchmark of the
deleted model prototype, `prototype/model/proto/bench-archive.php` in git history). Operation did:

- The database stays small, so copying it, opening it with `sqlite3` and DBAL's table rebuilds stay fast. With
  BLOBs it would grow by about 1.9 GB a year for each city (see below).
- Retention deletes files. A SQLite file does not shrink until a `VACUUM`.
- A body can be read with `zcat`, and a test can take one as its fixture.

A row and its file are not one transaction. The file is written first, then the row, so a row always has its
body. The hash in the name makes a repeated write harmless and lets a read check the body.

gzip, not zstd. On the Oglasnik page of the fixtures (1,780 KB), gzip -6 gives 166 KB and zstd -3 gives 126 KB,
24% less. The Oglasnik page is most of the archive: the Index page is 23 KB and the Njuškalo page 8 KB with gzip.
zstd needs `ext-zstd`, which the image does not have. The codec is the file extension, so a switch would touch new
files only.

Retention is on from the first day. `app:archive:purge` runs daily at 03:30 UTC and removes the bodies of the days
that ended more than `ARCHIVE_KEEP_DAYS` ago (30 by default). It removes whole days, because the responses of one
day can share a file. The rows stay: listings and prices refer to them for their order. After a body is removed,
a listing that was last seen in it keeps its columns, but a column added later stays null for it until it is seen
again. A run of one city that reads 1 Oglasnik page, 2 Index pages and 1 Njuškalo page stores about 220 KB, so
30 days of hourly runs of one city are about 160 MB.

The bodies hold what the sites sent, so they hold names and phone numbers (Oglasnik: `phones[]` in 890 of 898
ads, `docs/sources/oglasnik.md`). That is within `docs/pravno.md`: nothing is shown or published. So the archive is
never under `public/` (`ResponseArchive` refuses such a folder), its folders are `0700` and its files `0600`, and
the retention is short.

## List and detail

When the app reads the page of each listing, the detail goes to its own table, `listing_detail` (its own `id`,
`UNIQUE (listing_id)`), written only by detail responses. `listing` stays what the list says. Each table is a
function of its own responses, so both replay the same way. One PHP class decides at read time which side a
reader gets, as DQL expressions that the select, the filters and the sort share. A change of the precedence is
then a deploy, with no rows to rewrite. `prototype/effective/README.md` measures this design (variant C) against
three others on a copy of the live database:

- A SQL view (`listing_effective`) gives the same query plan, but Doctrine has no view mapping. The view needs
  `schema_ignore_classes`, hand-written migrations and a hook in the test reset, and a later rebuild of `listing`
  breaks it at read time, with a migration that reports success.
- Merging on write stores the winners on `listing`. It is correct only if `listing` also keeps the list's own
  values, and every change of the precedence then rewrites every row.
- Detail columns on `listing` are the fastest, with no join. They are the way out if the join gets slow.

The precedence: the list owns what changes while a listing lives (price, renewal, seller type, title, photo,
place, sightings). The detail wins where it is the site's structured value and the list may be a guess: rooms,
floor, point. A floor and a point come whole from one side. The first publication is the earliest that either
side has. A detail run never moves the watermark.

A trap of expressions in SQLite: DBAL binds a float as text, and `COALESCE()` has no type affinity, so
`rooms = :rooms` matched no row until the parameter was made numeric (`:rooms + 0`). A plain column converts the
text by itself.

## Not built yet

- Reconcile runs (`FetchMode::Reconcile`, `FetchRunRepository::reconcileFrom()`): a number of pages from where the
  last one stopped, whatever the watermark. They are the only way an old listing is read again.
- The detail fetch and `listing_detail`, as above.
- Mapping a place, the unmapped places as a list for a person, and a rule that maps a place by name: an
  unmapped place under a mapped parent gets the one location directly below the parent's with the same name,
  compared without case, diacritics, punctuation and OpenStreetMap's "Gradska četvrt", "Gradski kotar" and
  "Mjesni odbor". A near spelling waits for a person, because a wrong automatic mapping is silent.
- Neighbourhoods in `location`. They are points in OpenStreetMap, and placing a point in its district needs the
  outlines.
- Marks per user (saved, hidden, later) in `listing_mark`, photos in `listing_photo`, and dedupe as `flat` and
  `flat_listing`: each a table of its own, so that no existing table is rebuilt.
