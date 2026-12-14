# Njuškalo

Dvije rute: API Android aplikacije (glavna) i web stranica (rezerva). Obje su iza Radware / ShieldSquare
zaštite. Kod blokade, captche ili greške autorizacije adapter staje i ne zaobilazi zaštitu.

## API Android aplikacije

Aplikacija `com.undabot.android.njuskalo`, verzija 7.21.0g (version code `10005613`). API je JSON:API na
`https://iapi.njuskalo.hr`, bez certificate pinninga.

### Token

Anonimna sesija preko OAuth client credentials. `client_id` i `client_secret` su ugrađeni u APK; adapter ih
čita iz konfiguracije, ne iz repozitorija.

```http
POST /ccapi/v2/token
Authorization: Basic base64(client_id:client_secret)
Content-Type: application/x-www-form-urlencoded;charset=UTF-8
User-Agent: <Android user agent>
X-Fingerprint: <16 hex znakova>

grant_type=client_credentials
```

Token vrijedi 6 sati (`expires_in` 21600).

### Zahtjevi

```http
Authorization: Bearer <token>
Accept: application/vnd.api+json
User-Agent: <Android user agent>
X-Client-Application-Version: 10005613
X-Fingerprint: <isti kao za token>
Cookie: <kolačići iz prethodnih odgovora>
```

`X-Fingerprint` je u aplikaciji Android ID. Izmišljena stalna vrijednost po instalaciji radi. Dinamička
ShieldSquare zaglavlja (`zpst`, `zpsh1`...) nisu bila potrebna za 5 zahtjeva s razmakom od 30 s i više.

### Pretraga

```http
GET /ccapi/v4/ad-browse
    ?page[limit]=30&page[offset]=0
    &filter[mainCategoryId]=10920
    &filter[locationIds]=1153
    &sort=new
    &include=adListItems.image.variations,badges,category,mainImage.browseVariation,user
```

- `10920` je najam stanova, `1153` Grad Zagreb (isti ID-jevi kao na webu).
- Paginacija po offsetu. Ukupan broj je u `meta.total`.
- `sort`: `new`, `old`, `cheap`, `expensive`.
- Rasponi: `filter[price][min]`, `filter[price][max]`, `filter[livingArea][min|max]`. Boolean filtri s `1`, npr.
  `filter[petsAllowed]=1`.
- Svi filtri kategorije (27) i njihove vrijednosti: `GET /ccapi/v4/ad-filter?filter[context]=browse&filter[mainCategoryId]=10920`.

Polja oglasa (`type=ad`): `id`, `title`, `webUrl`, `description`, `abstract`, `highlights`, `price`,
`formattedPrice`, `hidePrice`, `isPriceOnRequest`, `createdAt` (zadnja obnova), `firstCreatedAt` (izvorna
objava), `expiresAt`, `location`, relacije `mainImage`, `category`, `badges`, `user` (`ad-user`).

### Detalj

```http
GET /ccapi/v2/classified-page/<id>?include=360View
```

Sadržaj je u polimorfnim `displayElements`: galerija (`media-gallery-display-element`, `mediaItem`,
`imageVariation`), atributi (`key-value-display-element`), karta (`map-display-element`), kontakt
(`contact-info-display-element`) i brojevi telefona (`dial-phone-number-action`). Atribut `userType` kaže je li
prodavač privatan.

## Web stranica

```text
GET https://www.njuskalo.hr/iznajmljivanje-stanova/zagreb?sort=new&page=<N>
```

- Firefox zaglavlja za otvaranje stranice (Accept, `Accept-Language: hr`, `Sec-Fetch-*`). Kolačići `__uzm*` iz
  odgovora šalju se dalje.
- Podaci su u `<script>window.__INITIAL_STATE__={...}`, čisti JSON. Lista je u
  `browseListings.pageData.regularListings[]` (25) i `promotedListings[]` (6, stariji, dedupliciraju se po ID-u),
  detalj u `listingDetail.pageData`.
