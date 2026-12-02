# Bezpečnosť Hadesa

Ako je Hades (AI-mind) chránený, čím konkrétne, a čo chránené **nie je**. Stav
k 13. 8. 2026, branch `feat/hades-hygiena`; doplnené 1. 12. 2026 (branch
`feat/hades-redesign`): debug len pre priame lokálne požiadavky (§3.5), token z
adresy sa za guardom čistí a postup prepnutia klienta na hlavičku a rotácie
(§3.1, §11), rotácia logu (§12), stav závislostí (§13), verejná plocha (§14).

Dokument opisuje mechanizmy, nie hodnoty. Žiadne tokeny, heslá ani hashe tu
nie sú a byť nemajú — tie žijú v `.env` (git-ignorovaný) a v `docker/Caddyfile`.

---

## 1. Čo chránime a proti čomu

Hades drží dlhodobú pamäť používateľa: skills, projekty, osobné fakty,
rozhodnutia, session záznamy. Nie je to verejná appka, ale **je verejne
tunelovaná cez ngrok**, takže model hrozby má tri vrstvy:

| Hrozba | Čo by sa stalo | Kde to riešime |
|---|---|---|
| Cudzí človek z internetu nájde ngrok domény | čítanie celej pamäte, zápis falošných uzlov | Caddy basic-auth + MCP token (§3) |
| Iný proces na tom istom stroji (47 docker kontajnerov, skripty) | volanie `mind_learn` / `mind_decision` bez akejkoľvek autorizácie | token guard na `/mcp` (§3.1) |
| Iný proces si otvorí interné `/api/*` alebo dashboard | čítanie celej pamäte a zápis (`POST /api/nodes`, `DELETE …`) bez autorizácie | session guard na UI okruhu (§3.3) |
| Cudzia stránka otvorená v prehliadači pošle zápis na `localhost:8080` | uzly a rozhodnutia vytvorené naslepo (odpoveď útočník neprečíta, zápis prejde) | CSRF + `SameSite` cookie na UI okruhu (§3.3) |
| Samotný model (Claude) uloží tajomstvo | heslo/API kľúč natrvalo v pamäti a v `.md` | `SecretScanner` na serveri (§4) |
| Zlyhanie zápisu / súbežný beh | polovičný `.md`, stratený uzol, rozbitý sync | atomický zápis, zámky, tombstones (§6) |

Explicitne **nie je** v modeli hrozby: viacero používateľov s rôznymi právami
(Hades je jednouživateľský), a útočník s prístupom k obsahu `.env`
(kto má `.env`, má všetko).

---

## 2. Sieťová hranica

```
internet ──ngrok──> 127.0.0.1:8095  (caddy)
                         │  basic-auth pre všetko
                         │  výnimka: presná cesta /mcp + správny ?token=
                         ├──> app:8080      (Laravel)
                         └──> reverb:8081   (WebSocket, tiež basic-auth)

localhost ──────────> 127.0.0.1:8080  (caddy, lokálny vstup, BEZ basic-auth;
                                       od 1. 12. 2026 — statické súbory + kompresia,
                                       zvyšok na app:8080)
                      127.0.0.1:8088  (app priamo, bez Caddy — diagnostika)
                      127.0.0.1:8081  (reverb priamo)
                      127.0.0.1:3307  (MariaDB)
```

Kľúčové vlastnosti (`docker-compose.yml`):

- **Každý port je bindnutý na `127.0.0.1`**, nie na `0.0.0.0`. Z LAN sa na
  Hadesa nedostane nikto — ani na appku, ani na DB, ani na Caddy.
- Verejná cesta existuje výhradne cez ngrok tunel na `hades-caddy` (8095).
  Tunel nie je systémová služba, spúšťa sa ručne — po reštarte PC je Hades
  offline pre svet, kým ho niekto nezapne.
- Caddy má `admin off` a `auto_https off` (TLS terminuje ngrok).
- OAuth discovery sondy appky Claude (`/.well-known/oauth-*`, `/register`)
  dostávajú tvrdé `404` **pred** basic-auth — inak by appka z `401` usúdila,
  že server má OAuth login, a pripojenie by zlyhalo.

---

## 3. Autentifikácia — štyri nezávislé okruhy

### 3.1 `/mcp` — token guard (`AuthenticateMcp`)

Zaregistrovaný priamo v `bootstrap/app.php` na všetky metódy (`GET`, `POST`,
`DELETE`), takže sa nedá obísť inou HTTP metódou.

- Prijíma `Authorization: Bearer <token>` **aj** `?token=<token>`.
  Query varianta nie je pohodlie, ale nutnosť: connectory appky Claude
  (mobil/desktop/web) nevedia poslať vlastnú hlavičku, len URL.
- Porovnanie cez `hash_equals()` → timing-safe, nedá sa uhádnuť po znakoch.
- **Fail-closed**: keď je `hades.mcp_token` prázdny, neprejde nikto (401).
  Nekonfigurovaný server je zamknutý server, nie otvorený.
- **Jeden zdroj tokenu**: `HADES_MCP_TOKEN` v `.env` čítajú obaja — Laravel
  cez `config/hades.php`, aj Caddy cez `{$HADES_MCP_TOKEN}` v query matcheri
  na porte 8095 (§8.2). Nedá sa teda stať, že tunel prepustí token, ktorý
  appka už neuznáva, alebo naopak. Rotácia = zmeniť jedno miesto a spustiť
  `docker compose up -d caddy`.

- **Token z adresy sa za guardom čistí** (od 1. 12. 2026, trait
  `ForgetsQueryToken`): po úspešnom overení zmizne `token` z query bagu,
  z `QUERY_STRING` aj z `REQUEST_URI`, takže ho nevidí kontrolér, `fullUrl()`
  v debug stránke ani žiadny budúci riadok logu. To isté robí `AuthenticateUi`
  na `/api/*`, kde sa po odomknutí nepresmerúva.
