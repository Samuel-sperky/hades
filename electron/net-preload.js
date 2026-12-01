/**
 * Preload okna „Hades — Sieť" (net.js). Sandboxovaný, CommonJS (viď
 * electron/package.json). Stránke dáva jediné: ovládanie okna bez rámu
 * (vždy navrchu, minimalizovať, maximalizovať / obnoviť, zavrieť, zmena
 * veľkosti úchytom) a jeho stav.
 * Tlačidlá kreslí public/js/mind/bare.js, keď `hadesNet` existuje.
 * Žiadny token, žiadne súbory, žiadny iný kanál.
 */

'use strict';

const { contextBridge, ipcRenderer } = require('electron');

const send = (action, arg) => ipcRenderer.send('hades-net:window', action, arg);
// Do mainu ide len dvojica čísel, nič iné z udalosti.
const xy = (x, y) => ({ x: Number(x), y: Number(y) });

contextBridge.exposeInMainWorld('hadesNet', {
    pin: () => send('pin'),
    minimize: () => send('minimize'),
    maximize: () => send('maximize'),
    close: () => send('close'),
    /** Priehľadnosť skla: 'clear' | 'glass' | 'solid' (main ju overí a zapamätá). */
    setGlass: (level) => send('glass', String(level)),
    /** Úchyt v rohu: `screenX/screenY` ukazovateľa; rozmer počíta main (net.js `resizeMove`). */
    resizeStart: (x, y) => send('resize-start', xy(x, y)),
    resizeMove: (x, y) => send('resize-move', xy(x, y)),
    resizeEnd: (x, y) => send('resize-end', xy(x, y)),
    /** `fn({ pinned, maximized, glass })` — hneď po prihlásení a pri každej zmene. */
    onState: (fn) => {
        if (typeof fn !== 'function') return;
        ipcRenderer.on('hades-net:state', (_event, s) => fn({ pinned: !!s.pinned, maximized: !!s.maximized, glass: String(s.glass || 'clear') }));
        send('state');
    },
});