- Lokacija kao slug (`/zagreb`, `/novi-zagreb-zapad`) ili `geo[locationIds]`. Kvartovi Zagreba imaju ID-jeve
  1247 do 1263 (`pageData.categories`).
- Blokada je 302 na `validate.perfdrive.com` ili HTML bez `__INITIAL_STATE__`. Blokira se IP adresa, nakon 2 do
  3 zahtjeva u minuti.

Polja liste: `id`, `url`, `title`, `priceFormatted` (samo tekst), `isPriceOnRequest`, `hidePrice`,
`location` (tekst "Gajišće - Sesvete"; ne dijeliti po " - ", jer ga imaju i nazivi kvartova; bolji je abstract
s `caption: "Lokacija"`), `abstracts[]` (kat u tekstu), `highlights[]` (`livingArea`, `furnishing`...),
`image` (jedna), `createdAt` (zadnja obnova), `isOwnerResidentialSeller` (privatnik). `owner.isStore` je
`false` i za agencije.

Samo u detalju: broj soba, koordinate, sve slike, opis, polog, režije, ljubimci. Broja telefona nema ni u
detalju: otkriva se klikom.

## Obnova oglasa

Obnovljeni oglas zadržava ID, a `createdAt` se pomakne na vrijeme obnove. Izvorni datum daje samo API
aplikacije (`firstCreatedAt`).

## Detail

The detail of a listing comes from the app API, with the same token and headers as `ad-browse`:

```http
GET https://iapi.njuskalo.hr/ccapi/v2/classified-page/<id>?include=360View
```

The numbers below come from 18 saved responses: one listing in each of 7 cities and 11 in Zagreb, including
listings first published from 2011 to 2026 and one listing whose `expiresAt` had passed. The responses and
the one-ad list pages of the same listings are in `prototype/out/details/njuskalo/`, the city samples in
`prototype/out/cities/*/njuskalo-detail.json`. `php prototype/detail-njuskalo.php` reads them again, prints
every path with its fill and shape, and writes `prototype/out/details/njuskalo/inventory.json`. It prints
no personal data and no free text. `php prototype/detail-njuskalo.php fetch <id>...` fetches more through
`NjuskaloAdapter`'s own token and headers.

### Shape of the response

- `data` is one `classified-page`: `title`, `categoryId`, `state`, `userType` (`c2c` private, `b2c`
  business), `webUrl`, `mobileUrl`, `ownerId`, `savedCount`, `forceWeb`, `isOnlinePaymentEnabled`, and
  `meta.tracking`, which repeats the price, the seller type and the seller id.
- `data.relationships.displayElements` lists the screen from top to bottom. `included` holds 147 to 267
  resources of 24 to 27 types.
- Each attribute is a `key-value-display-element` whose `key` and `value` point to two
  `text-display-element`s. The ids are positions (`keyvalue-id-7`), not names, so a parser must key on the
  label text ("Kat:"). The labels are Croatian UI strings; the app version and the language can change them.
- `contentMode: full` marks the basic attributes: one value each, such as "Kat:" "3.".
- `contentMode: vertical` marks the groups behind "Dodatne informacije" (`show-display-elements-action`).
  The value is one string of lines, "• Name" for a property the flat has, or "• Name: value". A missing line
  means "not stated", never "no".
- Two groups have the label "Grijanje:". The second one holds the bathrooms ("Broj kupaonica s WC-om: 1"), so
  the label does not say what a group holds.
- The description is `text-display-element` `expandable-text-1`, plain text with line breaks.
- The photos are `media-gallery-display-element` to `mediaItem` (`href` is the `image-xlsize` URL) to
  three `imageVariation`s: `image-xlsize`, `image-big`, `image-small`. Only the path segment differs.
- The point is in `map-action`: `currentClassified` is a `map-classified-list-item` with the listing's id,
  `coordinates.lat`, `coordinates.lng` and `isApproximateLocationOnMap`. `classifiedsNearby` holds 46 to 51
  other listings of the area, each with its title, price text, renewal date, card lines, point and image.
- No response had a 360 view, whatever `include=360View` asks for.

### Fields

