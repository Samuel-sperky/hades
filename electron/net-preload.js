/**
 * Preload okna „Hades — Sieť" (net.js). Sandboxovaný, CommonJS (viď
 * electron/package.json). Stránke dáva jediné: ovládanie okna bez rámu
 * (vždy navrchu, minimalizovať, maximalizovať / obnoviť, zavrieť) a jeho stav.
 * Tlačidlá kreslí public/js/mind/bare.js, keď `hadesNet` existuje.
 * Žiadny token, žiadne súbory, žiadny iný kanál.
 */

'use strict';

const { contextBridge, ipcRenderer } = require('electron');

const send = (action) => ipcRenderer.send('hades-net:window', action);

contextBridge.exposeInMainWorld('hadesNet', {
    pin: () => send('pin'),
    minimize: () => send('minimize'),
    maximize: () => send('maximize'),
    close: () => send('close'),
    /** `fn({ pinned, maximized })` — hneď po prihlásení a pri každej zmene. */
    onState: (fn) => {
        if (typeof fn !== 'function') return;
        ipcRenderer.on('hades-net:state', (_event, s) => fn({ pinned: !!s.pinned, maximized: !!s.maximized }));
        send('state');
    },
});
