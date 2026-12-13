# Kako oglasnici prikazuju oglase

Snimke zaslona najnovijih oglasa za najam stanova u Zagrebu na tri oglasnika: lista, filteri, karta i detalj
jednog oglasa, na širini 1440 px i 390 px (mobitel). Ovdje je samo ono što stranice prikazuju, a sirovi podaci
to ne pokazuju jasno. Polja odgovora opisuju [../sources/](../sources/), a model [../model.md](../model.md).

Odabrani oglasi postoje i u `prototype/out/`, pa se slika može usporediti sa zapisom:

| Oglasnik | Oglas | Zapis |
|---|---|---|
| Oglasnik | 4401265, "Jednosobni stan - Malešnica", jedini privatni oglas na prvoj stranici | `prototype/out/oglasnik.json` |
| Index | 7054500, garsonijera u Miroševcu, privatna, promovirana, cijena snižena | `prototype/out/index.json` |
| Njuškalo | 50558039, garsonijera u Mašićevoj, privatna, istaknuta | `prototype/out/njuskalo.json` |

Snimke sadrže stvarna imena, korisnička imena, brojeve telefona na fotografijama, fotografije i opise oglasa ([../prije-objave.md](../prije-objave.md)).

## Oglasnik

**Kartica ima pet podataka:** fotografiju, naslov, "površina • sobe", "Grad Zagreb, naselje" i cijenu. Nema
datuma, oznake privatno ili agencija, oznake promocije ni sniženja. Agencija se vidi samo po vodenom žigu na
fotografiji (OPERETA, REGENT). `user.type` i `sort_date` postoje u zapisu, ali ih stranica ne
prikazuje.

![Oglasnik, lista](screenshots/providers/oglasnik-list-1440.png)

**Naslov i polje "sobe" se razilaze.** Agencija Opereta piše sobe u naslovu ("5s, 162m2", "4,5s", "2,5s"), a
parametar zaokružuje naniže: kartica za "5s" kaže "4-sobni", za "2,5s" kaže "2-sobni". U 100 zapisa iz
`oglasnik.json` to vrijedi za 10 Opeterinih oglasa s "5s" ili polovinom sobe. Drugi oglasi imaju "5-sobni i više".

**Isti stan u više oglasa.** "NOVOGRADNJA VUKOMEREC- STAN ZA NAJAM" stoji četiri puta zaredom, s različitim
površinama, cijenama i fotografijama. "NAJAM – STAN, 38 m² – KNEŽIJA, STOLAČKA ULICA" stoji dvaput s istom
cijenom.