"Filled" counts the 18 samples. "List" says whether the app's `ad-browse` has the same fact. The enum labels
of the detail are the `label`s of the choices in `ad-filter` (`prototype/out/njuskalo-app/04-filter.body`),
so a parser can map a label to the choice's `id`, such as `Lođa (Loggia)` to `loggie`, and store the id.

| Field | Where | Filled | Encoding | Normalized | List |
| --- | --- | ---: | --- | --- | --- |
| Description | `expandable-text-1` | 18 | plain text, 143 to 1967 characters | text | no: `description` is empty in all 993 listings of the app's database |
| Photos | gallery `mediaItem`s | 18 | 5 to 23 URLs | list of URLs, in order | no: one `mainImage` |
| Rooms | "Broj soba:" | 18 | `Garsonijera`, `N-sobni`, `5+` | `Labels::rooms()`, 0 to 5 | rarely: a `roomCount` highlight in 56 of 993 listings of the app's database |
| Floor | "Kat:" | 16 | `Suteren`, `Prizemlje`, `Visoko prizemlje`, `N.`, `Potkrovlje`, `Penthouse` | `Labels::floor()` | yes: `abstract` line |
| Total floors | "Ukupni broj katova:" | 10 | integer text | int | no |
| Levels of the flat | "Broj etaža:" | 18 | `Jednoetažni` (16), `Dvoetažni` (1), `Višeetažni` (1) | enum: one, two, more | no |
| Area | "Stambena površina:" | 18 | `65 m²`, `61.23 m²` | float m² (`Labels::area()`) | yes: `livingArea` highlight |
| Net area | "Netto površina:" | 5 | same | float m² | no |
| Rent | "Iznos mjesečnog najma:" | 18 | `2200 EUR`; `price-display-element.primary` has `2.200 €` | int EUR | yes: `price` |
| Deposit | "Troškovi:" "Iznos pologa:" | 8 | `N EUR` | int EUR. No sample says it in months, so a "months of rent" value is derived: deposit / rent | no |
| Utilities | "Troškovi:" "Prosječni iznos režija:" | 6 | `N EUR`, a monthly average | int EUR a month | no |
| Utilities in the rent | "Troškovi:" "Režije uključene u cijenu najma:" | 2 | `Da` | bool, true or unknown | no |
| Agency fee for the tenant | "Troškovi:" | 9 | flag "Najmoprimac ne plaća agencijsku proviziju" (8), or "Iznos provizije koju plaća najmoprimac: N EUR" (1) | int EUR, 0 for the flag | no |
| Furnished | "Namještenost i stanje:" | 12 | only `Potpuno namješten` in the samples; `furnishLevelAndCondition` adds `Djelomično namješten`, `Nenamješten`, `Roh-bau/Za renoviranje` | enum | yes: `furnishing` highlight |
| Pets | "Kućni ljubimci dozvoljeni:" | 1 | `Da` | bool, true or unknown | no; `petsAllowed` is a filter |
| Available from | "Dostupno od:" | 7 | `DD.MM.YYYY.` | date | no |
| Yearly availability | "Dostupnost kroz godinu:" | 9 | `Dostupno cijele godine`, `Dostupno samo van turističke sezone` | enum | no |
| Heating | first "Grijanje:" group, flags | 12 | `Etažno plinsko centralno` (6), `Gradska toplana` (3), `Peć na plin`, `Grijalice i radijatori na struju`, `Sustav grijanja, klimatizacije i ventilacije` | set of enums | no |
| Air conditioning | "Grijanje:" "Klima uređaj:" | 9 | `Da` | bool, true or unknown | no |
| Extra heating | "Grijanje:" "Dodatni izvor grijanja:" | 3 | `Da` | bool | no |
| Bathrooms | second "Grijanje:" group | 14 | "Broj kupaonica s WC-om: N" (14), "Broj WC-a: N" (7), "Broj kupaonica bez WC-a: N" (2) | ints | no |
| Parking | "Vrsta parkinga:" flags | 9 | `Vanjsko ne-natkriveno mjesto` (4), `Naplatni javni parking` (3), `Besplatni javni parking` (2), `Garažno mjesto` (1) | set of enums | no |
| Parking spots | "Broj parkirnih mjesta:" | 4 | integer text | int | no |
| Balcony, loggia, terrace | "Balkon/Lođa/Terasa:" | 7 | `Balkon` (5), `Lođa (Loggia)` (2); `balconyInfo` adds `Terasa` | enum | no |
| Elevator | "Podaci o objektu:" "Lift" | 3 | flag | bool, true or unknown | yes: `elevator` highlight |
| New building | "Podaci o objektu:" "Novogradnja" | 3 | flag | bool | yes: `newBuilding` highlight |
| Energy class | "Energetski razred:" | 6 | `A`, `B`, `C`, `D`; `subjectEnergyCertificate` has `A+` to `G` | enum | no |
| Year built | "Godina izgradnje:" | 9 | `NNNN.` | int | yes: `yearOfConstruction` highlight |
| Year renovated | "Godina zadnje renovacije:" | 8 | `NNNN.` | int | no |
| Building type | "Tip stana:" | 18 | `U stambenoj zgradi` (16), `U kući` (2) | enum | no |
| Orientation | "Orijentacija stana:" flags | 10 | `Jug`, `Sjever`, `Istok`, `Zapad` | set | no |
| Other spaces | "Ostali objekti i površine:" flags | 7 | `Dvorište/vrt` (6), `Spremište/šupa` (4) | set | no |
| Building services | "Podaci o objektu:" flags | 10 | `Gradski vodovod`, `Gradska kanalizacija`, `Gradski plin`, `Pristup za osobe s invaliditetom` | set | no |
| Features | "Funkcionalnosti i karakteristike stana:" flags | 6 | `Perilica posuđa`, `Tuš kabina`, `Kada`, `Protuprovalna vrata`, `Zasebni ulaz u objekt`, `Video Portafon`, `Električne rolete`, `Podno grijanje` | set | no |
| Documents | "Dozvole i potvrde:" flags | 6 | `Vlasnički list`, `Uporabna dozvola`, `Građevinska dozvola` | set | no |
| Location | "Lokacija:" | 18 | three levels, broad to narrow: "Grad Zagreb, Maksimir, Remete" | place names | two levels in `location` |
| Street | "Ulica:" | 5 | free text | do not store | no |
| Point | `map-classified-list-item` of the listing | 18 | float `lat`, `lng`; `isApproximateLocationOnMap` true in 13, false in 5; `approximateLocationRadius` is 500 in all 18 | lat, lon, precision: approximate (500 m) or exact | no |
| Renewal | "Oglas objavljen:" | 18 | `DD.MM.YYYY. u HH:MM`, Zagreb time | datetime | yes: `createdAt` |
| Expiry | "Do isteka još:" | 18 | `N dana, N h, N min`, `do iznajmljivanja` (7), `oglas istekao` (1) | see below | yes: `expiresAt` |
| Views, saves | "Oglas prikazan:", "Oglas spremljen:", `savedCount` | 18, 13, 18 | `N puta`, int | int | no |
| Agency reference | "Šifra objekta:" | 5 | agency's own code | skip | no |
| State | `data.attributes.state` | 18 | `active` (17), `inactive` (1) | enum | no |
| Seller type | `data.attributes.userType` | 18 | `c2c`, `b2c` | bool | yes: `user.isAdOwnerResidentialSeller` |

