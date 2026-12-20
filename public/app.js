'use strict';

/**
 * Frontend: MapLibre GL JS vykresluje vektorové dlaždice z PHP backendu přes WebGL.
 * Bez build kroku a bez frameworku – jeden soubor, aby se dal snadno projít.
 */

// Barvy podle druhu pozemku (kódy z číselníku ČÚZK SC_D_POZEMKU)
const DRUHY = {
    2: ['orná půda', '#f1cf5b'],
    3: ['chmelnice', '#b6c95f'],
    4: ['vinice', '#a970a9'],
    5: ['zahrada', '#9ad16f'],
    6: ['ovocný sad', '#6fb553'],
    7: ['trvalý travní porost', '#c8e6a0'],
    10: ['lesní pozemek', '#3d8b47'],
    11: ['vodní plocha', '#6cb4e6'],
    13: ['zastavěná plocha a nádvoří', '#e0796b'],
    14: ['ostatní plocha', '#cbc5ba'],
};

const MAX_TILE_ZOOM = 16;     // musí odpovídat config tiles.max_zoom
const PARCEL_FULL_ZOOM = 14;  // od tohoto zoomu jsou v dlaždicích všechny parcely

const druhColorExpr = ['match', ['get', 'druh'],
    ...Object.entries(DRUHY).flatMap(([kod, [, color]]) => [Number(kod), color]),
    '#cccccc'];

const BASEMAPS = {
    osm: {
        tiles: ['https://tile.openstreetmap.org/{z}/{x}/{y}.png'],
        attribution: '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
        maxzoom: 19,
    },
    orto: {
        tiles: ['https://ags.cuzk.gov.cz/arcgis1/rest/services/ORTOFOTO_WM/MapServer/tile/{z}/{y}/{x}'],
        attribution: 'Ortofoto © <a href="https://www.cuzk.gov.cz">ČÚZK</a>',
        maxzoom: 20,
    },
};

const state = {
    selectedId: null,
    hoveredId: null,
    basemap: 'osm',
    areas: [],
};

const map = new maplibregl.Map({
    container: 'map',
    hash: 'mapa',
    center: [15.35, 50.43],
    zoom: 10,
    maxZoom: 20,
    style: {
        version: 8,
        // Fonty pro popisky jsou přibalené v public/fonts – aplikace nezávisí na cizím serveru
        glyphs: location.origin + '/fonts/{fontstack}/{range}.pbf',
        sources: {
            basemap: { type: 'raster', tileSize: 256, ...BASEMAPS.osm },
            kn: {
                // Oficiální katastrální mapa jako obrázek (WMS ČÚZK) – jen pro vizuální porovnání s našimi daty
                type: 'raster',
                tileSize: 512,
                tiles: ['https://services.cuzk.cz/wms/wms.asp?service=WMS&version=1.3.0&request=GetMap'
                    + '&layers=KN&styles=&crs=EPSG:3857&bbox={bbox-epsg-3857}&width=512&height=512'
                    + '&format=image/png&transparent=true'],
                attribution: 'Katastrální mapa © ČÚZK',
                minzoom: 14,
            },
            parcely: {
                type: 'vector',
                // ?v=<datum importu>: po novém importu se nepoužijí staré dlaždice z cache prohlížeče
                tiles: [location.origin + '/tiles/{z}/{x}/{y}.pbf?v=' + encodeURIComponent(window.DATA_VERSION ?? '0')],
                minzoom: 7,
                maxzoom: MAX_TILE_ZOOM, // nad z16 MapLibre dlaždice z16 jen zvětšuje (overzoom)
                attribution: 'Parcely: RÚIAN © <a href="https://www.cuzk.gov.cz">ČÚZK</a>',
            },
            vybrana: { type: 'geojson', data: emptyGeoJson() },
        },
        layers: [
            { id: 'basemap', type: 'raster', source: 'basemap' },
            {
                id: 'parcely-fill', type: 'fill', source: 'parcely', 'source-layer': 'parcely',
                paint: {
                    'fill-color': druhColorExpr,
                    'fill-opacity': fillOpacity(0.55, 0.4, 0.75),
                },
            },
            {
                id: 'parcely-line', type: 'line', source: 'parcely', 'source-layer': 'parcely',
                paint: {
                    'line-color': '#6b5a48',
                    'line-width': ['interpolate', ['linear'], ['zoom'], 11, 0.2, 15, 0.7, 19, 1.6],
                    'line-opacity': ['interpolate', ['linear'], ['zoom'], 10, 0.25, 13, 0.6, 16, 0.9],
                },
            },
            { id: 'kn', type: 'raster', source: 'kn', layout: { visibility: 'none' }, paint: { 'raster-opacity': 0.85 } },
            {
                id: 'ku-line', type: 'line', source: 'parcely', 'source-layer': 'ku',
                paint: {
                    'line-color': '#c2255c',
                    'line-width': ['interpolate', ['linear'], ['zoom'], 8, 1, 14, 2.5],
                    'line-dasharray': [3, 2],
                },
            },
            // neviditelná výplň KÚ – jen aby šlo na malém zoomu kliknout do katastru
            { id: 'ku-fill', type: 'fill', source: 'parcely', 'source-layer': 'ku', maxzoom: 13, paint: { 'fill-opacity': 0 } },
            {
                id: 'vybrana-fill', type: 'fill', source: 'vybrana',
                paint: { 'fill-color': '#e8590c', 'fill-opacity': 0.25 },
            },
            {
                id: 'vybrana-line', type: 'line', source: 'vybrana',
                paint: { 'line-color': '#e8590c', 'line-width': 3.5 },
            },
            {
                id: 'parcely-label', type: 'symbol', source: 'parcely', 'source-layer': 'parcely_popisky',
                minzoom: 17,
                layout: {
                    'text-field': ['get', 'cislo'],
                    'text-font': ['Open Sans Semibold'],
                    'text-size': ['interpolate', ['linear'], ['zoom'], 17, 10, 20, 14],
                },
                paint: { 'text-color': '#2b2b2b', 'text-halo-color': '#ffffff', 'text-halo-width': 1.4 },
            },
            {
                id: 'ku-label', type: 'symbol', source: 'parcely', 'source-layer': 'ku_popisky',
                maxzoom: 15,
                layout: {
                    'text-field': ['get', 'nazev'],
                    'text-font': ['Open Sans Semibold'],
                    'text-size': ['interpolate', ['linear'], ['zoom'], 9, 11, 14, 15],
                },
                paint: { 'text-color': '#a61e4d', 'text-halo-color': '#ffffff', 'text-halo-width': 2 },
            },
        ],
    },
});