**Kartica bez kvarta.** Neki oglasi imaju samo "Grad Zagreb" ("Iznajmljuje se trosoban stan sa
parkingom-Lovinčićeva!"), iako naslov imenuje ulicu.

**Filteri** su modalni popis: Fotografije, Vrsta stana, Površina, Broj soba, Cijena najma, Županija,
Grad/Općina, Naselje, Grijanje. Nema filtra po vrsti prodavača, katu ni datumu. Broj soba ima polovine (1,5,
2,5, 3,5) i "5-sobni i više". Poredak: Zadano, S višom cijenom, S nižom cijenom, Najnoviji, Najstariji. Kad
lokacija dođe iz URL-a, gumb kaže "Filtriraj 1", a Županija u panelu "Sve".

![Oglasnik, filteri](screenshots/providers/oglasnik-filters-1440.png)
![Oglasnik, broj soba](screenshots/providers/oglasnik-filters-rooms-1440.png)

**Karte nema.** Zapis ima samo središta razina iz `location[]`.

**Detalj i mobitel nisu snimljeni.** Headless Chrome dobije Cloudflareov "Sorry, you have been blocked". S
običnim Chrome User-Agentom lista se otvorila, a prvi detalj nakon nje pokazao je Cloudflare Turnstile ("Verify
you are human"). Tu je snimanje Oglasnika stalo. [../sources/oglasnik.md](../sources/oglasnik.md) kaže "Zaštite
od botova nema": to vrijedi za dohvat prototipa (curl s Firefox User-Agentom), ne za preglednik.

![Oglasnik, blokada headless preglednika](screenshots/providers/oglasnik-cloudflare-headless-1440.png)
![Oglasnik, Turnstile na detalju](screenshots/providers/oglasnik-detail-challenge-1440.png)

## Index Oglasi

**Cijena ima jedinicu.** Kartica kaže "700 €/mjesec" ili "80 €/dan" (Palmotićeva, prvi oglas liste). U zapisu
je to `rentPriceType`. Svih 72 oglasa u `index.json` ima vrijednost 1 (mjesec). `priceEur` u model.md nema
jedinicu, pa bi 80 €/dan bio najjeftiniji stan u tablici.

![Index, lista (prva stranica, sve promovirano)](screenshots/providers/index-list-1440.png)

**Sniženje se vidi na kartici:** crvena oznaka "-10%" na fotografiji i stara cijena precrtana uz novu. Filter
"Oglasi sa sniženom cijenom" postoji i na lijevoj traci. To su `previousPrice` i `priceReductionPercentage`.

**Datum na kartici ne znači uvijek isto.** Kartica pokazuje jedan datum uz kvart ("21.10.2025. | Miroševec").
Kod promoviranih oglasa to je izvorna objava: oglas 7054500 ima "21.10.2025.", a obnovljen je 11.12.2026. Kod
ostalih je to obnova ("13.12.2026." na drugoj stranici). Detalj pokazuje oba: "Objavljen: 21.10.25. 16:10 •
Obnovljen: 11.12.26. 15:33 • Kod: 7054500".

**Prodavač.** Poslovni prodavač ima sivu oznaku "Poslovni prodavač" u dnu kartice, privatni nema nikakvu.
Detalj kaže "Fizička osoba", "Registriran od", ocjene i "Verificiran broj telefona".

![Index, druga stranica: kraj promoviranih, poslovni prodavači](screenshots/providers/index-list-page2-1440.png)

**Promocija.** Oznaka "Promovirano" stoji na fotografiji. Prva stranica (24 oglasa) je sva promovirana, druga
počinje s još četiri. Između kartica su prazna mjesta za reklame ("OGLAS") i blok agencije ("Regent ... Svi
oglasi oglašivača").

**Druge oznake na kartici:** "GOD 1987" (godina izgradnje) u retku s površinom i sobama, "Video", srce
"Spremi oglas" i "Pogledano" na oglasu koji je posjetitelj već otvorio (stanje u pregledniku, ne u podacima).

![Index, lista na mobitelu](screenshots/providers/index-list-390.png)

**Garsonijera i broj soba.** Kartica kaže "GARSONIJERA" (`numberOfRooms` 0), a detalj istog oglasa "Broj soba
1".

**Naslov i polja se razilaze.** "Stan najam, Zagreb (Mlinovi), namješten, 82,20m2" ima na kartici "69,66 M2".
"luksuzan peterosoban stan 260 m²" ima "4-SOBNI".

**Detalj** ističe cijenu sa starom precrtanom, oznaku "-10%" na galeriji (1/7), pločice Broj soba i Stambena
površina, pa skupine Osnovne informacije (Kat: Prizemlje, Namještenost, Godina zadnje renovacije), Dodatni
podaci, Više informacija, Cijena i način plaćanja (Iznos pologa 500 €) i Opis. Opis i dalje kaže "Cijena: 500€",
iako je cijena 450 €. Karta pokazuje crveni krug, jer lokacija nije točna (`isPreciseLocation` false). Uz
"Spremi" postoji i "Sakrij".

![Index, detalj](screenshots/providers/index-detail-1440.png)
![Index, detalj na mobitelu](screenshots/providers/index-detail-390.png)

**Filteri.** Lijeva traka: Lokacija, površina, cijena, broj soba od-do, Prodavač (Poslovna osoba, Privatna
osoba), "Oglasi sa sniženom cijenom", "Bez agencijske provizije", "Kućni ljubimci dobrodošli". "Više opcija
filtriranja" otvara dijalog s katom, brojem etaža i kupaonica, godinom izgradnje i renovacije, stanjem,
novogradnjom, "Smještaj pogodan za radnike", liftom, grijanjem, parkingom. Na mobitelu je to donji panel.
Naslov liste kaže "Najam stanova Grad Zagreb - 2.909 oglasa".

![Index, svi filteri](screenshots/providers/index-filters-1440.png)
![Index, filteri na mobitelu](screenshots/providers/index-filters-390.png)

**Karta** je ista stranica s `&view=map` (podloga OpenFreeMap). Prekidač "Prikaži oglase s približnom
lokacijom" je uključen. Na razini grada su točke bez broja. Na razini ulice su oznake "900 €" i "2 oglasa". Na
mobitelu je plutajući gumb "Mapa", a natrag vodi "Lista".

![Index, karta](screenshots/providers/index-map-1440.png)
![Index, karta na razini ulice](screenshots/providers/index-map-popup-1440.png)
![Index, karta na mobitelu](screenshots/providers/index-map-390.png)

## Njuškalo

Šest učitavanja s razmakom od nekoliko sekundi prošlo je bez captche (`04-njuskalo-captcha.png` je s
homelab servera).

**Vrh liste nije po datumu.** Redom: poveznice na kvartove s brojem oglasa ("Donji Grad 553"), "3954 oglasa",
napomena "Pozicioniranje na listi može biti određeno različitim parametrima", reklama za kartu, blok jedne
agencije ("Regent, 811 oglasa", tri oglasa), pa kartice "Istaknuto" na žutoj pozadini sa starijim datumima
(13.12., 11.12., 07.12., 03.12., 28.10.). Oglasi u bloku agencije i istaknuti oglasi mijenjaju se sa svakim
učitavanjem (na mobitelu su istaknuti bili ROST-ovi, na desktopu Regentov i privatni). Oznaka "Istaknuto" stoji i na oglasima u običnom dijelu liste koji su po
datumu (50558039, `isPromoted` true u `regularListings`).

![Njuškalo, lista](screenshots/providers/njuskalo-list-1440.png)

**Kartica:** datum zadnje obnove i "naselje - kvart" ("13.12.2026. • Remete - Maksimir"), naslov, prodavač,
ikone, pločice i cijena. Prodavač je logo i ime tvrtke ("RE/MAX Centar nekretnina") ili korisničko ime sa
slovom u krugu ("A Anja969"). Riječi "privatni" ili "agencija" nema. Ikone znače "pozicioniran na karti",
"priložen je tlocrt" i "video prikaz". Pločice su površina, godina izgradnje, Lift, namještenost i
Novogradnja. Neke agencije (MARILUSA) imaju i "Soba: 3-3.5", "Soba: 4+", kat ("Prizemlje", "2") i
"jednoetažni", pa lista ponekad ipak ima sobe, kao raspon.

**Cijena je samo "1.250 €":** bez jedinice, bez €/m² i bez stare cijene.

**Desna traka** ima plaćene "Super Vau oglase" i "Posljednje oglase" iz drugih kategorija (PlayStation,
iPad, automobili).

![Njuškalo, lista na mobitelu](screenshots/providers/njuskalo-list-390.png)

**Detalj** ističe Cijenu, Šifru oglasa i pločice Stambena površina i Broj soba ("Garsonijera"). Osnovne
informacije imaju lokaciju u tri razine ("Grad Zagreb, Maksimir, Lašćina"), Kat (Suteren) i Ukupni broj katova
(4), netto površinu, godinu izgradnje i renovacije, "Dostupno od", "Dostupnost kroz godinu" i energetski razred.
Troškovi imaju agencijsku proviziju ("Najmoprimac ne plaća agencijsku proviziju"), prosječne režije (70 EUR) i
polog. Karta ima krug i napomenu "Prikazana je približna lokacija". Prodavač: "Korisnik je verificirao broj
telefona" i "Korisnik nije trgovac te na njega nisu primjenjive EU odredbe o zaštiti potrošača". To je jedino
mjesto gdje stranica riječima kaže da je prodavač privatan. Dno: "Oglas objavljen 13.12.2026. u 21:38", "Do
isteka još 176 dana i 17 sati", "Oglas prikazan 2698 puta", "Ovaj oglas je istaknut". "Objavljen" je ovdje zadnja
obnova: API za isti oglas daje `firstCreatedAt` 8. 5. 2026.

![Njuškalo, detalj](screenshots/providers/njuskalo-detail-1440.png)
![Njuškalo, detalj na mobitelu](screenshots/providers/njuskalo-detail-390.png)

**Filteri** su dugačka lijeva traka (na mobitelu gumb "FILTERI"): Županija, Grad/Općina i Naselje, Tip stana,
Broj etaža, Broj soba od-do (Garsonijera do 5+), Cijena, "Prikaži i luksuzne stanove" (isključeno), grijanje,
klima, površina, energetski razred, parking, ljubimci, "Samo oglasi sa slikom", "Odmah dostupno",
namještenost, Kat od-do (Suteren, Prizemlje, Visoko prizemlje, 1. do 25+, Potkrovlje, Visoko potkrovlje,
Penthouse), ukupno katova, godina izgradnje i renovacije, virtualna šetnja. Filtra po vrsti prodavača nema.

![Njuškalo, filteri](screenshots/providers/njuskalo-filters-1440.png)
![Njuškalo, filteri na mobitelu](screenshots/providers/njuskalo-filters-390.png)

**Karta** je zasebna stranica (`/map-view/iznajmljivanje-stanova/zagreb`, podloga Mireo i OpenStreetMap). Na
njoj su samo oglasi s točnom lokacijom. Padajući popis "2772 oglasa bez točne lokacije" sadrži ostale, dakle oko
70 % od 3954. Klik na pin otvara karticu s fotografijom, naslovom i cijenom ("1.850,00 €"). Uz kartu je i
"Objekti u blizini".

![Njuškalo, karta](screenshots/providers/njuskalo-map-1440.png)
![Njuškalo, kartica na karti](screenshots/providers/njuskalo-map-popup-1440.png)
![Njuškalo, karta na mobitelu](screenshots/providers/njuskalo-map-390.png)

## Što to znači za model.md

Opažanja, ne odluke:

- **Jedinica cijene.** Index ima cijenu po danu (`rentPriceType`). `priceEur` je jedan broj bez jedinice.
- **Datum na stranici.** Index na kartici promoviranog oglasa pokazuje izvornu objavu, a na ostalima obnovu.
  Njuškalov "Oglas objavljen" je obnova. Oglasnik ne pokazuje datum. `publishedAt` i `bumpedAt` pokrivaju oba
  značenja, ali jedan "datum" sa stranice ne odgovara uvijek istom polju.
- **Privatni prodavač** je na kartici vidljiv samo na Indexu (oznaka za poslovnog). Njuškalo ga pokazuje imenom
  i avatarom, riječima tek u detalju. Oglasnik ga ne pokazuje.
- **Sniženje** prikazuje samo Index (postotak i stara cijena), i samo Index ima filter za njega.
- **Točnost lokacije.** Index i Njuškalo crtaju krug za približnu lokaciju. Njuškalova karta izostavlja oko 70 %
  oglasa, Indexova ih prikazuje uz prekidač.
- **Sobe.** Garsonijera je 0 na Indexovoj kartici i 1 u detalju. Njuškalo kod nekih agencija ima raspon
  ("3-3.5", "4+"). Oglasnik ima polovine u filtru, a Opereta ih u parametru zaokružuje naniže.
- **Naslov i polja** se razilaze kod površine i soba na Indexu i Oglasniku.
- **Promocija** izgleda različito na svakom oglasniku: Indexov "Promovirano", Njuškalov "Istaknuto" (i usred
  liste po datumu) i blok agencije, a Oglasnik je na Zagrebu ne označava.
- **Podaci samo u detalju**, koje stranice ističu: polog, režije, agencijska provizija, "Dostupno od", kat i
  ukupni broj katova, energetski razred, broj prikaza i istek oglasa (Njuškalo).