The detail has no date of the first publication. "Oglas objavljen:" and the map item's `dateCreated` are
the last renewal: they equal the list's `createdAt` in all 18 samples, also for listings first published in
2011. Only the list's `firstCreatedAt` has the first publication. A detail parser must not write "Oglas
objavljen:" to `published_at`, or the rule "the earliest date of either side" in `docs/model.md` keeps the
list's date only by luck.

An approximate point is not the flat's address, and it does not move between responses: 95 listings were on
two maps or more, and each had the same point every time. The number of decimals does not tell exact from
approximate. Of the 818 listings on the 18 maps, the 567 approximate points had 12 to 15 decimals and the 251
exact points 4 to 15, so only `isApproximateLocationOnMap` tells them apart.

### Detail against the list

For each of the 18 listings, `NjuskaloAdapter::parse()` read the same listing's list ad, and the detail
value was normalized as in the table above:

| Field | Same | Empty in the list | Different |
| --- | ---: | ---: | ---: |
| Rooms | 4 | 13 | 1 |
| Floor | 16, and 2 empty on both sides | 0 | 0 |
| Area | 18 | 0 | 0 |
| Price | 18 | 0 | 0 |
| Renewal ("Oglas objavljen:" against `createdAt`) | 18 | 0 | 0 |
| Seller type (`userType` and the contact's `isAdOwnerResidentialSeller` against the list's) | 18 | 0 | 0 |
| First publication | 0 | 0 | 18: the detail has the renewal |

