# Parse the archive again

`bin/console app:responses:parse` parses archived responses again, oldest first, and updates the listings from them.
An operator runs it after a parser fix (`--failed`), for responses that were never parsed (`--pending`), or to
rebuild every listing column from the archive (`--all`).

## Sub-features

- `reparse-all` parses every archived response and prints `<n> parsed, 0 failed, <k> skipped because retention
  removed their body.`
- `reparse-failed` parses only the responses with a `parse_error`.
- `reparse-pending` parses only the responses with no `parsed_at`.
- `reparse-scope-required` refuses to run without exactly one of the three options.
- `reparse-idempotent` leaves the listings as they were when the parser did not change.

## How to get to it (user POV)

- Run `bin/console app:responses:parse --all`, `--failed` or `--pending`.

## Driving it with verify

Preconditions:

- The run is seeded (`$V seed "$RUN_ID"`), so the archive has 2 Oglasnik responses.

- **Before.** Record the state. Run `$V sql "$RUN_ID" "SELECT COUNT(*), SUM(price_eur), SUM(area_m2), MAX(last_seen_at) FROM
  listing"` and `$V sql "$RUN_ID" "SELECT COUNT(*) FROM price_point"`.
- **All.** Run `$V console "$RUN_ID" app:responses:parse --all; echo "exit $?"`. Output ends with `[OK] 2 parsed, 0
  failed, 0 skipped because retention removed their body.` and `exit 0`.
- **Unchanged.** Run the two queries of the first step again. Every value is the same: a replay of the same
  responses adds no listing and no price point, and moves no time.
- **Failed and pending.** Run `app:responses:parse --failed` and `app:responses:parse --pending`. Each prints `[OK] 0
  parsed, 0 failed, 0 skipped ...` on a run whose responses all parsed.
- **Scope required.** Run `app:responses:parse` and `app:responses:parse --all --failed`. Both exit 2 with `Give one
  of --pending, --failed and --all.`
- **Proof.** Save the outputs with their exit codes and the queries before and after, named `reparse-<step>`.

## Gotchas

- To prove `--failed` on a real failure, the archive needs a response the parser failed on. A fresh run has none.
  Do not insert one by hand: report the sub-feature as not reached, unless the change under test is a parser fix
  and the failing response came from a fetch.
- A replay with a changed parser can change listings on purpose. Compare with the expected change, not with
  "unchanged".
- The progress bar writes to the same output as the result line. Search the output for `[OK]` or `[ERROR]`.