- **Odporúčaná cesta je hlavička**, query je len pre klientov, ktorí inak
  nevedia. Prepnutie Claude Code a rotácia tokenu: §11.

Historický kontext (zapísaný aj v kóde): do 12. 8. 2026 bol `/mcp` úplne bez
autentifikácie a spoliehal sa len na binding na `127.0.0.1`. To nechránilo pred
ničím, čo beží na tom istom stroji.

**Lokálna cesta bez tunela** (`bin/hades-mcp-stdio.mjs`): most stdio ↔ HTTP pre
klientov, ktorí MCP server spúšťajú ako proces (aplikácia Claude, `--transport
stdio`). Posiela token v hlavičke `Authorization: Bearer`, nie v query stringe,
takže nekončí v access logoch (§8.3), a nejde cez ngrok ani Caddy. Token si číta
z `.env` — v konfigu klienta žiadna kópia tajomstva nevzniká.

### 3.2 Externé `/api/v1/*` — Bearer guard (`AuthenticateApiToken`)

- Alias middleware `auth.token`, aplikovaný na celú `v1` grupu okrem
  `/api/v1/health` (health je zámerne bez tokenu — má byť pinovateľný).
- Iba hlavička `Authorization: Bearer`, **žiadny query fallback** (na rozdiel
  od `/mcp` tu žiadny hlúpy klient nie je).
- `hash_equals()`, rovnaká **fail-closed** logika: prázdny `HADES_API_TOKEN`
  = 401 pre všetkých.

### 3.3 UI okruh — dashboard `/` a interné `/api/*` (`AuthenticateUi`)

Od 13. 8. 2026. Dovtedy tu ochrana nebola žiadna: SPA nedrží token (§4.3
kontraktu) a interné `/api/*` sa spoliehali výhradne na sieťovú hranicu, čiže
ktorýkoľvek lokálny proces vedel čítať celú pamäť aj zapisovať do nej. Bola to tá
istá diera, akú `/mcp` dostal zaplátanú 12. 8. 2026.

**Prečo session a nie token vložený do blade view.** Lokálny proces si spraví
`GET /` a token si z HTML vyparsuje — per-page token teda nechráni pred hlavnou
hrozbou. Rovnako kontrola `Origin`/`Referer`: hlavičku si klient, ktorý nie je
prehliadač, nastaví sám (zatvorila by CSRF, nie lokálne procesy). Ochrana musí
zamknúť **aj samotný dashboard**, a to znamená tajomstvo, ktoré drží prehliadač
(cookie), nie stránka. Preto je `/` pod guardom spolu s API — bez toho by celá
konštrukcia bola len na okrasu.

- **Token**: `HADES_UI_TOKEN`, zámerne **iný** ako `HADES_API_TOKEN` aj
  `HADES_MCP_TOKEN` — únik jedného okruhu nesmie otvoriť ďalší.
- **Dve cesty dovnútra**: `?token=` (jednorazové odomknutie v prehliadači; guard
  hneď presmeruje na URL bez tokenu, aby nezostal v histórii) a hlavička
  `X-Hades-Ui-Token`, ktorú na verejnej ceste vkladá Caddy (§3.4).
- **V session je `sha256` odtlačok tokenu**, nie token. Rotácia `HADES_UI_TOKEN`
  tým zneplatní všetky odomknuté session — nie je potrebné nič mazať.
- `hash_equals()` na oboch porovnaniach, **fail-closed**: prázdny `hades.ui_token`
  = 401 pre všetkých vrátane dashboardu.
- **CSRF**: interné `/api/*` majú `ValidateCsrfToken`, token nesie
  `<meta name="csrf-token">` a `public/js/mind.js` ho obalením `fetch` pripája do
  každého non-GET volania. Cudzia stránka teda zápis neprepasuje ani keby cookie
  nejako získala. Druhá vrstva je `SESSION_SAME_SITE=lax` (cross-site POST cookie
  nedostane); `strict` zámerne nie, aby kliknutie na tunelový odkaz zvonku
  neznamenalo zamknuté okno.
- **Poradie middleware je zámerné** (vypísané ručne v `routes/api.php`, nie group
  `web`): cookies → session → guard → CSRF, a `AuthenticateUi` je navyše cez
  `prependToPriorityList` posunutý **pred** `SubstituteBindings`. Inak by
  neexistujúce id vrátilo `404` skôr, než guard povie `401`, a nezamknutý klient
  by tým zistil, ktoré uzly v pamäti existujú.
- **Dôsledok pre klientov**: interné `/api/*` je odteraz cesta pre prehliadač
  (session + CSRF). Skripty a integrácie patria na `/api/v1/*` s Bearer tokenom —
  ten CSRF nemá a mať nemusí, lebo cookie nepoužíva.

### 3.4 Basic-auth na Caddy

Heslo je uložené ako **bcrypt hash** (cost 12), nie plaintext. Platí pre
dashboard, chat, interné `/api/*` aj WebSocket cestu `/app/*`. Lokálny prístup
na 8080 basic-auth neobchádza — on ním nikdy neprechádza.

Na tejto ceste Caddy zároveň **vkladá hlavičku `X-Hades-Ui-Token`** do každého
requestu na appku, takže verejný dashboard netreba odomykať druhýkrát: gate je
basic-auth. Použité je `header_up` (nastaví, nie pridá), takže vlastnú hlavičku od
klienta zároveň prepíše — token sa cez tunel nedá podstrčiť ani vyčítať.

### 3.5 Debug výstup len pre priame lokálne požiadavky (`DirectLocalRequest`)

