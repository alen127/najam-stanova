# Najam stanova

Self-hosted aplikacija koja oglase za najam stanova s više oglasnika skuplja na jedno mjesto, spaja duplikate i javlja nove oglase prije nego što nestanu.

**Tema seminara:** web aplikacije u PHP-u bez SPA frameworka, sa Symfony UX.

Projekt iz kolegija **Napredne tehnike projektiranja web servisa (open source, php)**, TVZ, zimski semestar 2026./27. Nositelj: doc. dr. sc. Alen Šimec. Autor: Alen Bogadi (Grupa 28).

## Problem

Tko traži stan u Zagrebu prati Njuškalo, Index oglase i Plavi oglasnik. Agencije isti stan objave svugdje, a privatni najmodavci samo na jednom oglasniku: od 483 stana objavljena od 23.9. do 31.10.2026. (Zagreb, do 600 EUR) njih 116 nije bilo na Njuškalu, od toga 74 od privatnih najmodavaca. Dobri oglasi nestanu za nekoliko sati, a obavijesti oglasnika kasne.

## Za koga

Za ljude koji traže stan, zasad u Zagrebu. Drugi grad mora biti postavka, ne nova verzija aplikacije.

Aplikaciju svatko može podići za sebe. Prvi korisnik koji se registrira postaje administrator i registracija se zatvara. Administrator zatim otvara račune drugima, na primjer prijateljima koji traže stan.

## Što mora imati

Oglasi:

- Novi oglasi s Njuškala, Index oglasa i Plavog oglasnika na jednom popisu.
- Isti stan objavljen na više oglasnika prikazan je jednom, s poveznicama na sve oglasnike.
- Jasno se vidi je li najmodavac privatna osoba ili agencija.
- Povijest cijene svakog oglasa i oznaka kad je pojeftinio.
- Oznaka kad je oglas obnovljen i kad je nestao s oglasnika.
- Bez kreveta i soba za radnike i studente, lažnih cijena i oglasa bez slike.

Pretrage i obavijesti:

- Svaki korisnik ima svoje pretrage: cijena, površina, broj soba, četvrti, samo privatni, bez suterena, poznat kat, pojeftinilo, novo u zadnjih 7 dana, na više oglasnika.
- Obavijest na mobitel čim se pojavi oglas ili pad cijene koji odgovara pretrazi. Više novih oglasa odjednom stiže kao jedna obavijest.
- Otvorena stranica s oglasima pokazuje nove oglase bez osvježavanja.
- Spremljeni oglasi s bilješkom i vlastitim redoslijedom.

Oglasnici:

- Administrator vidi stanje svakog oglasnika: kad je zadnji put uspio, što je pošlo krivo.
- Administrator dobiva upozorenje kad oglasnik prestane vraćati oglase, ne samo kad vrati grešku.
- Novi oglasnik mora se moći dodati bez mijenjanja ostatka aplikacije.

Agenti:

- Korisnik može spojiti svog AI agenta (MCP) i pretraživati oglase, pratiti nove i spremati ih.

## Što ne radi

- Nije javna stranica. Bez prijave nema oglasa.
- Ne objavljuje i ne prodaje preuzete oglase. Svaki oglas vodi na oglasnik.
- Ne sprema fotografije oglasa kod sebe.
- Ne čita Facebook grupe.
- Nema ugrađenog AI agenta. Korisnik spaja svoj.

## Plan

Do prezentacije 16.12.:

- prijava, prvi korisnik kao administrator, otvaranje računa
- Index oglasi i Plavi oglasnik
- popis oglasa s filtrima, stranica oglasa, spremljeni oglasi, stanje oglasnika
- izmišljeni podaci za demo

Do kraja semestra:

- Njuškalo
- pretrage po korisniku i obavijesti na mobitel
- novi oglasi bez osvježavanja
- spajanje agenta
- instanca u homelabu, video, seminar

## Bilješke

- [docs/research/README.md](docs/research/README.md): slične usluge, sa screenshotovima
- [docs/pravno.md](docs/pravno.md): uvjeti oglasnika, pravo baze podataka, Facebook, osobni podaci
- [docs/sources/](docs/sources/): kako se pojedini oglasnik dohvaća, iz prethodnika [alen/stanovi](https://git.spajza.org/alen/stanovi)

## Rokovi

- **Prezentacija:** srijeda 16. 12. 2026., 17:25–17:50 (25 minuta)
- **Seminar:** do kraja semestra, ne mora biti gotov do prezentacije

## Predaja

Upute: [asimec1/project-php-api](https://github.com/asimec1/project-php-api/blob/master/README.md).

- [ ] Javni repozitorij na GitHubu s cijelim projektom i backupom baze. Backup sadrži samo izmišljene oglase, nikad stvarne s oglasnika.
- [ ] Video (snimka zaslona svih ključnih stranica i funkcija) na YouTubeu, Unlisted ili Public
- [ ] `.txt` s imenom i prezimenom, predmetom, nazivom projekta i linkovima na GitHub i YouTube
- [ ] Teams, kanal grupe → Datoteke: video ili link, 5–6 screenshotova (barem jedan po stranici), linkovi na GitHub i YouTube
- [ ] Seminar (PDF/DOCX) na Teams; tko radi samostalno radi oslobođenja od nastave, seminar i `.txt` predaje i na Moodle
