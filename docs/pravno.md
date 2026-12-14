# Pravni okvir

Bilješke za odluke u README-u, ne pravni savjet.

## Oglasnici

- Njuškalo, [Uvjeti korištenja](https://www.njuskalo.hr/info/m-uvjeti-koristenja) §17: "Nije dopušteno kopiranje i uporaba bilo kojeg dijela stranice Njuškala, uključivši podatke koje daju korisnici, bez prethodnog pismenog dopuštenja Njuškala."
- Njuškalo je već ugasio javni alat nad svojim podacima. [WM forum, 6.1.2015.](https://wmforum.geek.hr/t/odlicna-aplikacija-njuskalo-ju-zabranio-ima-li-pravo/18778): na Njuškalov zahtjev hosting je ugasio stranicu, a Njuškalo je blokirao IP servera. Autor ju je dalje koristio samo za sebe.

## Pravo baze podataka (Direktiva 96/9/EZ)

- [Innoweb v Wegener, C-202/12](https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX:62012CJ0202): specijalizirana meta-tražilica oglasa za aute (Gaspedaal) povrijedila je pravo baze AutoTracka. Javni agregator oglasa za stanove ima isti oblik.
- [CV-Online Latvia v Melons, C-762/19](https://ipcuria.eu/case?reference=C-762%2F19): povreda postoji kad preuzimanje šteti ulaganju vlasnika baze.
- [Ryanair v PR Aviation, C-30/14](https://ipcuria.eu/case?reference=C-30%2F14): kad pravo baze ne vrijedi, uvjeti korištenja i dalje mogu obvezivati.
- Iznimka za privatnu upotrebu (čl. 9.a) vrijedi samo za neelektroničke baze. Osobna instanca zato nije formalno izuzeta. Mali opseg i nikakvo javno objavljivanje čine je niskorizičnom u praksi.

## Facebook

- Meta je s Graph API v19.0 ukinula Groups API za sve verzije 22.4.2024. ([changelog](https://developers.facebook.com/docs/graph-api/changelog/version19.0/)).
- [Automated Data Collection](https://developers.facebook.com/documentation/development/terms-and-policies/automated-data-collection/): "Platform APIs are the only allowable means to access data programmatically" i "regardless of whether such automated access or collection is undertaken while logged-in".
- Meta v. Bright Data (2024) dopušta samo dohvat javnih podataka bez prijave. Zatvorene grupe traže prijavu.

## Osobni podaci

Oglasi sadrže imena i telefone najmodavaca (GDPR). Zato: nema javnog prikaza, nema prodaje podataka, a javni repozitorij nosi samo izmišljene podatke.

The database keeps the description of each listing as the seller wrote it, with the names and phone numbers in it,
for as long as the listing row exists. Alen decided to keep the text whole instead of removing the personal data
from it. The page of a listing shows the description to the users of the instance. The instance serves its owner
and friends and is not reachable from the public internet. A public instance would need the descriptions stripped
or dropped. No copy of the database is given to others. The structured personal fields of a detail (phone lists,
seller names, user ids, street and house number) get no column, because nothing needs them.
