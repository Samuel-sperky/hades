/* HOLÝ REŽIM (`/?bare=1`) — sieť poznatkov ako pavučina, živý stav a detail uzla.

   Nosí ho priehľadné okno desktopového spúšťača (`electron/net.js`, ikona Hades
   na ploche), ale je to obyčajná adresa, takže sa dá otvoriť aj v prehliadači.
   Server o ňom vie len toľko, že na `<html>` zapíše `data-bare` a pripojí
   `/css/bare.css` (mind.blade.php) — prepínač platí pred prvým rámcom. Ostatné
   moduly sa pýtajú `BARE`, nie adresy.

   Vzhľad je štýl appky Šperky Reporting (iOS, sklo 3.2 tmavej témy, systémové
   písmo), nie Hades konzola. Čo režim mení, je zámerne málo a všetko je tu alebo
   pri `BARE` v kóde:
     - plátno sa nemaľuje papierom, ale maže (render.js) — pod ním je sklo okna,
     - pod sieťou je pavučina: sústredné prehnuté kruhy a lúče okolo stredu
       rozloženia (`drawWeb`, volá render.js v svetových súradniciach),
     - hrany sú výraznejšie a striebristé (`S.opts.edgeAlpha` len v pamäti — do
       `localStorage` sa nič nezapisuje, plná appka si nechá svoje nastavenie),
     - popisky systémovým písmom (render.js `labelFace()`),
     - kamera nerezervuje miesto pre rail, hlavičku ani dok; len pre detail uzla,
     - téma je vždy tmavá a obrazovka vždy Graf (main.js).
   DOM appky zostáva celý (moduly si ho pri štarte hľadajú) — skrýva ho CSS.
   Detail uzla je ten istý `#node-panel` (panels.js `selectNode`) bez úprav,
   zápisov a návrhov: v tomto okne sa číta, nemení. */

import { S, ctx } from './state.js';
import { THEMES } from './theme.js';

export const BARE = document.documentElement.hasAttribute('data-bare');

/* Stav spojenia so serverom. `ws` hlási Pusher (`state_change` v ws.js),
   `api` je posledná odpoveď `/up`. Živé = oboje v poriadku. */
const st = { ws: 'connecting', api: true };
let el = null;
let pulseTimer = 0;

const WORDS = { live: 'Živé', connecting: 'Pripájam', offline: 'Offline' };

function level() {
    if (!st.api) return 'offline';
    if (st.ws === 'connected') return 'live';
    if (st.ws === 'unavailable' || st.ws === 'failed' || st.ws === 'disconnected') return 'offline';
    return 'connecting';
}

function fmt(n) {
    return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
}

function paint() {
    if (!el) return;
    const lv = level();
    el.dataset.state = lv;
    el.querySelector('.bs-word').textContent = WORDS[lv];
    el.querySelector('.bs-count').textContent = S.nodes.length
        ? fmt(S.nodes.length) + ' uzlov · ' + fmt(S.edges.length) + ' prepojení'
        : '';
    el.title = lv === 'live'
        ? 'Hades beží — živé spojenie so serverom'
        : lv === 'offline' ? 'Hades neodpovedá' : 'Pripájam sa k Hadesovi';
}

async function probe() {
    try {
        const res = await fetch('/up', { cache: 'no-store' });
        st.api = res.ok;
    } catch (e) {
        st.api = false;
    }
    paint();
}

/* ---------- pavučina ----------
   Kreslí sa v SVETOVÝCH súradniciach (render.js ju volá po `translate`/`scale`
   kamery), takže sa s grafom posúva aj zoomuje. Geometria je deterministická:
   lúče majú pevné uhly s malou odchýlkou zo seedu, kruhy sú medzi lúčmi
   prehnuté k stredu (kvadratická krivka), ako vlákna skutočnej siete. */
const WEB = { spokes: 16, rings: 9, sag: 0.11 };
let webKey = '';
let webPath = null;
let webSpokes = null;