map.addControl(new maplibregl.NavigationControl({ visualizePitch: false }), 'bottom-right');
map.addControl(new maplibregl.ScaleControl({ unit: 'metric' }), 'bottom-right');

// ---------------------------------------------------------------------------
// Start: souhrn dat, výchozí výřez, seznam KÚ, případně parcela z URL
// ---------------------------------------------------------------------------

// Data se načítají hned, nezávisle na mapě (pohyb kamery jde volat i před načtením stylu).
init();

async function init() {
    const parcelFromUrl = new URLSearchParams(location.search).get('parcela');
    renderLegend();
    try {
        const [summary, areas] = await Promise.all([getJson('/api/stav'), getJson('/api/ku')]);
        state.areas = areas;
        const date = summary.importovano ? new Date(summary.importovano).toLocaleDateString('cs-CZ') : '?';
        document.getElementById('status').textContent =
            `${fmt(summary.pocet_parcel)} parcel · ${summary.pocet_ku} katastrálních území · `
            + `${summary.pocet_obci} obcí · data RÚIAN ČÚZK, import ${date}`;
        if (!parcelFromUrl && !location.hash.includes('mapa=') && summary.bbox) {
            map.fitBounds(summary.bbox, { padding: 30, duration: 0 });
        }
    } catch (e) {
        document.getElementById('status').textContent = 'Chyba: ' + e.message;
    }
    updateZoomHint();
    // Sdílitelný odkaz ?parcela=ID otevře rovnou detail parcely
    if (parcelFromUrl) {
        selectParcel(Number(parcelFromUrl), { fly: true });
    }
}

/**
 * Počká, až styl mapy vytvoří zdroje (do zdroje "vybrana" jde zapisovat až potom).
 * Pozor: map.isStyleLoaded() tu nepoužívám – vrací false i ve chvíli, kdy se jen načítají dlaždice.
 */
async function styleReady() {
    while (!map.getSource('vybrana')) {
        await new Promise((resolve) => map.once('styledata', resolve));
    }
}

map.on('zoomend', updateZoomHint);

function updateZoomHint() {
    document.getElementById('zoom-hint').hidden = map.getZoom() >= PARCEL_FULL_ZOOM - 0.5;
}

// ---------------------------------------------------------------------------
// Interakce s mapou: hover a klik
// ---------------------------------------------------------------------------