Od 1. 12. 2026. `.env` má `APP_ENV=local` a `APP_DEBUG=true` (vývojový stroj),
ale tá istá appka je dostupná cez ngrok → Caddy. Debug stránka Laravelu ukazuje
stack trace, cesty, SQL a **hlavičky požiadavky — teda aj `X-Hades-Ui-Token`,
ktorý Caddy na verejnej ceste vkladá sám**. Jedna chyba 500 cez tunel by vydala
token UI okruhu.

Rozhoduje kód, nie `.env`: `bootstrap/app.php` má v `withExceptions` callback,
ktorý pred vykreslením KAŽDEJ výnimky prepne `app.debug` na `false`, keď
požiadavka nie je priama. Priama je len tá, ktorá splní všetko naraz
(`DirectLocalRequest::matches()` v `app/Http/Middleware`, fail-closed):

1. nenesie žiadnu hlavičku proxy (`X-Forwarded-*`, `Forwarded`, `Via`,
   `X-Real-Ip`, `True-Client-Ip`, `CF-Connecting-Ip`, predpony `ngrok-`, `cf-`,
   `cdn-`) — Caddy `reverse_proxy` ich pridáva vždy a klient ich cez neho
   neodstráni,
2. `Host` je `localhost`, `127.0.0.1` alebo `::1` — cez tunel je to doména
   ngroku,
3. `REMOTE_ADDR` je loopback alebo súkromná sieť (vnútri kontajnera je lokálny
   klient brána docker siete, zmerané 172.19.0.1; Caddy je 172.19.0.2 — preto
   bod 3 sám nestačí a rozhoduje bod 1).

Zmerané naživo 1. 12. 2026 (`DELETE /up` → 405, ktorá nemá vlastnú šablónu):
priamo 852 kB debug stránka, s `X-Forwarded-For` alebo s cudzím `Host` 1 011 B
všeobecná stránka bez triedy výnimky a bez ciest. JSON na `/api/*`: priamo
`message` + `exception` + `file` + `line` + `trace`, cez proxy len `message`.

Pravidlo debug len vypína, nikdy nezapína. Ten istý test je middleware na
`POST /debug/snapshot` (§8.7).

Čo tým *nie je* vyriešené: `APP_ENV=local` ostáva; ak by raz tunel mieril na
8080 cez proxy, ktorý neposiela žiadnu z hlavičiek vyššie A prepisuje `Host`
na `localhost`, pravidlo ho nerozozná. Ngrok aj Caddy hlavičky posielajú.

---

## 4. Ochrana tajomstiev — `SecretScanner`

Jediný zdroj pravdy pre detekciu tajomstiev: `app/Services/Brain/SecretScanner.php`.
Volá ho **aj MCP boundary, aj brain-write** — nie je možné zapísať do pamäte
cestou, ktorá sken obíde.

Vzory (12): Anthropic key, OpenAI key, AWS key, GitHub token/PAT, Slack token,
PEM private key, JWT, connection string s heslom, URL s basic-auth,
`bearer <…>`, priradenie typu `password/heslo/secret/token/api_key = …`,
a Hades doplnok „dlhý hex ≥ 40 znakov" (SHA / API kľúč).

Dve vlastnosti, na ktorých stojí celá dôvera k tomuto mechanizmu:

1. **Scanner vracia len NÁZVY vzorov, nikdy matched hodnotu.** Nájdené
   tajomstvo sa nevypíše do odpovede, do logu, ani do výnimky. Inak by
   detektor tajomstiev bol sám únikom tajomstiev.
2. **Guard je na serveri, nie v promptoch.** MCP instrukcia „Never store
   passwords…" je len zdvorilosť voči modelu; `McpController::toolLearn()`
   a `toolDecision()` obsah reálne skenujú a pri zhode vrátia
   `isError: true` s odmietnutím. Overené testom, že skutočne odmietne.

Brain-write (`BrainWriter`) skenuje pri každom `create`/`update`/`writeDecision`.
Nález bez `force` → `SecretsDetectedException` → HTTP **422** s poľom
`patterns[]` (len názvy) a hintom na `force=true`. S `force=true` sa zapíše,
ale výsledok nesie explicitné varovanie.

Ďalšie miesta, kde sa tajomstvá nemajú kde ukázať:

- **Chat**: text výnimky sa klientovi nikdy neposiela — do odpovede ide
  generická veta, detail len do logu (`ChatController::send()`).
- **Systémový prompt chatu** má pravidlo neprezradiť heslá ani keby boli
  v sieti (druhá línia, nie primárna obrana).
- **Backup**: heslo k DB ide cez `MYSQL_PWD`, nie ako `-p` argument, aby
  nesvietilo v process liste (`routes/console.php`).
- **`.gitignore`**: `.env`, `.env.backup`, `.env.production`, `auth.json`,
  `storage/*.key`, celé `backups/*`.

---

## 5. Fail-closed a fail-safe defaulty

Tabuľka toho, čo sa stane, keď je konfigurácia prázdna alebo chybná — teda
či sa systém pri neistote zamkne alebo otvorí:

| Prepínač | Default | Pri prázdnom/OFF |
|---|---|---|
| `HADES_MCP_TOKEN` | prázdny | **401 pre všetkých** (fail-closed) + `caddy` sa nespustí (`:?` guard v compose) |
| `CADDY_BASIC_AUTH_HASH` | prázdny | `caddy` sa nespustí (`:?` guard); prázdny hash by aj tak zhodil parsovanie Caddyfile — tunel sa neotvorí bez hesla |
| `HADES_API_TOKEN` | prázdny | **401 pre všetkých** (fail-closed) |
| `HADES_UI_TOKEN` | prázdny | **401 pre všetkých vrátane dashboardu** (fail-closed) + `caddy` sa nespustí (`:?` guard) |
| `HADES_ALLOW_BRAIN_WRITE` | `false` | brain-write endpointy **403**, `.md` sa nemenia (fail-safe) |
| `ANTHROPIC_API_KEY` | prázdny | chat odpovie inštrukciou, nič nevolá von |
| `HADES_RECALL_FULLTEXT` | `false` | recall ide bezpečnejšou LIKE cestou |
| writable brain zdroj | žiadny | `RuntimeException`, zápis odmietnutý |

