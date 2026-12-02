<?php

/**
 * Štartér kontajnera `app`: vendor zo snímky na disku kontajnera, cache
 * frameworku, `php artisan serve` a zahriatie. V docker-compose.yml:
 *
 *     command: php docker/php/start.php serve --host=0.0.0.0 --port=8080 --no-reload
 *
 * VÝSLEDOK (2. 12. 2026, 3 reštarty, medián, priamo na 8088):
 *
 *                                        pôvodne    cache+zahriatie   + snímka vendor
 *   prvý `/up` (poslaný hneď po porte)   2 776 ms      1 606 ms           147 ms
 *   prvý `/api/nodes/1` (to isté)        3 735 ms      1 892 ms           226 ms
 *   odpoveď od príkazu `restart app`       9,9 s         9,8 s             1,5 s
 *   server teplý od štartu kontajnera       —           12,6 s             1,4 s
 *
 * PREČO EXISTUJE (zmerané 1.–2. 12. 2026, repo je bind-mount z Windows hostu):
 *
 *  1. Súbor z mountu stojí ~8 ms (stat 2,6 ms, open+close 2,9 ms) a na dopyt
 *     ich PHP načíta stovky: studený boot = 834 súborov = 6,6 s, z toho 787 je
 *     vendor. Opcache tú cenu platí raz na štart servera (SHM je spoločná pre
 *     všetkých workerov), ale platí ju — a štartér ju platil ešte raz sám, lebo
 *     CLI proces a `php -S` pamäť opcache nezdieľajú. Ten istý boot s vendor na
 *     disku kontajnera: 0,44 s. Preto snímka (viď HADES_VENDOR_DIR).
 *
 *  2. Bez config cache každý dopyt prehľadáva `config/` cez Symfony Finder —
 *     na mounte 86–104 ms zo 124 ms TEPLÉHO dopytu (`/up`). To nie je studený
 *     štart, to bola daň za každé kliknutie.
 *
 *  3. `PHP_CLI_SERVER_WORKERS=8` bolo v compose od začiatku, ale `artisan serve`
 *     ho bez `--no-reload` IGNORUJE (v logu: „Unable to respect the
 *     PHP_CLI_SERVER_WORKERS environment variable without the --no-reload
 *     flag. Only creating a single server."). Appka teda bežala na JEDNOM
 *     procese a šesť paralelných dopytov jednej obrazovky išlo za sebou.
 *
 * ČO ROBÍ, V PORADÍ:
 *
 *  a) Rozhodne, odkiaľ číta vendor: zo snímky /tmp/hades-vendor, keď jej
 *     odtlačok sedí s `vendor/` na mounte (~30 ms), inak z mountu. Aplikácia
 *     (`app/`, `routes/`, `config/`, šablóny) sa číta z mountu VŽDY. Procesu
 *     `php -S` pošle ten istý autoloader cez HADES_VENDOR_AUTOLOAD; použije ho
 *     router `server.php` v koreni projektu.
 *
 *  b) Cache (config, eventy, routy + manifesty balíkov) postaví do
 *     /tmp/hades-bootstrap — na disku KONTAJNERA, nie na mounte — a cestu k nim
 *     dá len procesom servera cez premenné APP_*_CACHE. Dve veci z toho:
 *       - pri každom štarte sa priečinok zmaže a postaví nanovo, takže platí
 *         jediné pravidlo „reštart = čerstvý kód, čerstvý .env, čerstvé cache";
 *       - `docker compose exec app php artisan test`, `tools/dev/probe.php`,
 *         queue ani scheduler tie premenné NEMAJÚ, takže cache nevidia. To je
 *         zámer, nie vedľajší účinok: config cache v `bootstrap/cache/` by si
 *         načítali aj testy a `phpunit.xml` (sqlite :memory:) by prestal platiť
 *         — RefreshDatabase by bežal nad ostrou MariaDB.
 *     Preto NIKDY nespúšťaj `php artisan config:cache` / `optimize` ručne.
 *
 *  c) `serve` beží V TOM ISTOM procese, ktorý cache postavil. Samostatný
 *     `php artisan optimize` pred `php artisan serve` by z mountu boli dva
 *     studené štarty CLI po ~5,5 s (zmerané: `php artisan --version` 5,3–6,0 s).
 *
 *  d) Odštiepený proces počká na port a pošle zahrievacie dopyty (zoznam
 *     nižšie) v JEDNEJ relácii. Tokeny si berie z configu tohto procesu a nikdy
 *     ich nevypisuje. Zahriatie je najlepšia snaha: zlyhanie server nezastaví.
 *
 *  e) Ten istý proces potom snímku vendor buď postaví (server bežal z mountu),
 *     alebo porovná s mountom súbor po súbore (bežal zo snímky) —
 *     hades_vendor_maintain().
 *
 * KEĎ SNÍMKA NIE JE (prvý štart po `up --force-recreate`, po zmene balíkov
 * composerom): štart ide z mountu ako pred ňou — port ~7 s, teplý ~12,6 s,
 * dopyt počas zahrievania 1,6–1,9 s — a snímka sa postaví na pozadí (~11 s).
 * `opcache.preload` by v tom režime kompiloval pred otvorením portu, ale chyba
 * v ňom nepustí server vôbec, preto tu nie je.
 *
 * Koniec zahriatia je v logu a v súbore /tmp/hades-bootstrap/warm.done.
 *
 * Súbor sa dá načítať aj z testu (`require_once`) — hlavný beh je až dole za
 * podmienkou, že ide o spustený skript.
 */

