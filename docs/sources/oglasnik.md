# Oglasnik

## Dohvat

Običan GET s Firefox User-Agentom vraća Next.js HTML (oko 1,7 MB). Zaštite od botova nema.

```text
GET https://oglasnik.hr/stanovi-najam?f[4][<lokacija>]=true&sort=newest&page=<N>
```

- Bez filtra lokacije pretraga pokriva cijelu Hrvatsku. Grad Zagreb je `f[4][7442]=true`.
- 100 oglasa po stranici. Ukupan broj je u `"total":N`.
- `sort=newest` slaže po zadnjoj obnovi (`sort_date`).

## Format

Podaci su u React Server Components "flight" nizovima `self.__next_f.push([1,"..."])`. Svaki je JS string
literal: odrezati do `"])`, dekodirati kao JSON string (`json_decode('"'.$chunk.'"')`) i sve spojiti.
Regex preko cijelog HTML-a puca na veličini; `explode` po `self.__next_f.push([1,"` radi.

U spojenom tekstu svaki oglas je objekt iza `"ad":{"id":N,`, a izvlači se brojanjem zagrada uz preskakanje
stringova.

Dugi tekstovi su zasebni redovi, a oglas ih referencira kao `"$<id>"` (npr. opis `"$1a7"`):

```text
1a7:T<duljina u bajtovima, hex>,<tekst>
```

Tekst slijedi odmah iza zareza, bez završnog znaka. Često je HTML iz uređivača. Na stranici od 100 oglasa
63 opisa bila su referenca.

URL oglasa nije u objektu. Uzima se iz HTML-a: `<a href="/stanovi-najam/<slug>-oglas-<id>">`.

## Polja oglasa

Lista nosi sve što prikazuje stranica oglasa, pa detalj nije potreban.

```text
id                    broj
title
price                 { value: 700, eur: "€ 700", hrk: "5.274,15 kn" }; 0 ili 1 su placeholderi
location[]            hijerarhija { id, name, point{lat,lon} }: Hrvatska > Grad Zagreb > Trešnjevka - Jug > Prečko
publish               "08.12.2026 14:31:51", lokalno vrijeme; jednak sort_date, pomakne se obnovom
sort_date             unix timestamp zadnje obnove
expire                lokalno vrijeme isteka
description           tekst ili referenca "$<id>"
details[].params[]    { name, value, formattedText, slug, typeId }
media[]               { fullscreen, thumb, gallery, listing }, apsolutni URL-ovi na media.oglasnik.hr
user                  { id, name, slug, type, shop_title }; type "privatni korisnik" ili "trgovina"
phones[]              puni brojevi
```

Parametri (`slug`): `re_flat_type`, `re_flat_room_number` ("2-sobni", "garsonijera"), `re_total_area`
("60 m²"), `re_floor_number` ("3. kat", "prizemlje"), `re_furnishings`, `re_flat_heating`,
`re_available_from`, `re_condition`, `re_construction_year`, `re_bathroom_number`, `re_flat_extra` (lift,
klima...), `re_vicinity` (tramvaj, vrtić...).

Agencije prevladavaju: od 100 najnovijih oglasa u Hrvatskoj 93 su bila od trgovina, 7 od privatnih korisnika.

## Obnova oglasa

Obnovljeni oglas zadržava `id`. I `publish` i `sort_date` pomaknu se na vrijeme obnove: na 100 najnovijih oglasa u Zagrebu
(ID-jevi od 4,4 do 7,4 milijuna) `publish` je jednak `sort_date`, a u Splitu se razlikuju na 15 od 100, za nekoliko
sati istog dana. Izvorni datum objave lista ne daje.

## Detail

Oglasnik needs no detail request for the data below: the list page already holds the whole ad object, with the
description, every photo and every parameter that the seller filled. The claim above that the ad page shows
nothing more is not verified. No ad page was ever saved: the browser got Cloudflare Turnstile on the first ad page
(docs/research/providers.md), and this investigation made no requests.

