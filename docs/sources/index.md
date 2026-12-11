# Index Oglasi

Provjereno 21.09.2026. Dohvat ponovno provjeren 11.12.2026.

## Dohvat od 9.12.2026.

Stari API `/oglasi/api/aditem` od 9.12.2026. vraća `404` i prazno tijelo, i s kolačićima. HTML stranice i dalje
vraćaju `200`. Novi frontend je React Router v7 (zahtjev na `/oglasi/__manifest`), a podatke svake stranice
daje "single fetch" URL: put stranice s nastavkom `.data`.

```text
GET https://www.index.hr/oglasi/nekretnine/najam-stanova/pretraga.data?searchQuery=<JSON, dvaput URL-kodiran>
```

- Kolačić kao i prije: prvo GET bilo koje HTML stranice, pa njezine kolačiće slati uz `.data`.
- `searchQuery` je JSON s nazivima iz javnog URL-a (`"category":"najam-stanova","module":"nekretnine"`) i
  parametrima iz tablice filtara niže (`includeCityIds`, `priceTo`, `sortOption` ...). Kodira se dvaput, kao u
  adresnoj traci preglednika.
- Odgovor je `text/x-script`, React Router "turbo-stream" format: ravni JSON niz u kojem objekti pokazuju na
  indekse u istom nizu. Dekodira ga `decode` iz npm paketa `turbo-stream` v2. U PHP-u treba vlastiti dekoder.
- Oglasi su u `["routes/seo-page"].data`, u nizu `ads`, 24 po stranici. Ukupan broj je u `count`.
- Filtar s lokacijom vraća `202` i `[["SingleFetchRedirect",1],...]` s putem koji sadrži slug lokacije, npr.
  `/nekretnine/najam-stanova/tresnjevka-jug/pretraga?searchQuery=...`. Adapter slijedi preusmjeravanje i traži
  `.data` na tom putu.
- Provjereno 11.12.2026: Trešnjevka - Jug, `priceTo` 600, `sortOption` 4 dalo je 23 oglasa, svi do 600 EUR i
  svi u Trešnjevci - Jug, najnoviji prvi. Filtri iz tablice niže dakle rade i ovdje.

Polja oglasa u `ads[]`: `id`, `code`, `title`, `price`, `priceM2`, `previousPrice`, `priceReductionPercentage`,
`settlementName`, `cityName`, `countyName`, `latitude`, `longitude`, `isPreciseLocation`, `postedTime`,
`renewalTime`, `images`, `floorPlans`, `url`, `smartLink`, `legalEntity` (`true`: poslovna osoba, pretpostavka),
`rentPriceType`, `priceType`, `summary`, `summaryLine`, `isPromoted`.

## Dohvat do 9.12.2026. (više ne radi)

JSON API, radi iz curl-a i Node fetch-a bez preglednika.

```text
GET https://www.index.hr/oglasi/api/aditem?<parametri>
```

Vraća `{ count, currentPage, nextPage, data: [...], redirectData }`. `nextPage` je `-1` kad nema
sljedeće stranice. `itemPerPage` maksimalno 50 (24 je default web aplikacije).

### Kolačić

Bez kolačića API vraća `400 Bad request` (Cloudflare, zaglavlja `past-get-check`, `past-user-agent-check`).
Ne pomažu ni Referer, Accept, Content-Type ni sec-ch zaglavlja. Rješenje:

1. GET bilo koje HTML stranice, npr. `https://www.index.hr/oglasi/nekretnine/najam-stanova`, i spremiti sve `Set-Cookie`
   (`_cfuvid`, `indexoglasi`, `dpc`).
2. Slati te kolačiće na API.

Kolačić se izdaje anonimno, nema prijave, nema privatnih podataka. Ručno sastavljen `indexoglasi=web1|...` sam ne radi.
Prebrza paginacija daje `429`.

## Parametri koje šalje web aplikacija

Vrijednosti u API-ju razlikuju se od javnog URL-a (`searchQuery` JSON):

| API | javni URL |
|---|---|
| `category=flats-for-rent` | `najam-stanova` |
| `module=real-estate` | `nekretnine` |

## Filtri koji rade server-side

Otkriveni klikanjem po dijalogu "Filtriraj" u agent-browseru i čitanjem zahtjeva prema `api/aditem`.

| Parametar | Primjer | Napomena |
|---|---|---|
| `includeCityIds` | ponoviti za svaki kvart | vidi ID-jeve niže |
| `includeSettlementIds` | | uže naselje, nije korišteno |
| `priceFrom` / `priceTo` | `500` | |
| `numberOfRoomsFrom` / `numberOfRoomsTo` | `2` | potvrđeno: 66 → 41 oglasa |
| `areaFrom` / `areaTo` | `35` | m² |
| `yearBuiltFrom` / `yearBuiltTo` | `1990-01-01T00:00:00.000Z` | ISO datum |
| `structuralRemodelYearFrom` / `To` | ISO datum | godina renovacije |
| `sortOption` | `4` | 4 = najnoviji, 1 = ?, 2 = ?, 3 = ? (nisu mapirani, 4 potvrđen kao najnoviji) |
| `useRelevancyScoreSort` | `false` | |
| `withReducedPrice` | `true` | |
| `noCommission` | `true` | bez agencijske provizije, potvrđeno 41 → 4 |
| `petsAllowed` | `true` | |
| `suitableForWorkers` | `true` | vidi niže |
| `page`, `itemPerPage` | | |

