# Architecture

This document keeps the reasons and the constraints that the code cannot show. The code says what each class
does.

## The archive comes first, and listings are a projection

`ListFetcher` stores every response that an adapter's `parse()` reads before it parses it: list pages, block pages
and Index's 202 redirect. `ResponseParser` then turns one stored response into rows. `app:responses:parse` calls
the same `ResponseParser` for stored responses in the order `(fetched_at, id)`, so the fetch and a replay cannot
drift apart. The `listing` and `price_point` tables can be rebuilt from the archive at any time.

- A broken parser loses nothing. The response stays in the archive with its `parse_error`, and
  `app:responses:parse --failed` parses it again after the fix.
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

## The watermark

- The stop rule is "a listing older than the watermark", not "a page with no new listing", because sites renew
  ads in bulk: on the Zagreb page in `tests/fixtures/oglasnik/zagreb.html`, 87 of the 100 ads have a
  `sort_date` within the same 9 seconds.
- What was on a site before the baseline, and a price that changes without a renewal, never come back to page 1.
  Reconcile runs are meant for that (see "Not built yet").
- After a capped run, the next run may read up to twice `--pages`. A run that this limit ends before the watermark
  ends `gave_up`, and its newest listing becomes the watermark. No later run could reach the old watermark,
  because the listings newer than it only grow in number. Njuškalo Zagreb shows it: on 14 Dec 2026 a bulk renewal
  of at least 120 listings within two minutes left the watermark out of reach, and every run for the next 35 hours
  ended capped. The listings between the old watermark and the oldest listing of the run that gave up stay unread,
  as they did while the runs were capped.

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
- `location.ref` keeps the OpenStreetMap type with the id, because a relation, a way and a node can have the
  same number, and a later import updates rows by `ref`.
- OpenStreetMap data is under the ODbL. A screen that shows a location name or a map credits "© OpenStreetMap
  contributors", and a copy of the `location` table given to others is under the ODbL too.

## SQLite

- The database runs in WAL mode, which keeps two more files beside it, so a backup copies all three or
  checkpoints first.
- DBAL changes a SQLite table by rebuilding it: copy, `DROP TABLE`, create, copy back. A plain nullable column is
  an in-place `ADD COLUMN`. A column with a foreign key, or a changed column, is a rebuild. So a later feature
  that needs a reference gets a table of its own that points to the old one.
- With foreign keys on, the rebuild of a referenced table fails, because `DROP TABLE` deletes its rows first. A
  migration that must rebuild a referenced table starts with `PRAGMA defer_foreign_keys = ON`.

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

Retention is on from the first day. `app:archive:purge` removes whole days, because the responses of one day can
share a file. The rows stay: listings and prices refer to them for their order. After a body is removed,
a listing that was last seen in it keeps its columns, but a column added later stays null for it until it is seen
again. A run of one city that reads 1 Oglasnik page, 2 Index pages and 1 Njuškalo page stores about 220 KB, so
30 days of hourly runs of one city are about 160 MB.

The bodies hold what the sites sent, so they hold names and phone numbers (Oglasnik: `phones[]` in 890 of 898
ads, `docs/sources/oglasnik.md`). So only the owner can read the archive, it is never under `public/`, and the
retention is short. `listing_detail.description` holds each description as the seller wrote it, with the names and
phone numbers in it: Alen decided to keep the text whole. The page of a listing shows it to the users of the
instance, and the row stays after retention removes the body.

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

Index and Njuškalo give the detail on a request of its own (`DetailAdapterInterface`). Oglasnik's list page
already holds the whole ad, so `OglasnikAdapter::parse()` gives the detail of every ad of the page with no request.

- **At most one request per listing.** Before the request, `DetailFetcher` commits a row of `detail_claim` with the
  unique key `(source, external_id)`, and no code deletes a claim. A crash, a network failure, a failed store or
  an answer that the parser does not know leaves the claim, so the listing is never asked again and stays without
  a detail. At most once wins over a retry, because a retry is one more request to a site that blocks.
- A detail response is a `fetch_response` of a run in the mode `detail`, with the listing's external id in
  `detail_of`. A claim without such a response is a request that got no answer.
- **Only new listings.** `listing.first_response_id` is the first response that had the listing. A listing is new
  when that id is above the boundary of the place whose run got that response: the last response of the first
  list run of that place that set its watermark. So a listing that a place's first run held stays held when it
  appears in another place. Ids, not times, because responses of the same second cannot be ordered by time.
  Listings from before the column have no first response id and never get a detail. A place sends no detail
  request before one of its own runs has set its watermark.
- The queue is not stored. It is a query: the new listings of a place without a claim, the newest first. When more
  listings arrive than a run can ask for, the newest get their detail first and the rest wait.
