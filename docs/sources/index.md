# Index Oglasi

## Dohvat

Stari JSON API `/oglasi/api/aditem` vraća `404`. HTML stranice i dalje
vraćaju `200`. Novi frontend je React Router v7 (zahtjev na `/oglasi/__manifest`), a podatke svake stranice
daje "single fetch" URL: put stranice s nastavkom `.data`.

```text
GET https://www.index.hr/oglasi/nekretnine/najam-stanova/pretraga.data?searchQuery=<JSON, jednom URL-kodiran>
```

- Kolačići nisu potrebni: dovoljni su Firefox User-Agent i `Accept-Language`.
- `searchQuery` je JSON s nazivima iz javnog URL-a (`"category":"najam-stanova","module":"nekretnine"`) i
  parametrima filtara (`includeCityIds`, `priceTo`, `sortOption` ...). Kodira se jednom
  (`URLSearchParams`).
- Odgovor je `text/x-script`, React Router "turbo-stream" format: ravni JSON niz u kojem objekti pokazuju na
  indekse u istom nizu. Dekodira ga `decode` iz npm paketa `turbo-stream` v2. U PHP-u treba vlastiti dekoder.
- Oglasi su u `["routes/seo-page"].data`, u nizu `ads`, 24 po stranici. `page` ide u `searchQuery`; `listing`
  ima `count`, `page`, `nextPage` i `pageCount`.
- `sortOption`: 1 cijena uzlazno, 2 cijena silazno, 3 najstariji, 4 najnoviji, 7 relevantnost. Kod 4 promovirani
  oglasi dolaze prvi (jednom njih 27, cijela prva stranica i dio druge).
- Grad Zagreb je županija: `includeCountyIds` `056b6c84-e6f1-433f-8bdc-9b8dbb86d6fb`; kvartovi su gradovi ispod nje.
- Detalj oglasa: URL oglasa s nastavkom `.data`, podaci u `routes/ad-detail.data.ad` i `.seller`. Ima opis,
  polog, režije, namještenost, kat (enum), ljubimce i izvorni datum objave.
- Filtar s lokacijom vraća `202` i `[["SingleFetchRedirect",1],...]` s putem koji sadrži slug lokacije, npr.
  `/nekretnine/najam-stanova/tresnjevka-jug/pretraga?searchQuery=...`. Podaci su na `.data` tog puta.
- Primjer: Trešnjevka - Jug, `priceTo` 600, `sortOption` 4 dalo je 23 oglasa, svi do 600 EUR i
  svi u Trešnjevci - Jug, najnoviji prvi.

Polja oglasa u `ads[]`: `id`, `code`, `title`, `price`, `priceM2`, `previousPrice`, `priceReductionPercentage`,
`settlementName`, `cityName`, `countyName`, `latitude`, `longitude`, `isPreciseLocation`, `postedTime`,
`renewalTime`, `images`, `floorPlans`, `url`, `smartLink`, `legalEntity` (`true`: poslovna osoba, `false`: privatna),
`rentPriceType`, `priceType`, `summary`, `summaryLine`, `isPromoted`.

`postedTime` u listi je kod obnovljenih (nepromoviranih) oglasa vrijeme obnove; izvorni datum je u detalju.

Broj telefona traži Cloudflare Turnstile captchu (`POST /akcije/oglas`, `intent=reveal-phone`) i ima dnevni limit.

## Floor in the detail (`flatFloorPosition`)

The values come from Index's own filter options: 31 basement, 1 ground floor, 2 raised ground floor, 3 to 26 floors
1 to 24, 27 "25+", 28 attic, 29 high attic, 30 penthouse. So 9 is the 7th floor.

## Promoted listings and paging

With `sortOption` 4 in Zagreb, 27 promoted listings fill all of page 1 and the first 3 places of page 2. The first
regular listing is on page 2, and after it the order by renewal holds. Page 1 alone never shows a new regular
listing in Zagreb.

## How the app fetches

`IndexAdapter` asks the search path without a place first. Index answers with the 202 redirect, and the adapter
follows it once to the path of the place, such as `/nekretnine/najam-stanova/grad-zagreb/pretraga.data`. The run
archives both responses and parses the second. The adapter keeps the path of each place in the app cache for a day,
so the next pages and runs go to it directly. Requests are 6 seconds apart.

A run of Zagreb needs 2 pages at least: page 1 has only promoted listings, which never end the paging.

