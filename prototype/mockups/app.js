const SRC = { njuskalo: { name: 'Njuškalo', letter: 'N' }, index: { name: 'Index oglasi', letter: 'I' }, oglasnik: { name: 'Oglasnik', letter: 'O' } };
const ROOMS = (n) => n == null ? '<span class="unknown" title="Njuškalo lista ne daje broj soba">? sobe</span>' : n === 0 ? 'garsonijera' : `${String(n).replace('.', ',')}-sobni`;
const EUR = (n) => `${n.toLocaleString('hr-HR')} €`;
const isNew = (l) => new Date(l.firstSeenAt) > new Date(NOW - 24 * 3600e3);
const isDrop = (l) => !!l.previousPrice;
const ppm = (l) => Math.round(l.price / l.area * 10) / 10;

function ago(iso) {
  const h = (NOW - new Date(iso)) / 3600e3;
  if (h < 1) return 'prije manje od sat';
  if (h < 24) return `prije ${Math.round(h)} h`;
  const d = Math.round(h / 24);
  return d === 1 ? 'jučer' : `prije ${d} dana`;
}

const state = {
  view: localStorage.getItem('view') || 'cards',
  sort: { key: 'firstSeenAt', dir: -1 },
  saved: new Set(JSON.parse(localStorage.getItem('saved') || '[]')),
  hidden: new Set(JSON.parse(localStorage.getItem('hidden') || '[]')),
  seen: new Set(JSON.parse(localStorage.getItem('seen') || '[]')),
  hl: null,
};
const persist = () => {
  for (const k of ['saved', 'hidden', 'seen']) localStorage.setItem(k, JSON.stringify([...state[k]]));
  localStorage.setItem('view', state.view);
};

const form = document.getElementById('filters');
const main = document.getElementById('main');

function fillDistricts() {
  const city = form.city.value;
  const ds = [...new Set(LISTINGS.filter((l) => !city || l.city === city).map((l) => l.district))].sort((a, b) => a.localeCompare(b, 'hr'));
  form.district.innerHTML = '<option value="">Svi kvartovi</option>' + ds.map((d) => `<option>${d}</option>`).join('');
}

function filters() {
  return {
    city: form.city.value, district: form.district.value,
    maxPrice: +form.maxPrice.value || null, minRooms: +form.minRooms.value || null, minArea: +form.minArea.value || null,
    privateOnly: form.privateOnly.checked, showHidden: form.showHidden.checked,
    src: [...form.querySelectorAll('[name=src]:checked')].map((i) => i.value),
  };
}

function filtered() {
  const f = filters();
  return LISTINGS.filter((l) =>
    (!f.city || l.city === f.city) &&
    (!f.district || l.district === f.district) &&
    (!f.maxPrice || l.price <= f.maxPrice) &&
    // Unknown rooms (Njuškalo without a room word in the title) stay visible, marked "?".
    (!f.minRooms || l.rooms == null || l.rooms >= f.minRooms) &&
    (!f.minArea || l.area >= f.minArea) &&
    (!f.privateOnly || l.private) &&
    l.sources.some((s) => f.src.includes(s.source)) &&
    (f.showHidden || !state.hidden.has(l.id)));
}

const srcDots = (l) => `<span class="srcdots">${l.sources.map((s) => `<span class="srcdot ${s.source}" title="${SRC[s.source].name}">${SRC[s.source].letter}</span>`).join('')}</span>`;
const flags = (l) => [
  isNew(l) ? '<span class="chip new">Novo</span>' : '',
  isDrop(l) ? `<span class="chip drop">−${EUR(l.previousPrice - l.price)}</span>` : '',
].join('');
const seller = (l) => l.private ? '<span class="chip private">Privatno</span>' : '<span class="chip agency">Agencija</span>';
const priceHtml = (l) => `${EUR(l.price)}${isDrop(l) ? ` <span class="old">${EUR(l.previousPrice)}</span>` : ''}`;
const star = (l) => state.saved.has(l.id) ? '<span class="star" title="Spremljeno">★</span> ' : '';
const floorOf = (l) => l.floor ?? l.detail.floor;