`BrainWriter` navyše kontroluje `writable` príznak konkrétneho zdroja — aj pri
zapnutom guarde sa do read-only zdroja (`skills`, `claude-memory`) nezapíše.

---

## 6. Bezpečnosť dát (nie len prístupu)

Zápis a mazanie sú v Hadesovi rovnako rizikové ako neoprávnené čítanie —
pamäť sa dá zničiť aj legitímnym volaním.

**Atomický zápis** (`BrainWriter::atomicWrite`): `<file>.tmp.<pid>` v tom istom
adresári + `rename()`. Čitateľ nikdy nevidí polovičný súbor, cross-device
rename nepadá, pri zlyhaní sa tmp uprataví a **originál zostáva nedotknutý**.

**Poradie pri presune**: cieľ zapíš a over, až potom zmaž zdroj. Nikdy naopak —
pri zlyhaní obsah zostane aspoň v jednom súbore.

**Mazanie je reverzibilné**:
- MCP `mind_delete` je **soft-delete** — uzol zmizne z recallu a grafu, hrany
  zostávajú, dá sa obnoviť.
- Brain delete zapíše `Tombstone(external_key)`, aby sync uzol znovu
  „neadoptoval" pri ďalšom prechode, a odstráni osirelé hrany.

**Zámky proti súbežnosti**: `Cache::lock('brain-sync')` serializuje UI, API aj
writer; obsadený zámok → HTTP **423** (`sync_locked`), nie tichý súbeh.
Scheduled joby majú `withoutOverlapping` a zámerne **nezdieľané** mutexy tam,
kde by spoločný zámok spôsobil preskočenie údržby.

**Záloha**: denne 03:00 `mariadb-dump`, rotácia 14 dní, fail-safe — dump ide
najprv do temp a do `backups/` sa presunie len keď nie je prázdny; zlyhanie
loguje `Log::error`.

**Retencia telemetrie** (`mind:prune-telemetry`): `sync_runs` 7 dní, čítacie
aktivácie 30 dní. Prevádzkové stopy po čítaní pamäte sa nedržia navždy.

**Mounty** (`docker-compose.yml`): Claude Code transcripty sú namountované
**read-only** (`:ro`) — Hades ich číta, nikdy nepíše. Zapisovateľný je len
`memory-rw` (export vedomia späť do Claude memory).

---

## 7. Vstupná validácia a stropy proti zneužitiu

| Miesto | Ochrana |
|---|---|
| `POST /api/chat` | `throttle:20,1` (20 req/min) — model-backed endpoint, ochrana pred útekom spendu |
| `POST /api/chat` payload | `message` max 4000 zn., `history` max 12 správ × 8000 zn., `context_node_ids` max 20 celých čísel |
| Priložený kontext v chate | tvrdý budget 6000 znakov, markdown snippet max 1500 zn. na uzol |
| MCP `mind_recall` | `limit` sa **serverovo klampuje na 1–30** bez ohľadu na to, čo klient pošle |
| MCP `mind_recall` výstup | stropy na dĺžku popisov (1200 zn. pre top 3, 300 pre ostatné) — jeden recall vracal 77 493 znakov |
| MCP `mind_learn` | povinné argumenty sa validujú, tagy sa trimujú a filtrujú |
| `/api/v1/knowledge` | `limit` 1–100, `type`/`origin`/`certainty` výhradne z whitelistu (`in:`) |
| `/api/nodes` | `type` len `memory,skill,project`; konzistencia `area_id` ↔ `department_id` |
| JSON-RPC na `/mcp` | nevalidný payload → `-32700 Parse error`, neznáma metóda → `-32601`, výnimka → `-32603` (bez stack trace) |

Chyby na `api/*` a `mcp` sa vždy renderujú ako JSON (`shouldRenderJsonWhen`),
takže sa nikam nevykreslí HTML debug stránka Laravelu. JSON pri `APP_DEBUG=true`
ale nesie `file`, `line` a `trace` — tie dostane len priama lokálna požiadavka
(§3.5), cez tunel ostáva iba `message`.

---

## 8. Známe riziká a limity (čo NIE je vyriešené)

Poctivý zoznam. Nič z toho nie je aktuálne exploitované, ale všetko je reálne.

1. **~~Interné `/api/*` sú bez autentifikácie~~ — vyriešené 13. 8. 2026
   (`AuthenticateUi`, §3.3).** Dashboard aj interné `/api/*` sú za session
   guardom s `HADES_UI_TOKEN` a zápisy majú CSRF. Lokálny proces bez tokenu
   dostane `401` na čítaní aj zápise, cudzia stránka v prehliadači `419`.

   Čo tým *nie je* vyriešené:
   - **Token sa raz objaví v URL** (`/?token=…`), takže skončí v histórii
     prehliadača a v access logoch — rovnaká cena ako pri `?token=` na `/mcp`
     (§8.3). Guard ho z URL hneď odstrihne presmerovaním, ale zápis v histórii
     tým nezmizne. Alternatíva bez tejto ceny je hlavička, tú však prehliadač
     pri ručnom otvorení URL poslať nevie.
   - **Odomknutie je dlhé** (`SESSION_LIFETIME=43200`, teda 30 dní). Kompromis:
     pôvodných 120 minút by znamenalo zamknutý dashboard po dvoch hodinách
     nečinnosti. Odomknutá session = plný prístup k pamäti pre toho, kto sedí
     za prehliadačom, a rotácia tokenu je jediný spôsob, ako ju zneplatniť.
   - **Kto vie čítať `.env`, prejde** — to je ale explicitne mimo modelu hrozby
     (§1) a platí rovnako pre všetky štyri okruhy.
   - Guard nechráni Reverb na 8081. (`POST /debug/snapshot` je od 1. 12. 2026
     pod `auth.ui`, bod 7 nižšie.)
