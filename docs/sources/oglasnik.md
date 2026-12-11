# Oglasnik

Provjereno 21.09.2026.

## Dohvat

Običan GET s Firefox user-agentom vraća Next.js HTML (1 do 1,7 MB) bez zaštite od botova.

```text
GET https://oglasnik.hr/stanovi-najam?<filtri>
```

Oglasi su u React Server Components "flight" podacima: nizovi `self.__next_f.push([1,"..."])`.
Svaki chunk je JS string literal; dekodirati s `JSON.parse('"' + chunk + '"')` i spojiti.
U spojenom tekstu svaki oglas je objekt iza `"ad":{"id":N,` i treba ga izvući brojanjem zagrada
(uz preskakanje stringova). 100 oglasa po stranici, `?page=N`, ukupno u `"total":N`.

URL oglasa nije u objektu. Uzeti iz HTML-a: `<a href="/stanovi-najam/<slug>-oglas-<id>">`.

## Filtri koji rade server-side

Oblik je `f[<filter-id>][<vrijednost>]`. Otkriveno iz `filters` liste u flight podacima i klikanjem po panelu "Filtriraj".

| Filter | ID | Oblik | Napomena |
|---|---|---|---|
| lokacija | 4 | `f[4][<loc-id>]=true` | ponoviti za više lokacija |
| cijena | 2 | `f[2][max]=500`, `f[2][min]=` | potvrđeno 206 → 39 |
| broj soba | 43 | `f[43][<opt-id>]=true` | ponoviti za više opcija |
| površina | 44 | `f[44][min]=35`, `f[44][max]=` | m² |
| vrsta stana | 42 | `f[42][<opt-id>]=true` | opcije nisu mapirane |
| grijanje | 60 | `f[60][<opt-id>]=true` | opcije nisu mapirane |
| fotografije | 5 | | |
| sortiranje | | `sort=newest` | `newest`, `oldest`, `low-price`, `high-price` |
| stranica | | `page=2` | |

Neispravni oblici (`f[2][to]`, `price[max]`, `f[2]=0-500`) vraćaju 200 bez `total`, dakle prazan rezultat, ne grešku.

### Opcije broja soba (filter 43)

```text
1985  garsonijera
1986  1-sobni
1987  1,5-sobni
1988  2-sobni
1989  2,5-sobni
1990  3-sobni
1991  3,5-sobni
1992  4-sobni
1993  5-sobni i više
```

1988 do 1993 potvrđeni iz URL-a nakon klika; 1985 potvrđen iz `searchable.re_flat_room_number` oglasa s garsonijerom;
1986 i 1987 pretpostavljeni po nizu.

Za trenutnu pretragu (3 kvarta, do 500 EUR, 2+ sobe, najnoviji): 25 oglasa, sve na jednoj stranici.

## Lokacije (filter 4)

```text
7442  Grad Zagreb           cijeli grad, NE koristiti uz kvartove
7669  Trešnjevka - Jug
7679  Trešnjevka - Sjever
7681  Trešnjevka            (podkvart unutar Sjevera)
7545  Novi Zagreb - Zapad
7549  Kajzerica             (podkvart unutar 7545, redundantan)
7683  Trnje                 četvrt (Savica, Sigečica, Cvjetno naselje...), 12 oglasa do 600 € 23.09.2026.
7689  Trnje                 istoimeni podkvart unutar 7683, redundantan
```

Ostali viđeni podkvartovi: 7673 Jarun, 7674 Knežija, 7675 Prečko, 7680 Rudeš, 7546 Blato, 7547 Botinec,
7550 Lanište, 7553 Otok, 7559 Trnsko. Panel filtera ima Županija → Grad/Općina → Naselje;
Trešnjevka - Jug se bira na razini "Grad/Općina".

## Polja oglasa

```text
id
title
price.value           broj; 1 ili 0 su placeholderi
price.eur, price.hrk  formatirano
publish               "21.09.2026 17:14:31" (lokalno vrijeme), izvorna objava
expire
sort_date             unix timestamp zadnje obnove; bez obnove jednak publish
location[]            hijerarhija { id, name, point{lat,lon} }, zadnji je najuži
details[].params[]    { name, value, formattedText, slug }
  re_flat_room_number "2-sobni", "garsonijera" ...
  re_total_area       "15.7"
  re_floor_number     "prizemlje", "1. kat", "6. - 10. kat" ...
  re_flat_type, re_furnishings, re_flat_heating, re_age_of_building, re_condition,
  re_construction_year, re_flat_extra, re_vicinity
list[]                skraćeni params za karticu
media[]               { fullscreen, thumb, gallery, listing }
user                  { id, name, type: "trgovina" | ..., slug }
phones[]              "<phone removed>", puni brojevi, bez klika
description           kratki opis inline, dugi kao referenca "$149" (vidi niže)
```

Provjereno 23.09.2026: lista nosi sve što prikazuje stranica oglasa (opis, sve slike, atribute, brojeve),
pa se stranica oglasa u aplikaciji puni iz snimke liste, bez dodatnih zahtjeva. Jedina razlika: lista je
iz opisa izbacila prijelome redova, stranica oglasa ih ima.

### Tekstualni redovi u flight podacima

Dugi tekstovi su zasebni RSC redovi, a oglas ih referencira kao `"$<id>"`:

```text
149:T3a2,<p>Tekst opisa...</p>
```

`T` je tekst, `3a2` duljina u UTF-8 bajtovima (hex), a tekst slijedi odmah iza zareza bez završnog
znaka. Takav opis je često HTML iz uređivača. Na stranici od 66 oglasa 13 opisa bilo je referenca.

## Obnova oglasa

Obnovljeni oglas zadržava `id`, `publish` ostaje izvorni datum, a `sort_date` se pomakne na vrijeme obnove.
`sort=newest` slaže po `sort_date`. Primjer 21.09.2026: oglas 5126776, `publish` 30.08., `sort_date` 16.09.
Aplikacija uzima `sort_date` kao `publishedAt`, isto značenje kao Indexov `postedTime`.

Slike dolaze u dva oblika:

- apsolutne `https://media.oglasnik.hr/ads/<uuid>-listing.jpg`
- relativne `/v2/repository/images/_var/x/y/<hash>-ListingMediumNoCrop.jpg`; radi `https://oglasnik.hr` + putanja
  (302 na `/created/repository/...`, pa 200 image/jpeg). `media.oglasnik.hr` za te putanje vraća 404.

## Nije server-side

- "za radnike" nema kao filter, ostaje lokalno po naslovu
- pretraga po opisu