function render() {
  document.querySelectorAll('.switch button').forEach((b) => b.setAttribute('aria-pressed', b.dataset.v === state.view));
  const list = filtered();
  const total = LISTINGS.filter((l) => !form.city.value || l.city === form.city.value).length;
  document.getElementById('resultCount').textContent = `${list.length} od ${total} oglasa`;
  document.getElementById('savedCount').textContent = state.saved.size ? `★ ${state.saved.size} spremljeno` : '';
  if (map && state.view !== 'map') { map.remove(); map = null; }
  if (!list.length && state.view !== 'triage') {
    main.innerHTML = `<div class="empty">Nijedan oglas ne odgovara filtrima.<br><button onclick="resetFilters()">Poništi filtre</button></div>`;
    return;
  }
  ({ cards: renderCards, table: renderTable, map: renderMap, triage: renderTriage })[state.view](list);
}

function resetFilters() {
  form.reset(); fillDistricts(); render();
}

// 1. Cards
function renderCards(list) {
  list = [...list].sort((a, b) => new Date(b.firstSeenAt) - new Date(a.firstSeenAt));
  main.innerHTML = `<div class="cards">${list.map((l) => `
    <article class="card ${state.hidden.has(l.id) ? 'hiddenrow' : ''}" data-id="${l.id}" tabindex="0">
      <div class="ph"><img loading="lazy" src="${l.photo.replace('960/640', '480/320')}" alt="">
        <div class="flags">${flags(l)}</div>
        <span class="nphotos">${l.detail.photos.length} slika</span>
        ${srcDots(l)}</div>
      <div class="body">
        <div class="price">${star(l)}${EUR(l.price)}${isDrop(l) ? `<small class="old">${EUR(l.previousPrice)}</small>` : ''}</div>
        <div class="facts">${l.area} m² · ${ROOMS(l.rooms)} · ${floorOf(l)}</div>
        <div class="where">${l.hood}, ${l.district}</div>
        <div class="meta"><span>${seller(l)}</span><span>viđen ${ago(l.firstSeenAt)}</span></div>
      </div>
    </article>`).join('')}</div>`;
}

// 2. Table
const COLS = [
  ['price', 'Cijena', 'r', (l) => l.price],
  ['ppm', '€/m²', 'r', ppm],
  ['area', 'm²', 'r', (l) => l.area],
  ['rooms', 'Sobe', 'r', (l) => l.rooms ?? -1],
  ['floor', 'Kat', '', (l) => { const f = floorOf(l); return ({ suteren: -1, prizemlje: 0, 'visoko prizemlje': 0.5, potkrovlje: 9 })[f] ?? parseInt(f, 10); }],
  ['district', 'Kvart', '', (l) => l.district],
  ['title', 'Naslov', '', (l) => l.title],
  ['private', 'Oglašivač', '', (l) => l.private ? 0 : 1],
  ['sources', 'Izvori', '', (l) => l.sources.length],
  ['firstSeenAt', 'Prvi put viđen', '', (l) => new Date(l.firstSeenAt)],
  ['postedAt', 'Objava ili obnova', '', (l) => new Date(l.sources[0].postedAt)],
];
function renderTable(list) {
  const col = COLS.find((c) => c[0] === state.sort.key);
  list = [...list].sort((a, b) => { const x = col[3](a), y = col[3](b); return (x > y ? 1 : x < y ? -1 : 0) * state.sort.dir; });
  main.innerHTML = `<div class="tablewrap"><table class="dense">
    <thead><tr>${COLS.map(([k, label, cls]) => `<th class="${cls}" data-sort="${k}" ${k === state.sort.key ? `aria-sort="${state.sort.dir > 0 ? 'ascending' : 'descending'}"` : ''}>${label}</th>`).join('')}</tr></thead>
    <tbody>${list.map((l) => `<tr data-id="${l.id}" class="${state.hidden.has(l.id) ? 'hiddenrow' : ''}">
      <td class="r price">${star(l)}${priceHtml(l)}</td>
      <td class="r">${ppm(l).toLocaleString('hr-HR')}</td>
      <td class="r">${l.area}</td>
      <td class="r">${l.rooms == null ? '<span class="unknown" title="Njuškalo lista ne daje broj soba">?</span>' : String(l.rooms).replace('.', ',')}</td>
      <td>${floorOf(l)}</td>
      <td>${l.district}<br><span class="note">${l.hood}</span></td>
      <td class="title">${flags(l)} ${l.title}</td>
      <td>${seller(l)}</td>
      <td>${srcDots(l)}</td>
      <td>${ago(l.firstSeenAt)}</td>
      <td class="note">${ago(l.sources[0].postedAt)}</td>
    </tr>`).join('')}</tbody></table></div>`;
  main.querySelectorAll('th').forEach((th) => th.onclick = () => {
    const k = th.dataset.sort;
    state.sort = { key: k, dir: state.sort.key === k ? -state.sort.dir : (k === 'firstSeenAt' || k === 'postedAt' ? -1 : 1) };
    render();
  });
}