map.on('mousemove', 'parcely-fill', (e) => {
    const id = e.features[0]?.id;
    if (id === state.hoveredId) return;
    setHover(id);
    map.getCanvas().style.cursor = 'pointer';
});
map.on('mouseleave', 'parcely-fill', () => {
    setHover(null);
    map.getCanvas().style.cursor = '';
});

function setHover(id) {
    if (state.hoveredId !== null) {
        map.setFeatureState({ source: 'parcely', sourceLayer: 'parcely', id: state.hoveredId }, { hover: false });
    }
    state.hoveredId = id ?? null;
    if (state.hoveredId !== null) {
        map.setFeatureState({ source: 'parcely', sourceLayer: 'parcely', id: state.hoveredId }, { hover: true });
    }
}

map.on('click', (e) => {
    const parcel = map.queryRenderedFeatures(e.point, { layers: ['parcely-fill'] })[0];
    if (parcel) {
        selectParcel(parcel.id);
        return;
    }
    // Na malém zoomu klik do katastrálního území přiblíží na celé KÚ
    const ku = map.queryRenderedFeatures(e.point, { layers: ['ku-fill'] })[0];
    if (ku) {
        const area = state.areas.find((a) => a.kod === ku.properties.kod);
        if (area) map.fitBounds(area.bbox, { padding: 40 });
    }
});

// ---------------------------------------------------------------------------
// Výběr parcely a panel s detailem
// ---------------------------------------------------------------------------

async function selectParcel(id, { fly = false } = {}) {
    state.selectedId = id;
    const panel = document.getElementById('panel');
    const content = document.getElementById('panel-content');
    panel.hidden = false;
    content.innerHTML = '<div class="loading">Načítám parcelu…</div>';

    const url = new URL(location.href);
    url.searchParams.set('parcela', String(id));
    history.replaceState(null, '', url);

    try {
        const p = await getJson('/api/parcely/' + id);
        if (state.selectedId !== id) return; // mezitím uživatel klikl jinam
        await styleReady();
        map.getSource('vybrana').setData({ type: 'Feature', geometry: p.geometrie, properties: {} });
        content.innerHTML = renderParcel(p);
        if (fly && p.geometrie) {
            map.fitBounds(geometryBounds(p.geometrie), { padding: { top: 60, bottom: 60, left: 60, right: 420 }, maxZoom: 18 });
        }
    } catch (e) {
        content.innerHTML = `<div class="loading">Parcelu se nepodařilo načíst: ${escapeHtml(e.message)}</div>`;
    }
}

document.getElementById('panel-close').addEventListener('click', () => {
    document.getElementById('panel').hidden = true;
    state.selectedId = null;
    map.getSource('vybrana').setData(emptyGeoJson());
    const url = new URL(location.href);
    url.searchParams.delete('parcela');
    history.replaceState(null, '', url);
});

