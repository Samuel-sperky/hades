/**
 * Snímka a meranie plochy Hadesa v headless Chrome — bez tokenu v príkaze.
 *
 * Appka je za `auth.ui`. Skript si HADES_UI_TOKEN prečíta z .env SÁM a pridá ho
 * ako hlavičku len na vlastný origin (127.0.0.1:8080); nikdy ho nevypisuje.
 * Browser pane v tomto prostredí snímky nevie — toto áno.
 *
 *   node tools/dev/shot.mjs --url "/?s=dnes" --out docs/screens/x.png
 *        [--w 1440] [--h 900] [--dpr 1] [--theme dark|light] [--wait 2500] [--full]
 *        [--eval "JS výraz"] [--evalFile cesta.js] [--storage '{"kľúč":"hodnota"}']
 *
 * --eval / --evalFile sa vyhodnotí v stránke po načítaní (smie byť async výraz,
 * napr. IIFE) a jeho výsledok ide do JSON na stdout — tak sa meria DOM a
 * computed style. Na stdout ide jeden riadok JSON: { url, status, title,
 * loadMs, consoleErrors, failedRequests, overflowX, eval }.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import puppeteer from 'puppeteer-core';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const ORIGIN = `http://127.0.0.1:${process.env.HADES_PORT || 8080}`;
const args = {};
for (let i = 2; i < process.argv.length; i++) {
    const a = process.argv[i];
    if (!a.startsWith('--')) continue;
    const next = process.argv[i + 1];
    if (next === undefined || next.startsWith('--')) args[a.slice(2)] = true;
    else { args[a.slice(2)] = next; i++; }
}

function token() {
    const env = (process.env.HADES_UI_TOKEN || '').trim();
    if (env) return env;
    const line = fs.readFileSync(path.join(ROOT, '.env'), 'utf8').split(/\r?\n/).find((l) => l.startsWith('HADES_UI_TOKEN='));
    return line ? line.slice('HADES_UI_TOKEN='.length).trim().replace(/^["']|["']$/g, '') : '';
}

const chrome = [
    process.env.CHROME_PATH,
    'C:/Program Files/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
].find((p) => p && fs.existsSync(p));
if (!chrome) { console.error('Chrome ani Edge som nenašiel (nastav CHROME_PATH).'); process.exit(2); }

const tok = token();
if (!tok) { console.error('Chýba HADES_UI_TOKEN v .env.'); process.exit(2); }

const browser = await puppeteer.launch({ executablePath: chrome, headless: true, args: ['--no-first-run', '--hide-scrollbars'] });
try {
    const page = await browser.newPage();
    await page.setViewport({ width: Number(args.w || 1440), height: Number(args.h || 900), deviceScaleFactor: Number(args.dpr || 1) });
    await page.setRequestInterception(true);
    const failed = [];
    page.on('request', (req) => {
        let own = false;
        try { own = new URL(req.url()).origin === ORIGIN; } catch { /* data: a pod. */ }
        req.continue(own ? { headers: { ...req.headers(), 'X-Hades-Ui-Token': tok } } : {}).catch(() => {});
    });
    page.on('requestfailed', (req) => { if (!req.url().startsWith('ws')) failed.push(req.url().replace(ORIGIN, '') + ' ' + (req.failure()?.errorText || '')); });
    page.on('response', (res) => { if (res.status() >= 400) failed.push(res.url().replace(ORIGIN, '') + ' ' + res.status()); });
    const errors = [];
    page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text().slice(0, 300)); });
    page.on('pageerror', (e) => errors.push('pageerror: ' + String(e.message).slice(0, 300)));

    const storage = { ...(args.theme ? { 'hades.theme': String(args.theme) } : {}), ...(args.storage ? JSON.parse(args.storage) : {}) };
    if (Object.keys(storage).length) {
        await page.evaluateOnNewDocument((s) => { for (const [k, v] of Object.entries(s)) localStorage.setItem(k, v); }, storage);
    }

    const url = ORIGIN + (String(args.url || '/').startsWith('/') ? args.url || '/' : '/' + args.url);
    const t0 = Date.now();
    const res = await page.goto(url, { waitUntil: 'load', timeout: 45000 });
    const loadMs = Date.now() - t0;
    await new Promise((r) => setTimeout(r, Number(args.wait || 2500)));

    let evalResult;
    const code = args.evalFile ? fs.readFileSync(String(args.evalFile), 'utf8') : args.eval;
    if (code) {
        try { evalResult = await page.evaluate(`(async () => (${code}))()`); } catch (e) { evalResult = { error: String(e.message).slice(0, 400) }; }
    }
    const overflowX = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    if (args.out) {
        fs.mkdirSync(path.dirname(path.resolve(String(args.out))), { recursive: true });
        await page.screenshot({ path: String(args.out), fullPage: !!args.full });
    }
    console.log(JSON.stringify({
        url: url.replace(ORIGIN, ''), status: res ? res.status() : null, title: await page.title(), loadMs,
        consoleErrors: errors.slice(0, 10), failedRequests: failed.slice(0, 10), overflowX, eval: evalResult,
    }));
} finally {
    await browser.close();
}