2. **~~Token a bcrypt hash sú natvrdo v `docker/Caddyfile`~~ — vyriešené
   13. 8. 2026, ale staré hodnoty zostávajú v histórii.**
   Caddyfile už berie oboje z `.env` cez `environment:` v `docker-compose.yml`
   (`{$HADES_MCP_TOKEN}`, `{$CADDY_BASIC_AUTH_HASH}`), takže MCP token má
   **jeden zdroj** pre Caddy aj Laravel (`config/hades.php`) a nemôžu sa
   rozísť. `:?` guard v compose znamená, že bez hodnôt stack vôbec nenabehne.

   Čo tým *nie je* vyriešené: token aj hash žijú v commitoch (hash v `83afa6c`
   na tejto vetve, token v `5eadb46`/`3246bc4` na `origin/feat/cloudflare-tunnel`,
   teda aj na remote). Prepnutie na env zabráni ďalšiemu leaku, históriu
   neprepíše — **obe tajomstvá treba považovať za kompromitované a rotovať.**
   Rotácia je jediná vec, ktorá ich zneplatní; `git filter-repo` na už
   pushnutých vetvách je viac škody ako úžitku.

   Pasca pri úprave: `$` v bcrypt hashi. Compose interpoluje hodnoty z `.env`
   **aj z `env_file`**, takže surové `$2y$12$e4ZV…` sa rozpadne na neexistujúce
   premenné a Caddy dostane zrezané `$2y$12` — potom *každé* heslo vráti 401
   a vyzerá to ako zle zadané heslo, nie ako rozbitá konfigurácia. Hodnota
   preto musí byť v `.env` v **jednoduchých úvodzovkách**
   (`CADDY_BASIC_AUTH_HASH='$2y$12$…'`); tie prežijú compose aj phpdotenv,
   a na rozdiel od zdvojovania `$$` fungujú pre oba čitatelia rovnako.
   V Caddyfile je zámerne `{$VAR}` (textová substitúcia pri načítaní), nie
   `{env.VAR}` — runtime placeholder sa v hashi `basic_auth` nevyhodnotí.
3. **Token v query stringu sa loguje — ale nie v Hadesovi.** Zmerané
   1. 12. 2026: v `storage/logs/laravel.log` (46 MB) nie je hodnota MCP ani UI
   tokenu ani raz; `php artisan serve` vypisuje len cestu bez query (0 z 10 147
   riadkov logu kontajnera `app` obsahuje `token=`); Caddy nemá zapnutý access
   log (0 z 590 riadkov). Za guardom sa token z požiadavky čistí (§3.1).
   `?token=` teda končí **pred** appkou: v inšpektore a dashboarde ngroku,
   v histórii URL a — hlavne — v konfigurácii klienta (Claude Code mal server
   zapísaný ako `/mcp?token=…`). Je to nutná cena za **vzdialené** connectory
   appky Claude, takže ten token treba považovať za „polo-verejný". Klienti na
   tom istom stroji túto cestu nepotrebujú: hlavička alebo
   `bin/hades-mcp-stdio.mjs` (§11).
4. **Jediný statický token na okruh, bez expirácie, rotácie a auditu.**
   Neexistuje zoznam, kto kedy čo cez MCP zapísal.
5. **DB credentials sú triviálne** (`hades`/`hades`, root `hades_root`)
   a v `docker-compose.yml`. Chráni ich len binding na `127.0.0.1:3307`.
6. **~~`APP_DEBUG=true` na tunelovanej appke~~ — vyriešené 1. 12. 2026 (§3.5).**
   Debug výstup dostane len priama lokálna požiadavka; cez Caddy/ngrok je
   odpoveď rovnaká ako pri `APP_DEBUG=false`. Ostáva `APP_ENV=local` a
   `LOG_LEVEL=debug` (rotácia logu: §12).
7. **~~Debug snapshot route je nechránený zápis na disk~~ — vyriešené
   1. 12. 2026.** `POST /debug/snapshot` je pod `DirectLocalRequest` (cez tunel
   404), pod `auth.ui` (bez odomknutej session 401) a pod CSRF skupiny `web`
   (výnimka je odstránená). Stále len v `local` env, názov sanitizovaný na
   `[a-z0-9_-]`. Ostáva: veľkosť tela obmedzuje iba `post_max_size` a obsah sa
   nekontroluje (zapíše sa čokoľvek ako `.png`).
8. **Detekcia tajomstiev je heuristika.** 12 vzorov pokrýva bežné formáty
   kľúčov; heslo typu `Mojemeno1985` neodhalí. Blacklist je poistka, nie
   garancia — pravidlo „tajomstvá do Hadesa nepatria" musí primárne držať
   volajúci.
9. **Rate limit má len `/api/chat` a `/api/console/run`.** Recall, graf ani
   zápisy throttle nemajú (lokálny model, ale platí to aj pre verejnú cestu za
   basic-auth).
10. **Chat a konzola posielajú obsah pamäte modelu.** Pri `provider=anthropic`
    odchádzajú recallnuté uzly a pripnutý kontext do Anthropic API. Pri
    `provider=ollama` (default konzoly) neodchádza nič — model beží v kontejneri
    na tom istom stroji. Rozdiel je vidno v UI (prepínač modelu) a je to jediná
    vec, ktorá určuje, či pamäť opustí počítač.