`php prototype/detail-oglasnik.php <archive dir> <copy of dev.db>` makes the inventory, and its output is
`prototype/out/detail-oglasnik.txt`. The script's header says how to copy the archive out of the Docker volume.
It decodes every page with `OglasnikAdapter::parse()`, for what the app stores, and with the same flight decoding
for the whole object. The samples are 142 list pages: the 127 pages in the app's archive (Zagreb, Osijek, Rijeka,
Split, Varaždin, Zadar) and 15 pages in `prototype/out/` (also Makarska, Velika Gorica and one page
of all of Croatia), fetched within about one day. They hold 10,129 ad objects of 898 distinct ads. Every count below is of the 898 ads, each in
its newest copy.

### The ad object

"App" says what `OglasnikAdapter` reads today.

| Path | Filled | Shape | Meaning | App |
|---|---|---|---|---|
| `id` | 898 | int, 455,547 to 7,401,323 | the ad, stable across renewals | yes |
| `title` | 898 | free text, 6 to 102 characters | | yes |
| `description` | 898 | free text, 35 to 4,862 characters (median 993); a `$<id>` reference to a T-row in 414 | see "Description" | no |
| `price.value` | 898 | int, EUR a month; 0 or 1 is a placeholder (6) | the rent | yes |
| `price.eur`, `price.hrk` | 898 | display text, `"€ 700"`, the kuna amount | `price.eur` names `price.value` in 898 of 898 | no |
| `location[]` | 897 | 2 to 4 levels of `{id, name, point{lat, lon}}`, from Hrvatska down | the place the seller chose; the point is the centre of the place | ids and names |
| `details[].params[]` | 898 | `{name, value, formattedText, slug, typeId}` in groups | see "Parameters" | 3 slugs |
| `list[]` | 898 | the area and rooms parameters again | what the card shows; equal to `details[]` in 898 | no |
| `searchable` | 898 | slug and `param_<n>` keys; dictionary ids as strings ("1990"), the area as an int | the values of the site's filters | no |
| `media[]` | 879 | 1 to 33 (median 11) of `{fullscreen, gallery, listing, thumb}`, URLs | the photos, the cover first | `media[0].listing` |
| `withMedia` | 898 | bool; false for 19 | false exactly when `media[]` is empty | no |
| `publish` | 898 | `"d.m.Y H:i:s"`, Europe/Zagreb | an earlier renewal, see "Disagreements" | no |
| `sort_date`, `sort` | 898 | Unix time; `sort` equals `sort_date` in 898 | the last renewal | `sort_date` |
| `expire` | 898 | `"d.m.Y H:i:s"`, Europe/Zagreb | when the paid period ends; never in the past at fetch time | no |
| `user.type` | 898 | `trgovina` 835, `privatni korisnik` 62, `tvrtka` 1 | the seller type | yes |
| `user.id`, `user.slug`, `user.name`, `user.shop_title` | 898, 898, 887, 835 | int; `/trgovina/<x>` or `/korisnik/<x>`; text; text for businesses only | the seller, personal data | no |
| `phones[]` | 890 | 1 or 2 strings of digits, most with `+` | the seller's phones, personal data | no |
| `product`, `product_tier` | 898 | `osnovni` 890, `premium` 5, `istaknuti-online` 3; tier 2 or 1 | paid placement | `product` |
| `active`, `activeCategory`, `moderation` | 898 | bool, true in 898 | see "Gone" | no |
| `restricted`, `owner.manualDeactivation` | 898 | bool, false in 898 | see "Gone" | no |
| `moderationReason` | 93 | `ok-oglas-prosao-moderaciju` 87, `ok-dodati-fotografije` 6; null 792, empty 13 | a moderator's note | no |
| `category`, `breadcrumbs[]` | 898 | the same for all: Nekretnine > Stanovi > Najam (234) | | no |
| `external`, `score` | 0 | null in 898 | | no |

### Parameters

`details[].params[]` holds the form that the seller filled. `value` is always a string, and `formattedText` is the
same text, except that a NUMBER gets its unit or loses its decimals (`"33.25"` and `"33 m²"`). A CHECKBOXGROUP
repeats its slug once for each ticked box. Fill counts are of the 898 ads.

