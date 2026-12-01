# KONTRAKT — Dokončenie Hadesa: backend, UX, UI (1. 12. 2026)

Stav: **NÁVRH, čaká na schválenie.** Pred schválením sa nič nestavia a žiadny
agent sa nespúšťa (globálne pravidlo: fan-out až po schválení plánu s odhadom).

## 1. Cieľ

Prejsť celý projekt a dotiahnuť ho: zrýchliť a spevniť backend, dokončiť UX
(praktické používanie všetkých plôch) a zjednotiť UI. Práca je rozdelená na tri
workplany, každý najviac 10 agentov, s odstupňovanými modelmi kvôli spendu.

## 2. Zmerané východisko (1. 12. 2026, pred behom, bez agentov)

Appka beží (7 kontajnerov), logy za posledné 2 h bez chýb, testy 636 OK / 45
preskočených. Korpus: 3 211 uzlov · ~15 300 hrán · 2 674 embeddingov.

| # | Nález | Meranie |
|---|---|---|
| N1 | **Embeddingy sa nevytvárajú od 19. 8.** `mind:embed` existuje, ale nie je v pláne (`routes/console.php`). Ollama aj `bge-m3` sú dostupné. | 655 z 3 211 uzlov (20 %) bez vektora; sémantický recall ich nevidí |
| N2 | **`/api/mind` je ťažký.** Hrany nesú polia, ktoré graf nekreslí (`created_at` 397 kB). | live 2,17 MB / ~520 ms; all 3,59 MB / ~890 ms |
| N3 | **Statické súbory bez cache a kompresie** na priamom 8080 (bez `Cache-Control`, `ETag`, gzip). | `mind.css` 358 kB pri každom načítaní, z toho 207 kB sú komentáre; `public/js` 2,4 MB |
| N4 | **Studený štart workerov.** Prvé volanie po reštarte je rádovo pomalšie; `bootstrap/cache` nemá config ani route cache. | `/api/nodes/<id>` 1,5–6 s vs 12 ms; `/api/hygiene` 2,8 s vs 108 ms; MCP `tools/list` 2,9 s |
| N5 | **Bezpečnosť.** `composer audit`: 31 hlásení v 8 balíkoch, z toho kritické v `laravel/framework`. `APP_DEBUG=true` a `APP_ENV=local` na appke tunelovanej cez ngrok. MCP token je v adrese (`/mcp?token=…`), takže končí v logoch a konfigurácii. | 31 hlásení; token v URL |
| N6 | **Log bez rotácie.** `LOG_STACK=single`. | `laravel.log` 46 MB |
| N7 | **MCP nástroje sa v session nenačítali** („listing tools failed"), hoci `tools/list` vnútorne odpovedá (21 nástrojov, 27 kB). | príčina nezistená |
| N8 | **Hygiena pamäte** (`mind:hygiene`). | raw-prompt 18 · tag-sprawl 54 · duplicate 13 · oversized 68 · misfiled 20 · stub 58 · orphan 26 · slug 8 |
| N9 | **Electron: zoznam NEOVERENÉ** (`electron/README.md`): skratka do chatu, notifikácie, rozlíšenie „dobehol / zaparkoval", inštalátor. | neoverené proti živej appke |

Čo je už hotové a NIE JE v rozsahu: okno „Hades — Sieť" (ikona na ploche), zápis
relácií Claude Code + Codex a jeho opravy, zlúčenie worktree projektov.
Posledné meranie endpointov obrazoviek (7. 9.) nenašlo N+1 ani pomalý dopyt —
to sa neopakuje, rieši sa len N2 a N4.

Pre UX a UI **zatiaľ nie sú zmerané nálezy** (okrem N3 a N9). Preto majú
workplany B a C ako prvý krok lacný audit meraním a stavbári dostanú až jeho
zoznam — neplatí sa stavba naslepo.

## 3. Rozsah

### ÁNO
- Workplan A — backend, dáta, bezpečnosť (nálezy N1–N8).
- Workplan B — UX všetkých plôch: `/` (8 obrazoviek), `/chat`, `/console`,
  plná desktopová appka (N9), okno Sieť.
- Workplan C — UI: konzistencia dizajnu, váha CSS, svetlá/tmavá téma, kontrast.

### NIE
- Zmena schémy DB bez zálohy a mimo toho, čo si vyžiada N1/N2 (indexy áno).
- Mazanie alebo zlučovanie uzlov pamäte automaticky: N8 dodá **zoznam na
  rozhodnutie**, automaticky sa opravia len triedy, ktoré nič nestrácajú.
- Výmena tokenov/kľúčov (nové kľúče nastavuje vlastník).
- Plošný upgrade závislostí; len opravy kritických a vysokých hlásení.
- Inštalátor a podpis kódu Electronu (viazne na právach prostredia).
- Build step pre vizualizáciu (zostáva bez buildu; N3 sa rieši servírovaním).

## 4. Rozhodnutia (predvolené, dajú sa zmeniť pred schválením)

- **R1 — vzhľad plnej appky:** zostáva značka Hades (amethyst + zlato, Geist),
  štýl Šperky Reporting má len okno Sieť. Workplan C teda zjednocuje a čistí,
  **neprekresľuje** appku do Šperky Reporting. *(Opačné rozhodnutie = iný,
  väčší rozsah C, odhad +1,5–2,5 M.)*
- **R2 — poradie:** A → audit B/C → B → C. A má zmerané nálezy, takže ide prvý.
- **R3 — vetva:** `feat/hades-redesign` (už na nej je dnešná práca), push po
  zelených testoch, nikdy `main`.
- **R4 — modely:** stavba a logika zdedený model; audit, dokumentácia a
  mechanické úpravy `sonnet`; finálny review `effort: high`.
- **R5 — reštarty:** kontajner `app` reštartuje iba orchestrátor medzi vlnami
  (zmena `.php`/Blade sa bez reštartu neprejaví); agenti nereštartujú.

## 5. Workplany

Súbory sú medzi agentmi jednej vlny disjunktné. Každý agent končí meraním
„pred / po" a testom, ktorý na starom kóde padá (zmena logiky = test).

### Workplan A — Backend, dáta, bezpečnosť (8 agentov)

| Agent | Úloha | Súbory | Hotové, keď | Model |
|---|---|---|---|---|
| A1 | Embeddingy: `mind:embed --stale` do plánu, doplniť 655 uzlov, test, že nový uzol dostane vektor do ďalšieho behu | `routes/console.php`, `EmbedNodes`, `EmbeddingService`, test | 0 uzlov bez vektora; test | default |
| A2 | Odľahčiť `/api/mind`: len polia, ktoré klient číta (overiť v `public/js/mind`), `ETag`/304 | `GraphService`, `MindController`, klient `api.js`, test | live ≤ 1,0 MB a ≤ 250 ms; graf kreslí rovnako | default |
| A3 | Statické súbory: cache hlavičky + kompresia aj na priamom 8080, verzia v adrese proti zastaraniu | `docker/Caddyfile`, `docker-compose.yml`, Blade `<link>/<script>` | opakované načítanie = 304 alebo z cache; prenos CSS/JS ≥ −70 % | default |
| A4 | Studený štart: config/route/event cache pri štarte kontajnera, zahriatie workerov, zdokumentovať s opcache | `docker/php/*`, compose `command` | prvé volanie po reštarte ≤ 400 ms | default |
| A5 | Bezpečnosť: opraviť kritické a vysoké hlásenia `composer audit`, `APP_DEBUG` na tuneli, MCP token aj hlavičkou, rotácia logu (daily, 14 dní) | `composer.*`, `config/logging.php`, auth middleware, `.env.example` | 0 kritických/vysokých; debug vypnutý na tuneli; log rotuje | default |
| A6 | MCP spoľahlivosť (N7): prečo klient hlási „listing tools failed", čas `tools/list`, časové limity | `McpController`, middleware | príčina pomenovaná a opravená alebo doložená mimo Hadesa | default |
| A7 | Hygiena (N8): bezpečné automatické opravy (titulky „raw-prompt" zo zápisu relácií, strojové slugy), ostatné ako zoznam na rozhodnutie | `TranscriptIngestService`, `MindHygiene`, report v `docs/` | raw-prompt z ingestu 0; zoznam ostatných | sonnet |
| A8 | Review celého diffu A proti kontraktu + **security prehliadka** (auth, tunel, MCP) | — (číta) | nálezy opravené | default, effort high |

### Workplan B — UX (najviac 9 agentov)

| Agent | Úloha | Model |
|---|---|---|
| B0 | **Audit meraním** všetkých plôch (DOM, časy, klávesnica, prázdne/chybové/načítavacie stavy, 375 px) → zoznam nálezov s prioritou a súbormi; vychádza z `docs/audit/01–05` a overí, čo z nich ešte platí | sonnet |
| B1 | `/` obrazovky Dnes · Denník · Knižnica: nálezy B0 | default |
| B2 | `/` obrazovky Rozhodnutia · Runy · Kontrola · Smernica: nálezy B0 | default |
| B3 | Graf v plnej appke: prvé vykreslenie (kostra počas načítania 2 MB), hľadanie → zaostrenie uzla | default |
| B4 | `/chat`: nálezy B0 | default |
| B5 | `/console` (Charón): nálezy B0 | default |
| B6 | Plná desktopová appka: overiť a opraviť body NEOVERENÉ (N9) proti živej appke | default |
| B7 | Okno Sieť: legenda oblastí s filtrom, nápoveda ovládania, drobnosti z B0 | default |
| B8 | Review diffu B + preklik v prehliadači so snímkami | default, effort high |

B1–B7 sa spustia len pre plochy, kde B0 nájde nález s prioritou vysoká/stredná.

### Workplan C — UI (najviac 7 agentov)

| Agent | Úloha | Model |
|---|---|---|
| C0 | **Audit meraním**: tokeny mimo škály, natvrdo písané farby/rozmery, kontrast svetlej a tmavej témy, rozdiely medzi `/`, `/chat`, `/console`; váha a duplicity v CSS | sonnet |
| C1 | `mind.css`: nálezy C0 (tokeny, duplicity) | default |
| C2 | `chat.css` + `console.css` + `charon.css`: zjednotenie s `mind.css` podľa C0 | default |
| C3 | Spoločné komponenty (tlačidlá, karty, tabuľky, čipy, prázdne stavy): jedna kresba na všetkých plochách | default |
| C4 | Svetlá téma a kontrast: opravy pod prahom AA z C0 | default |
| C5 | Dokumentácia dizajnu (`docs/BRAND-HADES.md`, `docs/dizajn.md`) podľa skutočného stavu | sonnet |
| C6 | Review diffu C + snímky všetkých plôch pred/po | default, effort high |

## 6. Odhad spendu

Projekt má veľký povinný kontext (`CLAUDE.md` ~25 k tokenov na agenta), preto
počítam stavbára na 200–320 k, audit/dokumentáciu na 120–200 k, review na 250–350 k.

| Časť | Agenti | Odhad | Navrhnutý strop |
|---|---:|---:|---:|
| Workplan A | 8 | 1,7–2,2 M | 2,5 M |
| Audity B0 + C0 | 2 | 0,3–0,4 M | 0,5 M |
| Workplan B (bez B0) | do 8 | 1,6–2,2 M | 2,5 M |
| Workplan C (bez C0) | do 6 | 1,2–1,7 M | 2,0 M |
| **Spolu** | do 24 | **4,8–6,5 M** | 7,5 M |

Veľkosť **L** (orchestrácia cez Workflow). Čas: A približne 2–3 h, B a C po
2–3 h. **Úsporný variant (odporúčaný):** schváliť teraz A + oba audity
(strop **3,0 M**); B a C spustiť až s ich zmeranými zoznamami — rozsah stavby
sa tým zúži na to, čo audit naozaj nájde.

## 7. Akceptačné kritériá

1. Každý riadok tabuliek v §5 má splnené „Hotové, keď" s meraním pred/po.
2. Celý testovací balík zelený pred každým commitom; každá zmena logiky má test,
   ktorý na starom kóde padá.
3. UI zmeny overené v prehliadači, snímky v `docs/screens/`.
4. Žiadny token, heslo ani kľúč v commite, logu ani reporte.
5. Review A obsahuje security prehliadku; jej nálezy sú opravené alebo
   pomenované ako otvorené.
6. `CLAUDE.md`, `README.md` a tento kontrakt (§9 Výsledok) aktualizované.

## 8. Riziká

- Zmena tvaru `/api/mind` (A2) sa dotkne 31 modulov klienta — preto sa najprv
  overí, ktoré polia klient číta, a graf sa porovná pred/po.
- Upgrade `laravel/framework` (A5) môže zmeniť správanie; drží sa v rámci
  minor verzie a rozhoduje celý balík testov.
- A3/A4 menia štart kontajnerov; pri chybe ostáva pôvodný `docker-compose.yml`
  v gite a appka sa vráti jedným príkazom.
- Agenti jednej vlny pracujú v tom istom checkoute (Docker servuje koreň repa);
  kolíziám bráni disjunktné vlastníctvo súborov v §5.

## 9. Výsledok

*(doplní sa po behu)*