function seeded(i) {
    const x = Math.sin(i * 12.9898 + 78.233) * 43758.5453;
    return x - Math.floor(x);
}

function buildWeb(cx, cy, R) {
    const ang = [];
    for (let i = 0; i < WEB.spokes; i++) {
        ang.push((i / WEB.spokes) * Math.PI * 2 + (seeded(i) - 0.5) * 0.16 - Math.PI / 2);
    }
    const spokes = new Path2D();
    for (const a of ang) {
        spokes.moveTo(cx, cy);
        spokes.lineTo(cx + Math.cos(a) * R, cy + Math.sin(a) * R);
    }
    const rings = new Path2D();
    for (let r = 1; r <= WEB.rings; r++) {
        const rr = R * Math.pow(r / WEB.rings, 0.92);
        for (let i = 0; i < ang.length; i++) {
            const a0 = ang[i];
            const a1 = ang[(i + 1) % ang.length] + (i + 1 === ang.length ? Math.PI * 2 : 0);
            const j0 = rr * (1 + (seeded(r * 31 + i) - 0.5) * 0.05);
            const j1 = rr * (1 + (seeded(r * 31 + ((i + 1) % ang.length)) - 0.5) * 0.05);
            const x0 = cx + Math.cos(a0) * j0, y0 = cy + Math.sin(a0) * j0;
            const x1 = cx + Math.cos(a1) * j1, y1 = cy + Math.sin(a1) * j1;
            const am = (a0 + a1) / 2;
            const rm = ((j0 + j1) / 2) * Math.cos((a1 - a0) / 2) * (1 - WEB.sag);
            if (i === 0) rings.moveTo(x0, y0);
            rings.quadraticCurveTo(cx + Math.cos(am) * rm, cy + Math.sin(am) * rm, x1, y1);
        }
    }
    webPath = rings;
    webSpokes = spokes;
}

export function drawWeb(L) {
    const b = L && L.bbox;
    if (!b || !Number.isFinite(b.minX)) return;
    const cx = (b.minX + b.maxX) / 2, cy = (b.minY + b.maxY) / 2;
    const R = 0.62 * Math.hypot(b.maxX - b.minX, b.maxY - b.minY) / 2 + 40;
    const key = [cx, cy, R].map((v) => Math.round(v)).join(',');
    if (key !== webKey) { webKey = key; buildWeb(cx, cy, R); }
    const invK = 1 / S.cam.k;
    ctx.save();
    ctx.lineWidth = 0.7 * invK;
    ctx.strokeStyle = 'rgba(200, 214, 240, 0.10)';
    ctx.stroke(webSpokes);
    ctx.strokeStyle = 'rgba(200, 214, 240, 0.075)';
    ctx.stroke(webPath);
    ctx.restore();
}

/* ---------- okno ---------- */

const ICONS = {
    pin: 'M 12 3.6 L 15.4 7 L 13.9 8.5 L 16.6 13.2 L 14.4 15.4 L 9.7 12.7 L 8.2 14.2 L 4.8 10.8 Z M 6.3 16.8 L 3.6 19.5',
    min: 'M 5.5 12 H 18.5',
    max: 'M 6 6 H 18 V 18 H 6 Z',
    restore: 'M 8.5 5.5 H 18.5 V 15.5 M 5.5 8.5 H 15.5 V 18.5 H 5.5 Z',
    close: 'M 6.5 6.5 L 17.5 17.5 M 17.5 6.5 L 6.5 17.5',
};
const svg = (d) => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' + d + '"/></svg>';