// 3. Map
let map = null;
function renderMap(list) {
  list = [...list].sort((a, b) => a.price - b.price);
  if (map) { map.remove(); map = null; }
  main.innerHTML = `<div class="mapview"><div class="maplist">${list.map((l) => `
    <div class="mrow ${state.hidden.has(l.id) ? 'hiddenrow' : ''}" data-id="${l.id}" tabindex="0">
      <img loading="lazy" src="${l.photo.replace('960/640', '200/150')}" alt="">
      <div><div class="price">${star(l)}${priceHtml(l)}</div>
        <div class="facts">${l.area} m² · ${ROOMS(l.rooms)} · ${floorOf(l)}</div>
        <div class="where">${l.hood}, ${l.district}</div>
        <div class="flags">${flags(l)} ${seller(l)} ${srcDots(l)}</div></div>
    </div>`).join('')}</div>
    <div style="position:relative"><div id="map"></div>
      <div class="maplegend"><div><span class="pin">750</span> lokacija s oglasa</div><div><span class="dpin">3</span> oglasa znaju samo kvart (klik filtrira kvart)</div><div><span class="pin new">750</span> novo <span class="pin drop">750</span> niža cijena</div></div>
    </div></div>`;
  const city = form.city.value || 'Zagreb';
  map = L.map('map', { zoomControl: true }).setView(CITIES[city].center, 12);
  L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap' }).addTo(map);
  const byDistrict = {};
  for (const l of list) {
    if (l.loc === 'district') { (byDistrict[l.district] ||= []).push(l); continue; }
    const cls = isNew(l) ? 'new' : isDrop(l) ? 'drop' : '';
    const m = L.marker([l.lat, l.lon], { icon: L.divIcon({ className: '', html: `<span class="pin ${cls}" data-id="${l.id}">${l.price}</span>`, iconSize: [0, 0] }) }).addTo(map);
    m.on('click', () => openDetail(l.id));
    m.on('mouseover', () => highlight(l.id, true));
    m.on('mouseout', () => highlight(null));
  }
  // Listings without coordinates (Njuškalo list, Oglasnik's district point) get one bubble per district, not fake pins.
  for (const [d, ls] of Object.entries(byDistrict)) {
    const [lat, lon] = CITIES[ls[0].city].districts[d];
    const m = L.marker([lat, lon], { icon: L.divIcon({ className: '', html: `<span class="dpin" data-district="${d}" title="${d}: ${ls.length} bez točne lokacije, od ${Math.min(...ls.map((x) => x.price))} €">${ls.length}</span>`, iconSize: [0, 0] }), zIndexOffset: -1000 }).addTo(map);
    L.circle([lat, lon], { radius: 900, color: '#1f4fa3', weight: 1, dashArray: '4 4', fillOpacity: 0.05, interactive: false }).addTo(map);
    m.on('click', () => { form.district.value = d; render(); });
    m.on('mouseover', () => ls.forEach((x) => document.querySelector(`.mrow[data-id="${x.id}"]`)?.classList.add('hl')));
    m.on('mouseout', () => highlight(null));
  }
  const pts = list.map((l) => [l.lat, l.lon]);
  if (pts.length) map.fitBounds(pts, { padding: [40, 40], maxZoom: 14 });
  main.querySelectorAll('.mrow').forEach((row) => {
    row.onmouseenter = () => highlight(+row.dataset.id);
    row.onmouseleave = () => highlight(null);
  });
}
function highlight(id, scroll) {
  document.querySelectorAll('.pin.hl, .dpin.hl, .mrow.hl').forEach((e) => e.classList.remove('hl'));
  if (id == null) return;
  const pin = document.querySelector(`.pin[data-id="${id}"]`);
  if (pin) pin.classList.add('hl');
  else { const l = LISTINGS.find((x) => x.id === id); document.querySelector(`.dpin[data-district="${l.district}"]`)?.classList.add('hl'); }
  const row = document.querySelector(`.mrow[data-id="${id}"]`);
  row?.classList.add('hl');
  if (scroll) row?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
}