/** Priečinok cache na disku kontajnera. Prežije `restart`, nie `up --force-recreate`; aj tak sa pri štarte maže. */
const HADES_BOOTSTRAP_DIR = '/tmp/hades-bootstrap';

/**
 * Premenné, ktorými Laravel presmeruje svoje cache súbory
 * (Application::normalizeCachePath). Absolútna cesta sa berie tak, ako je.
 *
 * @return array<string, string>
 */
function hades_cache_env(string $dir = HADES_BOOTSTRAP_DIR): array
{
    return [
        'APP_CONFIG_CACHE' => $dir.'/config.php',
        'APP_ROUTES_CACHE' => $dir.'/routes.php',
        'APP_EVENTS_CACHE' => $dir.'/events.php',
        // Manifesty balíkov a providerov sa stavajú samy pri prvom boote. Na
        // mounte stojí už len overenie, či existujú, 2,6 ms za súbor na dopyt.
        'APP_PACKAGES_CACHE' => $dir.'/packages.php',
        'APP_SERVICES_CACHE' => $dir.'/services.php',
    ];
}

/**
 * Cache príkazy v poradí, v akom ich púšťa `php artisan optimize`. `view:cache`
 * tu zámerne nie je: skompilované šablóny žijú v storage/framework/views na
 * mounte a prežijú reštart, takže ich netreba stavať pri každom štarte.
 *
 * @return array<string, string> príkaz => premenná s cestou k výsledku
 */
function hades_cache_commands(): array
{
    return [
        'config:cache' => 'APP_CONFIG_CACHE',
        'event:cache' => 'APP_EVENTS_CACHE',
        'route:cache' => 'APP_ROUTES_CACHE',
    ];
}

/**
 * Zahrievacie dopyty. Každý musí byť GET bez vedľajších účinkov a bez volania
 * von (`/api/search` a `/api/console/models` budia Ollamu). `/api/duplicates`
 * chýba pre cenu: 985 ms aj teplý.
 *
 * Prvý v zozname ide SÁM: skompiluje jadro frameworku (~480 z 537 súborov).
 * Keby išlo osem dopytov naraz od začiatku, každý worker by čítal tie isté
 * súbory z mountu a platili by sa osemkrát.
 *
 * Zoznam stráži ColdStartConfigTest: cesta bez routy = pád, cesta s throttle
 * smie byť len tá, ktorú vymenúva hades_warm_throttled().
 *
 * @return list<string>
 */
function hades_warm_paths(): array
{
    return [
        '/up',
        '/',
        '/console',
        '/chat',
        '/api/today',
        '/api/journal',
        '/api/dashboard',
        '/api/mind/stats',
        '/api/structure',
        '/api/decisions',
        '/api/directives',
        '/api/runs',
        '/api/review/queue',
        '/api/nodes/1',
        '/api/console/threads',
        '/api/console/projects',
        // veľké odpovede (150 kB – 1,5 MB) nakoniec, nech nezdržia ľahké obrazovky
        '/api/tags',
        '/api/activations',
        '/api/library',
        '/api/mind?scope=live',
        // Úplne nakoniec: `mind:hygiene` beží cez Artisan::call, takže prvé
        // volanie kompiluje celú konzolu (163 príkazov, +181 súborov; zmerané
        // 2,5 s po reštarte, 0,2 s teplé). Skôr v zozname čítal z mountu súbežne
        // s obrazovkami a tie sa zahrievali 5,0 s namiesto 2,5–3,7 s.
        '/api/hygiene',
    ];
}

/**
 * Zahrievané cesty, ktoré MAJÚ throttle — vymenované, nie prehliadnuté.
 *
 * `/api/hygiene` má 6/min. Limit sa ráta na adresu klienta: zahriatie volá z
 * 127.0.0.1 vnútri kontajnera, používateľ prichádza cez Caddy (adresa jeho
 * kontajnera) alebo cez port 8088 (brána Dockeru), takže ide o iné vedro a
 * používateľovi z limitu neubudne (overené: 6 volaní cez 8080 hneď po zahriatí
 * prešlo, siedme dostalo 429). Preto zahriatie NESMIE ísť cez Caddy.
 *
 * @return list<string>
 */
function hades_warm_throttled(): array
{
    return ['/api/hygiene'];
}

/**
 * Snímka `vendor/` na disku kontajnera — odkiaľ štartér a server čítajú
 * framework, keď sa zhoduje s `vendor/` na mounte.
 *
 * PREČO (zmerané 2. 12. 2026): studený boot je 834 súborov × ~8 ms cez mount
 * = 6,6 s a 787 z nich je vendor. Ten istý boot s vendor na disku kontajnera
 * trvá 0,44 s (0,3–0,7 ms na súbor). Opcache s tým nepohne: `opcache.file_cache`
 * dal 5,3 s proti 5,4 s, lebo PHP súbor na mounte najprv OTVORÍ a až potom sa
 * pozrie do cache — platí sa otvorenie, nie kompilácia.
 *
 * Pravdou zostáva `vendor/` na mounte (composer beží nad ním, CLI a testy ho
 * čítajú ako doteraz). Snímka je len kópia, ktorú smie použiť štartér a jeho
 * `php -S`; pravidlá, kedy áno, sú v hades_vendor_decide().
 */
