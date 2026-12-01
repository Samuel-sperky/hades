/**
 * Hades — Sieť: malé priehľadné okno bez rámu, ktoré ukáže IBA sieť poznatkov
 * a indikátor, že Hades žije. Spúšťa ho ikona „Hades" na ploche
 * (`bin/install-net-shortcut.ps1`), alebo `npm run net`.
 *
 * Je to druhý, samostatný vstup vedľa plnej appky (`main.js`), nie jej režim:
 * plná appka má lištu ako WebContentsView, tray, skratku a offline automat, a
 * nič z toho sa s priehľadným oknom nekamaráti. Tu je jedno BrowserWindow,
 * ktoré načíta tú istú stránku v holom režime `/?bare=1` (mind.blade.php,
 * public/js/mind/bare.js, public/css/bare.css).
 *
 * BEZPEČNOSŤ — rovnaký model ako main.js (prečítaj si jeho hlavičku):
 *   - token `HADES_UI_TOKEN` číta LEN tento main proces (prostredie, inak `.env`
 *     v koreni projektu) a pridáva ho ako hlavičku `X-Hades-Ui-Token` v sieťovej
 *     vrstve okna, iba na vlastný origin. Do URL, rendereru, logu ani zástupcu sa
 *     nedostane; žiadny lokálny proxy nevzniká.
 *   - renderer je sandbox bez Node, navigácia mimo originu sa nedeje, nové okná nie.
 *
 * ŠTART SERVERA: keď `/up` neodpovedá, okno ukáže „prebúdzam" a spustí
 * `docker compose up -d` v koreni projektu (keď Docker engine nebeží, najprv
 * Docker Desktop). Dvojklik na ikonu JE súhlas človeka so spustením — preto tu
 * nie je dialóg ako v `docker.js` plnej appky, ktorá sa ponúka sama pri štarte.
 * Príkazy sú pole argumentov a `spawn(…, { shell: false })`.
 */

'use strict';

const { app, BrowserWindow, ipcMain, session, shell, screen } = require('electron');
const { spawn } = require('node:child_process');
const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');

const APP_ROOT = path.resolve(__dirname, '..');
const PORT = Number(process.env.HADES_PORT || 8080);
const ORIGIN = `http://127.0.0.1:${PORT}`;
const START_URL = `${ORIGIN}/?bare=1&s=graf`;
const TOKEN_HEADER = 'X-Hades-Ui-Token';
const PARTITION = 'persist:hades-net';
const ICON = path.join(__dirname, 'assets', 'hades-net.ico');
const DOCKER_DESKTOP = path.join(process.env.ProgramFiles || 'C:\\Program Files', 'Docker', 'Docker', 'Docker Desktop.exe');

// Vlastná identita: bez nej by druhý vstup zdieľal userData (a s ním zámok
// single-instance) s plnou appkou `main.js` — jedna by druhú nepustila.
app.setName('hades-net');
app.setPath('userData', path.join(app.getPath('appData'), 'hades-net'));
app.setAppUserModelId('sk.sperky.hades.net');

let win = null;

/* ── Token ─────────────────────────────────────────────────────────────── */

/** Koreň projektu, v ktorom leží `.env` (prepísateľný cez `HADES_ROOT`). */
function projectRoot() {
    const fromEnv = (process.env.HADES_ROOT || '').trim();
    return fromEnv !== '' ? path.resolve(fromEnv) : APP_ROOT;
}

/**
 * `HADES_UI_TOKEN` z prostredia, inak z `.env` projektu. Hodnota sa nikam
 * nevypisuje — ani pri chybe (hláška hovorí len meno premennej).
 */