// 4. Triage: new since the last visit, one at a time.
function renderTriage(list) {
  const fresh = list.filter((l) => new Date(l.firstSeenAt) > LAST_VISIT || isNew(l) || (l.priceChangedAt && new Date(l.priceChangedAt) > LAST_VISIT));
  const queue = fresh.filter((l) => !state.seen.has(l.id) && !state.hidden.has(l.id) && !state.saved.has(l.id))
    .sort((a, b) => new Date(b.firstSeenAt) - new Date(a.firstSeenAt));
  const done = fresh.length - queue.length;
  const l = queue[0];
  const saved = LISTINGS.filter((x) => state.saved.has(x.id));
  main.innerHTML = `<section class="triage">
    <div class="triage-head"><h1>${queue.length ? `${queue.length} za pregled` : 'Sve pregledano'}</h1>
      <p>Novi oglasi i niže cijene od zadnjeg posjeta (sinoć u 21:30), s tvojim filtrima.</p></div>
    <div class="progress"><div style="width:${fresh.length ? done / fresh.length * 100 : 100}%"></div></div>
    ${l ? `<article class="tcard" data-id="${l.id}">
      <div class="gallery">${l.detail.photos.slice(0, 3).map((p) => `<img src="${p}" alt="">`).join('')}</div>
      <div class="info">
        <div>${flags(l)} ${seller(l)} ${srcDots(l)}</div>
        <div class="price">${priceHtml(l)}</div>
        <div><b>${l.hood}, ${l.district}</b><br><span class="note">${l.title}</span></div>
        <dl>
          <dt>Površina</dt><dd>${l.area} m² (${ppm(l).toLocaleString('hr-HR')} €/m²)</dd>
          <dt>Sobe</dt><dd>${ROOMS(l.rooms)}</dd>
          <dt>Kat</dt><dd>${floorOf(l)} od ${l.detail.floorsTotal}</dd>
          <dt>Namještenost</dt><dd>${l.detail.furnished}</dd>
          <dt>Režije</dt><dd>${l.detail.utilities ? `oko ${l.detail.utilities} €` : '<span class="unknown">nije navedeno</span>'}</dd>
          <dt>Prvi put viđen</dt><dd>${ago(l.firstSeenAt)}</dd>
        </dl>
        <p class="desc">${l.detail.description}</p>
        <div class="actions">
          <button class="no" data-act="hide">Ne zanima<kbd>N</kbd></button>
          <button data-act="skip">Kasnije<kbd>K</kbd></button>
          <button class="yes" data-act="save">Zanima me<kbd>Z</kbd></button>
        </div>
        <a href="#" data-open="${l.id}" class="note">Otvori detalje (Enter)</a>
      </div></article>`
    : `<div class="empty">Nema novih oglasa za pregled. Sljedeći dohvat za oko 10 minuta.<br>
        <button onclick="state.seen.clear(); state.hidden.clear(); state.saved.clear(); persist(); render()">Vrati sve (za demo)</button></div>`}
    <div class="shortlist"><h2>Zanima me (${saved.length})</h2>
      ${saved.length ? `<div class="strip">${saved.map((s) => `<div class="mini" data-id="${s.id}"><img src="${s.photo.replace('960/640', '360/200')}" alt=""><div><b>${EUR(s.price)}</b> · ${s.area} m²<br>${s.hood}</div></div>`).join('')}</div>` : '<p class="note">Oglasi koje označiš sa Z skupljaju se ovdje, za usporedbu i dijeljenje s prijateljima.</p>'}
    </div></section>`;
  main.querySelectorAll('[data-act]').forEach((b) => b.onclick = () => triage(l.id, b.dataset.act));
}
function triage(id, act) {
  if (act === 'save') state.saved.add(id);
  if (act === 'hide') state.hidden.add(id);
  state.seen.add(id);
  persist(); render();
}

