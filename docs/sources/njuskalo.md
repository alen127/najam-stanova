# Njuškalo

Provjereno 21.09.2026.

## Dohvat

Običan GET s Firefox user-agentom vraća HTML (oko 260 KB). Nema javnog JSON API-ja.

```text
GET https://www.njuskalo.hr/iznajmljivanje-stanova?<filtri>
```

Podaci su u `<script>window.__INITIAL_STATE__={...}</script>`. Put do oglasa:

```text
browseListingsStore.pageData.regularListings[]     25 po stranici
browseListingsStore.pageData.promotedListings[]    plaćeno istaknuti, isti oblik
browseListingsStore.pageData.listingsCount         ukupan broj
browseListingsStore.pageData.totalPageCount        broj stranica
```

Paginacija: `page=N`.

## API mobilne aplikacije (neistraženo)

Android aplikacija je `com.undabot.android.njuskalo`. Apify actor `memo23/njuskalo-scraper` piše da koristi
"the site's mobile API flow": web URL pretvara u API poziv preko "mobile deep-link resolver", a stranice liste
dohvaća kroz `page-ad-list` i `ad-search`. Host i oblik zahtjeva nisu javni. Plan: izvući ih iz APK-a (jadx, ili
skill `SimoneAvogadro/android-reverse-engineering-skill`) i provjeriti štiti li ga isti Radware kao web.

## Zaštita od botova

Radware / ShieldSquare. Blokada je HTTP 302 na `validate.perfdrive.com`. Blokira se po IP adresi,
ne po user-agentu: nakon blokade ne pomaže ni headless Chrome ni curl s punim Chrome zaglavljima.
Blokada je nastupila nakon 2 do 3 zahtjeva u minuti s jedne adrese, a druga adresa je odmah prošla.

Pravila za adapter:

- jedan dohvat po intervalu (60 minuta ± 10 minuta slučajnog pomaka), stranice s pauzom od barem 1,5 s
- 302 na perfdrive ili HTML bez `__INITIAL_STATE__` tretirati kao grešku izvora, ne kao prazan rezultat
- ne pokušavati rješavati captchu

Produkcija 22.09.2026, dohvat svakih 30 min s 2 stranice (4 zahtjeva na sat): blokada otprilike svakih
5 sati, uvijek na prvom zahtjevu, prolazi nakon 90 min backoffa. Zato se dohvaća samo prva stranica.

Produkcija 23.09.2026, jedna stranica svakih 35 min (interval 30 min, provjera svakih 5): 11 uspješnih
dohvata zaredom, onda blokada u 06:34 i 08:04 UTC (backoff 60 pa 120 min). Produkcija izlazi na internet
s druge javne adrese od kućne mreže, pa ručno pregledavanje Njuškala od kuće ne troši njezin limit.
Blokada nije prošla ni u 10:36 UTC (backoff 240 min). Zato je interval podignut na 60 min s pomakom
±10 min, a zahtjev šalje ista zaglavlja kao Firefox pri otvaranju stranice.

Detalj oglasa (opis, ostale slike, broj) aplikacija s Njuškala namjerno ne dohvaća: svaki dodatni zahtjev
s produkcijske adrese približava blokadu glavnog dohvata. Stranica oglasa za Njuškalo pokazuje samo
podatke iz liste.

## Obnova oglasa

Obnovljeni oglas zadržava ID, a `createdAt` se pomakne na vrijeme obnove i oglas se vrati na vrh
`sort=new`. Produkcija 22.09.2026: 5 oglasa viđenih 21.09. imalo je sljedeći dan novi `createdAt`.

## Filtri koji rade server-side

Svi su potvrđeni curl-om.

| Parametar | Primjer | Napomena |
|---|---|---|
| `price[max]` | `500` | radi izravno 500, nije potrebno 550 pa lokalno rezati |
| `price[min]` | | |
| `numberOfRooms[min]` | `two-rooms` | vrijednosti: `studio-apartment`, `one-room`, `two-rooms`, `three-rooms`, `four-rooms`, `five-rooms` |
| `numberOfRooms[max]` | | iste vrijednosti |
| `livingArea[min]` / `[max]` | `35` | m² |
| `sort` | `new` | `new`, `old`, `cheap`, `expensive` |
| `geo[locationIds]` | `2691,2697,...` | zarezom odvojeni ID-jevi kvartova |
| `page` | `2` | |