function readUiToken() {
    const fromEnv = (process.env.HADES_UI_TOKEN || '').trim();
    if (fromEnv !== '') return fromEnv;
    let raw;
    try {
        raw = fs.readFileSync(path.join(projectRoot(), '.env'), 'utf8');
    } catch {
        return null;
    }
    const line = raw.split(/\r?\n/).find((l) => l.startsWith('HADES_UI_TOKEN='));
    if (!line) return null;
    const value = line.slice('HADES_UI_TOKEN='.length).trim().replace(/^["']|["']$/g, '');
    return value !== '' ? value : null;
}

function isOwnOrigin(url) {
    try {
        return new URL(url).origin === ORIGIN;
    } catch {
        return false;
    }
}

/** Hlavička s tokenom len na vlastný origin (port presne), cudzím sa zmaže. */
function installTokenInjection(ses, token) {
    ses.webRequest.onBeforeSendHeaders((details, callback) => {
        const headers = { ...details.requestHeaders };
        for (const name of Object.keys(headers)) {
            if (name.toLowerCase() === TOKEN_HEADER.toLowerCase()) delete headers[name];
        }
        if (isOwnOrigin(details.url)) headers[TOKEN_HEADER] = token;
        callback({ requestHeaders: headers });
    });
}

/* ── Server a Docker ───────────────────────────────────────────────────── */

/** Beží Hades? `/up` je Laravel health route (bez tokenu, bez DB). */
function serverUp(timeout = 2500) {
    return new Promise((resolve) => {
        const req = http.get(`${ORIGIN}/up`, { timeout }, (res) => {
            res.resume();
            resolve(res.statusCode === 200);
        });
        req.on('timeout', () => req.destroy());
        req.on('error', () => resolve(false));
    });
}

/** Spustí príkaz bez shellu, vráti exit kód (null pri chybe spustenia). */
function run(cmd, args, opts = {}) {
    return new Promise((resolve) => {
        let child;
        try {
            child = spawn(cmd, args, { shell: false, windowsHide: true, stdio: 'ignore', ...opts });
        } catch {
            resolve(null);
            return;
        }
        child.on('error', () => resolve(null));
        child.on('exit', (code) => resolve(code));
    });
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function waitFor(check, totalMs, stepMs) {
    const until = Date.now() + totalMs;
    while (Date.now() < until) {
        if (await check()) return true;
        await sleep(stepMs);
    }
    return false;
}

/** Docker engine dostupný? (`docker info` končí 0 len keď démon beží.) */
async function dockerReady() {
    return (await run('docker', ['info'])) === 0;
}

/**
 * Prebudí server. Každý krok hlási do okna (`say`). Vráti true, keď `/up`
 * odpovedá; false s poslednou hláškou v okne, keď nie.
 */
async function wakeServer(say) {
    if (!(await dockerReady())) {
        if (!fs.existsSync(DOCKER_DESKTOP)) {
            say('Docker nebeží a Docker Desktop som nenašiel.', 'error');
            return false;
        }
        say('Spúšťam Docker Desktop…');
        spawn(DOCKER_DESKTOP, [], { detached: true, stdio: 'ignore', shell: false }).unref();
        if (!(await waitFor(dockerReady, 180000, 3000))) {
            say('Docker Desktop sa do 3 minút nerozbehol.', 'error');
            return false;
        }
    }

    say('Spúšťam kontajnery Hadesa…');
    const code = await run('docker', ['compose', 'up', '-d'], { cwd: projectRoot() });
    if (code !== 0) {
        say(`docker compose up skončil s kódom ${code}.`, 'error');
        return false;
    }

    say('Čakám, kým Hades odpovie…');
    if (!(await waitFor(() => serverUp(), 120000, 2000))) {
        say('Kontajnery bežia, ale Hades do 2 minút neodpovedal.', 'error');
        return false;
    }
    return true;
}

/* ── Okno ──────────────────────────────────────────────────────────────── */

const BOUNDS_FILE = () => path.join(app.getPath('userData'), 'bounds.json');

function loadBounds() {
    const def = { width: 1100, height: 720 };
    try {
        const b = JSON.parse(fs.readFileSync(BOUNDS_FILE(), 'utf8'));
        if (![b.x, b.y, b.width, b.height].every(Number.isFinite)) return def;
        // Okno musí sedieť aspoň čiastočne na niektorom existujúcom displeji.
        const visible = screen.getAllDisplays().some(({ workArea: w }) =>
            b.x < w.x + w.width - 80 && b.x + b.width > w.x + 80 && b.y >= w.y - 10 && b.y < w.y + w.height - 40);
        return visible
            ? { x: b.x, y: b.y, width: Math.max(480, b.width), height: Math.max(320, b.height), alwaysOnTop: b.pinned === true }
            : def;
    } catch {
        return def;
    }
}

function saveBounds() {
    if (!win || win.isDestroyed() || win.isMinimized()) return;
    try {
        // Pri maximalizovanom okne sa uloží jeho bežná poloha, nie celá obrazovka.
        const bounds = win.isMaximized() ? win.getNormalBounds() : win.getBounds();
        fs.mkdirSync(app.getPath('userData'), { recursive: true });
        fs.writeFileSync(BOUNDS_FILE(), JSON.stringify({ ...bounds, pinned: win.isAlwaysOnTop() }));
    } catch { /* poloha okna nie je dôvod na pád */ }
}

/** Stav okna pre lištu stránky (bare.js): vždy navrchu, maximalizované. */
function sendState() {
    if (!win || win.isDestroyed()) return;
    win.webContents.send('hades-net:state', { pinned: win.isAlwaysOnTop(), maximized: win.isMaximized() });
}

/** Úvodná obrazovka počas prebúdzania — to isté sklo, žiadna sieť. */
function splashHtml() {
    return `<!doctype html><html lang="sk"><head><meta charset="utf-8"><title>Hades</title>
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'">
<style>
html{background:transparent}
body{margin:0;height:100vh;display:grid;place-items:center;overflow:hidden;
 background:linear-gradient(160deg,rgba(10,16,26,.62),rgba(6,10,18,.74));
 border:1px solid rgba(140,200,255,.16);border-radius:14px;box-sizing:border-box;
 font:11px/1.6 "Cascadia Code",Consolas,ui-monospace,monospace;letter-spacing:.08em;color:#cfe9ff;
 -webkit-app-region:drag;user-select:none}
.box{text-align:center}
.dot{width:9px;height:9px;border-radius:50%;margin:0 auto 14px;background:#f2c76b;box-shadow:0 0 10px #f2c76b;
 animation:b 1.6s ease-in-out infinite}
.error .dot{background:#ff6b81;box-shadow:0 0 10px #ff6b81;animation:none}
h1{font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.24em;margin:0 0 6px}
#msg{color:rgba(190,220,245,.6)}
@keyframes b{50%{opacity:.4}}
</style></head><body><div class="box" id="box"><div class="dot"></div><h1>Hades</h1><div id="msg">Hľadám Hadesa…</div></div></body></html>`;
}

function say(text, kind) {
    if (!win || win.isDestroyed()) return;
    const js = `document.getElementById('msg').textContent=${JSON.stringify(text)};`
        + `document.getElementById('box').className=${JSON.stringify(kind === 'error' ? 'box error' : 'box')};`;
    win.webContents.executeJavaScript(js).catch(() => {});
}

function createWindow(token) {
    const ses = session.fromPartition(PARTITION);
    installTokenInjection(ses, token);
    // Stránka nič z toho nepotrebuje (žiadna kamera, notifikácie…).
    ses.setPermissionRequestHandler((_wc, _perm, cb) => cb(false));

    win = new BrowserWindow({
        ...loadBounds(),
        minWidth: 480,
        minHeight: 320,
        title: 'Hades — Sieť',
        icon: ICON,
        frame: false,
        transparent: true,
        backgroundColor: '#00000000',
        hasShadow: false,
        resizable: true,
        autoHideMenuBar: true,
        show: false,
        webPreferences: {
            partition: PARTITION,
            preload: path.join(__dirname, 'net-preload.js'),
            contextIsolation: true,
            sandbox: true,
            nodeIntegration: false,
            webviewTag: false,
            spellcheck: false,
        },
    });
    win.setMenu(null);

    const wc = win.webContents;
    wc.on('will-navigate', (event) => {
        if (isOwnOrigin(event.url)) return;
        event.preventDefault();
        if (/^https?:/i.test(event.url)) shell.openExternal(event.url);
    });
    wc.on('will-redirect', (event) => {
        if (!isOwnOrigin(event.url)) event.preventDefault();
    });
    wc.setWindowOpenHandler(() => ({ action: 'deny' }));
    // Ctrl+R obnoví, F12 nástroje — bez menu by inak neexistovali.
    wc.on('before-input-event', (event, input) => {
        if (input.type !== 'keyDown') return;
        const key = input.key.toLowerCase();
        if (input.control && key === 'r') { event.preventDefault(); wc.reload(); }
        else if (key === 'f12') { event.preventDefault(); wc.toggleDevTools({ mode: 'detach' }); }
        else if (input.control && key === 'w') { event.preventDefault(); win.close(); }
    });

    win.once('ready-to-show', () => win.show());
    win.on('maximize', sendState);
    win.on('unmaximize', sendState);
    win.on('close', saveBounds);
    win.on('closed', () => { win = null; });
    return win;
}

async function boot() {
    const token = readUiToken();
    createWindow(token || '');
    await win.loadURL('data:text/html;charset=utf-8,' + encodeURIComponent(splashHtml()));

    if (!token) {
        say('Chýba HADES_UI_TOKEN v .env projektu.', 'error');
        return;
    }
    if (!(await serverUp()) && !(await wakeServer(say))) return;
    if (!win) return;
    say('Odomykám…');
    await win.loadURL(START_URL).catch(() => say('Stránku Hadesa sa nepodarilo načítať.', 'error'));
    shotForTest();
}

/**
 * Overovací háčik: `HADES_NET_SHOT=<cesta.png>` uloží po dosadnutí siete obsah
 * TOHTO okna (`capturePage`, s alfa kanálom — priehľadnosť je v PNG vidieť)
 * a vedľa neho `.json` so zmeraným stavom stránky. Nezachytáva nič mimo okna.
 * Bez premennej sa nedeje nič.
 */
function shotForTest() {
    const out = (process.env.HADES_NET_SHOT || '').trim();
    if (out === '' || !win) return;
    setTimeout(async () => {
        if (!win) return;
        try {
            const img = await win.webContents.capturePage();
            fs.writeFileSync(out, img.toPNG());
            const probe = await win.webContents.executeJavaScript(`(() => {
                const s = document.getElementById('bare-status');
                const shown = [...document.body.children].filter((e) => getComputedStyle(e).display !== 'none').map((e) => e.id || e.tagName);
                return { bare: document.documentElement.hasAttribute('data-bare'), state: s && s.dataset.state,
                    winButtons: !!window.hadesNet && document.querySelectorAll('#bare-win button').length,
                    text: s && s.textContent, nodes: window.HADES && window.HADES.S.nodes.length, shown,
                    bg: getComputedStyle(document.documentElement).backgroundColor, url: location.pathname + location.search };
            })()`);
            const report = { out, size: img.getSize(), ...probe };

            // Druhý záber: skutočný klik myšou (sendInputEvent, nie volanie JS) na
            // najprepojenejší uzol → detail uzla a jeho prepojenia.
            const target = await win.webContents.executeJavaScript(`(() => {
                const H = window.HADES, S = H && H.S;
                if (!S) return null;
                const deg = new Map();
                for (const e of S.edges) for (const id of [e.source_id, e.target_id]) deg.set(id, (deg.get(id) || 0) + 1);
                const n = S.nodes.filter((m) => m.type !== 'core' && Number.isFinite(m.x))
                    .sort((a, b) => (deg.get(b.id) || 0) - (deg.get(a.id) || 0))[0];
                if (!n) return null;
                return { id: n.id, label: n.label, degree: deg.get(n.id) || 0,
                    x: Math.round(S.w / 2 + S.cam.x + n.x * S.cam.k), y: Math.round(S.h / 2 + S.cam.y + n.y * S.cam.k) };
            })()`);
            if (target) {
                const { x, y } = target;
                win.webContents.sendInputEvent({ type: 'mouseMove', x, y });
                await sleep(300);
                win.webContents.sendInputEvent({ type: 'mouseDown', x, y, button: 'left', clickCount: 1 });
                win.webContents.sendInputEvent({ type: 'mouseUp', x, y, button: 'left', clickCount: 1 });
                await sleep(3500);
                const img2 = await win.webContents.capturePage();
                const out2 = out.replace(/\.png$/i, '') + '-detail.png';
                fs.writeFileSync(out2, img2.toPNG());
                report.detail = await win.webContents.executeJavaScript(`(() => {
                    const p = document.getElementById('node-panel');
                    return { target: ${JSON.stringify(target)}, panelOpen: !p.classList.contains('hidden'),
                        label: document.getElementById('node-label').textContent,
                        neighbors: document.querySelectorAll('#node-neighbors .chip').length,
                        actionsHidden: getComputedStyle(document.querySelector('#node-panel .node-actions')).display === 'none' };
                })()`);
            }
            const json = JSON.stringify(report);
            fs.writeFileSync(out.replace(/\.png$/i, '') + '.json', json);
            process.stdout.write('HADES_NET_SHOT ' + json + '\n');
        } catch (e) {
            process.stdout.write('HADES_NET_SHOT failed ' + e.message + '\n');
        }
    }, Number(process.env.HADES_NET_SHOT_DELAY || 9000));
}

/* ── Most z rendereru: len ovládanie okna ─────────────────────────────── */

const ACTIONS = {
    close: () => win.close(),
    minimize: () => win.minimize(),
    maximize: () => (win.isMaximized() ? win.unmaximize() : win.maximize()),
    pin: () => { win.setAlwaysOnTop(!win.isAlwaysOnTop()); sendState(); saveBounds(); },
    state: () => sendState(),
};

ipcMain.on('hades-net:window', (event, action) => {
    if (!win || event.sender !== win.webContents) return;
    if (Object.prototype.hasOwnProperty.call(ACTIONS, action)) ACTIONS[action]();
});

if (!app.requestSingleInstanceLock()) {
    app.quit();
} else {
    app.on('second-instance', () => {
        if (!win) return;
        if (win.isMinimized()) win.restore();
        win.show();
        win.focus();
    });
    app.whenReady().then(boot);
    app.on('window-all-closed', () => app.quit());
}