function renderParcel(p) {
    const druhColor = DRUHY[p.druh_pozemku.kod]?.[1] ?? '#ccc';
    const vymera = p.vymera_m2 === null ? '–'
        : fmt(p.vymera_m2) + ' m²' + (p.vymera_m2 >= 10000 ? ` (${(p.vymera_m2 / 10000).toLocaleString('cs-CZ', { maximumFractionDigits: 2 })} ha)` : '');

    let html = `
        <h2>${escapeHtml(p.cislo)}</h2>
        <div class="subtitle">k.ú. ${escapeHtml(p.katastralni_uzemi.nazev)} (${p.katastralni_uzemi.kod})
            ${p.obec ? '· obec ' + escapeHtml(p.obec.nazev) : ''}<br>${escapeHtml(p.typ)}</div>
        <div class="facts">
            <div class="fact"><div class="label">Výměra</div><div class="value">${vymera}</div></div>
            <div class="fact"><div class="label">Druh pozemku</div>
                <div class="value"><span class="swatch" style="background:${druhColor}"></span>${escapeHtml(p.druh_pozemku.nazev ?? '–')}</div></div>
            ${p.zpusob_vyuziti ? `<div class="fact wide"><div class="label">Způsob využití</div>
                <div class="value">${escapeHtml(p.zpusob_vyuziti.nazev)}</div></div>` : ''}
        </div>`;

    if (p.zpusoby_ochrany.length) {
        html += `<h3>Způsob ochrany</h3><div class="chips">
            ${p.zpusoby_ochrany.map((o) => `<span class="chip">${escapeHtml(o.nazev)}</span>`).join('')}</div>`;
    }

    if (p.bpej.length) {
        html += `<h3>Bonitované půdně ekologické jednotky (BPEJ)</h3>
            <table class="simple"><tr><th>Kód BPEJ</th><th>Klimatický region</th><th class="num">Výměra</th></tr>
            ${p.bpej.map((b) => `<tr><td>${escapeHtml(formatBpej(b.kod))}</td><td>${escapeHtml(b.kod?.[0] ?? '')}</td>
                <td class="num">${fmt(b.vymera)} m²</td></tr>`).join('')}</table>`;
    }

    if (p.stavby.length) {
        html += '<h3>Stavby na parcele</h3>';
        for (const s of p.stavby) {
            const title = s.adresy.length ? s.adresy.join('; ')
                : (s.cisla_domovni ? `${s.cast_obce ?? ''} č. ${s.cisla_domovni}` : s.typ);
            const meta = [s.zpusob_vyuziti, s.dokonceni && `dokončeno ${s.dokonceni}`,
                s.pocet_podlazi && `${s.pocet_podlazi} podl.`, s.pocet_bytu && `${s.pocet_bytu} bytů`,
                s.zastavena_plocha_m2 && `${fmt(s.zastavena_plocha_m2)} m² zastavěno`].filter(Boolean).join(' · ');
            html += `<div class="building"><div class="addr">${escapeHtml(title)}</div><div class="meta">${escapeHtml(meta)}</div></div>`;
        }
    }

    html += `<h3>Údaje</h3><dl class="kv">
        <dt>ID parcely (ISKN)</dt><dd>${p.id}</dd>
        <dt>Platnost od</dt><dd>${p.plati_od ? new Date(p.plati_od).toLocaleDateString('cs-CZ') : '–'}</dd>
        ${p.definicni_bod ? `<dt>Souřadnice</dt><dd>${p.definicni_bod[1].toFixed(6)}, ${p.definicni_bod[0].toFixed(6)}</dd>` : ''}
        </dl>`;

    html += `<h3>Odkazy</h3><div class="links">
        <a href="${p.odkazy.nahlizeni_kn}" target="_blank" rel="noopener">Nahlížení do KN (vlastníci, LV)</a>
        ${p.odkazy.mapy_cz ? `<a class="secondary" href="${p.odkazy.mapy_cz}" target="_blank" rel="noopener">Letecký snímek na Mapy.cz</a>` : ''}
        </div>
        <p class="note">Vlastníky a list vlastnictví otevřená data RÚIAN neobsahují –
        jsou dostupné v Nahlížení do katastru nemovitostí.</p>`;
    return html;
}

/** BPEJ 31000 se píše jako 3.10.00 (klimatický region . hlavní půdní jednotka . svažitost/expozice a hloubka). */
function formatBpej(kod) {
    if (!kod || kod.length !== 5) return kod ?? '';
    return `${kod[0]}.${kod.slice(1, 3)}.${kod.slice(3)}`;
}

// ---------------------------------------------------------------------------
// Vyhledávání
// ---------------------------------------------------------------------------

const searchInput = document.getElementById('search');
const resultsList = document.getElementById('search-results');
let searchTimer = null;
let searchResults = [];
let activeIndex = -1;

searchInput.addEventListener('input', () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(runSearch, 200); // debounce – nehledat při každém stisku klávesy
});

searchInput.addEventListener('keydown', (e) => {
    if (resultsList.hidden) return;
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        activeIndex = (activeIndex + (e.key === 'ArrowDown' ? 1 : -1) + searchResults.length) % searchResults.length;
        renderResults();
    } else if (e.key === 'Enter') {
        e.preventDefault();
        pickResult(searchResults[Math.max(activeIndex, 0)]);
    } else if (e.key === 'Escape') {
        resultsList.hidden = true;
    }
});

document.addEventListener('click', (e) => {
    if (!e.target.closest('.search')) resultsList.hidden = true;
});

async function runSearch() {
    const q = searchInput.value.trim();
    if (q.length < 1) {
        resultsList.hidden = true;
        return;
    }
    try {
        searchResults = await getJson('/api/hledat?q=' + encodeURIComponent(q));
    } catch {
        searchResults = [];
    }
    activeIndex = searchResults.length ? 0 : -1;
    renderResults();
}

