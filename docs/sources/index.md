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


## The detail of a listing

The detail adds the description, the floor, the first publication of renewed ads, and the 70 attributes of the
site's form (deposit, utilities, furnishing, heating, parking...). It agrees with the list on every value that
both have. Each listing needs one request of about 10 KB.

The counts below are from 38 listings: one in each of 7 other cities (`prototype/out/cities/*/index-detail.data`)
and 31 in Zagreb (`prototype/out/raw/d1.data`, `d2.data` and `prototype/out/details/index/`). 30 Zagreb listings
were picked from the app's database: the 5 with the oldest `published_at`, the 6 not seen for the longest time,
the 3 with the lowest codes, 4 with an exact point, 2 without a price and 10 at random
(`prototype/out/details/index/pick.sql`). One of the 30 answered with a redirect, so 29 of them have a detail.
`php prototype/detail-index.php` prints every count of this section. Its output is
`prototype/out/details/index/inventory.out`, and `php prototype/detail-fetch.php index` fetches the listings of
`list.json` that are not saved yet. The 15 listings of "Listings that are gone" are in
`prototype/out/details/index/gone/` and are not in the counts above.

### Request

```text
GET https://www.index.hr/oglasi/nekretnine/najam-stanova/oglas/<slug>/<code>.data
```

- The headers of `IndexAdapter` are enough: the Firefox `User-Agent` and `Accept-Language`. No cookie and no token
  are needed. 29 requests without cookies were answered with 200. The response sets the cookies `indexoglasi` and
  `_cfuvid`, which the next request does not need.
- The body is 17 to 30 KB of turbo-stream (median 21 KB), and 8 to 16 KB with gzip on the wire (median 10 KB).
  A request takes 0.05 to 0.2 s. `TurboStream::decode()` reads the body. The data is in
  `["routes/ad-detail"].data`.
- The slug in the URL can go stale. The route is `:module/:category/oglas/:slug/:code` (`__manifest`). When the
  seller changes the title, the slug changes. Then the old URL answers with 202 and
  `[["SingleFetchRedirect",1],...]`, `status` 301, and the path with the new slug and the same code. This happened
  to 1 of 30 Zagreb listings, which the app had read from the list 19 hours earlier. A detail fetch follows the redirect once,
  as the list fetch does.
- `data.category` is the schema of the site's form for flats for rent: every attribute with its Croatian label,
  type, unit and options. It is the same in all 38 responses and is 26% to 64% of the decoded data as JSON. It can serve as the
  table of labels.

### How the ad object is shaped

- The object has a key only for the attributes that the seller set. A missing key means "not set", not "no".
  Flags such as `lift` or `airConditioner` are only ever `true`. A missing flag is unknown, not false.
- Two shapes occur. 14 of 38 ads, all from businesses, have `makeId`, `modelId`, `categoryLv1Id` and
  `categoryLv2Id` set to the zero UUID, `expirationPeriod` 999999, and sometimes `floorPosition` (equal to
  `flatFloorPosition` on 8 of 8), `numberOfFloors` and `bedroom`. They look like ads imported from agency
  software (inferred). The other 24 have `expirationPeriod` 90 or 30.
- `legalEntity` is an integer here: 1 is a private person and 2 is a business. In the list it is a boolean.

### Fields

"Filled" counts the listings of 38 with a value that is not null or empty. "List" says whether the list already
has the value.