Ostala polja iz forme (nazivi potvrđeni u `filtersLayout`, učinak nije testiran):
`airConditioning`, `adsWithImages`, `petsAllowed`, `availableFromDate`,
`buildingFloorPosition[min]/[max]` (`basement`, `ground-floor`, `high-ground`, `1`..`25`, `attic`, `high-attic`, `penthouse`),
`furnishLevelAndCondition[furnished|partially-furnished|unfurnished|unfinished-for-renovation]`,
`heatingSource`, `buildingInfo[new-building|lift|invalid-can|city-gas]`, `balconyInfo`,
`yearOfConstruction[min]/[max]`, `yearOfRenovation[min]/[max]`, `includeOtherCategories` (luksuzni stanovi).

Učinak na trenutnu pretragu (3 kvarta): bez filtera 91, s `numberOfRooms[min]=two-rooms` 40,
uz `price[max]=500` i `livingArea[min]=35` 30 oglasa.

## Lokacije

Aktualna pretraga koristi četiri gradske četvrti:

```text
geo[locationIds]=1261,1262,1255,1263
```

```text
1255  Novi Zagreb - Zapad
1261  Trešnjevka - Jug
1262  Trešnjevka - Sjever
1263  Trnje
```

Mapiranje potvrdio korisnik 21.09.2026 usporedbom pretraga `1255,1261` (Zapad i Jug) i `1255,1262` (Zapad i Sjever).

Hijerarhija u `stateTokens.levelModelValues.locationIds`: `[[1153],[1255,1261,1262,1263],[...kvartovi]]`.
`1153` je Grad Zagreb, a `1263` je Trnje (iz starije pretrage koja je vraćala Vrbik i Cvjetno naselje).
Trnje dodano 23.09.2026; provjera curl-om nije bila moguća jer je i kućna adresa bila blokirana.

Stariji, uži skup od 19 kvartova iz handoffa, pokrivao je i dio Trnja:
`2691,2697,2698,2700,2701,2804,2805,2806,2807,2808,2809,2810,2811,2812,2813,2814,2815,2816,2822`.

## Polja oglasa

```text
id                    broj, npr. 51530522
title
categorySlug          "nekretnine"
titleSlug             za URL
priceFormatted        "550 €"; isPriceOnRequest / hidePrice kad nema cijene
location              "Trešnjevka - Jug - Knežija"
abstracts[]           [ "Stan u stambenoj zgradi, prizemlje", "Stambena površina: 45 m2", {caption:"Lokacija", value} ]
highlights[]          { id: "livingArea", value: "45 m²" }, { id: "yearOfConstruction", value: "1970" }
image                 https://www.njuskalo.hr/image-200x150/nekretnine/<slug>-slika-<id>.jpg
createdAt             ISO datum
isOwnerResidentialSeller  true = privatnik, false = agencija (i "Licencirani posrednik")
isPromoted, hasVirtualTour, hasVideo, hasMap
owner.isStore         u listi uvijek false, i za agencije; ne koristiti za privatnika
```

URL oglasa: `https://www.njuskalo.hr/{categorySlug}/{titleSlug}-oglas-{id}`.

Broj soba nije u listi. Kat je samo u tekstu prvog abstracta iza zareza. Nema opisa.

## Nije server-side

- broj soba je jedini strukturirani "sobnost" filter, ali u podacima liste nema sobe pa se lokalno može čitati samo iz naslova
- "za radnike" nema kao filter

## Backfill

Server dohvaća samo prvu stranicu, pa stariji oglasi koji se ne obnavljaju ne stižu u bazu. Ručni backfill
23.09.2026: Brave pokrenut s `--remote-debugging-port=9222`, `agent-browser connect 9222`, stranice pretrage
otvarane s kućne adrese s pauzom 25 do 40 s, bez captche za 9 stranica (216 oglasa, najstariji iz 2024.).

`window.__INITIAL_STATE__` aplikacija nakon hidracije obriše; JSON je i dalje u `<script>` tagu. Spremljene
stranice uvozi `bun scripts/import-njuskalo.ts page*.json` (bez obavijesti, ne dira raspored dohvata).

Stranice oglasa (`/nekretnine/<slug>-oglas-<id>`) imaju `__INITIAL_STATE__.listingDetailStore.pageData`:
`boxes.detailDescriptionBox.text` (HTML opis), `boxes.basicDetailsBox.items[]` (`label`, `definition`),
`boxes.additionalDetailsBox.items[]` (`composite` s `items[]` ili `key-value` s `values[]`), `media.photos[]`
(`thumbnailUrl` 80x60, `previewUrl` 920x690, `fullUrl`), `listing.coordinates`, `listing.viewCount`.
Broja nema (`listingBannerData.tel` je prazan, otkriva se na klik); aplikacija ga traži u opisu.
`listing.createdAt` je i ovdje zadnja obnova. Uvoz: `bun scripts/import-njuskalo-details.ts nj-*.json`.

