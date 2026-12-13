# Slične usluge

Snimljeno 11. 12. 2026. Tri vrste aplikacija:

- **Agregator s obavijestima** (Rentbird, Stekkies, RentHunter, najam.hr, flathunter): skuplja oglase s više oglasnika i javlja nove.
- **Tracker potrage** (Huntr za poslove, NestTrack, CazaHQ): korisnik sprema oglase koje sam nađe, bilježi i uspoređuje.
- **Oglasnik** (Njuškalo): izvor oglasa, s vlastitim spremljenim pretragama i obavijestima.

## Hrvatska

**najam.hr**: jedna pretraga za 8 oglasnika, ali bez scrapanja: složi filtrirane linkove na oglasnike i prikaže oglase koje agencije pošalju XML feedom.

![najam.hr](screenshots/02-najam-hr.png)
![najam.hr, Zagreb](screenshots/03-najam-hr-zagreb.png)
![najam.hr, linkovi na oglasnike](screenshots/03b-najam-hr-zagreb-linkout.png)

**Njuškalo**: automatiziranom pristupu (ovdje s homelab servera) pokaže CAPTCHA.

![Njuškalo CAPTCHA](screenshots/04-njuskalo-captcha.png)

## Nizozemska: plaćeni agregatori s obavijestima (oko 29 €/mj)

**Rentbird** (1.400+ stranica)

**Stekkies** (1.000+ stranica, obavijest u 30 s)

**RentHunter** (1.100+ stranica, prijava jednim klikom, prijevod na engleski)

## Trackeri potrage

**Huntr**: Kanban za traženje posla (wishlist, applied, interview), oglasi se spremaju ekstenzijom.

**NestTrack**: screenshot oglasa, AI izvuče podatke, usporedba i status.

**CazaHQ**: bilješke i fotke s razgledavanja, usporedba kuća jedne uz drugu.

## Njuškalo scraper na Apifyju

Link, autor i kopija README-a: [apify-njuskalo-scraper.md](apify-njuskalo-scraper.md).

## Open source, self-hosted

**flathunter** (1,1k zvjezdica, AGPL): bot za ImmoScout24, WG-Gesucht, Idealista i druge, obavijesti na Telegram.

**notify-me**: Njuškalo i Index oglasi, Telegram obavijesti, React sučelje.
