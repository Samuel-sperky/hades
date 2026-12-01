/* HOLÝ REŽIM (`/?bare=1`) — iba sieť a indikátor, že Hades žije.

   Nosí ho priehľadné okno desktopového spúšťača (`electron/net.js`), ale je to
   obyčajná adresa, takže sa dá otvoriť aj v prehliadači. Server o ňom vie len
   toľko, že na `<html>` zapíše `data-bare` a pripojí `/css/bare.css`
   (mind.blade.php) — prepínač sa teda prejaví ešte pred prvým rámcom, nie až
   po dobehnutí JS. Všetky ostatné moduly sa pýtajú `BARE`, nie adresy.

   Čo režim mení, je zámerne málo a všetko je tu alebo pri `BARE` v kóde:
     - plátno sa nemaľuje papierom, ale maže (render.js) — pod ním je sklo okna,
     - popisky na plátne sú Geist Mono (render.js `labelFace()`),
     - kamera nerezervuje miesto pre rail, hlavičku ani bočné panely (layout.js),
     - téma je vždy tmavá a obrazovka vždy Graf (main.js).
   DOM appky zostáva celý (moduly si ho pri štarte hľadajú) — skrýva ho CSS. */

import { S } from './state.js';

export const BARE = document.documentElement.hasAttribute('data-bare');

/* Stav spojenia so serverom. `ws` hlási Pusher (`state_change` v ws.js),
   `api` je posledná odpoveď `/up`. Živé = oboje v poriadku. */
const st = { ws: 'connecting', api: true, pulses: 0 };
let el = null;
let pulseTimer = 0;

const WORDS = {
    live: 'živé',
    connecting: 'pripájam',
    offline: 'offline',
};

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
        ? fmt(S.nodes.length) + ' uzlov · ' + fmt(S.edges.length) + ' hrán'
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

export function setupBare() {
    if (!BARE) return;
    // Pás hore: za neho sa ťahá okno bez rámu (CSS `-webkit-app-region: drag`).
    const bar = document.createElement('div');
    bar.id = 'bare-bar';
    el = document.createElement('div');
    el.id = 'bare-status';
    el.setAttribute('role', 'status');
    el.setAttribute('aria-live', 'polite');
    el.innerHTML = '<span class="bs-dot" aria-hidden="true"></span>'
        + '<span class="bs-word"></span>'
        + '<span class="bs-count"></span>';
    bar.appendChild(el);

    // Ovládanie okna len v desktopovom okne — most `hadesNet` dáva jeho preload
    // (electron/net-preload.js). V prehliadači tlačidlá nevzniknú.
    const win = window.hadesNet;
    if (win) {
        const box = document.createElement('div');
        box.id = 'bare-win';
        const icon = (d) => '<svg viewBox="0 0 12 12" fill="none" stroke="currentColor" stroke-width="1.2" stroke-linecap="round" aria-hidden="true"><path d="' + d + '"/></svg>';
        box.innerHTML = '<button type="button" class="min" aria-label="Minimalizovať" title="Minimalizovať">' + icon('M 2.5 6 H 9.5') + '</button>'
            + '<button type="button" class="close" aria-label="Zavrieť" title="Zavrieť">' + icon('M 3 3 L 9 9 M 9 3 L 3 9') + '</button>';
        box.querySelector('.min').onclick = () => win.minimize();
        box.querySelector('.close').onclick = () => win.close();
        bar.appendChild(box);
    }
    document.body.appendChild(bar);

    document.addEventListener('hades:ws', (e) => { st.ws = e.detail; paint(); });
    // Pulz (nový uzol, aktivácia…) = dôkaz, že vedomie pracuje: bodka krátko blikne.
    document.addEventListener('hades:pulse', () => {
        st.pulses++;
        el.classList.add('pulse');
        clearTimeout(pulseTimer);
        pulseTimer = setTimeout(() => el.classList.remove('pulse'), 900);
        paint();
    });

    paint();
    probe();
    setInterval(probe, 15000);
}