Dodatni filtri iz dijaloga koje nisam mapirao na parametre: broj etaža, kupaonice, WC, kat
(Suteren, Prizemlje, Visoko prizemlje, 1 do 25+, Potkrovlje, Visoko potkrovlje, Penthouse),
prodavač (Poslovna osoba / Privatna osoba), novogradnja, lift, grijanje, balkon, parking.
Testirani nazivi `floor`, `floorIds`, `legalEntity`, `sellerType` nisu imali učinak.

### Radnici

`suitableForWorkers=true` pogađa 1 od 24 oglasa koji u naslovu spominju radnike, jer oglašivači atribut
ne označavaju. `suitableForWorkers=false` vraća 0 rezultata. Filter radnika mora ostati lokalni, po naslovu.

## Lokacije (`includeCityIds`)

```text
77cb2e80-9c36-4282-aea3-b2c3b026f3e9  Trešnjevka - Jug
6433d02a-b798-4479-8da7-af1bd91b5a56  Trešnjevka - Sjever
00a70eb0-4f43-45b1-9014-61732632251d  Novi Zagreb - Zapad
f116a1a3-8b9b-400b-a6df-2114c724dedd  Trnje (četvrt; istoimeno naselje unutar nje je f8dece61-...)
056b6c84-e6f1-433f-8bdc-9b8dbb86d6fb  Grad Zagreb (countyId)
```

Popis svih lokacija: `GET /oglasi/api/configuration/datasource/location` (učitava ga web aplikacija).

## Polja oglasa

```text
id                    GUID
code                  broj, npr. 7539862 (u URL-u)
smartLink             slug za URL
title
price                 broj; 0 znači bez cijene
priceTo, previousPrice, priceReductionPercentage
rentPriceType         1
summary.area          m²
summary.numberOfRooms
summary.yearBuilt     ISO datum
images[]              "<folder>/<file>.jpg", relativno
postedTime            ISO datum zadnje obnove, ne izvorne objave (vidi Obnova oglasa)
renewalTime           jednak postedTime osim kod promoviranih, gdje je vrijeme promotivnog podizanja
cityId, settlementId, countyId
permutiveData.location  ["HRVATSKA","Grad Zagreb","Trešnjevka - Jug","Prečko"]
legalEntity           true = poslovni prodavač
isPromoted
```

## Obnova oglasa

Stranica oglasa pokazuje "Objavljen" i "Obnovljen", ali lista iz API-ja ima samo vrijeme obnove, u `postedTime`.
Oglas 7517371 21.09.2026: na stranici objavljen 30.08., obnovljen 15.09. 23:00; API `postedTime`
`2026-09-15T21:00:12Z`. Izvorni datum objave nije u odgovoru liste. Obnova zadržava `code`, pa ne stvara
novi oglas ni obavijest. Isti par cijena vidi se kao `previousPrice` (520) i `price` (460).

URL oglasa: `https://www.index.hr/oglasi/nekretnine/najam-stanova/oglas/{smartLink}/{code}`.

Slike: `https://www.index.hr/oglasi/api/image/direct/{images[i]}?m=card_large`, dostupne bez kolačića.
Pronađeno u DOM-u (background-image) i u mrežnim zahtjevima.

Kat nije u odgovoru liste. Opis nije u odgovoru liste.

## Detalj oglasa

```text
GET https://www.index.hr/oglasi/api/aditem/single-ad?code=<code>
```

Isti kolačić kao za listu, bez njega `400`. Vraća isti omotač kao lista (`{ count, data: [oglas] }`) s punim
oglasom: `description`, sve `images`, `postedTime` je ovdje **izvorna objava** (lista daje zadnju obnovu),
`renewalTime`, `latitude`/`longitude` (`isPreciseLocation`), `hasPhones` i svi atributi stana kao plosnati
ključevi (`flatFloorPosition: 3`, `heatingSystem: [7]`, `lift: true`, `depositAmount: 600`, `noCommission`...).
Nepostojeći kod daje `404` s `{}`. `GET /api/aditem/<id>` traži prijavu (`401`).

Atributi su brojevi. Nazivi i vrijednosti su u obrascu za predaju oglasa,
`GET /oglasi/ui-config/hr/form.json` (2,6 MB, kategorija `flats-for-rent`). `bun scripts/index-fields.ts`
iz njega generira `lib/sources/index.fields.json`. Primjeri: `flatFloorPosition` 31 suteren, 1 prizemlje,
3 je 1. kat; `heatingSystem` 7 gradska toplana, 8 etažno plinsko; `energyCertificate` 5 je D.

Slike: bez `?m=` original (oko 1,5 MB), `?m=card_large` oko 50 KB, `card_medium` oko 25 KB, `fb` oko 70 KB.

Broj telefona nije u detalju. Web aplikacija ga otkriva s `POST /api/phone/reveal/ad/<id>`, a taj endpoint
ima captchu (`captchaRequired`) i rate limit (kod `1064`). Ne koristimo ga.