const HADES_VENDOR_DIR = '/tmp/hades-vendor';

/**
 * Súbory, ktoré composer prepíše pri KAŽDEJ zmene balíkov alebo autoloadu
 * (install, update, require, remove, dump-autoload). Ich obsah je odtlačok
 * stavu `vendor/` — päť čítaní cez mount namiesto 11 796 statov (10,8 s).
 *
 * Ručnú úpravu súboru vnútri balíka odtlačok NEVIDÍ; tú hľadá až
 * hades_vendor_drift() po zahriatí.
 *
 * @return list<string>
 */
function hades_vendor_fingerprint_files(): array
{
    return [
        'autoload.php',
        'composer/autoload_real.php',
        'composer/autoload_static.php',
        'composer/autoload_files.php',
        'composer/installed.php',
    ];
}

/** Odtlačok `vendor/`, alebo null, keď vendor nie je úplný (beží composer, chýba inštalácia). */
function hades_vendor_fingerprint(string $vendor): ?string
{
    $hash = hash_init('sha256');
    foreach (hades_vendor_fingerprint_files() as $file) {
        $content = @file_get_contents($vendor.'/'.$file);
        if ($content === false) {
            // `autoload_files.php` composer nevytvorí, keď žiadny balík nemá
            // `autoload.files`; všetko ostatné musí existovať vždy.
            if ($file !== 'composer/autoload_files.php') {
                return null;
            }
            $content = '';
        }
        hash_update($hash, $file."\0".strlen($content)."\0".$content);
    }

    return hash_final($hash);
}

/**
 * Smie tento štart čítať vendor zo snímky?
 *
 * Áno len vtedy, keď odtlačok uložený V snímke sedí s odtlačkom `vendor/` na
 * mounte práve teraz. Všetko ostatné (snímka ešte nie je, composer medzitým
 * niečo zmenil, kopírovanie nedobehlo, vypínač) znamená mount — pomalšie, ale
 * vždy správne. Tak ostáva v platnosti „reštart = čerstvý kód" aj pre balíky.
 *
 * `build` = má sa snímka po zahriatí postaviť nanovo.
 *
 * @return array{use: bool, build: bool, reason: string}
 */
function hades_vendor_decide(string $root, string $snapshot, ?string $switch): array
{
    if ($switch === '0') {
        return ['use' => false, 'build' => false, 'reason' => 'vypnutá (HADES_VENDOR_SNAPSHOT=0)'];
    }
    $current = hades_vendor_fingerprint($root.'/vendor');
    if ($current === null) {
        return ['use' => false, 'build' => false, 'reason' => 'vendor/ na mounte nie je úplný'];
    }
    $stored = @file_get_contents($snapshot.'/fingerprint');
    if ($stored === false) {
        return ['use' => false, 'build' => true, 'reason' => 'ešte nie je postavená'];
    }
    if (! hash_equals($current, trim($stored))) {
        return ['use' => false, 'build' => true, 'reason' => 'vendor/ sa od nej zmenil (composer)'];
    }
    if (! is_file($snapshot.'/vendor/autoload.php')) {
        return ['use' => false, 'build' => true, 'reason' => 'je neúplná'];
    }

    return ['use' => true, 'build' => false, 'reason' => 'sedí s vendor/ na mounte'];
}

/**
 * Položky koreňa projektu ako symlinky vedľa `vendor/` v snímke.
 *
 * Autoloader composera rieši cesty k triedam aplikácie relatívne od seba
 * (`__DIR__.'/../..'.'/app/…'`), takže zo snímky by `App\…` hľadal v
 * /tmp/hades-vendor/app. Symlink ho vráti na mount: aplikácia sa tak VŽDY číta
 * z mountu (čerstvý kód po reštarte), zo snímky ide len vendor. PHP si cestu
 * cez symlink rozvinie, takže `__FILE__` aj `base_path()` ostávajú /var/www/html.
 */
function hades_vendor_link_base(string $root, string $snapshot): void
{
    $entries = array_values(array_diff(scandir($root) ?: [], ['.', '..', 'vendor']));
    foreach ($entries as $entry) {
        $link = $snapshot.'/'.$entry;
        if (is_link($link)) {
            if (readlink($link) === $root.'/'.$entry) {
                continue;
            }
            @unlink($link);
        }
        @symlink($root.'/'.$entry, $link);
    }
    // položka, ktorá z koreňa zmizla, by ostala ako mŕtvy symlink
    foreach (array_diff(scandir($snapshot) ?: [], ['.', '..', 'vendor', 'fingerprint'], $entries) as $stale) {
        if (is_link($snapshot.'/'.$stale)) {
            @unlink($snapshot.'/'.$stale);
        }
    }
}

/**
 * Spustí príkaz cez bash, voliteľne mu pošle vstup. Vracia návratový kód a
 * koniec chybového výstupu (do logu, nikdy nie celý).
 *
 * @return array{code: int, error: string}
 */
