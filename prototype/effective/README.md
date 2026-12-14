# Who wins, list or detail: four shapes compared

`docs/model.md` ("The enrichment stage") keeps the detail page of a listing in `listing_detail` and lets a SQL
view, `listing_effective`, pick per field whether a reader gets the list's value or the detail's. This prototype
builds that design and three others on the real app, and measures them on a copy of the live database scaled to
20,448 listings, 10,224 of them with a detail row. The code here is throwaway. It decides the shape, and the real
build comes after.

## Result

| Variant | `/` query, median ms | Hand-written lines | Schema tool and migrations | Replay in any order, parser change | Precedence change |
|---|---|---|---|---|---|
| today (`listing` only) | 12.4 / 16.9 / 19.2 / 11.9 | | | | |
| A: `listing_detail` + view `listing_effective` | 16.3 / 20.6 / 22.7 / 17.9 | ~165 | needs `schema_ignore_classes`, a hand-written migration, a view hook in the Foundry reset. A later column drop breaks the view at read time | correct | new migration: `DROP VIEW` + `CREATE VIEW`, no rows rewritten |
| B: merge when a response is applied, winners stored on `listing` | 17.2 / 21.0 / 24.1 / 17.7 | ~135 | clean, but the inverse one-to-one costs 100 extra queries per page unless every `Listing` query joins the detail | correct only with the list's own values kept in 7 more columns; without them 6 of 6 orders fail | change `Listing::merge()`, then `app:listings:merge` rewrites every row (2.2 to 2.8 s for 20k) |
| C: `listing_detail`, precedence as DQL in one class, read time | 17.4 / 21.3 / 23.7 / 19.0 | ~40 | clean | correct | change `App\Listing\Effective`, no rows rewritten |
| D: detail columns on `listing`, precedence as in C | 13.9 / 19.4 / 22.0 / 14.2 | ~65 beyond C | clean, 9 in-place `ADD COLUMN`. The detail response gets no foreign key, because one would rebuild `listing` | correct | as C |

The four query times are, in order: newest first, page 1. Rooms = 2 and 500 to 900 EUR by price, page 1. The
same, page 10. By rooms, page 1. Each is the median of 3 rounds of 30 runs after 3 warm-up runs, through the app's own
repository with hydration (`results/run.out` has the spread, the SQL time alone, the query count and the plans).
Single rounds vary by up to 6 ms, so A, B and C are within noise of each other. The join to `listing_detail`
costs 3.5 to 7 ms over today, mostly in SQLite: every plan sorts all 9,720 Zagreb rows in a temporary B-tree
before the `LIMIT`, and the join adds one index lookup per row.

**Recommendation: C.** It keeps what the view was for: each table is a plain function of its own responses, and
a change of precedence is a code deploy with no rows to rewrite. It drops what the view costs with Doctrine. The
precedence is three DQL expressions in `src/Listing/Effective.php`, used by the select, the filters and the sort.
A reader traces `row.rooms` in the template to `ListingRow`, to `ListingRepository::findInCity()`, to
`Effective::ROOMS`, all in PHP. The one thing C loses is a place for plain SQL: a person in `sqlite3` sees the
two tables, not the winner. If the table gets slow at a larger size, D's extra columns are an in-place
`ADD COLUMN` away.

## What each variant showed

**A, the view.** SQLite does not store or materialize a view. It flattens the view into the query, and the plan
is the same as the hand-written join of C (`SEARCH l USING INDEX ... SEARCH d USING INDEX UNIQ_... LEFT-JOIN`). The
cost is all in the tooling (`results/tooling.out`):

- Doctrine has no view mapping. The read-only entity `ListingEffective` makes `doctrine:schema:validate` fail and
  `doctrine:schema:update` emit `CREATE TABLE listing_effective`, until the class is listed in
  `doctrine.orm.schema_ignore_classes`.
- `doctrine:migrations:diff` never sees the view, so the `CREATE VIEW` is written by hand, and every later change
  is a new hand-written `DROP VIEW` and `CREATE VIEW`.
- Foundry's schema reset runs `doctrine:schema:update`, which skips the ignored class. Without a hook that
  creates the view, 2 of 3 controller tests fail. The hook needs the view SQL as a PHP constant, so the SQL lives
  in the constant and in each migration.
- The entity maps the 22 columns of the view, and 21 of them repeat the mapping of `Listing`. A column that the table needs is
  then an edit in `Listing`, in the view SQL and in `ListingEffective`.
