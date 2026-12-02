<?php

namespace Tests\Feature;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Zmluva o studenom štarte: `docker/php/start.php` + služba `app` v
 * `docker-compose.yml`.
 *
 * Zmerané 1. 12. 2026 (repo je bind-mount z Windows, ~8 ms na prečítaný súbor):
 * prvý `/up` po reštarte 3,06 s, teplý dopyt 124 ms, z toho 86–104 ms
 * prehľadávanie `config/`, a appka bežala na JEDNOM procese, lebo `artisan
 * serve` bez `--no-reload` premennú PHP_CLI_SERVER_WORKERS zahodí. Štartér to
 * rieši cache na disku kontajnera a zahriatím; po zmene teplý `/up` 34 ms a
 * prvé dopyty obrazoviek po zahriatí 26–77 ms.
 *
 * PHPUnit beh servera nevidí, takže tu sa stráži to, čo sa dá pokaziť potichu:
 *
 *  - `--no-reload` vypadne z compose → späť jeden proces a žiadna cache
 *    (procesu `php -S` sa cesty k nej neprenesú), bez jedinej chyby v logu;
 *  - cache sa presunie na mount alebo jej cesta do `environment:` → načítajú
 *    ju aj testy a `phpunit.xml` (sqlite :memory:) prestane platiť;
 *  - niekto zavolá `env()` mimo `config/` → s config cache vráti null;
 *  - routa alebo config sa nedá serializovať → štartér cache zahodí a server
 *    beží pomaly, opäť bez chyby;
 *  - zahrievací zoznam mieri na routu, ktorá zmizla, alebo doň pribudne routa
 *    s throttle, o ktorej nikto nerozhodol.
 *
 * Skutočné časy sa merajú na bežiacom stacku — CLAUDE.md, „Docker a opcache".
 */
class ColdStartConfigTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Súbor pri načítaní len definuje funkcie; hlavný beh je za podmienkou,
        // že ide o spustený skript.
        require_once base_path('docker/php/start.php');
    }

    /** Príkaz služby z docker-compose.yml (bez komentárov — pravidlo sa nesmie „splniť" vetou v komentári). */
    private function composeCommand(string $service): string
    {
        $inside = false;
        foreach (explode("\n", str_replace("\r", '', (string) file_get_contents(base_path('docker-compose.yml')))) as $line) {
            if (preg_match('/^  ([a-z]+):\s*$/', $line, $m)) {
                $inside = $m[1] === $service;

                continue;
            }
            if ($inside && preg_match('/^    command:\s*(.+)$/', $line, $m)) {
                return trim($m[1]);
            }
        }

        $this->fail("Služba `$service` nemá v docker-compose.yml riadok `command:` — parser by inak vrátil prázdny reťazec a tvrdenia nižšie by prešli naprázdno.");
    }

    public function test_app_starts_serve_through_the_starter_with_real_workers(): void
    {
        $command = $this->composeCommand('app');

        $this->assertStringStartsWith('php docker/php/start.php serve ', $command);
        $this->assertStringContainsString('--port=8080', $command);
        $this->assertStringContainsString(
            '--no-reload',
            $command,
            'Bez --no-reload `artisan serve` ignoruje PHP_CLI_SERVER_WORKERS (jeden proces) a procesu `php -S` nepustí cesty ku cache.',
        );
        $this->assertMatchesRegularExpression('/^\s+PHP_CLI_SERVER_WORKERS:\s*[2-9]\d*\s*$/m', (string) file_get_contents(base_path('docker-compose.yml')));
    }

    public function test_starter_adds_no_reload_even_when_compose_loses_it(): void
    {
        $this->assertSame(
            ['serve', '--host=0.0.0.0', '--port=8080', '--no-reload'],
            hades_serve_args(['serve', '--host=0.0.0.0', '--port=8080']),
        );
        $this->assertSame(['serve', '--no-reload'], hades_serve_args(['serve', '--no-reload']), 'nesmie ho pridať dvakrát');
        $this->assertSame(['queue:work', 'redis'], hades_serve_args(['queue:work', 'redis']), 'iný príkaz sa nemení');

        $this->assertSame(8080, hades_serve_port(['serve', '--host=0.0.0.0', '--port=8080', '--no-reload']));
        $this->assertSame(8099, hades_serve_port(['serve', '--port', '8099']));
    }

    public function test_caches_live_on_the_container_disk_and_laravel_honours_the_paths(): void
    {
        $env = hades_cache_env();

        $this->assertSame(
            ['APP_CONFIG_CACHE', 'APP_ROUTES_CACHE', 'APP_EVENTS_CACHE', 'APP_PACKAGES_CACHE', 'APP_SERVICES_CACHE'],
            array_keys($env),
        );
        foreach ($env as $key => $path) {
            $this->assertStringStartsWith('/tmp/', $path, "$key musí byť na disku kontajnera, nie na mounte");
            $this->assertStringStartsNotWith(base_path(), $path);
        }

        // Kalibrácia: tie premenné musia byť presne tie, ktoré číta táto verzia
        // Laravelu — po premenovaní by štartér staval cache, ktorú nikto nenačíta.
        $this->withEnv($env, function () use ($env): void {
            $this->assertSame($env['APP_CONFIG_CACHE'], $this->app->getCachedConfigPath());
            $this->assertSame($env['APP_ROUTES_CACHE'], $this->app->getCachedRoutesPath());
            $this->assertSame($env['APP_EVENTS_CACHE'], $this->app->getCachedEventsPath());
            $this->assertSame($env['APP_PACKAGES_CACHE'], $this->app->getCachedPackagesPath());
            $this->assertSame($env['APP_SERVICES_CACHE'], $this->app->getCachedServicesPath());
        });
        $this->assertStringStartsWith(base_path(), $this->app->getCachedConfigPath(), 'withEnv po sebe neupratal');
    }

    /**
     * Cesty ku cache smú dostať LEN procesy servera (štartér ich nastaví sám
     * sebe). V `environment:` alebo v image by ich zdedil aj `docker compose
     * exec app php artisan test` — a testy by bežali s ostrým configom.
     */
    public function test_cache_paths_are_not_set_for_the_whole_container(): void
    {
        foreach (['docker-compose.yml', 'docker/php/Dockerfile', 'docker/php/php.ini', 'phpunit.xml'] as $file) {
            $this->assertDoesNotMatchRegularExpression(
                '/^\s*(?:-\s*|ENV\s+)?APP_(?:CONFIG|ROUTES|EVENTS|PACKAGES|SERVICES)_CACHE\b/m',
                (string) file_get_contents(base_path($file)),
                "$file nastavuje cestu ku cache pre celý kontajner",
            );
        }

        foreach (['queue', 'scheduler', 'reverb'] as $service) {
            $this->assertStringStartsWith(
                'php artisan ',
                $this->composeCommand($service),
                "`$service` je dlho bežiaci proces a config si číta raz — cez štartér by platil druhý studený štart CLI (~5,5 s) bez úžitku",
            );
        }
    }

    public function test_nothing_outside_config_calls_env(): void
    {
        $roots = ['app', 'routes', 'resources/views', 'database', 'bootstrap/app.php', 'bootstrap/providers.php', 'public/index.php'];

        $this->assertSame(
            [],
            $this->envCalls($roots),
            'S config cache sa .env nenačíta a env() vráti null — hodnotu daj do config/*.php a čítaj cez config().',
        );

        // Kalibrácia: ten istý skener musí volania v config/ NÁJSŤ, inak by
        // prázdny výsledok vyššie neznamenal nič.
        $this->assertNotSame([], $this->envCalls(['config']));
    }

    /**
     * Volania funkcií env() / getenv() v daných cestách ako `súbor:riadok`.
     * Cez tokeny, nie regex: slovo v komentári ani metóda `->env()` sa nepočíta.
     *
     * @param  list<string>  $roots
     * @return list<string>
     */
    private function envCalls(array $roots): array
    {
        $hits = [];
        foreach ($roots as $root) {
            $path = base_path($root);
            $files = is_dir($path)
                ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS))
                : (is_file($path) ? [new \SplFileInfo($path)] : []);
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $tokens = array_values(array_filter(
                    token_get_all((string) file_get_contents($file->getPathname())),
                    fn ($t) => ! is_array($t) || ! in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
                ));
                foreach ($tokens as $i => $token) {
                    if (! is_array($token) || ! in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)
                        || ! in_array(strtolower(ltrim($token[1], '\\')), ['env', 'getenv'], true)) {
                        continue;
                    }
                    $before = $tokens[$i - 1] ?? null;
                    $isCall = ($tokens[$i + 1] ?? null) === '('
                        && ! (is_array($before) && in_array($before[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true));
                    if ($isCall) {
                        $hits[] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname()).':'.$token[2];
                    }
                }
            }
        }

        return $hits;
    }

    /**
     * To isté, čo robí štartér pri každom štarte kontajnera, ale do dočasného
     * priečinka. Keď to padne tu, na serveri by cache potichu chýbala.
     */
    public function test_config_and_routes_can_be_cached(): void
    {
        $dir = sys_get_temp_dir().'/hades-coldstart-test-'.getmypid();
        @mkdir($dir, 0700, true);
        $env = hades_cache_env($dir);

        try {
            $this->withEnv($env, function () use ($env): void {
                foreach (array_keys(hades_cache_commands()) as $command) {
                    $this->assertSame(0, Artisan::call($command), "`$command` zlyhal: ".Artisan::output());
                    // príkaz si postavil vlastnú inštanciu aplikácie a nechal ju ako globálnu
                    Container::setInstance($this->app);
                    Facade::clearResolvedInstances();
                    Facade::setFacadeApplication($this->app);
                }

                $config = require $env['APP_CONFIG_CACHE'];
                $this->assertIsArray($config['hades'] ?? null);
                $this->assertArrayHasKey('ui_token', $config['hades']);

                $routes = (string) file_get_contents($env['APP_ROUTES_CACHE']);
                // `/mcp` sa registruje v `then:` closure v bootstrap/app.php — musí byť v cache tiež
                foreach (["'/mcp'", "'/api/today'", "'/up'"] as $needle) {
                    $this->assertStringContainsString($needle, $routes);
                }
            });
        } finally {
            foreach (glob($dir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
            Container::setInstance($this->app);
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($this->app);
        }
    }

    public function test_warm_up_only_touches_get_routes_and_names_every_throttled_one(): void
    {
        $paths = hades_warm_paths();

        $this->assertSame('/up', $paths[0], 'prvý dopyt ide sám a kompiluje jadro frameworku — má byť čo najlacnejší');
        $this->assertGreaterThanOrEqual(10, count($paths));

        $throttled = [];
        foreach ($paths as $path) {
            $route = Route::getRoutes()->match(Request::create($path, 'GET'));

            $this->assertFalse($route->isFallback, "$path nemá routu");
            $this->assertContains('GET', $route->methods());

            foreach (Route::gatherRouteMiddleware($route) as $middleware) {
                if (stripos(is_string($middleware) ? $middleware : $middleware::class, 'throttle') !== false) {
                    $throttled[] = strtok($path, '?');
                }
            }
        }

        // Routa s throttle v zozname byť smie, ale len vedome: zahriatie má
        // vlastné vedro (127.0.0.1 v kontajneri), a to treba pri každej novej
        // ceste znova zvážiť — nie zistiť z 429 u používateľa.
        $this->assertSame(hades_warm_throttled(), array_values(array_unique($throttled)));
        $this->assertStringContainsString("curl_init('http://127.0.0.1:'", (string) file_get_contents(base_path('docker/php/start.php')), 'zahriatie nesmie ísť cez Caddy — delilo by sa s používateľom o limit');

        foreach (['/api/search', '/api/console/models', '/api/duplicates'] as $excluded) {
            $this->assertNotContains($excluded, array_map(fn (string $p) => strtok($p, '?'), $paths));
        }
    }

    /**
     * Zahriatie proti maketovému serveru, ktorý sa správa ako Laravel: dopyt
     * bez cookie dostane NOVÚ reláciu, `/up` a `/mcp` relácie nemajú.
     *
     * Zmerané 2. 12. 2026: každý dopyt bez cookie na `/` a `/api/*` založí súbor
     * v storage/framework/sessions (žije 30 dní) a upratovanie relácií — lotéria
     * 2 zo 100 dopytov — prejde celý priečinok cez mount: 1 901 súborov = 2,9 s
     * na dopyt, ktorý mal trvať 30 ms. Zahriatie bez cookie pridávalo 20 súborov
     * za KAŽDÝ reštart; teraz jeden natrvalo.
     */
    public function test_warm_up_keeps_one_session_across_requests_and_restarts(): void
    {
        $dir = sys_get_temp_dir().'/hades-warm-test-'.getmypid().'-'.bin2hex(random_bytes(3));
        mkdir($dir, 0700, true);
        file_put_contents($dir.'/router.php', <<<'PHP'
            <?php
            $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
            $line = $path.' ui='.($_SERVER['HTTP_X_HADES_UI_TOKEN'] ?? '-').' auth='.($_SERVER['HTTP_AUTHORIZATION'] ?? '-');
            if (in_array($path, ['/up', '/mcp'], true)) {
                $line .= isset($_COOKIE['sid']) ? ' COOKIE-LEAK' : ' nosession';
            } elseif (isset($_COOKIE['sid'])) {
                $line .= ' reuse '.$_COOKIE['sid'];
            } else {
                $sid = bin2hex(random_bytes(4));
                header('Set-Cookie: XSRF-TOKEN=x'.$sid.'; path=/; samesite=lax');
                header('Set-Cookie: sid='.$sid.'; path=/; httponly; samesite=lax', false);
                $line .= ' new '.$sid;
            }
            file_put_contents(__DIR__.'/hits.log', $line."\n", FILE_APPEND | LOCK_EX);
            echo 'ok';
            PHP);

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.$port, $dir.'/router.php'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, $dir);
        $auth = ['ui_header' => 'X-Hades-Ui-Token', 'ui_token' => 'ui-secret', 'mcp_token' => 'mcp-secret'];
        $hits = function () use ($dir): array {
            $lines = file($dir.'/hits.log', FILE_IGNORE_NEW_LINES) ?: [];
            @unlink($dir.'/hits.log');

            return $lines;
        };

        try {
            $message = hades_warm($port, 2, $auth, $dir, hrtime(true), $dir.'/warm.cookie');
            $first = $hits();

            $this->assertStringStartsWith('zahriate: ', $message);
            $this->assertStringNotContainsString('neúspešných', $message);
            $this->assertStringNotContainsString('secret', $message, 'tokeny ani cookie nesmú do logu');
            $this->assertFileExists($dir.'/warm.done');

            $new = array_values(preg_grep('/ new /', $first));
            $this->assertCount(1, $new, "zahriatie smie založiť JEDNU reláciu, založilo:\n".implode("\n", $new));
            $sid = substr($new[0], -8);
            $sessionful = count(hades_warm_paths()) - 1; // všetko okrem /up
            $this->assertCount($sessionful - 1, preg_grep('/ reuse '.$sid.'$/', $first), 'zvyšné obrazovky musia ísť v tej istej relácii');
            $this->assertSame([], preg_grep('/COOKIE-LEAK/', $first), '`/up` a `/mcp` cookie nepotrebujú');

            // cookie prežije reštart: mimo priečinka, ktorý štartér pri štarte maže, a len pre vlastníka
            $this->assertStringContainsString('sid='.$sid, (string) file_get_contents($dir.'/warm.cookie'));
            $this->assertSame('0600', substr(sprintf('%o', fileperms($dir.'/warm.cookie')), -4));
            $this->assertStringStartsWith('/tmp/', HADES_WARM_COOKIE);
            $this->assertStringStartsNotWith(HADES_BOOTSTRAP_DIR.'/', HADES_WARM_COOKIE, 'hades_reset_dir() by cookie pri každom štarte zmazal');

            // tokeny: UI hlavička na obrazovkách, Bearer len na /mcp
            $this->assertNotSame([], preg_grep('#^/api/today ui=ui-secret auth=- #', $first));
            $this->assertCount(1, preg_grep('#^/mcp ui=- auth=Bearer mcp-secret nosession$#', $first));

            // „reštart": druhé zahriatie nezaloží nič
            hades_warm($port, 2, $auth, $dir, hrtime(true), $dir.'/warm.cookie');
            $second = $hits();
            $this->assertSame([], preg_grep('/ new /', $second), 'po reštarte sa má použiť uložená cookie');
            $this->assertCount($sessionful, preg_grep('/ reuse '.$sid.'$/', $second));
        } finally {
            proc_terminate($server);
            proc_close($server);
            exec('rm -rf '.escapeshellarg($dir));
        }
    }

    /**
     * Nastaví premenné tak, ako ich číta Laravel (Env repozitár: $_SERVER,
     * $_ENV aj getenv), a po sebe ich zruší — aj keď tvrdenie vo vnútri padne.
     *
     * @param  array<string, string>  $env
     */
    private function withEnv(array $env, callable $callback): void
    {
        try {
            foreach ($env as $key => $value) {
                putenv($key.'='.$value);
                $_ENV[$key] = $_SERVER[$key] = $value;
            }
            $callback();
        } finally {
            foreach (array_keys($env) as $key) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            }
        }
    }
}