11. **Charón (`/console`) je najsilnejší vstup do appky.** Jej tooly
    vedia pamäť čítať aj prepisovať a siahajú na súbory v `hades.console.files_root`.
    Čo ju drží:
    - Celý okruh `/console` + `/api/console/*` je za `AuthenticateUi` + CSRF
      (§3.3) a `ConsoleGuardTest` to overuje **na celom prefixe**, nie na
      vymenovaných routách — nový endpoint pridaný mimo skupinu zhodí test.
    - **Bash/shell tool zámerne neexistuje.** Bola to vedomá voľba pri zadaní:
      appka je verejne tunelovaná cez ngrok a shell za HTTP endpointom je iná
      kategória rizika než zápis do súboru.
    - Zápisové tooly (`mind_learn`, `mind_rename`, `mind_delete`, `edit_file`,
      `write_file`) sa **nevykonajú bez rozhodnutia človeka** — beh je dvojfázový
      a tool call čaká v stave `pending` s náhľadom zmeny. `auto_accept` je
      per-vlákno a default vypnutý.
    - Cesta mimo `files_root` je **odmietnutá, nie sanitizovaná** — sanitizácia
      by ticho zapísala niekam inam.

    Čo tým *nie je* vyriešené: kto má odomknutú session, má cez konzolu zápis do
    súborov projektu. To je zámer (je to nástroj vlastníka), ale je to väčšia
    plocha než mal dashboard — odomknutá session na 30 dní (bod 1) teraz váži viac.

---

## 9. Testové pokrytie bezpečnostných mechanizmov

| Test | Čo overuje |
|---|---|
| `tests/Feature/AuthenticateMcpTest.php` | odmietnutie bez tokenu / so zlým tokenom (Bearer aj query), akceptáciu správneho, case-insensitive `bearer`, **fail-closed** pri nenakonfigurovanom tokene, pokrytie `GET`/`DELETE` |
| `tests/Feature/AuthenticateUiTest.php` | UI okruh: odmietnutie čítania aj zápisu bez odomknutia, zamknutý dashboard, zlý token, odomknutie hlavičkou (Caddy) aj `?token=` s odstrihnutím z URL, **fail-closed**, rotácia tokenu ruší staré session, CSRF na zápisoch (419) a 401 **pred** CSRF aj pred route model bindingom, oddelenie od `/api/v1` a `/mcp` |
| `tests/Unit/SecretScannerTest.php` | jednotlivé vzory a to, že sa nevracia hodnota |
| `tests/Feature/McpToolsTest.php` | odmietnutie `mind_learn` s obsahom podobným tajomstvu, klamp recall limitu |
| `tests/Feature/ApiV1Test.php` | Bearer guard na `v1`, health bez tokenu |
| `tests/Feature/BrainWriterTest.php` | atomický zápis, poradie pri move, guard OFF → 403, secrets → 422, tombstone pri delete |
| `tests/Feature/PruneTelemetryTest.php` | retenčné okná telemetrie |
| `tests/Feature/SecurityDebugExposureTest.php` | debug detail (JSON aj HTML, aj HTTP chyba bez šablóny) len pre priamu lokálnu požiadavku; pravidlo `DirectLocalRequest` na 13 prípadoch (hlavičky proxy, `Host` tunela, verejná adresa, IPv4 v IPv6); `POST /debug/snapshot` cez tunel 404, bez session 401, vlastník lokálne 200 |
| `tests/Feature/SecurityTokenScrubTest.php` | `?token=` po overení nevidí nič za guardom (`query`, `fullUrl`, `QUERY_STRING`, `REQUEST_URI`) na `/mcp` aj na `/api/*`; zlý token stále 401; cesta hlavičkou nepotrebuje v adrese nič |
| `tests/Feature/SecurityLogRotationTest.php` | predvolený stack je `daily` so 14 dňami, píše datovaný súbor a staršie súbory maže |
| `tests/Feature/ReviewFlowTest.php`, `NodeCurationTest.php` | zápisové cesty pri guard ON/OFF |

---

## 10. Checklist pri zmene čohokoľvek z tohto

- Nový endpoint pod `/api/v1/*` → patrí do `auth.token` grupy (nie mimo nej).
- Nový interný endpoint pre SPA → **do `auth.ui` grupy** v `routes/api.php`
  (nie pod ňu ani vedľa nej), a zápis musí ísť cez `fetch` z `mind.js`, aby
  dostal CSRF token. Programatický klient patrí na `/api/v1/*`, nie sem.
- Nová HTML route mimo `/` → tiež `->middleware('auth.ui')`, inak z nej cudzí
  proces vyčíta CSRF token aj obsah pamäte.
- Nový MCP nástroj, ktorý zapisuje text → pretlač obsah cez `SecretScanner`.
- Nová zápisová cesta do `.md` → **len** cez `BrainWriter` (atomicita + sken
  + guard na jednom mieste).
- Nový destruktívny nástroj → soft-delete alebo tombstone, nikdy tvrdé
  `DELETE` bez možnosti obnovy.
- Zmena tokenu → `.env` (jediný zdroj pre Laravel aj Caddy) + `docker compose up -d caddy`
  + `docker compose restart app queue scheduler` (celý postup §11).
  Pri `HADES_UI_TOKEN` to zároveň zamkne všetky odomknuté okná — odomknúť treba znova.
- Nová trasa len pre lokálny vývoj → `->middleware(DirectLocalRequest::class)`
  a `auth.ui`; podmienka `environment('local')` nestačí, `.env` je `local` aj
  na tunelovanej appke.
- Nový kód, ktorý vracia alebo loguje detail chyby → nesmie obísť
  `config('app.debug')` (napr. vlastným `$e->getTraceAsString()` v odpovedi).