function hades_shell(string $command, string $stdin = ''): array
{
    $process = proc_open(
        ['bash', '-c', 'set -o pipefail; '.$command],
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    if (! is_resource($process)) {
        return ['code' => 127, 'error' => 'proc_open zlyhal'];
    }
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $error = (string) stream_get_contents($pipes[2]);
    fclose($pipes[2]);

    return ['code' => proc_close($process), 'error' => substr(trim($error), -300)];
}

/**
 * Zoznam súborov pod `$base/vendor`: cesta => „veľkosť mtime". Čas na celé
 * sekundy — tar pri kopírovaní zlomky sekundy neprenáša.
 *
 * Paralelne po dodávateľoch: jeden prechod cez mount trval 10,8 s, osem naraz
 * 3,1 s (cena je čakanie na mount, nie CPU). Každý `find` píše do vlastného
 * súboru, lebo riadky z viacerých procesov do jednej rúry by sa mohli premiešať.
 *
 * @return array<string, string>|null null = výpis zlyhal
 */
function hades_vendor_listing(string $base, int $parallel): ?array
{
    $tmp = sys_get_temp_dir().'/hades-vendor-ls-'.getmypid().'-'.bin2hex(random_bytes(4));
    if (! @mkdir($tmp, 0700, true)) {
        return null;
    }
    try {
        $result = hades_shell(sprintf(
            'cd %s && find vendor -mindepth 1 -maxdepth 1 -print0 | xargs -0 -r -n 1 -P %d bash -c %s %s',
            escapeshellarg($base),
            max(1, $parallel),
            escapeshellarg('find "$1" -type f -printf "%s %T@ %p\n" > "$0/$$.lst"'),
            escapeshellarg($tmp),
        ));
        if ($result['code'] !== 0) {
            return null;
        }
        $out = [];
        foreach (glob($tmp.'/*.lst') ?: [] as $file) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $parts = explode(' ', $line, 3);
                if (count($parts) === 3) {
                    $out[$parts[2]] = $parts[0].' '.(int) $parts[1];
                }
            }
        }

        return $out;
    } finally {
        foreach (glob($tmp.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($tmp);
    }
}

/**
 * Súbory, v ktorých sa snímka líši od `vendor/` na mounte (chýba, navyše, iná
 * veľkosť alebo čas). Prázdne pole = zhodné; null = nedalo sa porovnať.
 *
 * Toto chytí, čo odtlačok nevidí: ručnú úpravu súboru v balíku.
 *
 * @return list<string>|null
 */
function hades_vendor_drift(string $root, string $snapshot, int $parallel = 6): ?array
{
    $mount = hades_vendor_listing($root, $parallel);
    $copy = hades_vendor_listing($snapshot, $parallel);
    if ($mount === null || $copy === null || $mount === []) {
        return null;
    }
    $changed = [];
    foreach ($mount as $path => $stamp) {
        if (($copy[$path] ?? null) !== $stamp) {
            $changed[] = $path;
        }
    }

    return array_values(array_merge($changed, array_keys(array_diff_key($copy, $mount))));
}

/**
 * Postaví snímku nanovo vedľa starej a vymení ju až hotovú a overenú.
 *
 * 11 796 súborov / 105 MB cez mount: 16 tarov naraz 10,0 s. Preto sa stavia
 * NA POZADÍ po zahriatí a len keď ju server práve nepoužíva (beží z mountu) —
 * štart na ňu nikdy nečaká.
 *
 * Odtlačok sa berie PRED kopírovaním a porovná PO ňom: composer, ktorý by
 * bežal súbežne, tak nenechá v snímke polovicu starého a polovicu nového.
 *
 * @return array{ok: bool, detail: string}
 */
function hades_vendor_build(string $root, string $snapshot, int $parallel = 8): array
{
    $since = hrtime(true);
    $before = hades_vendor_fingerprint($root.'/vendor');
    if ($before === null) {
        return ['ok' => false, 'detail' => 'vendor/ na mounte nie je úplný'];
    }

    $new = $snapshot.'.new';
    $old = $snapshot.'.old';
    hades_shell('rm -rf '.escapeshellarg($new).' '.escapeshellarg($old));
    if (! @mkdir($new.'/vendor', 0755, true)) {
        return ['ok' => false, 'detail' => 'nedá sa vytvoriť '.$new];
    }

    // Jednotka kopírovania = balík (vendor/laravel/framework), nie dodávateľ:
    // inak by jeden tar niesol celé laravel/* a ostatné procesy by stáli.
    $units = [];
    foreach (array_diff(scandir($root.'/vendor') ?: [], ['.', '..']) as $entry) {
        $children = is_dir($root.'/vendor/'.$entry) ? array_diff(scandir($root.'/vendor/'.$entry) ?: [], ['.', '..']) : [];
        if ($children === []) {
            $units[] = 'vendor/'.$entry;
        }
        foreach ($children as $child) {
            $units[] = 'vendor/'.$entry.'/'.$child;
        }
    }

    $copy = hades_shell(sprintf(
        'cd %s && xargs -0 -r -n 2 -P %d bash -c %s %s',
        escapeshellarg($root),
        max(1, $parallel),
        escapeshellarg('set -o pipefail; tar -cf - "$@" | tar -xf - -C "$0"'),
        escapeshellarg($new),
    ), implode("\0", $units)."\0");
    if ($copy['code'] !== 0) {
        return ['ok' => false, 'detail' => 'kopírovanie zlyhalo (kód '.$copy['code'].'): '.$copy['error']];
    }

    $drift = hades_vendor_drift($root, $new, $parallel);
    if ($drift !== []) {
        return ['ok' => false, 'detail' => $drift === null ? 'kópiu sa nepodarilo overiť' : 'kópia sa líši v '.count($drift).' súboroch, napr. '.$drift[0]];
    }
    if (hades_vendor_fingerprint($root.'/vendor') !== $before) {
        return ['ok' => false, 'detail' => 'vendor/ sa počas kopírovania zmenil (beží composer?)'];
    }

    hades_vendor_link_base($root, $new);
    // Odtlačok ako POSLEDNÝ: snímka bez neho sa nikdy nepoužije.
    if (@file_put_contents($new.'/fingerprint', $before) === false) {
        return ['ok' => false, 'detail' => 'nedá sa zapísať odtlačok'];
    }
    if (is_dir($snapshot) && ! @rename($snapshot, $old)) {
        return ['ok' => false, 'detail' => 'starú snímku sa nepodarilo odložiť'];
    }
    if (! @rename($new, $snapshot)) {
        return ['ok' => false, 'detail' => 'novú snímku sa nepodarilo nasadiť'];
    }
    hades_shell('rm -rf '.escapeshellarg($old));

    return ['ok' => true, 'detail' => count($units).' balíkov za '.hades_ms($since)];
}

/**
 * Údržba snímky po zahriatí (v odštiepenom procese, server už odpovedá):
 *  - server beží z mountu → postaviť snímku pre ĎALŠÍ štart;
 *  - server beží zo snímky → porovnať ju s mountom súbor po súbore. Rozdiel
 *    znamená ručnú úpravu vo vendor/, ktorú odtlačok nevidel: tento beh ju
 *    NEMÁ. Odtlačok sa preto zmaže, aby ďalší reštart išiel z mountu, a do logu
 *    ide veta, ktorá to povie. Server sa sám nereštartuje — reštart kontajnera
 *    by zabil aj `docker compose exec` procesy v ňom (bežiaci composer, testy).
 *
 * Vracia vetu do logu (prázdnu, keď nebolo čo robiť) — nevypisuje sama, aby
 * sa dala zavolať z testu.
 *
 * @param  array{use: bool, build: bool, reason: string}  $mode
 * @return array{action: 'verified'|'drift'|'unverified'|'built'|'build-failed'|'none', message: string}
 */
function hades_vendor_maintain(string $root, string $snapshot, array $mode): array
{
    if ($mode['use']) {
        $since = hrtime(true);
        $drift = hades_vendor_drift($root, $snapshot);
        if ($drift === null) {
            return ['action' => 'unverified', 'message' => 'vendor: snímku sa nepodarilo porovnať s mountom (beh pokračuje zo snímky)'];
        }
        if ($drift !== []) {
            @unlink($snapshot.'/fingerprint');

            return ['action' => 'drift', 'message' => sprintf(
                'POZOR: vendor/ na mounte sa líši od snímky v %d súboroch (napr. %s) — ručná úprava balíka? TENTO beh ju nemá. Reštartuj ešte raz: pôjde z mountu a snímka sa postaví nanovo.',
                count($drift),
                $drift[0],
            )];
        }

        return ['action' => 'verified', 'message' => 'vendor: snímka overená proti mountu za '.hades_ms($since)];
    }
    if ($mode['build']) {
        $built = hades_vendor_build($root, $snapshot);

        return $built['ok']
            ? ['action' => 'built', 'message' => 'vendor: snímka postavená ('.$built['detail'].') — ďalší reštart z nej nabehne rýchlo']
            : ['action' => 'build-failed', 'message' => 'vendor: snímku sa nepodarilo postaviť ('.$built['detail'].') — ďalší reštart pôjde opäť z mountu'];
    }

    return ['action' => 'none', 'message' => ''];
}

/** Hodnota `--port=` z argumentov `serve`; bez nej platí predvoľba Laravelu. */
function hades_serve_port(array $args): int
{
    foreach ($args as $i => $arg) {
        if (preg_match('/^--port=(\d+)$/', (string) $arg, $m)) {
            return (int) $m[1];
        }
        if ($arg === '--port' && isset($args[$i + 1]) && ctype_digit((string) $args[$i + 1])) {
            return (int) $args[$i + 1];
        }
    }

    return (int) (getenv('SERVER_PORT') ?: 8000);
}

/**
 * `serve` bez `--no-reload` má dva následky, oba tiché: zahodí
 * PHP_CLI_SERVER_WORKERS (jeden proces namiesto ôsmich) a procesu `php -S`
 * nepustí iné premenné než svoj krátky zoznam — teda ani cesty ku cache.
 * Preto ho štartér doplní, aj keby z compose vypadol.
 *
 * @param  list<string>  $args
 * @return list<string>
 */
function hades_serve_args(array $args): array
{
    if (($args[0] ?? '') === 'serve' && ! in_array('--no-reload', $args, true)) {
        $args[] = '--no-reload';
    }

    return array_values($args);
}

function hades_log(string $message): void
{
    fwrite(STDERR, '  [start] '.$message.PHP_EOL);
}

function hades_ms(float $since): string
{
    return number_format((hrtime(true) - $since) / 1e6, 0, ',', ' ').' ms';
}

/** Zmaže a nanovo vytvorí priečinok cache — „reštart = čerstvé cache" začína tu. */
function hades_reset_dir(string $dir): void
{
    if (is_dir($dir)) {
        foreach (glob($dir.'/*') ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    } else {
        @mkdir($dir, 0700, true);
    }
}

/**
 * Pošle dopyty na lokálny server, najviac $concurrency naraz.
 *
 * `cookies` = meno => hodnota zo `Set-Cookie` odpovedí (pre jednu reláciu zahriatia).
 *
 * @param  list<array{path: string, method?: string, headers?: list<string>, body?: string}>  $requests
 * @return array{count: int, failed: int, slowest: string, slowest_ms: float, cookies: array<string, string>}
 */
function hades_warm_batch(int $port, array $requests, int $concurrency): array
{
    $multi = curl_multi_init();
    $queue = $requests;
    $active = [];
    $out = ['count' => 0, 'failed' => 0, 'slowest' => '', 'slowest_ms' => 0.0, 'cookies' => []];

    $add = function () use (&$queue, &$active, &$out, $multi, $port): void {
        $request = array_shift($queue);
        $handle = curl_init('http://127.0.0.1:'.$port.$request['path']);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $request['method'] ?? 'GET',
            CURLOPT_HTTPHEADER => array_merge(['User-Agent: hades-warmup'], $request['headers'] ?? []),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 30,
            // nové spojenie na každý dopyt — inak by keep-alive držal všetko na jednom workeri
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$out): int {
                if (preg_match('/^Set-Cookie:\s*([^=;\s]+)=([^;\r\n]*)/i', $line, $m)) {
                    $out['cookies'][$m[1]] = $m[2];
                }

                return strlen($line);
            },
        ]);
        if (isset($request['body'])) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $request['body']);
        }
        curl_multi_add_handle($multi, $handle);
        $active[(int) $handle] = $request['path'];
    };

    while ($queue !== [] || $active !== []) {
        while ($queue !== [] && count($active) < $concurrency) {
            $add();
        }
        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 0.2);

        while ($info = curl_multi_info_read($multi)) {
            $handle = $info['handle'];
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $ms = curl_getinfo($handle, CURLINFO_TOTAL_TIME) * 1000;
            $out['count']++;
            if ($info['result'] !== CURLE_OK || $status < 200 || $status >= 400) {
                $out['failed']++;
            }
            if ($ms > $out['slowest_ms']) {
                $out['slowest_ms'] = $ms;
                $out['slowest'] = strtok($active[(int) $handle], '?');
            }
            unset($active[(int) $handle]);
            curl_multi_remove_handle($multi, $handle);
        }
    }
    curl_multi_close($multi);

    return $out;
}

