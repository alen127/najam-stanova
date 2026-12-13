// Throwaway mock data. Everything is invented. Raw records mimic the field
// shapes of each source's list response, then normalize() merges them.
const NOW = new Date('2026-12-14T08:00:00+01:00');
const LAST_VISIT = new Date('2026-12-13T21:30:00+01:00');

function rng(seed) { return () => (seed = (seed * 16807) % 2147483647) / 2147483647; }
const r = rng(20261214);
const pick = (a) => a[Math.floor(r() * a.length)];
const between = (a, b) => a + Math.floor(r() * (b - a + 1));
const hoursAgo = (h) => new Date(NOW.getTime() - h * 3600e3);

const CITIES = {
  Zagreb: {
    center: [45.807, 15.975],
    districts: {
      'Donji grad': [45.8075, 15.9735], 'Gornji grad - Medveščak': [45.8205, 15.976],
      'Trnje': [45.799, 15.985], 'Trešnjevka - sjever': [45.8025, 15.9505],
      'Trešnjevka - jug': [45.7925, 15.946], 'Maksimir': [45.8205, 16.012],
      'Peščenica - Žitnjak': [45.799, 16.012], 'Novi Zagreb - zapad': [45.7765, 15.9505],
      'Novi Zagreb - istok': [45.776, 15.99], 'Črnomerec': [45.8155, 15.9355],
      'Stenjevec': [45.8045, 15.889], 'Dubrava': [45.8295, 16.0565],
      'Sesvete': [45.8305, 16.111], 'Podsljeme': [45.85, 15.968],
    },
    neighbourhoods: {
      'Donji grad': ['Centar', 'Cvjetni trg', 'Zrinjevac'], 'Gornji grad - Medveščak': ['Voćarsko naselje', 'Šalata'],
      'Trnje': ['Vrbik', 'Kanal', 'Sigečica', 'Martinovka'], 'Trešnjevka - sjever': ['Rudeš', 'Ćirilometodska'],
      'Trešnjevka - jug': ['Jarun', 'Knežija', 'Gajevo'], 'Maksimir': ['Lašćina', 'Ravnice', 'Bukovac'],
      'Peščenica - Žitnjak': ['Ferenščica', 'Volovčica'], 'Novi Zagreb - zapad': ['Siget', 'Remetinec', 'Blato'],
      'Novi Zagreb - istok': ['Sopot', 'Zapruđe', 'Travno'], 'Črnomerec': ['Kustošija', 'Vrapče'],
      'Stenjevec': ['Špansko', 'Malešnica'], 'Dubrava': ['Klaka', 'Studentski grad'],
      'Sesvete': ['Gajišće', 'Novi Jelkovec'], 'Podsljeme': ['Šestine', 'Gračani'],
    },
  },
  Rijeka: {
    center: [45.335, 14.43],
    districts: { 'Centar': [45.3275, 14.442], 'Trsat': [45.333, 14.457], 'Zamet': [45.344, 14.394], 'Kantrida': [45.3415, 14.374], 'Krnjevo': [45.338, 14.415] },
    neighbourhoods: { 'Centar': ['Korzo', 'Brajda'], 'Trsat': ['Vukovarska'], 'Zamet': ['Bujska'], 'Kantrida': ['Pećine'], 'Krnjevo': ['Krnjevo'] },
  },
};

const ROOM_WORD = { 1: 'Jednosoban', 1.5: 'Jednoiposoban', 2: 'Dvosoban', 3: 'Trosoban', 4: 'Četverosoban' };
const ROOM_LABEL = { 0: 'garsonijera', 1: '1-sobni', 1.5: '1,5-sobni', 2: '2-sobni', 2.5: '2,5-sobni', 3: '3-sobni', 4: '4-sobni' };
const AGENCIES = ['Kvadrat Nekretnine d.o.o.', 'Ključ & Krov', 'Nekretnine Sava', 'Urbanis Stan', 'Lipa Real Estate'];
const STREETS = ['Ulica Lipovac', 'Ulica Jasena', 'Trg Mlinara', 'Ulica Kestena', 'Ulica Brijega', 'Ulica Ribnjaka', 'Ulica Javora', 'Ulica Zvonika'];
const FEATURES = ['balkon', 'lođa', 'lift', 'parkirno mjesto', 'garaža', 'klima', 'perilica posuđa', 'podno grijanje', 'spremište'];
const FLOORS = ['suteren', 'prizemlje', 'visoko prizemlje', '1. kat', '2. kat', '3. kat', '4. kat', '5. kat', '7. kat', 'potkrovlje'];
const FLOOR_NUM = { suteren: -1, prizemlje: 0, 'visoko prizemlje': 0.5, potkrovlje: 6 };