- Zmena v auth/uploadoch/exponovaných endpointoch → povinná security prehliadka
  (appka je verejne tunelovaná).
- Nikdy nevypisuj hodnoty kľúčov do chatu, logov, commitov ani do Hadesa.

---

## 11. MCP klient: hlavička namiesto tokenu v adrese, a rotácia tokenu

Kroky pre vlastníka. Agent ich nerobí: nemení `~/.claude.json` a nevytvára
nové tokeny (nové kľúče nastavuje vlastník).

**Prečo.** Server prijíma hlavičku `Authorization: Bearer <token>` od 12. 8. 2026
(test `AuthenticateMcpTest::test_bearer_token_is_accepted`). Claude Code mal
napriek tomu server zapísaný ako `http://localhost:8080/mcp?token=…`, takže
token žil v adrese v konfigurácii klienta a v každom jej výpise.

### 11.1 Prepnutie Claude Code (vyber jednu cestu)

Najprv zisti, kde je server zapísaný, a odstráň starý zápis:

```powershell
claude mcp list
claude mcp get hades
claude mcp remove hades
```

**Cesta A — most stdio (odporúčaná: v konfigurácii klienta nie je žiadny token).**
`bin/hades-mcp-stdio.mjs` si token číta z `.env` v repozitári a posiela ho
v hlavičke `Authorization: Bearer` rovno na `localhost:8080`:

```powershell
claude mcp add --transport stdio --scope user hades -- node C:\Users\Ucet\Desktop\AI-mind\bin\hades-mcp-stdio.mjs
```

Po rotácii tokenu netreba v klientovi meniť nič.

**Cesta B — HTTP s hlavičkou (token je v konfigurácii klienta, ale nie v adrese).**

```powershell
claude mcp add --transport http --scope user --header "Authorization: Bearer <HADES_MCP_TOKEN>" hades http://localhost:8080/mcp
```

Hodnotu doplň ručne z `.env`; po rotácii treba zápis odstrániť a pridať znova
s novou. (Prepínače patria pred meno servera; presný tvar ukáže
`claude mcp add --help` — agent ho 1. 12. 2026 overiť nemohol, `claude` nebol
v jeho PATH.)

Overenie v oboch prípadoch: `claude mcp list` ukáže `hades` ako pripojený,
v novej session je 21 nástrojov `mind_*` a `claude mcp get hades` už neukáže
adresu s `?token=`.

**Vzdialené connectory appky Claude** (mobil, web) hlavičku poslať nevedia —
tie ostávajú na `https://<ngrok doména>/mcp?token=…` cez Caddy. Hlavička cez
tunel dnes neprejde: `docker/Caddyfile` púšťa bez basic-auth len presný
`?token=`, takže `Authorization: Bearer` by narazila na basic-auth (401). Ak sa
to má raz povoliť, je to nový matcher v Caddyfile (cesta `/mcp` + hlavička
`Authorization` rovná `Bearer {$HADES_MCP_TOKEN}`), nie zmena v appke.

### 11.2 Rotácia `HADES_MCP_TOKEN`

Starý token treba považovať za prezradený: bol v adrese v konfigurácii klienta,
v inšpektore ngroku a podľa §8.2 aj v histórii gitu.

1. Vygeneruj nový (len znaky `[A-Za-z0-9_-]`, iné rozbijú Caddyfile):

   ```powershell
   docker compose exec -T app php -r "echo rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');"
   ```

2. Zapíš ho do `.env` ako `HADES_MCP_TOKEN=…` (jediný zdroj pre Laravel aj Caddy).
3. Načítaj ho do oboch:

   ```powershell
   docker compose up -d caddy
   docker compose restart app queue scheduler
   ```

4. Klienti: cesta A nič; cesta B odstrániť a pridať server s novou hodnotou;
   v appke Claude upraviť adresu connectora (nový `?token=`).
5. Over, že starý neplatí a nový áno — bez tokenu v adrese a bez vypisovania
   hodnôt do chatu či logu. Najjednoduchšie cez most, ktorý číta `.env`:

   ```powershell
   '{"jsonrpc":"2.0","id":1,"method":"ping"}' | node bin\hades-mcp-stdio.mjs
   ```

   Odpoveď `{"jsonrpc":"2.0","id":1,"result":{}}` = nový token platí. Starý
   over tak, že pôvodný zápis klienta (kým ho neodstrániš) dostane 401.
6. Vymaž starú hodnotu z miest, kde ostala: história PowerShellu, poznámky,
   uložené adresy connectorov.

---

## 12. Log: rotácia po dňoch, 14 dní

Do 1. 12. 2026 `LOG_STACK=single` → jeden `storage/logs/laravel.log` bez
rotácie, 46 MB (256 tis. riadkov od mája). Od 1. 12. je predvolená hodnota
v `config/logging.php` aj v `.env.example` `daily`: súbory
`storage/logs/laravel-RRRR-MM-DD.log`, drží sa `LOG_DAILY_DAYS` (14) dní,
staršie maže Monolog pri prvom zápise dňa.

- **`.env` na tomto stroji treba prepnúť ručne.** Riadok `LOG_STACK=single`
  v ňom má prednosť pred predvolenou hodnotou, takže kým tam je, píše sa ďalej
  do jedného súboru. Zmeň ho na `LOG_STACK=daily` a spusti
  `docker compose restart app queue scheduler reverb`. (Agent 1. 12. 2026
  `.env` upraviť nemohol — pravidlo oprávnení mu zápis do `.env` zakázalo.)
- Starý `laravel.log` (46 MB) rotácia nezmaže — nezodpovedá vzoru
  `laravel-*.log`. Po prepnutí sa doň už nepíše; archivovať alebo zmazať ho
  môže vlastník.
- `php artisan pail` aj ručné `tail` treba po prepnutí mieriť na dnešný
  datovaný súbor.

