# MCP diagnostika — prečo session nevidela nástroje Hadesa (A6, 1. 12. 2026)

Nález N7 kontraktu `KONTRAKT-DOKONCENIE-2026-12-01.md`: server `hades` sa v Claude
Code pripojí, ale „listing tools failed", a zápisy cez MCP od septembra takmer ustali.

## 1. Príčina (jedna, v Hadesovi)

Nástroj `mind_today` nemá argumenty a jeho schéma bola napísaná ako
`'properties' => []`. PHP nerozlišuje prázdny zoznam od prázdnej mapy, takže do
odpovede `tools/list` odišlo `"properties":[]` namiesto `"properties":{}`.

Klient MCP validuje **celú** odpoveď `tools/list` naraz a `properties` musí byť
objekt. Jeden chybný nástroj tak zahodil všetkých 21 — `initialize` prešiel
(preto „connected" a preto session videla inštrukcie servera), zoznam nástrojov nie.

Chyba je v commite `1e3dd66` z **20. 8. 2026 10:13** („Make Dnes and Dennik say the
same thing to both readers"), ktorý `mind_today` pridal. `mind_overview` (tiež bez
argumentov) mal tú istú vec už skôr opravenú ručne cez `(object) []`, takže ide
o druhý výskyt tej istej triedy chyby.

## 2. Dôkazy

| Čo | Výsledok |
|---|---|
| Oficiálne MCP SDK 1.32.0 (`ListToolsResultSchema`) nad odpoveďou **pred** opravou | `tools.14.inputSchema.properties — Invalid input: expected record, received array` (index 14 = `mind_today`) |
| Skutočný klient SDK proti **živému** serveru cez `bin/hades-mcp-stdio.mjs` | `connect` OK za 204 ms · `listTools` **FAILED** s tou istou chybou · `callTool mind_overview` OK |
| To isté nad odpoveďou **po** oprave | `OK, 21 tools`; rozdiel odpovedí sú presne 2 bajty (`[]` → `{}`), veľkosť 27 465 B sa nemení |
| Skutočný klient SDK proti opravenému kódu (in-process, bez reštartu) | `listTools` OK 21 nástrojov (19 ms prvé, 3 ms ďalšie), `callTool mind_today` OK, `ping` OK |
| Táto session Claude Code (1. 12.) | „hades: connected, but listing tools failed" — zhoduje sa |

Časová os zápisov (`activations`, druhy `learn` / `activate` / `merge`, bez hromadných
importov 8.–10. 8.):

- do 20. 8. 2026 09:48 zapisovalo denne 2–10 rôznych sessions (3–20 zápisov denne),
- 20. 8. 10:13 commit s chybou,
- po ňom **ani jeden doložený zápis cez nástroj MCP**. Zvyšných 24 zápisov
  (24. 8. – 16. 9.) tvorí 18 zápisov dvoch sessions a 6 volaní bez `session_key`
  (31. 8. a 1. 9.; ich pôvod sa z databázy určiť nedá). Obe sessions som overil
  v ich prepisoch: majú 0 volaní `mcp__hades__mind_learn` a namiesto toho ručné
  JSON-RPC na `localhost:8080/mcp` (obchádzka cez HTTP). Jedna je vývojová session
  Hadesa (`00e9f774…`, 15 zápisov), druhá session v `C:\Aura\ovl-da-zliav`
  (`a7126648…`, 16. 9., 3 zápisy).
- Druh `skill-used` (7 v septembri, 2 v októbri, 14 v decembri) nevzniká cez MCP, ale
  zápisom relácií, preto ako jediný pokračoval.

Čísla z evidencie úlohy (689 / 2 072 / 14 / 2 / 0 / 14 za mesiac) sedia; augustových
2 072 je z väčšej časti import (8.–10. 8. spolu 1 892 zápisov s kľúčmi `hades-30…`,
`hades-ex…`), takže skutočný zlom nie je „september", ale 20. august.

Čo príčinou **nie je** (overené):

- autentifikácia: pripojenie aj `tools/call` s tokenom prechádzajú,
- čas: `tools/list` je statický zoznam, časový limit klienta (desiatky sekúnd) je ďaleko,
- zmeny z 31. 8. – 7. 9.: jediný commit v tom okne, ktorý sa dotkol kontroléra,
  middleware, trás, Caddy alebo mosta stdio, je `2b0bb3e` (1. 9.); zoznamu nástrojov
  pridal štyri argumenty s platnou schémou a texty popisov. Middleware
  `AuthenticateMcp` sa od 12. 8. nemenil. V tom čase už zoznam 12 dní neprechádzal,
- konfigurácia klienta: server je dostupný a odpovedá, chybná je odpoveď.

Logy kontajnera `app` za 48 h (kontajner beží 3 h, staršie riadky nemá): 17 riadkov
`/mcp` — dve dávky po 8 požiadavkách (16:08 a 16:27) a jedna o 17:44. `php artisan serve` do logu
nepíše stavové kódy, takže z neho sa zlyhanie u klienta vyčítať nedá — odpoveď mala
vždy 200, chybný bol jej obsah.

## 3. Čo sa opravilo (`app/Http/Controllers/McpController.php`)

1. `mind_today`: `'properties' => (object) []`.
2. **Poistka proti opakovaniu** — `clientSafeTools()` + `schemaForClient()`: `tools/list`
   už neposiela definície tak, ako sú napísané, ale cez jedno miesto, ktoré vynúti
   `inputSchema.type = "object"`, `properties` ako JSON objekt (aj prázdne, aj vnorené
   a v `items`), `required` ako zoznam (prázdne sa vypustí). Ďalší nástroj napísaný
   „po PHP" už zoznam nezhodí.
3. Drobné odchýlky od JSON-RPC 2.0 / Streamable HTTP (príčinou neboli):
   - telo `{}` alebo `[]` → chyba `-32600 Invalid Request` (predtým 202 bez tela, klient
     čakajúci odpoveď by čakal do timeoutu),
   - správa bez `method`, ale s `result`/`error` (odpoveď klienta) → 202 bez tela
     (predtým chyba `-32601` s cudzím `id`),
   - požiadavka bez `method` alebo s `method`, ktoré nie je reťazec → `-32600`
     (predtým `-32601 Method not found: `).

Testy: `tests/Feature/McpClientContractTest.php` (9 testov, 1 338 tvrdení). Na rozdiel
od `McpToolsTest` číta **surový JSON dekódovaný na objekty** — cez `->json()` je `{}`
aj `[]` to isté PHP pole, a preto chybu 103 dní žiadny test nevidel. Proti kontroléru
z `HEAD` padajú 4 z nich (schéma `mind_today`, prázdne telo, odpoveď klienta, chýbajúca
metóda); piaty (`the guard repairs…`) na starom kóde neexistuje metódu, ktorú volá.

## 4. Kontrola protokolu (Streamable HTTP, stav po oprave)

| Bod | Stav |
|---|---|
| `initialize` | 200, `application/json`, obálka JSON-RPC, `capabilities.tools` je `{}`, `serverInfo`, `instructions` |
| Vyjednanie verzie | pozná `2024-11-05`, `2025-03-26`, `2025-06-18`; na neznámu (aj `2025-11-25`) odpovie `2025-06-18` — podľa špecifikácie, SDK 1.32 to prijme |
| `notifications/initialized` | 202, prázdne telo |
| `GET /mcp` | 405 + `Allow: POST, DELETE` (server neponúka SSE; klient to berie ako „bez streamu") |
| `DELETE /mcp` | 204 |
| `Mcp-Session-Id` | nevydáva sa (server je bezstavový) — povolené |
| `ping` | `"result":{}` |
| Dávka | odpoveď je zoznam, notifikácie v nej odpoveď nemajú |
| Neznáma metóda | `-32601` (aj `resources/list`, `prompts/list` — server ich v capabilities nesľubuje) |
| Schémy 21 nástrojov | platné: `type: object`, `properties` objekt, `required` ⊆ `properties`, žiadne `null`, mená `[A-Za-z0-9_-]`, najdlhšie meno s predponou `mcp__hades__` sa zmestí do 64 znakov |

Vedomé odchýlky, ktoré som nechal (klienti ich znášajú, zmena by rozbila existujúce
správanie a testy):

- nevalidný JSON → HTTP 200 s `-32700` (špecifikácia pripúšťa aj 400),
- neznámy nástroj v `tools/call` → výsledok s `isError: true` (špecifikácia odporúča
  protokolovú chybu `-32602`); model text chyby dostane tak či tak,
- hlavičky `Accept`, `MCP-Protocol-Version` a `Origin` sa nekontrolujú.

## 5. Merania `tools/list`

| Meranie | Čas |
|---|---|
| In-process, prvá požiadavka čerstvého procesu (štart frameworku + zoznam) | 603–623 ms |
| In-process, ďalšie požiadavky | 0,8–5,5 ms (typicky 1 ms) |
| Živý server cez HTTP (`bin/hades-mcp-stdio.mjs`), zahriate workery, 16 volaní | medián 87 ms, max 180 ms |
| Živý server, prvé volanie po reštarte (východisko kontraktu, N4) | 2,9 s — nemerané znova, agenti kontajner nereštartujú |

Zoznam sám stojí ~1 ms; zvyšok je štart frameworku pri každej požiadavke pod
`php artisan serve` a studený worker (N4, agent A4). Oprava čas ani veľkosť nemení
(27 465 B pred aj po). Popisy nástrojov majú spolu 17 487 znakov; najdlhší
(`mind_runs`) má 2 044 znakov.

## 6. Čo má urobiť vlastník

1. **Reštart kontajnera `app`** (`docker compose restart app`) — bez neho beží starý
   kód (`opcache.validate_timestamps=0`). Podľa R5 to robí orchestrátor medzi vlnami.
2. V bežiacich sessions Claude Code server znovu pripojiť (`/mcp` → hades → Reconnect),
   alebo otvoriť novú session. Správne: 21 nástrojov `mcp__hades__mind_*` a žiadna
   veta „listing tools failed".
3. Overenie kedykoľvek: `docker compose exec -T app php artisan test --filter=McpClientContractTest`.
4. Na rozhodnutie (nič z toho som nemenil):
   - Globálne pravidlo v `~/.claude/CLAUDE.md` hovorí „ak Hades nebeží, pokračuj bez
     neho a nič nevyčítaj". Vďaka nemu bolo zlyhanie 103 dní ticho. Návrh znenia:
     „Ak sú nástroje `hades` nedostupné (aj »listing tools failed«), povedz to jednou
     vetou na začiatku session a pokračuj."
   - Obrazovka Dnes nemá údaj „posledný zápis cez MCP". Jeden riadok (dátum posledného
     `learn`/`activate` so `session_key`) by rovnaký výpadok ukázal do dňa.
   - Za 103 dní sa cez MCP nezapísalo nič. Relácie sú v denníku (zápis relácií bežal),
     ale poznatky, ktoré mal uložiť `mind_learn`, v sieti nie sú. Spätné doplnenie je
     samostatná úloha, nie súčasť tejto opravy.

## 7. Otvorené (mimo súborov A6)

- `AuthenticateMcp` (agent A5): odpoveď 401 nenesie `WWW-Authenticate: Bearer` a pri
  `APP_DEBUG=true` má 10,2 kB so stack trace a cestami súborov.
- `docs/BEZPECNOST.md`, riadok „JSON-RPC na `/mcp`": doplniť `-32600` pre prázdne telo
  a chýbajúcu metódu.
- Claude Code podľa svojej dokumentácie skracuje popis nástroja MCP nad 2 kB;
  `mind_runs` (2 044 znakov) je 4 znaky pod hranicou. Hranicu som nemeral — ďalšie
  predĺženie popisu treba overiť v klientovi.
