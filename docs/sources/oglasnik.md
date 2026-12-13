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