/**
 * Cookie zahrievacej relácie. Mimo HADES_BOOTSTRAP_DIR (ten sa pri štarte maže),
 * aby prežila reštart — viď hades_warm().
 */
const HADES_WARM_COOKIE = '/tmp/hades-warm.cookie';

/**
 * Telo odštiepeného procesu: počká na port, zahreje, zapíše značku. Vracia
 * vetu do logu.
 *
 * JEDNA RELÁCIA NA VŠETKY ZAHRIATIA. Každý dopyt bez cookie na `/` alebo
 * `/api/*` založí nový súbor v storage/framework/sessions (zmerané 2. 12. 2026:
 * 3 dopyty = +3 súbory; `/up` a `/mcp` nie) a relácia žije 30 dní. Zahriatie
 * bez cookie tak pridávalo 20 súborov za každý reštart. Tie súbory nie sú
 * zadarmo: upratovanie relácií (lotéria 2 zo 100 dopytov) prejde celý priečinok
 * cez mount — pri 1 901 súboroch 2,9 s, a to je tá „zriedkavá špička" z php.ini.
 * Preto si zahriatie cookie z prvej odpovede zapamätá, pošle ju vo zvyšných
 * dopytoch a uloží pre ďalší reštart: jeden súbor relácie natrvalo.
 *
 * @param  array{ui_header: string, ui_token: string, mcp_token: string}  $auth
 */
