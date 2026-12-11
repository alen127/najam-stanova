# Najam stanova

Symfony aplikacija koja oglase za najam stanova iz više oglasnika skuplja na jedno mjesto i olakšava njihovo praćenje, pretragu i usporedbu.

**Tema seminara:** web aplikacije u PHP-u bez SPA frameworka, sa Symfony UX.

Projekt iz kolegija **Napredne tehnike projektiranja web servisa (open source, php)**, TVZ, zimski semestar 2026./27. Nositelj: doc. dr. sc. Alen Šimec. Autor: Alen Bogadi (Grupa 28).

## Problem

Tko traži stan u Zagrebu prati Njuškalo, Index oglase i Plavi oglasnik. Agencije isti stan objave svugdje, a privatni najmodavci samo na jednom oglasniku: od 483 stana u listopadu 2026. njih 116 nije bilo na Njuškalu, od toga 74 od privatnih najmodavaca. Dobri oglasi nestanu za nekoliko sati, a obavijesti oglasnika kasne.

## Za koga

Za mene i prijatelje koji traže stan, zasad u Zagrebu. Aplikacija je self-hosted: jedna instanca služi vlasniku i onima koje pozove, a svatko može podići svoju. Drugi grad je drugi filtar, ne novi kod.

## Što radi

- Skuplja nove oglase s Njuškala, Index oglasa i Plavog oglasnika za zadane filtre.
- Spaja isti stan s više oglasnika u jedan oglas s poveznicama na sve izvore.
- Označava privatne najmodavce i agencije.
- Pamti povijest cijene i javlja pad cijene.
- Javlja nove oglase na mobitel.
- Upozorava kad izvor utihne, ne samo kad vrati grešku: nakon tri uspješna dohvata zaredom bez ijednog oglasa, kao prethodnik.
- Sprema oglase s bilješkom.
- Ima MCP server, pa korisnikov agent pretražuje oglase sam. Ugrađenog agenta nema.

## Što ne radi

- Nije javna stranica. Oglasi se vide samo uz prijavu, a račune otvara vlasnik instance.
- Ne objavljuje i ne prodaje preuzete oglase. Svaki oglas vodi na izvor.
- Ne čita Facebook grupe. Meta je ukinula Groups API 22. 4. 2024., a uvjeti korištenja zabranjuju automatsko prikupljanje i uz prijavu.

## Izvori

| Izvor | Dohvat | Ritam |
|---|---|---|
| Njuškalo | HTML stranice pretrage. Blokira IP nakon 2 do 3 zahtjeva u minuti. API mobilne aplikacije tek treba istražiti. | jedna stranica na sat, ± 10 min |
| Index oglasi | React Router `.data` uz stranicu pretrage, turbo-stream format. Stari `/oglasi/api/aditem` vraća 404 od 9. 12. 2026. | 15 min |
| Plavi oglasnik | Next.js HTML, oglasi u RSC flight podacima | 15 min |

Prethodnik je [alen/stanovi](https://git.spajza.org/alen/stanovi) (Bun, TypeScript). Njegove bilješke o izvorima (`docs/njuskalo.md`, `docs/index.md`, `docs/oglasnik.md`) vrijede i ovdje.

## Sučelja

- **HTML za ljude.** Sve se renderira na serveru: Symfony, Twig i Symfony UX (Turbo, Live Components, Stimulus). Nema SPA frameworka.
- **MCP za agente.** [symfony/mcp-bundle](https://symfony.com/doc/current/ai/bundles/mcp-bundle.html) nad istim servisima kao HTML. Bundle je još beta.

## Podaci u repozitoriju

Predaja traži javni repozitorij s backupom baze. Backup sadrži izmišljene oglase iz fixtura, nikad stvarne oglase s oglasnika: uvjeti Njuškala zabranjuju kopiranje, a oglasi sadrže imena i telefone najmodavaca.

## Rokovi

- **Prezentacija:** srijeda 16. 12. 2026., 17:25–17:50 (25 minuta)
- **Seminar:** do kraja semestra, ne mora biti gotov do prezentacije

## Predaja

Upute: [asimec1/project-php-api](https://github.com/asimec1/project-php-api/blob/master/README.md).

- [ ] Javni repozitorij na GitHubu s cijelim projektom
- [ ] Video (snimka zaslona svih ključnih stranica i funkcija) na YouTubeu, Unlisted ili Public
- [ ] `.txt` s imenom i prezimenom, predmetom, nazivom projekta i linkovima na GitHub i YouTube
- [ ] Teams, kanal grupe → Datoteke: video ili link, 5–6 screenshotova (barem jedan po stranici), linkovi na GitHub i YouTube
- [ ] Seminar (PDF/DOCX) na Teams; tko radi samostalno radi oslobođenja od nastave, seminar i `.txt` predaje i na Moodle
