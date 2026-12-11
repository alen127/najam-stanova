# Najam stanova

Self-hosted Symfony aplikacija koja oglase za najam stanova s više oglasnika skuplja na jedno mjesto, spaja duplikate i javlja nove oglase prije nego što nestanu.

**Tema seminara:** web aplikacije u PHP-u bez SPA frameworka, sa Symfony UX.

Projekt iz kolegija **Napredne tehnike projektiranja web servisa (open source, php)**, TVZ, zimski semestar 2026./27. Nositelj: doc. dr. sc. Alen Šimec. Autor: Alen Bogadi (Grupa 28).

## Problem

Tko traži stan u Zagrebu prati Njuškalo, Index oglase i Plavi oglasnik. Agencije isti stan objave svugdje, a privatni najmodavci samo na jednom oglasniku: od 483 stana objavljena od 23.9. do 31.10.2026. (Zagreb, do 600 EUR) njih 116 nije bilo na Njuškalu, od toga 74 od privatnih najmodavaca. Dobri oglasi nestanu za nekoliko sati, a obavijesti oglasnika kasne.

## Za koga

Za ljude koji traže stan, zasad u Zagrebu. Drugi grad je druga postavka, ne novi kod.

Aplikacija je self-hosted. Prvi korisnik koji se registrira postaje administrator i registracija se zatvara. Administrator zatim otvara račune drugima. Svaki korisnik ima svoje pretrage, spremljene oglase, obavijesti i MCP token.

Instanca dohvaća oglase jednom za sve korisnike, a svaki korisnik filtrira svoj pogled. Više korisnika zato ne znači više zahtjeva prema oglasnicima.

## Što radi

Oglasi:

- Dohvaća nove oglase za opseg instance (grad, četvrti, najviša cijena), koji postavlja administrator.
- Spaja isti stan s više oglasnika u jedan, s poveznicama na sve izvore. Pravilo je od prethodnika: ista cijena i zaokružena površina, sobe se ne razlikuju, a četvrt ili naslov to potvrđuju. Dva oglasa s istog oglasnika su dva stana.
- Razlikuje privatne najmodavce i agencije.
- Pamti povijest cijene i obnove. Obnovljen oglas zadrži ID, a datum mu se pomakne.
- Označava oglase koji su nestali s izvora.
- Izbacuje krevete i sobe za radnike i studente, lažne cijene (0 ili 1 EUR) i oglase bez slike.

Pretrage i obavijesti:

