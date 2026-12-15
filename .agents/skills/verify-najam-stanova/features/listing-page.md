# Listing page

The listing page at `/<city>` shows the rental listings of one city and its districts, newest first, with the total
count above the table. `/` is Zagreb. Links above the table switch the city. With no listings the page shows a message
that names the fetch command.

## Sub-features

- `page-empty` shows `0 oglasa` and the message `Još nema oglasa. Pokrenite bin/console app:fetch oglasnik zagreb.`
- `page-count` shows the number of the city's listings in the header, with the Croatian plural (`1 oglas`,
  `21 oglas`, `200 oglasa`).
- `page-row` shows one row per listing: photo, title linked to the listing's page, price, area, price per m², rooms, floor,
  district, seller type, site and the time it was first seen.
- `page-city` shows the listings of one city, and its name in the heading (`Najam stanova u Splitu`). The navigation
  `Grad` links to every city that has a watched place. A city without one, or an unknown name, is a 404.

## How to get to it (user POV)

- Open the base URL, `$($V url "$RUN_ID")/`, or the page of a city, `/split`.
- Choose a city in the navigation `Grad`.
- Choose `Svi oglasi` on the page of a listing.

## Driving it with verify

Preconditions:

- A fresh launch for `page-empty`. The same run after `$V seed "$RUN_ID"` for the other sub-features.

- **Empty state.** Open the page before seeding. Run `$V browser "$RUN_ID" open "$($V url "$RUN_ID")/"`, then
  `$V browser "$RUN_ID" snapshot`. The banner has the heading `Najam stanova u Zagrebu` and the text `0 oglasa`. A
  paragraph reads `Još nema oglasa. Pokrenite bin/console app:fetch oglasnik zagreb.` There is no table and no
  navigation.
- **Seed.** Run `$V seed "$RUN_ID"`. The output ends with `[OK] Run 1 of oglasnik Grad Zagreb: baseline, pages 1 to
  2.`
- **Count.** Reload. Run `$V browser "$RUN_ID" reload` and `snapshot`. The banner shows `<N> oglasa`. Compare N with
  `$V sql "$RUN_ID" "SELECT COUNT(*) FROM listing"`: they are equal while every fetch of the run was of Zagreb.
- **Rows.** In the same snapshot, the table has 100 rows below the header row. The first row's link name is a
  listing title, and `snapshot -i -u` shows its URL, `<URL>/oglas/oglasnik/<id>` on the run's own port (see
  [listing detail](./listing-detail.md)). The `Izvor` cell reads `Oglasnik` (`Index oglasi` and `Njuškalo` for the
  other sites) and the `Oglašivač` cell `privatni` or `agencija`.
- **Newest first.** The header `Prvi put viđen ▼` is the active sort.
- **Switch city.** Run `find role link click --name "Split" --exact` and `wait --url "**/split"`. The heading is
  `Najam stanova u Splitu`, the link `Split` has `aria-current="page"`, and a seeded run shows `0 oglasa`: the seed
  fetches Zagreb only. A sort or a page link keeps `/split`, and a city link keeps the sort.
- **Back from a listing.** Open a row's title, then choose `Svi oglasi`. Run `find role link click --name "Svi
  oglasi" --exact` and `wait --text "Najam stanova u Zagrebu"`. The listing page shows again, on page 1 with the
  default sort.
- **Proof.** Save `snapshot` and `screenshot` of the empty state and of the seeded page, plus the `COUNT(*)` output.

## Gotchas

- All listings of one baseline fetch have the same `Prvi put viđen` time, the time of the fetch. Newest first then
  falls back to the site's renewal time, so the first row is not always the one with the latest cell.
- Columns can be empty: a listing without a price leaves `Cijena` and `€/m²` blank, and about a quarter of the
  Oglasnik listings have no floor.
- The empty-state message also appears on a page number past the last page (see [pagination](./pagination.md)). It
  proves `page-empty` only when the header reads `0 oglasa`.
- Photos load from the sites' servers with `referrerpolicy="no-referrer"`. A screenshot without photos is a network
  matter, not a broken page.