function renderResults() {
    resultsList.hidden = false;
    if (!searchResults.length) {
        resultsList.innerHTML = '<li class="empty">Nic nenalezeno. Zkuste např. „1854/42“ nebo „Jičín 2371“.</li>';
        return;
    }
    resultsList.innerHTML = searchResults.map((r, i) =>
        `<li data-i="${i}" class="${i === activeIndex ? 'active' : ''}">${escapeHtml(r.nazev)}<small>${escapeHtml(r.popis)}</small></li>`,
    ).join('');
    resultsList.querySelectorAll('li').forEach((li) =>
        li.addEventListener('click', () => pickResult(searchResults[Number(li.dataset.i)])));
}

function pickResult(r) {
    if (!r) return;
    resultsList.hidden = true;
    if (r.typ === 'ku') {
        map.fitBounds(r.bbox, { padding: 40 });
    } else {
        selectParcel(r.id, { fly: true });
    }
}

// ---------------------------------------------------------------------------
// Ovládací prvky: podklad, barvy, katastrální mapa
// ---------------------------------------------------------------------------

document.querySelectorAll('[data-basemap]').forEach((btn) => btn.addEventListener('click', () => {
    const key = btn.dataset.basemap;
    if (key === state.basemap) return;
    state.basemap = key;
    document.querySelectorAll('[data-basemap]').forEach((b) => b.classList.toggle('active', b === btn));
    // zdroj nejde "přepnout", vyměníme vrstvu i zdroj a vrstvu vložíme zpět pod parcely
    map.removeLayer('basemap');
    map.removeSource('basemap');
    map.addSource('basemap', { type: 'raster', tileSize: 256, ...BASEMAPS[key] });
    map.addLayer({ id: 'basemap', type: 'raster', source: 'basemap' }, 'parcely-fill');
    // na leteckém snímku jsou hranice lépe vidět žlutě (jako v katastrálních aplikacích)
    map.setPaintProperty('parcely-line', 'line-color', key === 'orto' ? '#ffd43b' : '#6b5a48');
    applyFillMode();
}));

document.getElementById('toggle-colors').addEventListener('change', applyFillMode);

function applyFillMode() {
    const colored = document.getElementById('toggle-colors').checked;
    let opacity;
    if (!colored) opacity = fillOpacity(0.01, 0.01, 0.35);
    else if (state.basemap === 'orto') opacity = fillOpacity(0.35, 0.18, 0.6);
    else opacity = fillOpacity(0.55, 0.4, 0.75);
    map.setPaintProperty('parcely-fill', 'fill-color', colored ? druhColorExpr : '#ffffff');
    map.setPaintProperty('parcely-fill', 'fill-opacity', opacity);
    document.getElementById('legend').hidden = !colored;
}

document.getElementById('toggle-kn').addEventListener('change', (e) => {
    map.setLayoutProperty('kn', 'visibility', e.target.checked ? 'visible' : 'none');
});

function renderLegend() {
    document.getElementById('legend').innerHTML = Object.values(DRUHY)
        .map(([name, color]) => `<div><span class="swatch" style="background:${color}"></span>${name}</div>`)
        .join('');
}

// ---------------------------------------------------------------------------
// Pomocné funkce
// ---------------------------------------------------------------------------

async function getJson(url) {
    const res = await fetch(url);
    const body = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(body.chyba ?? `HTTP ${res.status}`);
    return body;
}

/**
 * Průhlednost výplně: plynule podle zoomu, zvýrazněná pod kurzorem (feature-state hover).
 * MapLibre vyžaduje, aby "zoom" byl jen v nejvyšší úrovni výrazu, proto je "case" uvnitř zastávek.
 */
function fillOpacity(atLowZoom, atHighZoom, hovered) {
    const hover = ['boolean', ['feature-state', 'hover'], false];
    return ['interpolate', ['linear'], ['zoom'],
        10, ['case', hover, hovered, atLowZoom],
        16, ['case', hover, hovered, atHighZoom]];
}

function emptyGeoJson() {
    return { type: 'FeatureCollection', features: [] };
}

function geometryBounds(geometry) {
    const polygons = geometry.type === 'Polygon' ? [geometry.coordinates] : geometry.coordinates;
    const b = [Infinity, Infinity, -Infinity, -Infinity];
    for (const poly of polygons) for (const [x, y] of poly[0]) {
        b[0] = Math.min(b[0], x); b[1] = Math.min(b[1], y);
        b[2] = Math.max(b[2], x); b[3] = Math.max(b[3], y);
    }
    return b;
}

function fmt(n) {
    return n === null || n === undefined ? '–' : Number(n).toLocaleString('cs-CZ');
}

function escapeHtml(s) {
    return String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}
