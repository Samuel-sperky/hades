/**
 * Preload okna „Hades — Sieť" (net.js). Sandboxovaný, CommonJS (viď
 * electron/package.json). Stránke dáva jediné: zavrieť a minimalizovať okno
 * bez rámu — tlačidlá kreslí public/js/mind/bare.js, keď `hadesNet` existuje.
 * Žiadny token, žiadne súbory, žiadny iný kanál.
 */

'use strict';

const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('hadesNet', {
    close: () => ipcRenderer.send('hades-net:window', 'close'),
    minimize: () => ipcRenderer.send('hades-net:window', 'minimize'),
});