const DESC_OPEN = [
  'Iznajmljujem uredan stan u mirnoj ulici, blizu tramvajske stanice.',
  'Stan je nakon renovacije, svijetao i dobro raspoređen.',
  'Dajem u najam stan u zgradi s liftom, pogled na park.',
  'Novouređen stan u novogradnji, prvi najam.',
  'Stan je potpuno opremljen, spreman za useljenje odmah.',
  'U ponudi je stan u starijoj zgradi s visokim stropovima.',
];
const DESC_MID = [
  'Sastoji se od predsoblja, kuhinje s blagovaonom, dnevnog boravka i kupaonice.',
  'Kuhinja je opremljena novim aparatima, kupaonica ima tuš kabinu.',
  'Grijanje je centralno, režije se plaćaju prema potrošnji.',
  'U blizini su trgovina, pekara, ljekarna i dječji vrtić.',
  'Do centra grada ima 15 minuta tramvajem.',
];
const DESC_END = [
  'Traži se polog u visini jedne najamnine. Kućni ljubimci nisu dozvoljeni.',
  'Poželjni zaposleni najmoprimci, na duži period.',
  'Mogućnost prijave boravišta. Polog dvije najamnine.',
  'Kućni ljubimci po dogovoru. Agencijska provizija jedna najamnina.',
];

function makeFlat(i, city) {
  const C = CITIES[city];
  const district = pick(Object.keys(C.districts));
  const hood = pick(C.neighbourhoods[district]);
  const rooms = pick([0, 1, 1, 1.5, 2, 2, 2, 2.5, 3, 3, 4]);
  const area = Math.round((rooms === 0 ? between(18, 32) : rooms * between(19, 27) + between(8, 16)));
  const base = city === 'Rijeka' ? 9.5 : 12.5;
  const districtFactor = /Donji|Gornji|Trnje|Podsljeme/.test(district) ? 1.25 : /Sesvete|Dubrava|Stenjevec/.test(district) ? 0.8 : 1;
  const price = Math.round((area * base * districtFactor * (0.85 + r() * 0.35)) / 10) * 10;
  const agency = r() < 0.45;
  const [clat, clon] = C.districts[district];
  const lat = clat + (r() - 0.5) * 0.016, lon = clon + (r() - 0.5) * 0.022;
  const floor = pick(FLOORS);
  const features = FEATURES.filter(() => r() < 0.35);
  return {
    i, city, district, hood, rooms, area, price, agency, lat, lon, floor,
    floorsTotal: Math.max(between(3, 9), Math.ceil(FLOOR_NUM[floor] ?? parseInt(floor, 10)) + 1), features,
    seller: agency ? pick(AGENCIES) : pick(['Marija K.', 'Tomislav', 'vlasnik_stana', 'Ivana P.', 'Darko', 'Ana i Luka', 'privatni najmodavac']),
    furnished: pick(['Potpuno namješten', 'Potpuno namješten', 'Djelomično namješten', 'Nenamješten']),
    heating: pick(['Centralno (toplana)', 'Plin, etažno', 'Dizalica topline', 'Struja']),
    yearBuilt: pick([1938, 1962, 1971, 1978, 1985, 2004, 2012, 2019, 2023, null]),
    deposit: pick([1, 1, 2, null]),
    utilities: pick([60, 80, 100, 120, 150, null]),
    pets: pick(['Nisu dozvoljeni', 'Po dogovoru', 'Dozvoljeni', null]),
    availableFrom: pick(['odmah', '1. 1. 2027.', '15. 1. 2027.', '1. 2. 2027.']),
    street: pick(STREETS),
    description: [pick(DESC_OPEN), pick(DESC_MID), pick(DESC_MID), pick(DESC_END)].join(' '),
    photos: Array.from({ length: between(4, 8) }, (_, k) => `https://picsum.photos/seed/stan${i}-${k}/960/640`),
    firstSeenH: i < 7 ? between(1, 10) : i < 12 ? between(11, 30) : between(31, 24 * 20),
    dropped: r() < 0.16,
  };
}

const flats = [];
for (let i = 0; i < 31; i++) flats.push(makeFlat(i, 'Zagreb'));
for (let i = 31; i < 37; i++) flats.push(makeFlat(i, 'Rijeka'));

// Which sources carry each flat. Private landlords mostly use Njuškalo, agencies cross-post and dominate Oglasnik.
for (const f of flats) {
  const s = new Set();
  if (f.agency) {
    if (r() < 0.75) s.add('oglasnik');
    if (r() < 0.55) s.add('index');
    if (r() < 0.2) s.add('njuskalo');
  } else {
    if (r() < 0.8) s.add('njuskalo');
    if (r() < 0.35) s.add('index');
    if (r() < 0.04) s.add('oglasnik');
  }
  if (!s.size) s.add(f.agency ? 'oglasnik' : 'njuskalo');
  if (f.dropped) s.add('index');
  f.sources = [...s];
}