function hades_warm(int $port, int $workers, array $auth, string $dir, float $bootedAt, string $cookieFile = HADES_WARM_COOKIE): string
{
    // `artisan serve` v rodičovi ešte len spúšťa `php -S`; port sa otvorí o ~0,2 s.
    $deadline = microtime(true) + 90;
    while (true) {
        $socket = @stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $error, 0.5);
        if ($socket !== false) {
            fclose($socket);
            break;
        }
        if (microtime(true) > $deadline) {
            return 'zahriatie: port '.$port.' sa do 90 s neotvoril, vynechávam';
        }
        usleep(20_000);
    }
    $listening = hrtime(true);

    $ui = $auth['ui_token'] === '' ? [] : [$auth['ui_header'].': '.$auth['ui_token']];
    $requests = array_map(
        fn (string $path) => ['path' => $path, 'headers' => array_merge(['Accept: '.(str_starts_with($path, '/api/') ? 'application/json' : 'text/html')], $ui)],
        hades_warm_paths(),
    );
    $withCookie = static function (array $request, string $cookie): array {
        if ($cookie !== '') {
            $request['headers'][] = 'Cookie: '.$cookie;
        }

        return $request;
    };

    // 1. jadro frameworku — jeden dopyt, zvyšok workerov zatiaľ nečíta to isté z mountu
    $first = hades_warm_batch($port, [array_shift($requests)], 1);

    // 2. relácia — jeden dopyt s cookie z minulého štartu (ak je). Odpoveď ju
    //    buď potvrdí, alebo vydá novú (prvý štart, relácia vypršala, iný APP_KEY).
    $cookie = trim((string) @file_get_contents($cookieFile));
    $session = hades_warm_batch($port, [$withCookie(array_shift($requests), $cookie)], 1);
    if ($session['cookies'] !== []) {
        $cookie = implode('; ', array_map(
            fn (string $name, string $value) => $name.'='.$value,
            array_keys($session['cookies']),
            $session['cookies'],
        ));
        // Cookie relácie je prístupový údaj: len pre roota v kontajneri, nikdy do logu.
        @touch($cookieFile);
        @chmod($cookieFile, 0600);
        @file_put_contents($cookieFile, $cookie);
    }

    // 3. obrazovky a MCP — toľko naraz, koľko je workerov; všetky v tej istej relácii
    $requests = array_map(fn (array $request) => $withCookie($request, $cookie), $requests);
    if ($auth['mcp_token'] !== '') {
        // Prvé `tools/list` MCP klienta trvalo za studena 2,9 s (21 nástrojov, 27 kB).
        $requests[] = [
            'path' => '/mcp',
            'method' => 'POST',
            'headers' => ['Authorization: Bearer '.$auth['mcp_token'], 'Content-Type: application/json', 'Accept: application/json, text/event-stream'],
            'body' => '{"jsonrpc":"2.0","id":1,"method":"tools/list"}',
        ];
    }
    $rest = hades_warm_batch($port, $requests, max(1, $workers));

    // 4. každý worker aspoň raz: súbežné dopyty nemôže vybaviť jeden proces
    $each = $workers > 1
        ? hades_warm_batch($port, array_fill(0, $workers * 2, ['path' => '/up']), $workers * 2)
        : ['count' => 0, 'failed' => 0, 'slowest' => '', 'slowest_ms' => 0.0];

    $failed = $first['failed'] + $session['failed'] + $rest['failed'] + $each['failed'];
    $slowest = $first;
    foreach ([$session, $rest] as $batch) {
        if ($batch['slowest_ms'] > $slowest['slowest_ms']) {
            $slowest = $batch;
        }
    }
    @file_put_contents($dir.'/warm.done', (string) round((hrtime(true) - $bootedAt) / 1e6));

    return sprintf(
        'zahriate: %d dopytov za %s od otvorenia portu (najpomalší %s %.0f ms%s), %d workerov; server je teplý %s po štarte kontajnera',
        $first['count'] + $session['count'] + $rest['count'] + $each['count'],
        hades_ms($listening),
        $slowest['slowest'],
        $slowest['slowest_ms'],
        $failed > 0 ? ', '.$failed.' neúspešných' : '',
        $workers,
        hades_ms($bootedAt),
    );
}