// Detail
function openDetail(id) {
  const l = LISTINGS.find((x) => x.id === id);
  const d = l.detail;
  const attrs = [
    ['Površina', `${l.area} m²`], ['Sobe', ROOMS(l.rooms)], ['Kat', `${d.floor} od ${d.floorsTotal}`],
    ['Cijena po m²', `${ppm(l).toLocaleString('hr-HR')} €`], ['Režije', d.utilities ? `oko ${d.utilities} € mjesečno` : null],
    ['Polog', d.deposit ? `${d.deposit} ${d.deposit === 1 ? 'najamnina' : 'najamnine'}` : null], ['Namještenost', d.furnished],
    ['Grijanje', d.heating], ['Godina izgradnje', d.yearBuilt], ['Kućni ljubimci', d.pets], ['Useljenje', d.availableFrom],
    ['Oglašivač', `${l.private ? 'Privatni najmodavac' : 'Agencija'}: ${l.sellerName}`],
  ];
  const panel = document.querySelector('.detail-panel');
  panel.innerHTML = `
    <div class="d-close"><span class="note">${l.city} · oglas ${l.id}</span><button data-close>Zatvori (Esc)</button></div>
    <div class="d-gallery"><img class="main" src="${d.photos[0]}" alt=""></div>
    <div class="d-thumbs">${d.photos.map((p, i) => `<img src="${p.replace('960/640', '168/112')}" data-full="${p}" class="${i ? '' : 'on'}" alt="Slika ${i + 1}">`).join('')}</div>
    <div class="d-body">
      <div>${flags(l)} ${seller(l)}</div>
      <h2 id="dTitle">${l.title}</h2>
      <div>${l.hood}, ${l.district}, ${l.city}${d.street ? ` (${d.street})` : ''}<br><span class="note">${l.loc === 'precise' ? 'Točna lokacija' : l.loc === 'approx' ? 'Približna lokacija' : 'Lokacija poznata samo do kvarta'}</span></div>
      <div class="d-price"><span class="big">${EUR(l.price)}</span>${isDrop(l) ? `<span class="old">${EUR(l.previousPrice)}</span><span class="chip drop">−${Math.round((1 - l.price / l.previousPrice) * 100)} %</span>` : ''}<span class="note">mjesečno</span></div>
      <div class="d-actions">
        <a class="primary" href="${l.sources[0].url}" target="_blank" rel="noopener">Otvori na ${SRC[l.sources[0].source].name.replace('Njuškalo', 'Njuškalu').replace('Index oglasi', 'Index oglasima').replace('Oglasnik', 'Oglasniku')}</a>
        <button data-act="save">${state.saved.has(l.id) ? '★ Spremljeno' : 'Zanima me'}</button>
        <button data-act="hide">${state.hidden.has(l.id) ? 'Vrati' : 'Sakrij'}</button>
      </div>
      <dl class="d-attrs">${attrs.filter(([, v]) => v != null).map(([k, v]) => `<div><dt>${k}</dt><dd>${v}</dd></div>`).join('')}</dl>
      ${d.features.length ? `<div><h3>Dodatno</h3>${d.features.join(', ')}</div>` : ''}
      <div><h3>Opis</h3><p class="d-desc">${d.description}</p></div>
      <div><h3>Gdje je objavljen (${l.sources.length})</h3><div class="d-sources">${l.sources.map((s) => `
        <a href="${s.url}" target="_blank" rel="noopener"><span class="srcdot ${s.source}">${SRC[s.source].letter}</span><span><b>${SRC[s.source].name}</b><br><span class="note">${s.title}</span></span><span class="when">objavljen ili obnovljen ${ago(s.postedAt)}</span></a>`).join('')}</div></div>
      <div><h3>Povijest cijene</h3><div class="d-hist">${l.priceHistory.map((h) => `<div>${new Date(h.at).toLocaleDateString('hr-HR')}: ${EUR(h.price)}</div>`).join('')}</div>
        <p class="note">Prvi put viđen ${ago(l.firstSeenAt)}. Datum na oglasniku često je datum zadnje obnove, ne prve objave.</p></div>
    </div>`;
  panel.querySelectorAll('.d-thumbs img').forEach((t) => t.onclick = () => {
    panel.querySelector('.d-gallery .main').src = t.dataset.full;
    panel.querySelectorAll('.d-thumbs img').forEach((x) => x.classList.toggle('on', x === t));
  });
  panel.querySelectorAll('[data-act]').forEach((b) => b.onclick = () => {
    const set = b.dataset.act === 'save' ? state.saved : state.hidden;
    set.has(l.id) ? set.delete(l.id) : set.add(l.id);
    persist(); render(); openDetail(l.id);
  });
  document.getElementById('detail').hidden = false;
  panel.querySelector('[data-close]').focus();
}
function closeDetail() { document.getElementById('detail').hidden = true; }