---

## 13. Závislosti (`composer audit`)

| | pred (1. 12. 2026) | po |
|---|---|---|
| hlásenia | 31 v 8 balíkoch (1 kritické, 10 vysokých, 6 stredných, 4 nízke, 10 bez stupňa) | **0** |
| `laravel/framework` | 13.20.0 (kritické: obídenie `TokenGuard` neštandardnými údajmi) | 13.45.0 |
| `league/commonmark` | 2.8.3 (9 vysokých: DoS a XSS v rozšíreniach) | 2.10.11 |
| `league/flysystem` | 3.35.2 | 3.36.0 |
| `symfony/http-foundation`, `http-kernel`, `mailer`, `mime`, `routing` | 8.1.0 – 8.1.1 (1 vysoké: ReDoS v `HeaderUtils::split()`) | 8.2.0 |

Aktualizovaných bolo iba týchto 8 balíkov so závislosťami, v rámci súčasnej
hlavnej verzie (`composer update <balíky> --with-dependencies`; `composer.json`
sa nemenil, v `composer.lock` 55 aktualizácií, 2 nové balíky, 1 odstránený).
Dve prechodné závislosti pritom prešli na novú hlavnú verziu, lebo to ich
nadradené balíky dovoľujú: `brick/math` 0.18 → 1.0 a `guzzlehttp/uri-template`
1.0 → 2.0. Celý balík testov po aktualizácii: 696 prešlo, 45 preskočených.

Kritické hlásenie sa Hadesa priamo netýkalo — `TokenGuard` (auth driver
`token`) appka nepoužíva, tokeny overujú vlastné middleware cez `hash_equals`.
Opravené je aj tak.

Vedľajší nález aktualizácie: skupina `web` v Laraveli 13 beží CSRF ako
`PreventRequestForgery`; `ValidateCsrfToken` je už len jeho zastaraný potomok.
`routes/api.php` ho menuje priamo (funguje), ale `withoutMiddleware(ValidateCsrfToken)`
nad trasou skupiny `web` nič nevypne — tak prišla o „výnimku" trasa
`/debug/snapshot` (§8.7).

---

## 14. Verejná plocha: čo odpovie bez prihlásenia (prehliadka 1. 12. 2026)

92 trás. Všetky HTML plochy a interné `/api/*` sú pod `auth.ui`, `/api/v1/*`
pod `auth.token`, `/mcp` pod `AuthenticateMcp`. Bez guardu ostáva:

| Trasa | Bez prihlásenia vráti | Posúdenie |
|---|---|---|
| `GET /up` | 200, stavová stránka Laravelu | bez dát; cez tunel za basic-auth |
| `GET /api/v1/health` | 200: `status`, `name`, `version`, `time`, `brain_write_enabled` | zámerne otvorené (§3.2); žiadne dáta pamäte. Prezrádza, či je zapnutý zápis do `.md` — nízke |
| `GET`, `POST /broadcasting/auth` | 403 | trasa frameworku pre súkromné kanály; appka nemá prihláseného používateľa, takže nikoho neoverí |
| `GET`, `PUT /storage/{path}` | 403 | trasy lokálneho disku (`'serve' => true`); púšťajú len adresu podpísanú `APP_KEY` |
| `POST /debug/snapshot` | 419 / 401, cez tunel 404 | len `local` env, §8.7 |
| statické súbory `public/` (`css`, `js`, `fonts`, `brand`, `manifest.json`, `robots.txt`, `favicon.ico`) | 200 | kód a vzhľad rozhrania, žiadne dáta; `/.env` → 404, `/storage/logs/laravel.log` → 403 |
| Reverb `ws://…:8081/app/<key>` | pripojenie s kľúčom appky | kanál pulzov je verejný (`Channel`) a nesie udalosti aktivácie uzlov; cez tunel za basic-auth, lokálne otvorený (§8.1) |

Hlavičky: `Content-Security-Policy-Report-Only` je na HTML odpovediach skupiny
`web` vrátane 401 (overené naživo 1. 12. 2026). Od 2. 12. 2026 (review A8)
pridáva Caddy na OBOCH vstupoch (`(hades_headers)` v `docker/Caddyfile`)
`X-Content-Type-Options: nosniff` a `Referrer-Policy: same-origin` a odoberá
`X-Powered-By` — overené naživo na 8080 (HTML, JSON, statický súbor, `/mcp`) a
na 8095 cez cestu `/mcp?token=`; cestu za basic-auth sa overiť nedalo (heslo
nepoznám), používa ten istý snippet. Holá 401 z basic-auth ich nenesie (nemá
telo). **Stále chýba**: `X-Frame-Options` alebo vynucované `frame-ancestors`
(CSP je len report-only, takže rámovanie dnes nič neblokuje). Priamy port appky
`127.0.0.1:8088` hlavičky Caddy nemá (PHP tam ďalej posiela `X-Powered-By`).

Čo prehliadka A8 (2. 12. 2026) overila naživo zvnútra docker siete, bez hesla
basic-auth: na 8095 vráti 401 `/`, `/css/mind.css`, `/api/mind` (aj s tokenom UI
v hlavičke), `/up`, `/app/*`, `/mcp` bez tokenu, `/mcp?token=<zlý>`,
`/mcp` s Bearer bez tokenu v adrese, `/mcp/?token=<správny>` a
`/mcp/../api/mind?token=<správny>`. `//mcp?token=<správny>` prejde cez matcher
(Caddy cestu pri porovnaní čistí) a appka odpovie 404 — s platným MCP tokenom sa
takto dá dostať len na 404, nie na dáta. Chyba cez tunel (401 so zlým Bearer)
má 45 B bez stack trace; tá istá priamo z tohto stroja 10,6 kB s trace.