| What | Path in `ad` | Filled | Shape | Typed value | List |
|---|---|---|---|---|---|
| description | `description` | 38 | free text, 63 to 9,487 characters | text | no |
| photos | `images[]` | 38 | 1 to 20 image paths below `/oglasi/api/image/direct/` | list of URLs | yes: the same list in 9 of 9 compared |
| floor plans | `floorPlans[]` | 3 | image paths | list of URLs | yes |
| price | `price`, `rentPriceType` | 38 | integer EUR; `rentPriceType` 1 a month (37), 2 another period (1) | as the list | yes: equal on 36, both empty on 2 (a placeholder 1, a period that is not a month) |
| previous price | `previousPrice`, `priceReductionPercentage` | 5 | integer EUR, negative percent | as the list | yes |
| deposit | `depositAmount` | 17 | integer EUR. The form field is text with the unit €. | EUR amount. It is one month of rent on 11 of 16, 0.8 to 1.11 months on 5, and the placeholder 2 beside a price of 1 on 1. | no |
| utilities | `billsPrice`, `includedBills` | 9, 5 | average EUR a month; `includedBills` is only `true` | EUR amount, and a flag "included in the rent" | no |
| agency fee | `commission`, `noCommission` | 1, 12 | EUR; `noCommission` is only `true` | EUR amount, or none | no |
| negotiable | `canNegotiate` | 4 | only `true` (label "Fiksna cijena: Ne") | flag | no |
| furnished | `furnishing` | 26 | enum: 1 full (25), 2 partly (1), 3 empty (0) | enum | no |
| pets | `petsAllowed` | 5 | only `true` | flag; missing is unknown | no |
| rooms | `numberOfRooms` | 38 | integer 0 to 5. Options 0 and 1 both have the label "1", and 5 is "5+". | the list's scale: 0 a studio, 5 five or more | yes: equal on 38 of 38 |
| bedrooms | `bedroom` | 4 | integer, imported ads only | count | no |
| floor | `flatFloorPosition` | 32 | enum 1 to 31, "Floor in the detail" above. The label of 27 is "25". | `ListingData` floor scale | no: the list has no floor |
| total floors | none | 0 | `numberOfFloors` (10, imported ads) is 1 on 9 of them, one of which is on the 7th floor, so it is not the height of the building | none | no |
| levels of the flat | `numberOfStories` | 38 | enum: 1 one level (35), 2 two (3), 3 more | enum | no |
| flat type | `flatType` | 29 | enum: 1 in a house (5), 2 in a building (24) | enum | no |
| area | `area` | 38 | m², number | m² | yes: equal on 38 of 38 |
| balcony, loggia, terrace | `balcony`, `loggia`, `terrace`; `balconyArea`, `loggiaArea`, `terraceArea` | 19 have one | flags (8, 8, 6), areas in m² (4, 2, 2) | flags and m² | no |
| point | `latitude`, `longitude`, `isPreciseLocation` | 31 (9 exact) | floats with 6 to 15 decimals | point and precision | yes: equal on 31 of 31 |
| settlement centre | `settlementLatitude`, `settlementLongitude` | 38 | floats | a point of the settlement, for the 7 without a point | no |
| first publication | `postedTime` | 38 | ISO 8601 UTC with milliseconds | time | partly: the list has it for 18, and it is equal on 18 of 18. The detail adds it for the other 20. |
| last renewal | `renewalTime` | 27 | as above; null when never renewed | time | yes: `renewalTime ?? postedTime` equals `bumpedAt` on 38 of 38 |
| available from | none | 0 | 8 descriptions mention a move-in date | none | no |
| heating | `heatingSystem[]`; flags `underfloorHeating`, `wallHeating`, `fireplace` | 23 have one | list of an enum of 18 values (8 floor gas central 13, 7 district heating 6, 15 electric 1, 16 HVAC 1) | set of enums | no |
| air conditioning | `airConditioner` | 19 | only `true` | flag | no |
| parking | flags `garage`, `garageSpace`, `enclosedCarPark`, `noEnclosedCarPark`, `freePublicParking`, `chargeablePublicParking`, `onSiteParking`; `numberOfParkingSpaces` | 23 have one | flags (3, 7, 0, 7, 6, 3, 0); count (1) | set of enums | no |
| elevator | `lift`, `freightElevator` | 12, 0 | only `true` | flag | no |
| energy class | `energyCertificate` | 11 | enum: 1 A+, 2 A, 3 B, 4 C, 5 D, 6 F, 7 G, 8 E. Seen: A 4, B 4, C 3. | enum. 8 is E, after G. | no |
| year built | `yearBuilt` | 20 | a date on 1 January or 1 June, at midnight UTC or local time | the year in Europe/Zagreb | no |
| last renovation | `structuralRemodelYear` | 23 | as `yearBuilt` | year | no |
| condition | `propertyCondition` | 10 | enum: 1 to renovate, 2 good (6), 3 renovated (2), 4 new (2) | enum | no |
| bathrooms | `numberOfBathroomsWithToilet`, `numberOfBathroomsWithoutToilet`, `numberToilets` | 27, 2, 15 | enum 1 to 5, 5 is "5+" | count | no |
| new building | `newBuild` | 6 | only `true` | flag | no |
| utilities connected | `cityGas`, `cityWaterSupply`, `citySewerage`, `cityStream`, `cityHeating` | 17, 19, 18, 0, 0 | only `true` | flags | no |
| other flags | bathroom (21 have one), security (15), permits (15), garden and storage (12), video call viewing (3) | | only `true`, except `viewViaVideoCall` (false on 2) | flags | no |
| seller type | `legalEntity` | 38 | 1 private (20), 2 business (18) | the list's `privateSeller` | yes: agrees on 38 of 38 |
| licensed agent | `seller.isLicensedRealEstateAgent` | 38 | `true` on 2 | flag | no |
| agency's own code | `propertyCode` | 15 | text, 5 to 15 characters | text | no |
| promotion | `isPromoted`, `promotionStartDate`, `promotionExpirationDate` | 38, 12, 12 | 10 promoted now; 2 with a promotion that has ended | flag and times | `isPromoted` only |
| status | `status` | 38 | 1 on all 38 | see below | no |
| period | `expirationPeriod` | 38 | days: 90 (20), 30 (4), 999999 (14, the imported ads) | days | no |
| saved by users | `favoriteCount` | 38 | 0 to 8 | count | no |

Never filled in 38: `priceM2`, `videoUrl`, `externalUrl`, `featuredProperty`, `exchangeDescription`,
`suitableForWorkers`, the internet and telephone flags, `jacuzzi`, `sauna`, `swimmingPool`. `data` also has
`hidden` (false on 38), `seo` (title, description and schema.org `Product` with `offers.availability`), and
fields for the signed-in user, which are empty without a session.

