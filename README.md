# Najam stanova

Symfony aplikacija koja oglase za najam stanova iz više oglasnika skuplja na jedno mjesto i olakšava njihovo praćenje, pretragu i usporedbu.

**Tema seminara:** web aplikacije u PHP-u bez SPA frameworka, sa Symfony UX.

Projekt iz kolegija **Napredne tehnike projektiranja web servisa (open source, php)**, TVZ, zimski semestar 2026./27. Nositelj: doc. dr. sc. Alen Šimec. Autor: Alen Bogadi (Grupa 28).

## Problem

Traženje stana preko više oglasnika je naporno. Njuškalo ima obavijesti, ali su ograničene (otprilike svakih šest sati), pa dobri oglasi promaknu.

## Za koga

Za bilo koga tko traži stan. Aplikacija od početka računa s više gradova.

## Što mora imati

- Oglase s Njuškala, Index oglasa i Plavog oglasnika.
- Novi oglasnik mora se moći lako dodati.
- Vlastiti sustav za dohvat oglasa, bez ovisnosti o ijednom cloud servisu.
- Oglase privatnih najmodavaca, ne samo agencija.
- Self-hosting: svatko može podići svoju instancu.
- Dobar REST API.

## Bonus

- MCP. Možda REST API bude dovoljan.

## Što ne radi

- Ne prodaje se. Služi meni i prijateljima.
- Ne čita Facebook grupe.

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

## Development

The laptop runs Symfony's dev environment, with the profiler (`/_profiler`) and the toolbar. Production runs
`APP_ENV=prod` on Kubernetes ([docs/architecture.md](docs/architecture.md), "Production"). The database file is
named after the environment, so `dev.db`, `prod.db` and `test.db` never mix.

Start the app in one of two ways. Both use `var/data/` of the checkout: the database, the response archive and the
log of warnings and errors (`var/data/log/`).

- `symfony serve`: PHP 8.6 comes from `.php-version`, and `mise install` installs it (`mise.toml`).
- `docker compose up --watch`: the `dev` stage of the `Dockerfile`, on http://localhost:8000. A worktree gets a free
  port (`docker compose port app 80`). `--watch` copies each edit into the container. `var/data/` must exist first.

Refresh the data with `bin/pull-prod-data`. Through `kubectl`, it copies production's database (`VACUUM INTO`, with
the database opened read-only) and the response archive, and replaces `var/data/dev.db` and `var/data/responses/`
only when the copy is complete. A branch with new migrations then runs `bin/console doctrine:migrations:migrate`.
Without access to the cluster, start from an empty database: `mkdir -p var/data`, then
`bin/console doctrine:migrations:migrate` and `bin/console app:locations:seed`.

The copy holds personal data: the names and phone numbers of sellers, in the descriptions and in the archived
responses. It stays in `var/data/`, which git and `.dockerignore` exclude. Do not commit it, attach it to an issue
or copy it to another machine.

Never:

- Run a worker in dev. Production's worker is the only one that fetches on its own. A second one from the same home
  IP doubles the requests to sites that block (Njuškalo blocks at 2 to 3 requests a minute) and writes half of the
  runs into another database. In dev, `messenger:consume scheduler_default` stops with "The receiver
  "scheduler_default" does not exist", and `compose.yaml` has no worker.
- Fetch more than a test needs. `bin/console app:fetch <site> <city> --pages 1` sends real requests from the home IP.
  What it writes goes into `dev.db`, and the next `bin/pull-prod-data` replaces it.
- Write to production. Nothing copies a database or an archive to the pod.