- **The schedule.** Each hourly batch of `FetchSchedule` runs `app:fetch` for every watched place first, then
  `app:fetch:details --limit=30` for every place whose adapter implements `DetailAdapterInterface`. The one worker
  handles the messages of a batch one after another, so no list run waits for a detail request of its batch.
- **The deadline.** Each detail run gets `--until`, one minute before the next batch is due. The deadline reaches
  every limiter wait and every request in the adapters (`Deadline`), so no detail run reaches into the next batch.
  A run takes no claim when less than 120 s are left, the time of two requests with their full limiter waits and
  timeouts, and ends `capped`. The minute covers parsing the last response and writing the outcome.
- The schedule logs when each batch was due (`triggeredAt`), when it started and when the next one is due. The
  first two show how late a batch started. The worker prints the line because it runs with `-vv`
  (`kubectl --namespace najam-stanova logs deploy/najam-stanova --container worker`).
- **The cooldown.** When a run of any place of a site, list or detail, ends `blocked`, the list and detail runs of
  that site send nothing for an hour and write no run row: a row that ended `blocked` would extend the cooldown
  with every call. When an answer of the blocked run has a `Retry-After` that ends later, the cooldown lasts until
  then. RFC 6585 lets a site count a limit across all its pages, so a block of one place stops the other places of
  the site too. A `failed` run does not pause the site, because it means no answer or an unknown answer, not a
  refusal by the site.
- 30 details a place: Njuškalo's two places then send at most 60 detail requests an hour, under the 120 that its
  30 s limiter allows. Detail runs that end `capped` hour after hour are the sign to raise it.

A trap of expressions in SQLite: DBAL binds a float as text, and `COALESCE()` has no type affinity, so
`rooms = :rooms` matched no row until the parameter was made numeric (`:rooms + 0`). A plain column converts the
text by itself.

## Production

Production runs the `prod` stage of the `Dockerfile` on Alen's Kubernetes cluster (homelab repository,
`kubernetes/apps/najam-stanova`). git.spajza.org keeps a pull mirror of this repository, and its workflow
`.forgejo/workflows/image.yaml` builds `git.spajza.org/alen/najam-stanova:sha-<commit>` from each new commit of
`main`. A deploy is a new tag in the homelab manifest.

- One pod runs the web server and the worker as two containers on one volume. SQLite and the flock locks work only
  within one filesystem, so the two cannot run on different machines, and the deployment has one replica.
- Production's worker is the only worker. A second one, such as one on the laptop at the same home IP, would have
  its own rate limiters, so the sites would get twice the requests that one limiter allows, and Njuškalo blocks at
  2 to 3 a minute. So `FetchSchedule` is no service in dev (`#[WhenNot(env: 'dev')]`), and `compose.yaml` has no
  worker. A second worker would also write half of the runs into another database.
- The database of `APP_ENV=prod` is `var/data/prod.db`. `bin/pull-prod-data` copies it into a checkout as
  `dev.db` (README.md, "Development"). No database is copied to production.
- Logs go to stderr, and the cluster keeps them: errors with the records before them, and the worker's lines from
  `-vv`. The file of warnings and errors in `var/data/log/` exists in dev only.

## Not built yet

- Reconcile runs: a number of pages from where the last one stopped, whatever the watermark. They are the only
  way an old listing is read again.
- A detail for the listings that are held: those from before `first_response_id` and those of the first list run
  of a place. It would be a second selection in `DetailFetcher`, such as a lower boundary. The rule of one claim
  per listing stays.
- Fetching a detail again: after an edit of the ad, for a claim that got no answer, or to confirm that an ad is
  gone. Each needs a claim that can be taken again, such as a claim per listing and reason. A detail that finds a
  gone ad would also need `ListingDetail::observe()` to keep the content of the older response.
- A full rebuild of `listing` (delete the rows, then `app:responses:parse --all`) fills `first_response_id` from
  the oldest kept response. When retention removed the first responses of a listing, that id can be above the
  boundary, so a listing without a claim gets one request. Before such a rebuild, keep a copy of
  `first_response_id`, or accept one request for each such listing.
- Detail fields in the table at `/`, and a mark of the side that gave each value on the page of a listing
  (`ListingView`).
- Mapping a place, the unmapped places as a list for a person, and a rule that maps a place by name: an
  unmapped place under a mapped parent gets the one location directly below the parent's with the same name,
  compared without case, diacritics, punctuation and OpenStreetMap's "Gradska četvrt", "Gradski kotar" and
  "Mjesni odbor". A near spelling waits for a person, because a wrong automatic mapping is silent.
- Neighbourhoods in `location`. They are points in OpenStreetMap, and placing a point in its district needs the
  outlines.
- Marks per user (saved, hidden, later) in `listing_mark`, photos in `listing_photo`, and dedupe as `flat` and
  `flat_listing`: each a table of its own, so that no existing table is rebuilt.
