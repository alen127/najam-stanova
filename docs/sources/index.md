# Index Oglasi

Provjereno 11.12.2026.

## Dohvat

JSON API `/oglasi/api/aditem` od 9.12.2026. vraća `404`. HTML stranice i dalje
vraćaju `200`. Novi frontend je React Router v7 (zahtjev na `/oglasi/__manifest`), a podatke svake stranice
daje "single fetch" URL: put stranice s nastavkom `.data`.

```text
GET https://www.index.hr/oglasi/nekretnine/najam-stanova/pretraga.data?searchQuery=<JSON, dvaput URL-kodiran>
```

- Kolačić: prvo GET bilo koje HTML stranice, pa njezine kolačiće slati uz `.data`.
- `searchQuery` je JSON s nazivima iz javnog URL-a (`"category":"najam-stanova","module":"nekretnine"`) i
  parametrima filtara (`includeCityIds`, `priceTo`, `sortOption` ...). Kodira se dvaput, kao u
  adresnoj traci preglednika.
- Odgovor je `text/x-script`, React Router "turbo-stream" format: ravni JSON niz u kojem objekti pokazuju na
  indekse u istom nizu. Dekodira ga `decode` iz npm paketa `turbo-stream` v2. U PHP-u treba vlastiti dekoder.
- Oglasi su u `["routes/seo-page"].data`, u nizu `ads`, 24 po stranici. Ukupan broj je u `count`.
- Filtar s lokacijom vraća `202` i `[["SingleFetchRedirect",1],...]` s putem koji sadrži slug lokacije, npr.
  `/nekretnine/najam-stanova/tresnjevka-jug/pretraga?searchQuery=...`. Podaci su na `.data` tog puta.
- Provjereno 11.12.2026: Trešnjevka - Jug, `priceTo` 600, `sortOption` 4 dalo je 23 oglasa, svi do 600 EUR i
  svi u Trešnjevci - Jug, najnoviji prvi.

Polja oglasa u `ads[]`: `id`, `code`, `title`, `price`, `priceM2`, `previousPrice`, `priceReductionPercentage`,
`settlementName`, `cityName`, `countyName`, `latitude`, `longitude`, `isPreciseLocation`, `postedTime`,
`renewalTime`, `images`, `floorPlans`, `url`, `smartLink`, `legalEntity` (`true`: poslovna osoba, pretpostavka),
`rentPriceType`, `priceType`, `summary`, `summaryLine`, `isPromoted`.