- Korisnik ima jednu ili više pretraga: cijena, površina, broj soba, četvrti, samo privatni, bez suterena, poznat kat, pojeftinilo, novo u 7 dana, na više izvora.
- Novi oglas ili pad cijene koji odgovara pretrazi šalje obavijest preko [ntfy](https://ntfy.sh). Više od pet novih odjednom stiže kao jedna poruka.
- Otvorena stranica s oglasima dobiva nove oglase uživo, bez osvježavanja.
- Spremljeni oglasi imaju bilješku i ručni redoslijed.

Izvori:

- Stranica izvora pokazuje zadnji uspješan dohvat, zadnju grešku, HTTP statuse i backoff.
- Kad izvor utihne, administrator dobiva upozorenje: tri uspješna dohvata zaredom bez ijednog oglasa znače da se format promijenio.
- Svaki dohvat se zapisuje. Sirove stranice i izvorni objekt oglasa čuvaju se kad se promijene, da se parser može popraviti i testirati na stvarnim odgovorima.

Agent:

- MCP server s alatima `search_listings`, `get_listing`, `new_since`, `price_history` i `save_listing`. Korisnik spaja svoj agent osobnim tokenom. Ugrađenog agenta nema.

## Što ne radi

- Nije javna stranica. Bez prijave nema oglasa.
- Ne objavljuje i ne prodaje preuzete oglase. Svaki oglas vodi na izvor.
- Ne sprema fotografije. Prikazuje ih s izvora.
- Ne dohvaća stranice pojedinih Njuškalo oglasa, jer svaki dodatni zahtjev približava blokadu.
- Ne čita Facebook grupe. Razlozi su u [docs/pravno.md](docs/pravno.md).

## Izvori

| Izvor | Dohvat | Ritam | Bilješke |
|---|---|---|---|
| Njuškalo | HTML pretrage, podaci u `window.__INITIAL_STATE__`. Radware blokira IP nakon 2 do 3 zahtjeva u minuti. Slijedi istraživanje API-ja mobilne aplikacije. | jedna stranica na sat, ± 10 min | [njuskalo.md](docs/sources/njuskalo.md) |
| Index oglasi | React Router `.data` uz stranicu pretrage, turbo-stream format. Stari `/oglasi/api/aditem` od 9.12.2026. vraća 404. | 15 min | [index.md](docs/sources/index.md) |
| Plavi oglasnik | Next.js HTML, oglasi u RSC flight podacima, 100 po stranici | 15 min | [oglasnik.md](docs/sources/oglasnik.md) |

Bilješke o izvorima preuzete su iz prethodnika [alen/stanovi](https://git.spajza.org/alen/stanovi) (Bun, TypeScript) i dopunjene 11.12.2026.

### Dodavanje izvora

Svaki oglasnik je jedna klasa iza zajedničkog sučelja:

```php
interface Source
{
    public function key(): SourceKey;                  // njuskalo, index, oglasnik
    public function policy(): FetchPolicy;             // interval, pomak, najviše stranica, pauza između stranica
    public function fetch(Scope $scope): FetchResult;  // oglasi, sirove stranice, greška
}

interface ListingDetails                               // samo izvori koji smiju dohvatiti detalj oglasa
{
    public function detail(string $externalId): DetailResult;
}
```

- `Scope` je opseg instance. Izvor ga prevodi u svoje filtre i svoje ID-jeve lokacija.
- `FetchResult` nosi oglase u zajedničkom obliku (`SourceListing`), sirove stranice i grešku. Blokada, na primjer `302` na `validate.perfdrive.com`, je greška, ne prazan rezultat.
- Izvori su Symfony servisi s tagom `app.source`. Novi oglasnik je jedna klasa, njezina tablica lokacija i testovi parsera na spremljenim stranicama. Raspored dohvata, backoff, spajanje duplikata, obavijesti i MCP ne znaju koji izvori postoje.

## Podatkovni model

| Entitet | Polja |
|---|---|
| `User` | email, lozinka, uloga (`ADMIN`, `USER`), ntfy tema, MCP token |
| `Search` | korisnik, filtri, obavijesti da ili ne |
| `Listing` | izvor, vanjski ID, URL, naslov, cijena, površina, sobe, kat, četvrt, privatni, slika, objavljen, prvi put viđen, zadnji put viđen, nestao |
| `PricePoint` | oglas, cijena, vrijeme |
| `Snapshot` | oglas, dohvat, hash, izvorni JSON |
| `Fetch` | izvor, početak, kraj, HTTP statusi, broj oglasa, greška |
| `SourceStatus` | izvor, zadnji dohvat, zadnji uspjeh, zadnja greška, backoff, broj praznih dohvata zaredom |
| `Favorite` | korisnik, oglas, bilješka, redoslijed |

Isti stan s više izvora računa se iz oglasa pri čitanju i ne sprema se, kao u prethodniku.

## Stranice

| Put | Sadržaj |
|---|---|
| `/` | oglasi: filtri, rezultati, novi oglasi uživo |
| `/oglas/{id}` | stan sa svim izvorima, povijest cijene, opis, fotografije |
| `/spremljeni` | spremljeni oglasi, bilješke, redoslijed povlačenjem |
| `/pretrage` | moje pretrage i obavijesti |
| `/postavke` | ntfy tema, MCP token, lozinka |
| `/izvori` | stanje izvora (administrator) |
| `/korisnici` | računi (administrator) |
| `/prijava`, `/registracija` | registracija postoji samo dok nema nijednog korisnika |

## Što seminar pokazuje

| Koncept | Gdje u aplikaciji |
|---|---|
| Cijela stranica renderirana na serveru (Twig) | svaka stranica |
| Turbo Drive: navigacija bez punog učitavanja | cijela aplikacija |
| Turbo Frames: zamjena dijela stranice | rezultati pretrage, kartica oglasa |
| Turbo Streams preko Mercurea: server gura HTML | novi oglasi uživo na `/` |
| Live Components: stanje komponente na serveru | obrazac filtara |
| Stimulus: malo JavaScripta uz HTML | redoslijed spremljenih povlačenjem |
| Forms, CSRF, Security | prijava, prvi administrator, računi, pretrage |
| Scheduler i Messenger | dohvat izvora u pozadini |
| MCP kao drugo sučelje | isti servisi kao HTML, za agente |

## Tehnologija

- PHP 8.4 i Symfony 8.2 (Symfony 8.2 traži PHP 8.4.1 ili noviji).
- Doctrine ORM i SQLite: jedna datoteka, jednostavan backup.
- Symfony UX: Turbo, Live Components i Stimulus preko AssetMappera, bez Node builda.
- Mercure za oglase uživo.
- Symfony Scheduler i Messenger za dohvat.
- [symfony/mcp-bundle](https://symfony.com/doc/current/ai/bundles/mcp-bundle.html), zasad `v1.0.0-BETA1`.
- ntfy za obavijesti.
- Jedan Docker image. Instanca u homelabu gradi se na Forgejo pushu, kao `alen/stanovi`.

## Podaci u repozitoriju

Predaja traži javni repozitorij s backupom baze. Backup sadrži izmišljene oglase iz fixtura, nikad stvarne oglase s oglasnika: uvjeti Njuškala zabranjuju kopiranje, a oglasi sadrže imena i telefone najmodavaca.

## Plan

Do prezentacije 16.12.:

- prijava, prvi korisnik kao administrator, otvaranje računa
- Index oglasi i Plavi oglasnik iza sučelja `Source`
- oglasi s filtrima, stranica oglasa, spremljeni, stanje izvora
- fixture podaci za demo

Do kraja semestra:

- Njuškalo: web, zatim API mobilne aplikacije
- pretrage po korisniku i ntfy obavijesti
- oglasi uživo preko Mercurea
- MCP server
- deploy u homelab, video, seminar

## Rokovi

- **Prezentacija:** srijeda 16. 12. 2026., 17:25–17:50 (25 minuta)
- **Seminar:** do kraja semestra, ne mora biti gotov do prezentacije

## Predaja

Upute: [asimec1/project-php-api](https://github.com/asimec1/project-php-api/blob/master/README.md).

- [ ] Javni repozitorij na GitHubu s cijelim projektom i backupom baze
- [ ] Video (snimka zaslona svih ključnih stranica i funkcija) na YouTubeu, Unlisted ili Public
- [ ] `.txt` s imenom i prezimenom, predmetom, nazivom projekta i linkovima na GitHub i YouTube
- [ ] Teams, kanal grupe → Datoteke: video ili link, 5–6 screenshotova (barem jedan po stranici), linkovi na GitHub i YouTube
- [ ] Seminar (PDF/DOCX) na Teams; tko radi samostalno radi oslobođenja od nastave, seminar i `.txt` predaje i na Moodle