function njuskaloTitle(f) {
  const style = r();
  if (style < 0.4) return `Stan: ${f.city} (${f.hood}), ${f.area.toFixed(2)} m2`;
  if (style < 0.7 && ROOM_WORD[f.rooms]) return `${ROOM_WORD[f.rooms]} stan ${f.area}m2, ${pick(['blizu tramvaja', 'mirna lokacija', 'prvi najam', 's balkonom'])}, ${f.hood}`;
  if (f.rooms === 0) return `Iznajmljujem garsonijeru, ${f.hood}, ${f.area} m2`;
  return `${f.street}, svijetao stan za najam, ${f.hood}`;
}

const RAW = { njuskalo: [], index: [], oglasnik: [] };
for (const f of flats) {
  const first = hoursAgo(f.firstSeenH);
  const renew = hoursAgo(Math.max(0.5, f.firstSeenH * r() * 0.4));
  const prev = f.dropped ? Math.round((f.price * (1.08 + r() * 0.2)) / 10) * 10 : null;
  if (f.sources.includes('njuskalo')) RAW.njuskalo.push({
    _flat: f.i, id: 47000000 + f.i * 137,
    title: njuskaloTitle(f),
    abstracts: [
      { caption: null, value: `Stan u stambenoj zgradi, ${f.floor}`, highlight: false },
      { caption: null, value: `Stambena površina: ${f.area} m2`, highlight: false },
      { caption: 'Lokacija', value: `${f.district}, ${f.hood}`, highlight: false },
    ],
    createdAt: renew.toISOString(),
    priceFormatted: `${f.price.toLocaleString('de-DE')} €`,
    location: `${f.hood} - ${f.district}`,
    highlights: [{ id: 'furnishing', label: 'Opremljenost', value: f.furnished }],
    isOwnerResidentialSeller: !f.agency,
    hasMap: true,
    image: f.photos[0],
    url: `https://www.njuskalo.hr/nekretnine/primjer-oglas-${47000000 + f.i * 137}`,
  });
  if (f.sources.includes('index')) RAW.index.push({
    _flat: f.i, id: `idx-${f.i}`, code: 7700000 + f.i * 91,
    title: `Stan ${f.city}, ${f.district} (${f.hood}), ${f.area}m2, ${ROOM_LABEL[f.rooms]}`,
    price: f.price, previousPrice: prev,
    priceReductionPercentage: prev ? -Math.round((1 - f.price / prev) * 100) : null,
    settlementName: f.hood, cityName: f.district, countyName: f.city === 'Zagreb' ? 'Grad Zagreb' : 'Primorsko-goranska',
    latitude: f.lat, longitude: f.lon, isPreciseLocation: r() < 0.3,
    postedTime: renew.toISOString(), renewalTime: f.firstSeenH > 48 ? renew.toISOString() : null,
    legalEntity: f.agency,
    summary: { area: f.area, numberOfRooms: Math.ceil(f.rooms) || 1, yearBuilt: f.yearBuilt },
    summaryLine: `${f.area} M2 · ${ROOM_LABEL[f.rooms].toUpperCase()}`,
    imageUrls: f.photos.slice(0, 3),
    absoluteUrl: `https://www.index.hr/oglasi/nekretnine/najam-stanova/oglas/primjer/${7700000 + f.i * 91}`,
  });
  if (f.sources.includes('oglasnik')) RAW.oglasnik.push({
    _flat: f.i, id: String(4400000 + f.i * 53),
    title: `${ROOM_WORD[f.rooms] || 'Garsonijera'}${f.rooms ? ' stan' : ''} - ${f.hood}`,
    price: { eur: `€ ${f.price}`, value: f.price },
    location: [
      { name: 'Hrvatska' }, { name: f.city === 'Zagreb' ? 'Grad Zagreb' : 'Rijeka' },
      { name: f.district, point: { lat: CITIES[f.city].districts[f.district][0], lon: CITIES[f.city].districts[f.district][1] } },
    ],
    publish: renew.toLocaleString('hr-HR'),
    list: [
      { name: 'Površina', value: String(f.area), formattedText: `${f.area} m²`, slug: 're_total_area' },
      { name: 'Broj soba', value: ROOM_LABEL[f.rooms], formattedText: ROOM_LABEL[f.rooms], slug: 're_flat_room_number' },
    ],
    user: { type: f.agency ? 'trgovina' : 'privatni korisnik', shop_title: f.agency ? f.seller : null },
    media: [{ listing: f.photos[0] }],
    url: `https://www.oglasnik.hr/stanovi-najam/primjer-${4400000 + f.i * 53}`,
  });
  f._first = first; f._prev = prev;
}