The one different room count came from the title: the app's `Labels::roomsInTitle()` read 2, and the detail
says `1-sobni`. In the app's database, 513 of 993 Njuškalo listings have no rooms, because the list rarely has
`roomCount` and the title has no room word. The detail has "Broj soba:" in all 18 samples.

Every fact of the list's `highlights` and `abstract` is also in the detail, with the same value in all 18
samples: `livingArea` (18), `furnishing` (12), `yearOfConstruction` (9), `elevator` (3), `newBuilding` (3) and
the floor line (18). The list has nothing that the detail lacks, except `firstCreatedAt`.

### Listings that are gone

- A listing whose `expiresAt` had passed 13 hours before still answered HTTP 200, with `state: inactive`, a
  `status-display-element` ("Ovaj oglas je neaktivan."), "Do isteka još:" `oglas istekao`, no
  `dial-phone-number-action` and an empty `data.relationships.actions`. The photos, the attributes, the
  description and the point were still there. So the status code does not tell a gone listing; `state` does.
- The app's code (`AdDetailsResource.State`) knows four states: `active`, `inactive`, `sold`, `deleted`. For
  `deleted` the app expects a `status-display-element`. No sample was `sold` or `deleted`, and no request got
  a 404.
- `expiresAt` in the list is `2038-01-07` for a listing that runs until it is rented: the detail says
  `do iznajmljivanja` for all 7 such samples. 737 of the 993 Njuškalo listings in the app's database have
  that date. Such a listing has no expiry to watch, so its end can show only in `state` or in its absence
  from the list (inferred, no sample of such an end).
- None of the samples says "rented". `sold` is the only state that could mean it.

### Personal data

The response has personal data at these paths. A parser should read none of them by default.

- `dial-phone-number-action.phoneNumbers[].number` and `.label` (15 of 18): phone numbers. The label can
  hold a first name in parentheses.
- `contact-info-display-element`: `usernameLabel`, `locationLabel` (postal code and town of the seller),
  `emailLabel` (3, businesses), `profileImage` (3, logos), `additionalInfoLabel`, `verification`.
- `user-classifieds-action.seller.name` and `.id`, `public-profile-page-action.publicProfile.id`,
  `internal-url-action.url` (the profile URL holds the user name), `external-url-action.url` (a `mailto:`
  address for businesses), `data.attributes.ownerId`, `data.meta.tracking.customerDataPlatform.seller_id`.
- "Ulica:" (5): the street of the flat.
- The description: 10 of 18 have a number in phone format and 3 an email address.
- `map-action.classifiedsNearby`: titles and points of about 50 other listings.

### Cost of a request

- The body is 107 to 163 KB of JSON (median 139 KB). It comes gzipped: 9.2 to 12.3 KB on the wire for the 10
  measured. The 46 to 51 nearby listings of the map are 23 to 28 KB of each body.
- One detail is one request: no second call for the attributes, the photos or the point.
- The request needs the bearer token, `X-Fingerprint`, `X-Client-Application-Version` and the user agent, as
  for `ad-browse`. The answer sets the `__uzmc`, `__uzmd` and `__uzmf` cookies and `cache-control: no-cache,
  private`.
- One token request and then 10 detail requests 65 seconds apart, from the same IP address as the worker's
  hourly runs, all got HTTP 200 with no captcha.