| Slug | Label | typeId | Filled | Values |
|---|---|---|---|---|
| `re_flat_room_number` | Broj soba | DROPDOWN | 898 | `3-sobni` 314, `2-sobni` 306, `4-sobni` 143, `1-sobni` 83, `garsonijera` 42, `5-sobni i više` 6, `1,5-sobni` 3, `2,5-sobni` 1 |
| `re_total_area` | Površina | NUMBER | 898 | m², 1 to 1,500; decimals in 111; 1 is a placeholder (2) |
| `re_flat_type` | Vrsta stana | DROPDOWN | 858 | `stan u zgradi` 778, `stan u kući` 80 |
| `re_floor_number` | Kat | DROPDOWN | 691 | `1. kat` to `5. kat`, `suteren` 79, `visoko prizemlje` 41, `prizemlje` 20, `potkrovlje` 6, `podrum` 1, ranges `6. - 10. kat` 16, `11. - 15. kat` 10, `16. - 20. kat` 1, and `149` 2 |
| `re_flat_extra` | Dodatno | CHECKBOXGROUP | 498 | 1 to 10 per ad: `klima` 436, `lift` 77, `WIFI` 30, `TV antena` 13, `optički pristup` 11, `video nadzor` 7, `roštilj` 6, `alarm`, `satelitski priključak`, `pristup invalidima`, `kablovski pristup` 5 each, `niskoenergetska učinkovitost` 4, `ADSL` 4, `ISDN priključak` 3, `fiksni telefon` 2, `bazen` 1 |
| `re_energy_certificate` | Energetski certifikat | TEXT | 254 | `[object Object]` 188, `U izradi` 17, a class in mixed spelling 46 (`A`, `a`, `A+`, `a_plus`, `B`, `b`, `c`, `C`, `d`), `Ima` 1, `ne`/`Ne` 2 |
| `re_construction_year` | Godina izgradnje | YEAR | 251 | 1700 to 2026 |
| `re_ownership_certificate` | Vlasnički list | CHECKBOX | 229 | `1` only |
| `re_parking_number` | Broj parkirališnih mjesta | NUMBER | 152 | `1` 87, `2` 38, `,1` 9, `,2` 4, `7+` 4, `,none` 3, `3`, `4`, `6`, `20`; `formattedText` null for 16 |
| `re_construction_permit`, `re_use_permit` | Građevinska / Uporabna dozvola | CHECKBOX | 143 each | `1` only |
| `re_furnishings` | Namještenost | DROPDOWN | 140 | `namješteno` 133, `polunamješteno` 5, `nenamješteno` 2 |
| `re_bathroom_number` | Broj kupaonica | NUMBER | 134 | `1` 116, `2` 15, `5` 1, `1,1` 2 |
| `re_age_of_building` | Tip gradnje | RADIO | 130 | `novogradnja` 113, `starogradnja` 17 |
| `re_balcony_number` | Broj balkona | NUMBER | 117 | `1` 98, `2` 17, `3` 2 |
| `re_vicinity` | Blizina | CHECKBOXGROUP | 98 | 1 to 13 per ad, of 13 values: `osnovna škola`, `autobus`, `park ili šuma`, `vrtić`, `tramvaj`, `vlak`... |
| `re_flat_heating` | Grijanje | DROPDOWN | 87 | `klima uređajem s grijanjem` 34, `gradska toplana` 24, `plin centralno` 9, `električno grijanje, centralno` 9, `plin etažno` 8, `električno grijanje, pojedinačno` 1, `drva/ugljen` 1, `ostalo` 1 |
| `re_condition` | Stanje nekretnine | DROPDOWN | 86 | `odlično` 75, `dobro` 10, `u izgradnji` 1 |
| `re_toilette_number` | Broj sanitarnih čvorova | NUMBER | 77 | `1` 55, `2` 9, and pairs `1,1` 9, `1,2`, `2,2`, `2,1`, `,1` |
| `re_invoice_payment` | Režije | RADIO | 69 | `posebno` 56, `u cijeni najma` 13 |
| `re_door_material` | Vanjska vrata | DROPDOWN | 61 | 4 values |
| `re_pets_allowed` | Kućni ljubimci dozvoljeni | RADIO | 40 | `ne` 35, `da` 5 |
| `re_available_from` | Dostupno od | DATE | 33 | `Y-m-d` |
| `re_window_material` | Tip prozora | DROPDOWN | 31 | 4 values |
| `re_floor_type` | Tip poda | DROPDOWN | 28 | 4 values |
| `parameter_4` | Ulica | TEXT | 24 | a street name, personal data |
| `re_terrace_number` | Broj terasa | NUMBER | 20 | `1` 19, `2` 1 |
| `parameter_5` | Kućni broj | TEXT | 20 | a house number, personal data |