function windowControls(win, bar) {
    const box = document.createElement('div');
    box.id = 'bare-win';
    box.innerHTML = '<button type="button" class="pin" aria-pressed="false" aria-label="Vždy navrchu" title="Vždy navrchu">' + svg(ICONS.pin) + '</button>'
        + '<button type="button" class="min" aria-label="Minimalizovať" title="Minimalizovať">' + svg(ICONS.min) + '</button>'
        + '<button type="button" class="max" aria-label="Maximalizovať" title="Maximalizovať">' + svg(ICONS.max) + '</button>'
        + '<button type="button" class="close" aria-label="Zavrieť" title="Zavrieť">' + svg(ICONS.close) + '</button>';
    const pin = box.querySelector('.pin');
    const max = box.querySelector('.max');
    pin.onclick = () => win.pin();
    box.querySelector('.min').onclick = () => win.minimize();
    max.onclick = () => win.maximize();
    box.querySelector('.close').onclick = () => win.close();
    // Dvojklik na pás = maximalizovať / obnoviť, ako pri každom okne Windows.
    bar.addEventListener('dblclick', (e) => { if (!e.target.closest('button')) win.maximize(); });
    win.onState((s) => {
        pin.setAttribute('aria-pressed', s.pinned ? 'true' : 'false');
        pin.title = s.pinned ? 'Vždy navrchu — zapnuté' : 'Vždy navrchu';
        max.innerHTML = svg(s.maximized ? ICONS.restore : ICONS.max);
        max.title = max.ariaLabel = s.maximized ? 'Obnoviť' : 'Maximalizovať';
        document.documentElement.toggleAttribute('data-maximized', !!s.maximized);
        if (s.glass) applyGlass(s.glass);
    });
    return box;
}

/* ---------- lišta: Späť, hľadanie, priehľadnosť ----------
   Navigácia ide cez tlačidlá appky, ktoré v holom režime len nevidno: `#btn-up`
   (o úroveň von, panels/sim) a `#cmdk-trigger` (paleta hľadania). Žiadny nový
   import zo sim.js / cmdk.js — tie bare.js importujú samy (kruh modulov). */

function backChip() {
    const chip = document.createElement('button');
    chip.type = 'button';
    chip.id = 'bare-back';
    chip.hidden = true;
    chip.innerHTML = '<span class="bb-arrow" aria-hidden="true">‹</span><span class="bb-label"></span>';
    chip.onclick = () => { const up = document.getElementById('btn-up'); if (up) up.click(); };
    const update = () => {
        const path = window.HADES && typeof window.HADES.currentPath === 'function' ? window.HADES.currentPath() : null;
        const crumbs = path ? path.crumbs : [];
        chip.hidden = crumbs.length < 2;
        if (chip.hidden) return;
        const here = crumbs[crumbs.length - 1].label;
        chip.querySelector('.bb-label').textContent = here;
        chip.title = 'Späť: ' + crumbs[crumbs.length - 2].label + ' (Backspace)';
        chip.setAttribute('aria-label', 'Späť z ' + here + ' na ' + crumbs[crumbs.length - 2].label);
    };
    // Breadcrumb appky je skrytý, ale appka ho prepisuje pri každej zmene úrovne.
    const crumb = document.getElementById('breadcrumb');
    if (crumb) new MutationObserver(update).observe(crumb, { childList: true, subtree: true, characterData: true });
    setTimeout(update, 0);
    return chip;
}

function searchPill() {
    const b = document.createElement('button');
    b.type = 'button';
    b.id = 'bare-search';
    b.title = 'Hľadať uzol (Ctrl K)';
    b.innerHTML = svg('M 10.4 4.2 a 6.2 6.2 0 1 0 0.01 0 Z M 14.9 14.9 L 20.3 20.3')
        + '<span class="bs-q">Hľadať</span><kbd>Ctrl K</kbd>';
    b.onclick = () => { const t = document.getElementById('cmdk-trigger'); if (t) t.click(); };
    return b;
}

/* Priehľadnosť skla: Priehľadné (predvolené) · Sklo · Plné. V desktopovom okne ju
   pamätá main proces (bounds.json, localStorage okna sa pri štarte maže),
   v prehliadači localStorage. Mení len podfarbenie skla, nie text ani sieť. */
