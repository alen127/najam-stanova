# Slične usluge

Snimljeno 11. 12. 2026. Tri vrste aplikacija:

- **Agregator s obavijestima** (Rentbird, Stekkies, RentHunter, najam.hr, flathunter): skuplja oglase s više oglasnika i javlja nove.
- **Tracker potrage** (Huntr za poslove, NestTrack, CazaHQ): korisnik sprema oglase koje sam nađe, bilježi i uspoređuje.
- **Oglasnik** (Njuškalo): izvor oglasa, s vlastitim spremljenim pretragama i obavijestima.

## Hrvatska

**Stanovi Zagreb** (`alen/stanovi`, stanovi.spajza.org): naš postojeći agregator. Njuškalo i Index trenutno javljaju grešku.

![Stanovi Zagreb](screenshots/01-stanovi-spajza.png)

**najam.hr**: jedna pretraga za 8 oglasnika, ali bez scrapanja: složi filtrirane linkove na oglasnike i prikaže oglase koje agencije pošalju XML feedom.

![najam.hr](screenshots/02-najam-hr.png)
![najam.hr, Zagreb](screenshots/03-najam-hr-zagreb.png)
![najam.hr, linkovi na oglasnike](screenshots/03b-najam-hr-zagreb-linkout.png)

**Njuškalo**: automatiziranom pristupu (ovdje s homelab servera) pokaže CAPTCHA.

![Njuškalo CAPTCHA](screenshots/04-njuskalo-captcha.png)

## Nizozemska: plaćeni agregatori s obavijestima (oko 29 €/mj)

**Rentbird** (1.400+ stranica)

![Rentbird](screenshots/05-rentbird.png)

**Stekkies** (1.000+ stranica, obavijest u 30 s)

![Stekkies](screenshots/06-stekkies.png)

**RentHunter** (1.100+ stranica, prijava jednim klikom, prijevod na engleski)

![RentHunter](screenshots/07-renthunter.png)

## Trackeri potrage

**Huntr**: Kanban za traženje posla (wishlist, applied, interview), oglasi se spremaju ekstenzijom.

![Huntr](screenshots/08-huntr.png)

**NestTrack**: screenshot oglasa, AI izvuče podatke, usporedba i status.

![NestTrack](screenshots/09-nesttrack.png)

**CazaHQ**: bilješke i fotke s razgledavanja, usporedba kuća jedne uz drugu.

![CazaHQ](screenshots/10-cazahq.png)

## Njuškalo scraper na Apifyju

Link, autor i kopija README-a: [apify-njuskalo-scraper.md](apify-njuskalo-scraper.md).

## Open source, self-hosted

**flathunter** (1,1k zvjezdica, AGPL): bot za ImmoScout24, WG-Gesucht, Idealista i druge, obavijesti na Telegram.

![flathunter](screenshots/11-flathunter.png)

**notify-me**: Njuškalo i Index oglasi, Telegram obavijesti, React sučelje.

![notify-me](screenshots/12-notify-me.png)