`searchable` repeats four of these as the ids of the site's filter dictionaries: `param_42` is `re_flat_type`,
`param_43` is `re_flat_room_number`, `param_44` is `re_total_area` (an int, rounded) and `param_60` is
`re_flat_heating`.

### What the app would gain, and how each value would normalize

| Attribute | Where | Filled | Typed value |
|---|---|---|---|
| description | `description`, a T-row in 414 | 898 | text. Plain text with line breaks (831); no HTML tag in any of the 898, although the older text above says it is often HTML |
| all photos | `media[]` | 879 | a list of URLs; `listing` is the list size, `fullscreen` the largest. 109 photos are on `api.oglasnik.hr/v1/`, the rest on `media.oglasnik.hr/ads/` |
| deposit | no parameter | 0 | none. 161 descriptions match `polog`, `depozit`, `kaucija` or `jamčevina` |
| utilities | `re_invoice_payment` | 69 | a bool, included in the rent or not. No amount. 214 descriptions mention `režije` |
| furnished | `re_furnishings` | 140 | an enum of three: furnished, partly, unfurnished |
| pets | `re_pets_allowed` | 40 | a bool |
| rooms | `re_flat_room_number` | 898 | stored today |
| floor | `re_floor_number` | 691 | stored today. `Labels::floor()` reads 688; it does not read `149` (2) or `podrum` (1) |
| total floors | no parameter | 0 | none. 12 descriptions match a pattern such as "od 5 katova" |
| area | `re_total_area` | 898 | stored today |
| coordinates | `location[].point` | 897 | none for the flat. The point of the narrowest level is the centre of that place: all 116 places with two or more ads give one point to all of their ads. It has 5 to 12 decimals, which says nothing about precision |
| original publish date | no field | 0 | none, see "Disagreements" |
| available from | `re_available_from` | 33 | a date |
| heating | `re_flat_heating` | 87 | an enum of 8 |
| parking | `re_parking_number` | 152 | an int for 136 (`1`, `2`, ..., `7+` as 7). 16 values are `,1`, `,2` or `,none`, a second field of the form after a comma; `formattedText` is null for those |
| balcony, terrace | `re_balcony_number`, `re_terrace_number` | 117, 20 | ints. No loggia field |
| elevator | `re_flat_extra` = `lift` | 77 | true when ticked. An unticked box is not "no": null |
| air conditioning | `re_flat_extra` = `klima` | 436 | the same; `re_flat_heating` = `klima uređajem s grijanjem` (34) implies it |
| energy class | `re_energy_certificate` | 46 usable of 254 | an enum A+ to G after case folding and `a_plus` → A+. 188 values are the string `[object Object]`: the site's form saved an object as text |
| bathrooms, toilets | `re_bathroom_number`, `re_toilette_number` | 134, 77 | ints; a pair such as `1,1` takes its first number, as `formattedText` does |
| flat in a house | `re_flat_type` | 858 | a bool |
| new building, year | `re_age_of_building`, `re_construction_year` | 130, 251 | a bool and a year |
| condition, windows, door, floor covering | `re_condition`, `re_window_material`, `re_door_material`, `re_floor_type` | 86, 31, 61, 28 | enums |
| permits | `re_ownership_certificate`, `re_construction_permit`, `re_use_permit` | 229, 143, 143 | `1` or absent |
| nearby | `re_vicinity` | 98 | a set of 13 values |
| street and number | `parameter_4`, `parameter_5` | 24, 20 | text, personal data |
| paid placement tier | `product_tier` | 898 | an int |
| seller | `user.id` | 898 | 105 sellers. A key for dedupe |