// Wiring
document.querySelectorAll('.switch button').forEach((b) => b.onclick = () => { state.view = b.dataset.v; persist(); render(); });
form.addEventListener('input', (e) => { if (e.target.name === 'city') fillDistricts(); render(); });
document.getElementById('detail').addEventListener('click', (e) => { if (e.target.closest('[data-close]')) closeDetail(); });
main.addEventListener('click', (e) => {
  if (e.target.closest('[data-act]')) return;
  const open = e.target.closest('[data-open]');
  if (open) { e.preventDefault(); return openDetail(+open.dataset.open); }
  const el = e.target.closest('[data-id]');
  if (el && !el.classList.contains('tcard')) openDetail(+el.dataset.id);
});
main.addEventListener('keydown', (e) => { if (e.key === 'Enter' && e.target.dataset?.id) openDetail(+e.target.dataset.id); });
document.addEventListener('keydown', (e) => {
  if (e.target.matches('input, select, textarea')) return;
  const detailOpen = !document.getElementById('detail').hidden;
  if (e.key === 'Escape' && detailOpen) return closeDetail();
  const v = { 1: 'cards', 2: 'table', 3: 'map', 4: 'triage' }[e.key];
  if (v && !detailOpen) { state.view = v; persist(); render(); return; }
  if (state.view === 'triage' && !detailOpen) {
    const card = document.querySelector('.tcard');
    if (!card) return;
    const act = { z: 'save', n: 'hide', k: 'skip' }[e.key.toLowerCase()];
    if (act) triage(+card.dataset.id, act);
    if (e.key === 'Enter') openDetail(+card.dataset.id);
  }
});

fillDistricts();
render();