// ---------------------------------------------------------------------------
// Hlavný beh — len keď je súbor spustený, nie keď ho načíta test.
// ---------------------------------------------------------------------------
if (PHP_SAPI !== 'cli' || ! isset($_SERVER['SCRIPT_FILENAME']) || realpath((string) $_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return;
}

$bootedAt = hrtime(true);
$root = dirname(__DIR__, 2);
$args = hades_serve_args(array_slice($_SERVER['argv'], 1));
if ($args === []) {
    fwrite(STDERR, "Použitie: php docker/php/start.php serve --host=0.0.0.0 --port=8080 --no-reload\n");
    exit(2);
}

// Pod compose je štartér PID 1. Ručné spustenie v bežiacom kontajneri (ladenie
// na inom porte) dostane vlastný priečinok, aby živému serveru nezmazalo cache
// pod rukami.
$dir = posix_getpid() === 1 ? HADES_BOOTSTRAP_DIR : HADES_BOOTSTRAP_DIR.'-'.posix_getpid();
hades_reset_dir($dir);
foreach (hades_cache_env($dir) as $key => $value) {
    // Všetky tri miesta: Laravel číta $_SERVER/$_ENV/getenv a `serve` posiela
    // procesu `php -S` práve $_ENV.
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
}

// Cache omylom postavená na mounte by otrávila testy aj CLI (viď hlavička).
foreach (['config.php', 'routes-v7.php', 'events.php'] as $stale) {
    if (is_file($root.'/bootstrap/cache/'.$stale)) {
        hades_log('POZOR: bootstrap/cache/'.$stale.' existuje na mounte — načítajú ju testy aj CLI. Zmaž ju: php artisan optimize:clear');
    }
}

// Vendor zo snímky na disku kontajnera, keď sedí s mountom; inak z mountu.
// Rozhoduje sa PRED prvým `require` — dva autoloadery v jednom procese sa
// nedajú (trieda ComposerAutoloaderInit… by sa deklarovala dvakrát).
$switch = getenv('HADES_VENDOR_SNAPSHOT');
$vendorMode = hades_vendor_decide($root, HADES_VENDOR_DIR, $switch === false ? null : trim($switch));
$autoload = $root.'/vendor/autoload.php';
if ($vendorMode['use']) {
    hades_vendor_link_base($root, HADES_VENDOR_DIR);
    $autoload = HADES_VENDOR_DIR.'/vendor/autoload.php';
    // Router `server.php` v koreni projektu podľa tejto premennej načíta ten
    // istý autoloader; bez nej sa správa ako pôvodný router Laravelu.
    putenv('HADES_VENDOR_AUTOLOAD='.$autoload);
    $_ENV['HADES_VENDOR_AUTOLOAD'] = $_SERVER['HADES_VENDOR_AUTOLOAD'] = $autoload;
}
$decidedMs = hades_ms($bootedAt);
if (posix_getpid() === 1) {
    // Reštart uprostred porovnávania snímky zabije proces skôr, než po sebe
    // uprace (zmerané: 11 priečinkov po 9 reštartoch). Sú na disku kontajnera,
    // takže ich zmazanie nič nestojí — ale samy by nezmizli nikdy.
    foreach (glob(sys_get_temp_dir().'/hades-vendor-ls-*', GLOB_ONLYDIR) ?: [] as $leftover) {
        array_map('unlink', glob($leftover.'/*') ?: []);
        @rmdir($leftover);
    }
}

require $autoload;
/** @var Illuminate\Foundation\Application $app */
$app = require $root.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
// Boot konzoly zvlášť, nech sa jeho čas (studené CLI, ~5 s) nepripíše prvej cache.
$kernel->bootstrap();
$kernel->all();
$bootMs = hades_ms($bootedAt);

$built = [];
foreach (hades_cache_commands() as $command => $envKey) {
    $since = hrtime(true);
    try {
        // Výstup príkazu sa zahadzuje; výnimka aj nenulový kód idú do logu nižšie.
        $ok = $kernel->call($command) === 0;
        $problem = $ok ? '' : 'kód != 0';
    } catch (Throwable $e) {
        $ok = false;
        $problem = $e::class.': '.$e->getMessage();
    }
    if ($ok) {
        $built[] = strtok($command, ':').' '.hades_ms($since);
    } else {
        // Polovičná cache je horšia než žiadna: bez súboru si Laravel načíta
        // config/routy priamo (pomalšie, ale správne) a server nabehne.
        @unlink(hades_cache_env($dir)[$envKey]);
        hades_log($command.' ZLYHAL ('.$problem.') — server beží bez tejto cache');
    }
}
hades_log(sprintf(
    'vendor %s — snímka %s (rozhodnuté za %s); boot konzoly %s; cache v %s: %s',
    $vendorMode['use'] ? 'zo snímky '.HADES_VENDOR_DIR : 'z mountu',
    $vendorMode['reason'],
    $decidedMs,
    $bootMs,
    $dir,
    $built === [] ? 'žiadna' : implode(', ', $built),
));

// `config:cache` a `route:cache` si na čítanie postavia vlastnú inštanciu
// aplikácie a tá sa zapíše ako globálna. Vrátime späť tú, v ktorej beží `serve`.
Illuminate\Container\Container::setInstance($app);
Illuminate\Support\Facades\Facade::clearResolvedInstances();
Illuminate\Support\Facades\Facade::setFacadeApplication($app);

pcntl_async_signals(true);
// `artisan serve` ako PID 1 nemá predvolenú reakciu na SIGTERM, takže
// `docker compose restart app` bez `-t 1` čakal 10 s na SIGKILL (zmerané 11 s).
// Ukončenie cez exit() pustí deštruktor Symfony Process, ktorý zastaví `php -S`.
foreach ([SIGTERM, SIGINT] as $signal) {
    pcntl_signal($signal, static function () use ($signal): void {
        exit(128 + $signal);
    });
}

if ($args[0] === 'serve') {
    $auth = [
        'ui_header' => App\Http\Middleware\AuthenticateUi::HEADER,
        'ui_token' => (string) config('hades.ui_token'),
        'mcp_token' => (string) config('hades.mcp_token'),
    ];
    $workers = max(1, (int) getenv('PHP_CLI_SERVER_WORKERS'));
    $warmPid = pcntl_fork();
    if ($warmPid === 0) {
        try {
            hades_log(hades_warm(hades_serve_port($args), $workers, $auth, $dir, $bootedAt));
        } catch (Throwable $e) {
            hades_log('zahriatie zlyhalo: '.$e::class);
        }
        // Snímku spravuje len štartér kontajnera (PID 1). Ručne spustený
        // štartér na inom porte ju smie čítať, nie prestavovať pod živým serverom.
        if (posix_getppid() === 1) {
            try {
                $maintained = hades_vendor_maintain($root, HADES_VENDOR_DIR, $vendorMode);
                if ($maintained['message'] !== '') {
                    hades_log($maintained['message']);
                }
            } catch (Throwable $e) {
                hades_log('vendor: údržba snímky zlyhala: '.$e::class);
            }
        }
        exit(0);
    }
    if ($warmPid > 0) {
        // Zahrievací proces skončí o pár sekúnd; bez prevzatia by ostal ako
        // zombie do ďalšieho reštartu. Preberá sa LEN on — stav `php -S` si
        // číta Symfony Process sám.
        pcntl_signal(SIGCHLD, static function () use ($warmPid): void {
            pcntl_waitpid($warmPid, $status, WNOHANG);
        });
    }
}

// Odtiaľto je to presne súbor `artisan`: ten istý ServeCommand, ten istý výstup.
$_SERVER['argv'] = array_merge(['artisan'], $args);
$_SERVER['argc'] = count($_SERVER['argv']);
exit($app->handleCommand(new Symfony\Component\Console\Input\ArgvInput($_SERVER['argv'])));