Apart from rooms, area, flat type, floor and `re_flat_extra`, every parameter is filled in fewer than 30% of the
ads.

### Disagreements

- **Rooms.** 308 titles name a room count (`Labels::roomsInTitle()`). 48 of them differ from
  `re_flat_room_number`. In 42 the title has fewer: `3-sobni` against two rooms in the title 22 times, `2-sobni`
  against one 8 times. This is probably the habit of counting the living room or not. In 6 the title has more:
  one room more in 5, half a room more in 1.
- **Area.** `re_total_area` has decimals in 111. `formattedText`, `list[]` and `searchable.re_total_area` round
  them, so `searchable` differs from `value` for the same 111. 374 titles name an area, and 21 of them differ from
  `re_total_area` by 1 m² or more.
- **Floor.** 27 floors are ranges (`6. - 10. kat`). `149` (2) looks like a dictionary id that the site shows as
  the label.
- **Price.** `price.value` and `price.eur` agree in 898 of 898. No price changed in the 444 ads seen in more than
  one response.
- **Publish date.** `publish` equals `sort_date` in 767 and is before it in 131: by 1 to 3 hours in 104, 3 to 24
  hours in 19, more than a day in 6, at most 20 days. Of the 444 ads seen more than once, `sort_date` moved in 6
  and `publish` in 3. No field gives the first publication.
- **Point.** See "coordinates" above: no field gives the flat's point.
- **Seller type.** `user.type`, the `user.slug` prefix and `user.shop_title` agree: `/trgovina/` and a shop title
  for the 835 `trgovina`, `/korisnik/` and no shop title for the 62 `privatni korisnik` and the 1 `tvrtka`.
- **One ad without a place.** One ad has an empty `location[]`. The app skips it ("The ad is not in the place
  that was searched").

### Gone, expired, rented

No sample shows a gone ad. All 898 have `active`, `activeCategory` and `moderation` true, and `restricted` and
`owner.manualDeactivation` false, so the list shows live ads only. The names of these fields suggest how an ad
page would mark a removed ad, which is a guess until an ad page is fetched. `expire` was never in the past when the
page was fetched. It is 4 days to more than a year after `sort_date`: up to 31 days for 68, 32 to 120 for 228,
121 to 365 for 416, more than a year for 186. No field says "rented". All 142 responses were 200. The adapter
follows no redirect (`max_redirects: 0`), so a redirect would show as a non-200 response. What the ad page of a
removed ad returns (404, a redirect to the list, or a page with `active` false) is not known.

### Personal data

The whole object is in the archive, so all of these are kept as long as the archive keeps the body:

- `user.name` (887; 2 of them are phone numbers), `user.slug` (898; `/korisnik/<x>` for the 62 private sellers and the 1 `tvrtka`),
  `user.shop_title` (835), `user.id` (898).
- `phones[]` (890 ads, 1,371 numbers).
- `params[]` with slug `parameter_4` (street, 24) and `parameter_5` (house number, 20).
- `description`: 614 match a phone pattern and 477 an e-mail pattern.
- Outside the ads: a shop block with the shop's phone and e-mail, 284 in the 142 pages.
- Photos can show people and watermarks with names. Not counted.

### Cost

One list page carries 100 ads. Measured on 142 pages: 310 KB to 1.79 MB raw (median 1.61 MB), 28 KB to 175 KB
gzipped (median 164 KB), about 18 KB raw per ad (median). The flight text is 62% of the raw body. The request is a
plain GET with a browser `User-Agent` and `Accept-Language`, with no token and no cookie. The 13 saved header sets
in `prototype/out/` have no `Set-Cookie`. The responses come through Cloudflare (`server: cloudflare`, `cf-ray`)
from Next.js (`x-powered-by`), with `cache-control: private, no-cache, no-store`. Reading the detail of an ad costs
nothing beyond the list page that the fetch reads already. An ad page request was never made, so its size and
whether Cloudflare challenges it outside a browser are not known.