// Rooms are missing in Njuškalo's list; the title often names them.
function roomsFromTitle(t) {
  const words = { garsonijer: 0, jednoiposob: 1.5, jednosob: 1, dvosob: 2, trosob: 3, 'četverosob': 4 };
  const low = t.toLowerCase();
  for (const [w, n] of Object.entries(words)) if (low.includes(w)) return n;
  const m = low.match(/(\d(?:[.,]5)?)-sobn/);
  return m ? parseFloat(m[1].replace(',', '.')) : null;
}

// One listing per flat. Real dedup would match on area, price, district and photo hashes.
function normalize() {
  const byFlat = new Map();
  const get = (i) => byFlat.get(i) || byFlat.set(i, { sources: [] }).get(i);
  for (const n of RAW.njuskalo) {
    const L = get(n._flat), f = flats[n._flat];
    const floorTxt = n.abstracts[0].value.split(', ').pop();
    L.sources.push({ source: 'njuskalo', url: n.url, postedAt: n.createdAt, title: n.title });
    L.title ??= n.title;
    L.price ??= parseInt(n.priceFormatted.replace(/\D/g, ''), 10);
    L.area ??= parseInt(n.abstracts[1].value.match(/(\d+)/)[1], 10);
    L.rooms ??= roomsFromTitle(n.title);
    L.floor ??= floorTxt;
    L.private ??= n.isOwnerResidentialSeller;
    L.photo ??= n.image;
    Object.assign(L, { city: f.city, district: f.district, hood: f.hood });
  }
  for (const x of RAW.index) {
    const L = get(x._flat), f = flats[x._flat];
    L.sources.push({ source: 'index', url: x.absoluteUrl, postedAt: x.postedTime, title: x.title });
    L.title = x.title;
    L.price = x.price; L.previousPrice = x.previousPrice;
    L.area = x.summary.area; L.rooms = f.rooms;
    L.lat = x.latitude; L.lon = x.longitude; L.loc = x.isPreciseLocation ? 'precise' : 'approx';
    L.private ??= !x.legalEntity;
    L.photo ??= x.imageUrls[0];
    Object.assign(L, { city: f.city, district: x.cityName, hood: x.settlementName });
  }
  for (const o of RAW.oglasnik) {
    const L = get(o._flat), f = flats[o._flat];
    L.sources.push({ source: 'oglasnik', url: o.url, postedAt: new Date(NOW - 0).toISOString(), title: o.title });
    L.sources.at(-1).postedAt = hoursAgo(Math.max(1, f.firstSeenH * 0.3)).toISOString();
    L.title ??= o.title;
    L.price ??= o.price.value;
    L.area ??= parseInt(o.list[0].value, 10);
    L.rooms ??= f.rooms;
    L.private ??= o.user.type !== 'trgovina';
    L.photo ??= o.media[0].listing;
    if (L.lat == null) { const p = o.location.at(-1).point; L.lat = p.lat; L.lon = p.lon; L.loc = 'district'; }
    Object.assign(L, { city: f.city, district: f.district, hood: f.hood });
  }
  return [...byFlat.entries()].map(([i, L]) => {
    const f = flats[i];
    if (L.lat == null) { [L.lat, L.lon] = CITIES[f.city].districts[f.district]; L.loc = 'district'; L.lat += (i % 5 - 2) * 0.0025; L.lon += (i % 3 - 1) * 0.0035; }
    // Price history is our own: what we saw on earlier fetches. Index also gives previousPrice.
    const history = L.previousPrice ? [{ at: hoursAgo(f.firstSeenH).toISOString(), price: L.previousPrice }, { at: hoursAgo(Math.min(f.firstSeenH, between(2, 40))).toISOString(), price: L.price }] : [{ at: hoursAgo(f.firstSeenH).toISOString(), price: L.price }];
    return {
      id: i, ...L,
      firstSeenAt: hoursAgo(f.firstSeenH).toISOString(),
      priceChangedAt: L.previousPrice ? history[1].at : null,
      priceHistory: history,
      sellerName: f.seller,
      // Detail-page fields: one extra request per listing.
      detail: {
        floor: L.floor ?? f.floor, floorsTotal: f.floorsTotal, furnished: f.furnished, heating: f.heating,
        yearBuilt: f.yearBuilt, deposit: f.deposit, utilities: f.utilities, pets: f.pets,
        availableFrom: f.availableFrom, features: f.features, description: f.description, photos: f.photos,
        street: f.street,
      },
    };
  });
}

const LISTINGS = normalize();