- SQLite refuses `ALTER TABLE DROP COLUMN` on a column that a view reads, but DBAL drops a column by rebuilding
  the table. The generated migration that drops `listing.photo_url` ends with `[OK] Successfully migrated`, and
  the next read of the view fails with `no such column: l.photo_url`.
- `CREATE VIEW` checks no column names. A view that names a missing column is created without an error.

**B, merge on write.** The list and the detail each overwrite what the other wrote, unless `listing` keeps the
list's values beside the winners. `B-naive.patch` drops those columns for rooms and floor. In `ReplayTest.php`,
after the detail parser changes so that it leaves rooms empty, the listing keeps the old detail value in all 6
orders. With the columns kept, B is correct, and it is then C plus a stored copy of the result. That copy has
five writers that must call `merge()`, needs `app:listings:merge` after every precedence change, and is wrong
between the deploy and that command. `#[OneToOne(mappedBy)]` on `Listing` is never lazy in Doctrine, so the table
query made 103 queries until it joined the detail, and `findByExternalIds()` in the fetch needs the same join.

**C, read time in DQL.** No tooling friction: the diff only creates `listing_detail`. The template reads a
`ListingRow` instead of a `Listing`. A filter on an expression needs care: DBAL binds a float as text, and an
expression such as `COALESCE()` has no type affinity in SQLite, so `rooms = 2` matched 0 rows until the parameter
was made numeric with `:rooms + 0`. The view has the same trap, fixed there with `CAST(... AS REAL)`. A plain
column, as in B and D, converts the text by itself.

**D, detail columns on `listing`.** The fastest of the four, because there is no join: 1.5 to 2.8 ms over today.
It adds 9 columns to `listing`. The order of the detail responses is kept as a fetch time and a response id
without a foreign key, because a foreign key column rebuilds `listing` on SQLite (`docs/model.md`, "Later").
`ListingDetail` as its own table is the cleaner model.

**Generated columns** (`GENERATED ALWAYS AS (COALESCE(detail_rooms, rooms)) VIRTUAL`) would put the precedence
in the table. DBAL's SQLite introspection does not list generated columns, so a diff would add the column again
(inferred from the introspection, not run). Not built further.

## Why "views are bad" is said, and what applies here

- **Hidden cost.** In MySQL, a view with `GROUP BY`, `DISTINCT` or `UNION` runs with the `TEMPTABLE` algorithm,
  which materializes the whole view before the outer `WHERE` applies
  ([MySQL view algorithms](https://dev.mysql.com/doc/refman/8.4/en/view-algorithms.html)). Views on views hide
  joins. Does not apply: this view is one `LEFT JOIN`, and SQLite flattens it
  ([query flattening](https://www.sqlite.org/optoverview.html#flattening)). The plans and timings above match C.
- **Tools do not model views.** Applies, measured above. Doctrine's answer is to exclude the entity from the
  schema tool ([doctrine/orm#8195](https://github.com/doctrine/orm/issues/8195), closed by `setSchemaIgnoreClasses()`.
  [doctrine/orm#7127](https://github.com/doctrine/orm/issues/7127) was closed pointing at it). The view itself
  stays outside the diff, the validation and the test reset.
- **A view couples to the columns of its tables.** Applies. SQLite's `DROP COLUMN` fails on a column that a view
  reads ([ALTER TABLE](https://www.sqlite.org/lang_altertable.html)), but Doctrine rebuilds the table instead, so
  the break shows up at read time.
- **Logic in SQL is outside the type checks.** Applies in part. PHPStan does not read the view, and a view column
  computed by an expression has no type affinity unless it is a `CAST`
  ([datatypes](https://www.sqlite.org/datatype3.html#affinity_of_expressions)).

## Run it again

1. Copy the live database read-only: `docker compose cp app:/app/var/data/dev.db /tmp/najam-live.db`.
2. Make the scratch checkout, one branch per variant: `setup.sh ~/najam-stanova /var/tmp/effproto-app`. The
   patches in `variants/` apply to commit 0db09b7. `base.patch` adds `ListingDetail`, `DetailData` and the filters
   that all variants share. `A`, `B` and `C` apply on top of it, `B-naive` on top of `B`, and `D` on 0db09b7 alone.
3. Run `run.sh /var/tmp/effproto-app /tmp/najam-live.db` for the timings (`scale.php` builds the data,
   `bench.php` times the query). It writes only to `/tmp/effective/`.
4. Run `tooling.sh /var/tmp/effproto-app` for the migrations, the schema validation, the tests and
   `ReplayTest.php`.