const GLASS = [['clear', 'Priehľadné'], ['glass', 'Sklo'], ['solid', 'Plné']];

function applyGlass(level) {
    const ok = GLASS.some(([k]) => k === level) ? level : 'clear';
    document.documentElement.dataset.glass = ok;
    document.querySelectorAll('#bare-glass button').forEach((btn) => {
        btn.setAttribute('aria-pressed', btn.dataset.glass === ok ? 'true' : 'false');
    });
}

function glassControl(win) {
    const box = document.createElement('div');
    box.id = 'bare-glass';
    box.setAttribute('role', 'group');
    box.setAttribute('aria-label', 'Priehľadnosť okna');
    box.innerHTML = GLASS.map(([k, label]) => '<button type="button" data-glass="' + k + '">' + label + '</button>').join('');
    box.querySelectorAll('button').forEach((btn) => {
        btn.onclick = () => {
            applyGlass(btn.dataset.glass);
            if (win && typeof win.setGlass === 'function') win.setGlass(btn.dataset.glass);
            else { try { localStorage.setItem('hades.bare.glass', btn.dataset.glass); } catch (e) { /* súkromné okno */ } }
        };
    });
    let start = 'clear';
    if (!win) { try { start = localStorage.getItem('hades.bare.glass') || 'clear'; } catch (e) { /* nič */ } }
    setTimeout(() => applyGlass(start), 0);
    return box;
}

/* Úchyt v pravom dolnom rohu: priehľadné okno sa za okraj ťahať nedá, takže
   zmenu veľkosti robí main proces (net.js) z posunu ukazovateľa. Stránka mu
   posiela `screenX/screenY` začiatku, pohybu (najviac raz za snímku) a konca. */
function resizeGrip(win) {
    const grip = document.createElement('div');
    grip.id = 'bare-grip';
    grip.title = 'Zmeniť veľkosť';
    grip.setAttribute('aria-hidden', 'true');
    let raf = 0;
    let last = null;
    grip.addEventListener('pointerdown', (e) => {
        if (e.button !== 0 || document.documentElement.hasAttribute('data-maximized')) return;
        e.preventDefault();
        grip.setPointerCapture(e.pointerId);
        win.resizeStart(e.screenX, e.screenY);
    });
    grip.addEventListener('pointermove', (e) => {
        if (!grip.hasPointerCapture(e.pointerId)) return;
        last = [e.screenX, e.screenY];
        if (raf) return;
        raf = requestAnimationFrame(() => { raf = 0; if (last) win.resizeMove(last[0], last[1]); });
    });
    const end = (e) => {
        if (!grip.hasPointerCapture(e.pointerId)) return;
        grip.releasePointerCapture(e.pointerId);
        cancelAnimationFrame(raf);
        raf = 0;
        win.resizeEnd(e.screenX, e.screenY);
    };
    grip.addEventListener('pointerup', end);
    grip.addEventListener('pointercancel', end);
    return grip;
}

/* ---------- technické údaje uzla ----------
   Do detailu uzla (`#node-panel`, plní ho panels.js) pridá blok „Technické"
   s presnými hodnotami: ID, typ, oblasť, oddelenie, počet prepojení (stupeň
   v aktuálnom grafe), sila a časy, ak ich uzol nesie. Hodnoty sú monospace,
   blok je iOS grouped list. Spúšťa ho zmena výberu (MutationObserver nad
   názvom uzla), takže panels.js sa nemení. */
