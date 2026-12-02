import { clearLocal } from './filters.js';
import { closeNodePanel } from './panels.js';
import { draw } from './render.js';
import { buildSim, kickSim } from './sim.js';
import { S } from './state.js';
import { renderBreadcrumb, setFocus, updateHeaderMetrics } from './util.js';

/* ---------- načítanie grafu z /api/mind ----------

   Od 1. 12. 2026 si klient pýta ZBALENÝ tvar (`?f=2`): uzly a hrany neprídu ako
   pole objektov, ale ako tabuľka `{ cols, dict, time, fill, rows }` — názvy polí
   raz, opakované reťazce (type, kind, relation…) ako index do slovníka, časy
   ako unix sekundy. Dôvod sú bajty: pri 1 628 uzloch a 9 924 hranách (scope
   live) mal pôvodný tvar 2 167 kB, z toho 1 434 kB hrany, v ktorých sa 9 924×
   opakovalo `"source_id":`, `"created_at":"2026-…+02:00"` atď. Zbalený tvar má
   459 kB (scope all 3 594 → 771 kB) a nesie presne tie polia, ktoré moduly
   v public/js/mind čítajú (zoznam drží GraphService::NODE_FIELDS/EDGE_FIELDS).

   Klient MUSÍ zvládnuť oba tvary: JS je živý hneď, PHP až po reštarte kontajnera
   (opcache), takže tento kód istý čas beží proti serveru, ktorý `f` nepozná a
   vráti staré pole objektov. Preto `unpackTable()` pole len prepustí.

   ETag: server posiela `ETag` + `Cache-Control: private, no-cache`. Netreba tu
   robiť nič — prehliadač si telo uloží a pri ďalšom fetchi tej istej adresy pošle
   `If-None-Match` sám; pri zhode dostane 304 (13 ms, 0 B namiesto ~50 ms a
   459 kB) a tomuto kódu podá uložené telo ako bežnú 200. Vlastnú hlavičku
   `If-None-Match` sem NEPRIDÁVAŤ: fetch by tým prepol do režimu, kde 304 vidí
   skript a telo si musí pamätať sám. */

// Verzia zbaleného tvaru, ktorú tento klient vie čítať (GraphService::PACKED_FORMAT).
const GRAPH_FORMAT = 2;

/**
 * Tabuľka zo zbaleného tvaru → pole objektov v tom istom tvare, aký posielal
 * starý server. Pole (starý server alebo `?f` bez podpory) vráti bez zmeny.
 *
 * Časové stĺpce (`time`) prídu ako unix sekundy a menia sa na ISO reťazec, lebo
 * všetci čitatelia (`ts()`, `when()`, `timeAgo()`) robia `new Date(iso)`. Vyjde
 * tvar s `Z` namiesto `+02:00` — ten istý okamih, len iný zápis; nikto z nich
 * reťazec nekrája.
 */
export function unpackTable(table) {
    if (Array.isArray(table)) return table;
    if (!table || !Array.isArray(table.cols) || !Array.isArray(table.rows)) {
        throw new Error('Neznámy tvar tabuľky grafu');
    }

    const cols = table.cols;
    const width = cols.length;
    const dicts = cols.map((c) => (table.dict && table.dict[c]) || null);
    const isTime = cols.map((c) => Array.isArray(table.time) && table.time.includes(c));
    const fill = table.fill || null;

    const out = new Array(table.rows.length);
    for (let r = 0; r < out.length; r++) {
        const row = table.rows[r];
        const o = {};
        for (let i = 0; i < width; i++) {
            let v = row[i];
            if (dicts[i]) v = dicts[i][v];
            else if (isTime[i] && v !== null) v = new Date(v * 1000).toISOString();
            o[cols[i]] = v;
        }
        if (fill) Object.assign(o, fill); // polia s rovnakou hodnotou pre každý riadok (description: null)
        out[r] = o;
    }

    return out;
}

/**
 * Jediné miesto, ktoré volá /api/mind — štart (main.js) aj reload. Vracia
 * odpoveď s `nodes` a `edges` vždy ako polia objektov, nech prišli v ktoromkoľvek
 * tvare. Pri chybe HTTP alebo nečitateľnom tele hádže; volajúci rozhodne, čo s tým.
 */
export async function fetchGraph(scope) {
    const res = await fetch('/api/mind?scope=' + encodeURIComponent(scope) + '&f=' + GRAPH_FORMAT);
    if (!res.ok) throw new Error('HTTP ' + res.status);
    const data = await res.json();
    data.nodes = unpackTable(data.nodes);
    data.edges = unpackTable(data.edges);

    return data;
}

// Znovunačítanie grafu bez straty pozícií existujúcich uzlov
export let reloadSeq = 0;
export async function reloadGraph() {
    const seq = ++reloadSeq;
    try {
        const data = await fetchGraph(S.graphScope);
        if (seq !== reloadSeq) return; // medzitým beží novší reload — táto odpoveď je zastaraná

        S.areas = new Map(data.areas.map((a) => [a.id, a]));
        S.departments = new Map(data.departments.map((d) => [d.id, d]));

        const old = S.byId;
        S.nodes = data.nodes.map((n) => {
            const prev = old.get(n.id);
            return prev ? Object.assign(prev, n) : { ...n };
        });
        S.byId = new Map(S.nodes.map((n) => [n.id, n]));

        S.edges = data.edges
            .filter((e) => S.byId.has(e.source_id) && S.byId.has(e.target_id))
            .map((e) => ({ ...e, source: S.byId.get(e.source_id), target: S.byId.get(e.target_id) }));

        if (S.selected && !S.byId.has(S.selected.id)) closeNodePanel();
        if (S.focus.areaId && !S.areas.has(S.focus.areaId)) setFocus(null, null);
        if (S.local && !S.byId.has(S.local.rootId)) clearLocal();
        S._localFor = null; // nové hrany — BFS množinu prepočítať

        buildSim();
        kickSim();
        updateHeaderMetrics();
        renderBreadcrumb();
        draw();
    } catch (e) { /* offline reload nevadí */ }
}
