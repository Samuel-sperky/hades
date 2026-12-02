<?php

namespace Tests\Feature;

use Illuminate\Foundation\Console\ServeCommand;
use Tests\TestCase;

/**
 * Zmluva o snímke `vendor/`: `docker/php/start.php` + router `server.php`.
 *
 * Zmerané 2. 12. 2026 (repo je bind-mount z Windows, ~8 ms na súbor): studený
 * boot je 834 súborov, z toho 787 vendor = 6,6 s; s vendor na disku kontajnera
 * 0,44 s. Prvý `/up` po reštarte 2 776 ms → 167 ms, server teplý 12,6 s → 1,4 s
 * po štarte kontajnera.
 *
 * Snímka je kópia, takže jediné, čo sa na nej dá pokaziť, je ZASTARANOSŤ —
 * a to potichu. Preto sa tu stráži:
 *
 *  - snímka sa použije LEN keď jej odtlačok sedí s `vendor/` na mounte; po
 *    `composer install/update/require/dump-autoload` ide štart z mountu;
 *  - ručnú úpravu súboru v balíku (odtlačok ju nevidí) nájde porovnanie po
 *    zahriatí a snímku zneplatní;
 *  - nedokončená alebo neoverená kópia sa nikdy nenasadí;
 *  - router bez snímky robí presne to, čo pôvodný (volá `public/index.php`), a
 *    so snímkou tie isté kroky ako `index.php` — po zmene `index.php` padne
 *    test, nie produkcia;
 *  - aplikácia (`app/`, `routes/`, …) sa číta z mountu aj so snímkou.
 *
 * Skutočné časy sa merajú na bežiacom stacku — CLAUDE.md, „Docker a opcache".
 */
class VendorSnapshotTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();

        // Súbor pri načítaní len definuje funkcie; hlavný beh je za podmienkou,
        // že ide o spustený skript.
        require_once base_path('docker/php/start.php');

        // sys_get_temp_dir() je v kontajneri /tmp — disk kontajnera, nie mount,
        // takže test neplatí 8 ms za súbor.
        $this->tmp = sys_get_temp_dir().'/hades-vendor-test-'.getmypid().'-'.bin2hex(random_bytes(3));
        mkdir($this->tmp, 0700, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->tmp));

        parent::tearDown();
    }

    /** Malý projekt s `vendor/` v tvare, aký necháva composer. */
    private function fakeProject(): string
    {
        $root = $this->tmp.'/project';
        $files = [
            'vendor/autoload.php' => "<?php require_once __DIR__.'/composer/autoload_real.php';",
            'vendor/composer/autoload_real.php' => '<?php // real',
            'vendor/composer/autoload_static.php' => '<?php // static',
            'vendor/composer/autoload_files.php' => '<?php // files',
            'vendor/composer/installed.php' => '<?php return ["versions" => ["acme/one" => "1.0.0"]];',
            'vendor/acme/one/src/One.php' => '<?php class One {}',
            'vendor/acme/one/resources/data file.json' => '{"medzera v názve": true}',
            'vendor/acme/two/Two.php' => '<?php class Two {}',
            'vendor/solo/pkg/deep/er/Solo.php' => '<?php class Solo {}',
            'vendor/bin/tool' => "#!/usr/bin/env php\n",
            'app/Models/Node.php' => '<?php // aplikácia ostáva na mounte',
            'artisan' => '<?php',
        ];
        foreach ($files as $path => $content) {
            @mkdir(dirname($root.'/'.$path), 0755, true);
            file_put_contents($root.'/'.$path, $content);
        }

        return $root;
    }

    public function test_snapshot_lives_on_the_container_disk_not_on_the_mount(): void
    {
        $this->assertStringStartsWith('/tmp/', HADES_VENDOR_DIR);
        $this->assertStringStartsNotWith(base_path(), HADES_VENDOR_DIR, 'snímka na mounte by stála tých istých 8 ms na súbor');
    }

    public function test_fingerprint_follows_every_file_composer_rewrites(): void
    {
        $vendor = $this->fakeProject().'/vendor';
        $base = hades_vendor_fingerprint($vendor);
        $this->assertNotNull($base);
        $this->assertSame($base, hades_vendor_fingerprint($vendor), 'odtlačok musí byť stabilný');

        foreach (hades_vendor_fingerprint_files() as $file) {
            $original = file_get_contents($vendor.'/'.$file);
            file_put_contents($vendor.'/'.$file, $original.' // zmena');
            $this->assertNotSame($base, hades_vendor_fingerprint($vendor), "zmenu v $file odtlačok nevidí");
            file_put_contents($vendor.'/'.$file, $original);
        }
        $this->assertSame($base, hades_vendor_fingerprint($vendor));

        // `composer require/update` → installed.php; `dump-autoload` → autoload_static.php
        $this->assertContains('composer/installed.php', hades_vendor_fingerprint_files());
        $this->assertContains('composer/autoload_static.php', hades_vendor_fingerprint_files());

        // balík bez `autoload.files`: composer súbor nevytvorí, vendor je aj tak úplný
        unlink($vendor.'/composer/autoload_files.php');
        $this->assertNotNull(hades_vendor_fingerprint($vendor));
        $this->assertNotSame($base, hades_vendor_fingerprint($vendor));

        // rozbehnutý `composer install`: installed.php ešte nie je → vendor nie je úplný
        unlink($vendor.'/composer/installed.php');
        $this->assertNull(hades_vendor_fingerprint($vendor));
    }

    public function test_snapshot_is_used_only_while_it_matches_vendor_on_the_mount(): void
    {
        $root = $this->fakeProject();
        $snapshot = $this->tmp.'/snapshot';

        $before = hades_vendor_decide($root, $snapshot, null);
        $this->assertFalse($before['use']);
        $this->assertTrue($before['build'], 'chýbajúca snímka sa má po zahriatí postaviť');

        $built = hades_vendor_build($root, $snapshot, 2);
        $this->assertTrue($built['ok'], $built['detail']);

        // úplná kópia vrátane názvu s medzerou a hlbokých priečinkov
        foreach (['vendor/autoload.php', 'vendor/acme/one/src/One.php', 'vendor/acme/one/resources/data file.json', 'vendor/acme/two/Two.php', 'vendor/solo/pkg/deep/er/Solo.php', 'vendor/bin/tool'] as $path) {
            $this->assertFileEquals($root.'/'.$path, $snapshot.'/'.$path);
        }
        $this->assertFalse(is_link($snapshot.'/vendor'), 'vendor v snímke musí byť kópia, nie odkaz na mount');
        $this->assertDirectoryDoesNotExist($snapshot.'.new');
        $this->assertDirectoryDoesNotExist($snapshot.'.old');

        $after = hades_vendor_decide($root, $snapshot, null);
        $this->assertTrue($after['use'], $after['reason']);
        $this->assertFalse($after['build']);

        // vypínač má prednosť a snímku ani nestavia
        $off = hades_vendor_decide($root, $snapshot, '0');
        $this->assertFalse($off['use']);
        $this->assertFalse($off['build']);
        $this->assertTrue(hades_vendor_decide($root, $snapshot, '1')['use']);

        // `composer update`: zmení sa installed.php → tento štart ide z mountu a snímka sa postaví nanovo
        file_put_contents($root.'/vendor/composer/installed.php', '<?php return ["versions" => ["acme/one" => "1.0.1"]];');
        $stale = hades_vendor_decide($root, $snapshot, null);
        $this->assertFalse($stale['use'], 'po zmene balíkov sa stará snímka NESMIE použiť');
        $this->assertTrue($stale['build']);
        $this->assertStringContainsString('composer', $stale['reason']);

        $this->assertTrue(hades_vendor_build($root, $snapshot, 2)['ok']);
        $this->assertTrue(hades_vendor_decide($root, $snapshot, null)['use']);
        $this->assertStringContainsString('1.0.1', (string) file_get_contents($snapshot.'/vendor/composer/installed.php'));

        // snímka bez autoloadera (zmazaná spod rúk) sa nepoužije, aj keď odtlačok sedí
        unlink($snapshot.'/vendor/autoload.php');
        $this->assertFalse(hades_vendor_decide($root, $snapshot, null)['use']);
    }

    public function test_application_code_is_read_from_the_mount_even_with_the_snapshot(): void
    {
        $root = $this->fakeProject();
        $snapshot = $this->tmp.'/snapshot';
        $this->assertTrue(hades_vendor_build($root, $snapshot, 2)['ok']);

        // Autoloader composera hľadá `App\…` relatívne od seba (`vendor/composer/../../app`).
        $this->assertTrue(is_link($snapshot.'/app'));
        $this->assertSame($root.'/app', readlink($snapshot.'/app'));
        $this->assertSame(
            realpath($root.'/app/Models/Node.php'),
            realpath($snapshot.'/vendor/composer/../../app/Models/Node.php'),
            'trieda aplikácie sa zo snímky musí rozvinúť na súbor na mounte',
        );

        // nový priečinok v koreni (napr. po zmene autoload v composer.json) dostane odkaz pri ďalšom štarte,
        // zmiznutý ho stratí — mŕtvy odkaz by pri autoloade vyzeral ako chýbajúca trieda
        mkdir($root.'/modules');
        unlink($root.'/artisan');
        hades_vendor_link_base($root, $snapshot);
        $this->assertTrue(is_link($snapshot.'/modules'));
        $this->assertFalse(is_link($snapshot.'/artisan'));
        $this->assertFileExists($snapshot.'/fingerprint', 'upratovanie odkazov nesmie zobrať odtlačok');
        $this->assertDirectoryExists($snapshot.'/vendor');
    }

    public function test_hand_edit_inside_a_package_is_caught_and_invalidates_the_snapshot(): void
    {
        $root = $this->fakeProject();
        $snapshot = $this->tmp.'/snapshot';
        $this->assertTrue(hades_vendor_build($root, $snapshot, 2)['ok']);
        $mode = hades_vendor_decide($root, $snapshot, null);

        $this->assertSame([], hades_vendor_drift($root, $snapshot, 2));
        $this->assertSame('verified', hades_vendor_maintain($root, $snapshot, $mode)['action']);
        $this->assertFileExists($snapshot.'/fingerprint');

        // 1. iný obsah rovnakej dĺžky — prezradí ho len čas
        $file = $root.'/vendor/acme/one/src/One.php';
        file_put_contents($file, '<?php class Eno {}');
        touch($file, time() + 5);
        // 2. nový súbor v balíku  3. zmazaný súbor
        file_put_contents($root.'/vendor/acme/two/Debug.php', '<?php dd(1);');
        unlink($root.'/vendor/solo/pkg/deep/er/Solo.php');

        $drift = hades_vendor_drift($root, $snapshot, 2);
        sort($drift);
        $this->assertSame(['vendor/acme/one/src/One.php', 'vendor/acme/two/Debug.php', 'vendor/solo/pkg/deep/er/Solo.php'], $drift);

        // odtlačok composera sa nezmenil → rozhodnutie pri štarte by snímku ešte použilo …
        $this->assertTrue(hades_vendor_decide($root, $snapshot, null)['use']);

        // … preto ju údržba po zahriatí zneplatní a povie to
        $result = hades_vendor_maintain($root, $snapshot, $mode);
        $this->assertSame('drift', $result['action']);
        $this->assertStringContainsString('POZOR', $result['message']);
        $this->assertStringContainsString('3 súboroch', $result['message']);
        $this->assertFileDoesNotExist($snapshot.'/fingerprint');

        $next = hades_vendor_decide($root, $snapshot, null);
        $this->assertFalse($next['use'], 'ďalší reštart musí ísť z mountu');
        $this->assertTrue($next['build']);

        // a z mountu sa postaví nová, už s úpravou
        $this->assertSame('built', hades_vendor_maintain($root, $snapshot, $next)['action']);
        $this->assertSame('<?php class Eno {}', file_get_contents($snapshot.'/vendor/acme/one/src/One.php'));
        $this->assertFileDoesNotExist($snapshot.'/vendor/solo/pkg/deep/er/Solo.php');
        $this->assertSame([], hades_vendor_drift($root, $snapshot, 2));
    }

    public function test_failed_build_never_replaces_a_working_snapshot(): void
    {
        $root = $this->fakeProject();
        $snapshot = $this->tmp.'/snapshot';
        $this->assertTrue(hades_vendor_build($root, $snapshot, 2)['ok']);
        $fingerprint = file_get_contents($snapshot.'/fingerprint');

        // composer uprostred práce: installed.php zmizol
        rename($root.'/vendor/composer/installed.php', $root.'/installed.bak');
        $failed = hades_vendor_build($root, $snapshot, 2);
        $this->assertFalse($failed['ok']);
        $this->assertSame($fingerprint, file_get_contents($snapshot.'/fingerprint'));
        $this->assertFileExists($snapshot.'/vendor/composer/installed.php');

        $mode = hades_vendor_decide($root, $snapshot, null);
        $this->assertFalse($mode['use'], 'neúplný vendor na mounte = žiadna snímka');
        $this->assertFalse($mode['build']);
        $this->assertSame('none', hades_vendor_maintain($root, $snapshot, $mode)['action']);
    }

    /**
     * Router spustený v podprocese nad maketou projektu: bez snímky musí
     * zavolať `public/index.php`, so snímkou urobiť jeho kroky s rýchlym
     * autoloaderom a `index.php` vynechať (dva autoloadery = fatálna chyba).
     */
    public function test_router_uses_the_snapshot_autoloader_only_when_the_starter_names_it(): void
    {
        $site = $this->tmp.'/site';
        mkdir($site.'/public/css', 0755, true);
        mkdir($site.'/bootstrap', 0755, true);
        mkdir($site.'/fast', 0755, true);
        copy(base_path('server.php'), $site.'/server.php');
        file_put_contents($site.'/public/index.php', '<?php echo "INDEX\n";');
        file_put_contents($site.'/public/css/a.css', 'a{}');
        file_put_contents($site.'/bootstrap/app.php', '<?php return new class { public function handleRequest($request) { echo "HANDLED ".$request."\n"; } };');
        file_put_contents($site.'/fast/autoload.php', '<?php namespace Illuminate\Http; echo "FAST\n"; class Request { public static function capture() { return "captured"; } }');

        $run = function (string $uri, ?string $autoload) use ($site): string {
            $code = '$_SERVER["REQUEST_URI"] = '.var_export($uri, true).'; $_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["REMOTE_ADDR"] = "127.0.0.1"; $_SERVER["REMOTE_PORT"] = 1;'
                .' chdir('.var_export($site.'/public', true).'); $r = require '.var_export($site.'/server.php', true).'; echo "RETURN ".var_export($r, true)."\n";';
            $env = $autoload === null ? 'env -u HADES_VENDOR_AUTOLOAD' : 'env HADES_VENDOR_AUTOLOAD='.escapeshellarg($autoload);

            return (string) shell_exec($env.' '.escapeshellarg(PHP_BINARY).' -d opcache.enable_cli=0 -r '.escapeshellarg($code).' 2>&1');
        };

        // bez premennej: presne pôvodný router
        $plain = $run('/api/today', null);
        $this->assertStringContainsString("INDEX\n", $plain);
        $this->assertStringNotContainsString('FAST', $plain);
        $this->assertMatchesRegularExpression('/^\[.+\] 127\.0\.0\.1:1 \[GET\] URI: \/api\/today$/m', $plain, 'riadok, z ktorého `artisan serve` skladá výpis požiadaviek');

        // so snímkou: rýchly autoloader, kroky index.php, index.php sa nevolá
        $fast = $run('/api/today', $site.'/fast/autoload.php');
        $this->assertStringContainsString("FAST\nHANDLED captured\n", $fast);
        $this->assertStringNotContainsString('INDEX', $fast);
        $this->assertStringNotContainsString('already defined', $fast);

        // premenná mieri na snímku, ktorá zmizla: späť na index.php, nie fatálna chyba
        $gone = $run('/api/today', $site.'/fast/missing.php');
        $this->assertStringContainsString("INDEX\n", $gone);
        $this->assertStringNotContainsString('FAST', $gone);

        // statický súbor podá vstavaný server sám, v oboch režimoch
        foreach ([null, $site.'/fast/autoload.php'] as $autoload) {
            $static = $run('/css/a.css', $autoload);
            $this->assertStringContainsString('RETURN false', $static);
            $this->assertStringNotContainsString('INDEX', $static);
            $this->assertStringNotContainsString('FAST', $static);
        }

        // Čo router vráti serveru, to `php -S` zapíše do výpisu kontajnera aj
        // s `?token=…` (zmerané 2. 12. 2026: `[404]: POST //mcp?token=<hodnota>`).
        // Adresa bez čitateľnej cesty a adresár preto NESMÚ skončiť ako
        // „statický súbor" — idú do appky, ktorá vypíše len cestu.
        foreach (['//mcp?token=SECRET', '/css?token=SECRET', '/css/?token=SECRET'] as $uri) {
            $handled = $run($uri, null);
            $this->assertStringNotContainsString('RETURN false', $handled, "Adresa {$uri} sa nesmie vrátiť vstavanému serveru.");
            $this->assertStringContainsString("INDEX\n", $handled);
            $this->assertStringNotContainsString('SECRET', $handled, 'Riadok routera nesmie niesť query string.');
        }
    }

    /**
     * Vetva so snímkou je kópia `public/index.php`. Porovnáva sa kód bez
     * komentárov po dvoch zámenách, ktorými sa smie líšiť (autoloader a o
     * priečinok kratšie cesty) — keď sa `index.php` zmení (údržba, nový krok
     * bootu), tento test povie, že treba upraviť aj router.
     */
    public function test_router_snapshot_branch_mirrors_public_index(): void
    {
        $code = fn (string $php): string => implode('', array_map(
            fn ($token) => is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE, T_OPEN_TAG], true) ? '' : $token[1]) : $token,
            token_get_all($php),
        ));
        $imports = fn (string $compact): array => preg_match_all('/use[^;(]+;/', $compact, $m) ? $m[0] : [];

        $index = $code((string) file_get_contents(base_path('public/index.php')));
        $router = (string) file_get_contents(base_path('server.php'));

        // importy sú v oboch súboroch hore; telo sa porovnáva bez nich
        $this->assertNotSame([], $imports($index));
        $this->assertSame($imports($index), $imports($code($router)), 'server.php musí importovať tie isté triedy ako public/index.php');

        $expected = strtr(str_replace($imports($index), '', $index), [
            "__DIR__.'/../vendor/autoload.php'" => '$autoload',
            "__DIR__.'/../" => "__DIR__.'/",
        ]);

        $marker = '// --- odtiaľto kópia public/index.php';
        $this->assertSame(1, substr_count($router, $marker));
        $branch = $code('<?php '.substr($router, strpos($router, $marker)));

        $this->assertSame(
            $expected,
            $branch,
            'public/index.php a vetva so snímkou v server.php sa rozišli — premietni zmenu do server.php.',
        );
        // kalibrácia: zámeny naozaj niečo našli (inak by porovnanie prešlo aj nad prázdnym súborom)
        $this->assertStringContainsString('require$autoload;', $branch);
        $this->assertStringContainsString("__DIR__.'/bootstrap/app.php'", $branch);
        $this->assertStringContainsString("require_once\$publicPath.'/index.php';", $code($router));
    }

    /**
     * Router v koreni projektu funguje len preto, že ho `artisan serve` sám
     * hľadá. Keby to budúca verzia frameworku prestala robiť, server by bez
     * jedinej chyby bežal z mountu — 13 s štart namiesto 1,5 s.
     */
    public function test_framework_still_picks_up_the_router_and_passes_the_environment(): void
    {
        $this->assertFileExists(base_path('server.php'));

        $serve = (string) file_get_contents((new \ReflectionClass(ServeCommand::class))->getFileName());
        $this->assertStringContainsString("file_exists(base_path('server.php'))", $serve);
        // s --no-reload dostane `php -S` celé $_ENV — teda aj HADES_VENDOR_AUTOLOAD
        $this->assertMatchesRegularExpression('/option\(\'no-reload\'\)\s*\|\|\s*!\s*\$hasEnvironment\)\s*\{\s*return \[\$key => \$value\];/', $serve);

        $starter = (string) file_get_contents(base_path('docker/php/start.php'));
        $this->assertStringContainsString("\$_ENV['HADES_VENDOR_AUTOLOAD']", $starter);
        $this->assertStringContainsString("getenv('HADES_VENDOR_AUTOLOAD')", (string) file_get_contents(base_path('server.php')));
    }

    public function test_compose_exposes_the_emergency_switch_and_keeps_the_snapshot_private_to_app(): void
    {
        $compose = (string) file_get_contents(base_path('docker-compose.yml'));

        $this->assertMatchesRegularExpression('/^\s+HADES_VENDOR_SNAPSHOT:\s*"\$\{HADES_VENDOR_SNAPSHOT:-1\}"\s*$/m', $compose);
        // Autoloader zo snímky smie dostať len `php -S` od štartéra. V `environment:`
        // by ho zdedil aj `docker compose exec app php artisan test` — ten ale
        // načíta vendor z mountu a druhý autoloader by bol fatálna chyba.
        foreach (['docker-compose.yml', 'docker/php/Dockerfile', 'docker/php/php.ini', 'phpunit.xml'] as $file) {
            $this->assertDoesNotMatchRegularExpression(
                '/^\s*(?:-\s*|ENV\s+)?HADES_VENDOR_AUTOLOAD\b/m',
                (string) file_get_contents(base_path($file)),
                "$file nastavuje autoloader zo snímky pre celý kontajner",
            );
        }
    }
}