What sellers write as text instead of in the form, counted in the descriptions of 38: deposit 16 (the field 17),
utilities 17 (the field 9), pets 12 (the flag 5), a move-in date 8 (no field). A parser of the description would
add more than the form for pets and utilities, and it is the only source of a move-in date.

### Against the list

The detail and the list agree on rooms (38 of 38), area (38), price (36, both empty on 2), point and precision
(31, both empty on 7), seller type (38), last renewal (38) and first publication (18 where both have one).
Zagreb was compared with the app's rows, the other cities with the saved list page.

What the detail adds to the same listing: the floor (32 of 38) and the first publication of a renewed ad (20 of
38). Renewed ads in the samples were first published up to 1,020 days before their last renewal, and 22 of 38
more than 30 days before it. For the 7 listings without a point, the detail has the centre of the settlement.

The only disagreement is the URL: 1 of 30 Zagreb URLs had a stale slug (see "Request").

Approximate points are not always the settlement centre: 11 of 22 approximate points are exactly the centre, and
the other 11 are 3 m to 1.1 km from it. The 9 exact points are 22 m to 1 km from it. 3 listings have
`isPreciseLocation` true and no point.

### Listings that are gone

None of the 38 listings was gone. That includes the 6 that the app had not seen for the longest time (19 hours, in
a database of one day of fetches) and ads first published almost three years ago. The time since the app last saw
a listing does not say that it is gone: each run reads the newest pages until it reaches ads that it has seen, so
an old ad is not read again.

`prototype/detail-gone.php` uses a stronger signal. It reads the app's archive and finds the listings that a later
list page of the same place should have shown (the listing's renewal is between the oldest and the newest
listing of the page that are not promoted) and did not. In 142 list pages of 775 listings it found 1, code
7727451, a private ad first published 6 days earlier and missing from the run at 20:06 UTC. Its detail answered
(measured on 1):

- HTTP 404 with `content-type: text/x-script`, `x-remix-response: yes`, the cookies of a 200, and 1,070 bytes of
  turbo-stream. It is not a Cloudflare page.
- `routes/ad-detail` has no `data`, only `error`: an `ErrorResponse` with status 404, the status text "Internal
  Server Error" and the data `{adNotFound: {adId, module, category, redirectUrl}, notify: true}`. `adId` is the
  ad's UUID (`id` in the list), `redirectUrl` is `nekretnine/najam-stanova`.
- `root` has its usual data, with `turnstileSiteKey`. Every response of the site has it, so the word "turnstile" in
  a body is no sign of a challenge.

A detail fetch can tell a removed listing by the 404 with `adNotFound`, and a block by a body that is not
turbo-stream, as `IndexAdapter::parse()` does for the list. Whether an expired listing answers the same 404 is not
measured, and the 404 does not say why the ad is gone.

What a live response has:

- `ad.status` and `ad.redirectData.status` are 1 on all 38. The admin routes include `routes/admin/data/oglas-statusi`
  (`__manifest`), so the site keeps a table of ad statuses. Other values were not seen.
- `hidden` is false on all 38. `seo.structuredData[0].offers.availability` is `https://schema.org/InStock` on all 38.
- `expirationPeriod` with `renewalTime ?? postedTime` gives the day an ad runs out, if it is not renewed (inferred
  from the name). All 38 had at least 14 days left. 14 more listings were picked to test the rule
  (`gone/expiry.sql`): the 5 renewed longest ago (65 to 72 days) and 9 renewed 27 to 33 days ago. All 14
  answered 200 with `status` 1, and none was near the end of its period: the 7 private ads have
  `expirationPeriod` 90 and 18 to 61 days left, the 7 business ads 999999. So the rule is still not confirmed. It
  agrees with the list: the oldest renewal in the app's database is 71.5 days old, under 90.
- `routes/ad-detail` has no error boundary of its own (`hasErrorBoundary: false` in `__manifest`), so a loader
  that does not find the ad probably answers with an error status through the root route (inferred).

The detail fetch should keep the status, the redirect and the body of every answer, as the archive does, so that
the next expired listing shows what it returns.

### Personal data

The response holds no phone number: `hasPhones` is true on 38, and the number needs a captcha (`POST
/akcije/oglas`). Personal data is in these paths:

- `seller.username` (38), `seller.avatar` (23), `seller.id` and `ad.creatorId` (38; one id links all ads of one
  account), `seller.registrationDate` (38).
- `seller.countyName`, `cityName`, `settlementName`, `locationName` and their ids (37): the place of the seller's
  account, also of private persons (19 of 20).
- `seller.street`, `houseNumber`, `zipCode`, `latitude`, `longitude` (1, a business) and `seller.description`
  (3, businesses).
- `ad.description` and its copies `seo.description` and `seo.structuredData[0].description`: an email address in
  10 descriptions (2 private) and a phone number in 11.
- `ad.title` and `ad.images[]` can name or show people.
