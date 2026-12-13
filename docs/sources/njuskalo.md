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
