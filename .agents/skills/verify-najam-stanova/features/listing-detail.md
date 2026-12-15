# Listing detail

The page of one listing, `/oglas/<site>/<id>`, shows the listing's title, its facts, the price history, and the
site's details when the app has them: attributes, description and photos. It links back to the list and out to the
ad on its site.

## Sub-features

- `detail-open` opens the page from the title of a row in the listing table.
- `detail-facts` shows `Cijena`, `Površina`, `€/m²`, `Sobe`, `Kat`, `Kvart`, `Oglašivač`, `Izvor`, `Lokacija`,
  `Objavljen`, `Obnovljen`, `Prvi put viđen` and `Zadnji put viđen`, each only when the listing has the value.
- `detail-full` shows the sections `Podaci s oglasa`, `Opis` and `Slike`, and `Detalji dohvaćeni <time>.`, for a
  listing with a detail. Every Oglasnik listing has one after its list fetch.
- `detail-missing` shows `Detalji ovog oglasa nisu dohvaćeni.` and the list's photo for a listing without a detail.
- `detail-gone` shows `Oglas više nije objavljen na izvoru (stanje od <time>).` when the detail fetch found the ad
  removed.
- `detail-prices` shows `Povijest cijene` when the listing had more than one price.
- `detail-links` has `Svi oglasi` back to `/` and `Otvori izvorni oglas (<site>)` out to the ad.
- `detail-not-found` answers 404 to an unknown site or id.

## How to get to it (user POV)

- Choose a listing's title in the table on `/`.
- Open `/oglas/<site>/<id>`, where site is `oglasnik`, `index` or `njuskalo` and id is the site's id of the ad.

## Driving it with verify

Preconditions:

- The run is seeded (`$V seed "$RUN_ID"`). For `detail-missing`, also run `$V console "$RUN_ID" app:fetch index
  zagreb --pages 2`.

- **Open from the table.** Run `$V browser "$RUN_ID" open "$($V url "$RUN_ID")/"` and `snapshot -i -u`. Pick the
  ref of the first row's title link, whose URL is `<URL>/oglas/<site>/<id>`. Run `click @<ref>` and `wait --url
  "**/oglas/**"`. The heading is the title that the row showed.
- **Oglasnik with details.** Open an Oglasnik listing: `ID=$($V sql "$RUN_ID" "SELECT external_id FROM listing WHERE
  source='oglasnik' LIMIT 1" | sed -n 5p | tr -d ' ')`, then `open "$($V url "$RUN_ID")/oglas/oglasnik/$ID"` and
  `snapshot`. It has the link `Otvori izvorni oglas (Oglasnik)`, the headings `Podaci s oglasa`, `Opis` and `Slike`,
  and the text `Detalji dohvaćeni <time>.` The facts match `SELECT price_eur, area_m2, private_seller FROM listing
  WHERE external_id = '<id>'`.
- **Index without details.** Open an Index listing the same way, with `source='index'` and `/oglas/index/$ID`. It
  shows `Detalji ovog oglasa nisu dohvaćeni.`, the link `Otvori izvorni oglas (Index oglasi)` and no `Opis`.
- **Back.** Run `find role link click --name "Svi oglasi" --exact` and `wait --text "Najam stanova u Zagrebu"`. The
  listing page of the listing's city shows.
- **Not found.** Run `curl -s -o /dev/null -w '%{http_code}' "$($V url "$RUN_ID")/oglas/oglasnik/999999999"` and the
  same with `/oglas/bogus/1`. Both print `404`.
- **Proof.** Save `snapshot` and `screenshot --full` of each page, named `listing-detail-<site>`, and the SQL output.

## Gotchas

- `Otvori izvorni oglas`, the photo links and the `Lokacija` link lead to other sites. Read their URLs with
  `snapshot -i -u`; do not click them.
- The photos load from the sites' servers. A screenshot without photos is a network matter.
- `Sobe`, `Kat`, `Lokacija` and `Objavljen` come from the detail when it has them, and the table shows the list's
  values. The two can differ for one listing.
- `detail-prices` needs a listing with more than one price point. Index lists a previous price for some ads, so
  after an Index fetch `SELECT l.source, l.external_id FROM listing l WHERE (SELECT COUNT(*) FROM price_point p
  WHERE p.listing_id = l.id) > 1` usually finds one; its page shows `Povijest cijene` with a row `prije, prema
  izvoru`. `detail-gone` needs an ad that a detail fetch found removed, which a short run rarely meets. Report it as
  not reached rather than editing rows.
- The id in the URL is the site's id (`listing.external_id`), not the app's `listing.id`.