function techRows(n) {
    let degree = 0;
    for (const e of S.edges) if (e.source_id === n.id || e.target_id === n.id) degree++;
    const area = n.area_id != null && S.areas.get(n.area_id);
    const dept = n.department_id != null && S.departments.get(n.department_id);
    const when = (v) => {
        if (!v) return null;
        const d = new Date(v);
        return Number.isNaN(d.getTime()) ? null : d.toLocaleString('sk', { dateStyle: 'short', timeStyle: 'short' });
    };
    return [
        ['ID', '#' + n.id],
        ['Typ', n.type],
        ['Oblasť', area && area.name],
        ['Oddelenie', dept && dept.name],
        ['Prepojení', fmt(degree)],
        ['Sila', n.strength != null ? Number(n.strength).toFixed(2) : null],
        ['Zdroj', n.source],
        ['Vytvorené', when(n.created_at)],
        ['Naposledy aktívne', when(n.last_activated_at || n.updated_at)],
    ].filter(([, v]) => v != null && v !== '' && v !== false);
}

function wireTech() {
    const label = document.getElementById('node-label');
    const meta = document.getElementById('node-meta');
    if (!label || !meta) return;
    const box = document.createElement('dl');
    box.id = 'bare-tech';
    const head = document.createElement('h3');
    head.textContent = 'Technické';
    meta.after(head, box);
    const render = () => {
        const n = S.selected;
        box.innerHTML = '';
        if (!n) return;
        for (const [k, v] of techRows(n)) {
            const dt = document.createElement('dt');
            dt.textContent = k;
            const dd = document.createElement('dd');
            dd.textContent = v;
            box.append(dt, dd);
        }
    };
    new MutationObserver(render).observe(label, { childList: true, characterData: true, subtree: true });
}

export function setupBare() {
    if (!BARE) return;
    wireTech();

    // Hrany sú v pavučine nosič obrazu: striebristé, výraznejšie a bez tlmenia
    // podľa hustoty (`_densOff`, edges.js) — inak by na celej mape v hustých
    // oblastiach zmizli práve prepojenia, kvôli ktorým sa okno otvára. Len v pamäti.
    S.opts = Object.assign({}, S.opts, { edgeAlpha: 1.9, labelAlpha: 1 });
    S._densOff = true;
    THEMES.dark.edge = '214,224,242';
    THEMES.dark.gridAlpha = 0;   // bodkovaná mriežka by sa bila s pavučinou

    const bar = document.createElement('div');
    bar.id = 'bare-bar';
    const brand = document.createElement('div');
    brand.id = 'bare-title';
    brand.textContent = 'Hades';
    el = document.createElement('div');
    el.id = 'bare-status';
    el.setAttribute('role', 'status');
    el.setAttribute('aria-live', 'polite');
    el.innerHTML = '<span class="bs-dot" aria-hidden="true"></span>'
        + '<span class="bs-word"></span>'
        + '<span class="bs-count"></span>';
    const left = document.createElement('div');
    left.className = 'bare-left';
    left.append(brand, el);
    bar.appendChild(left);

    left.appendChild(backChip());
    const right = document.createElement('div');
    right.className = 'bare-right';
    right.append(searchPill(), glassControl(window.hadesNet));
    bar.appendChild(right);

    // Ovládanie okna len v desktopovom okne — most `hadesNet` dáva jeho preload
    // (electron/net-preload.js). V prehliadači tlačidlá nevzniknú.
    if (window.hadesNet) right.appendChild(windowControls(window.hadesNet, bar));
    document.body.appendChild(bar);
    const ci = document.getElementById('cmdk-input');
    if (ci) ci.placeholder = 'Hľadať uzol alebo playbook…';
    if (window.hadesNet && typeof window.hadesNet.resizeStart === 'function') {
        document.body.appendChild(resizeGrip(window.hadesNet));
    }

    document.addEventListener('hades:ws', (e) => { st.ws = e.detail; paint(); });
    // Pulz (nový uzol, aktivácia…) = dôkaz, že vedomie pracuje: bodka krátko blikne.
    document.addEventListener('hades:pulse', () => {
        el.classList.add('pulse');
        clearTimeout(pulseTimer);
        pulseTimer = setTimeout(() => el.classList.remove('pulse'), 900);
        paint();
    });

    paint();
    probe();
    setInterval(probe, 15000);
}
