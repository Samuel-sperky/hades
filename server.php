<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

/**
 * Router vstavaného servera PHP. `php artisan serve` ho použije sám, keď v
 * koreni projektu existuje (ServeCommand::serverCommand), namiesto
 * vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php.
 *
 * PREČO EXISTUJE: `public/index.php` načíta autoloader natvrdo z
 * `vendor/` na mounte (~8 ms na súbor; 787 z 834 súborov studeného bootu je
 * vendor = 6,6 s, to isté z disku kontajnera 0,44 s; zmerané 2. 12. 2026).
 * Štartér `docker/php/start.php` drží overenú kópiu `vendor/` na disku
 * kontajnera a jej autoloader pošle procesu `php -S` v premennej
 * HADES_VENDOR_AUTOLOAD. Druhý autoloader sa PRED `index.php` nedá len tak
 * pridať — trieda ComposerAutoloaderInit… by sa deklarovala dvakrát — preto
 * tento router v tom prípade urobí kroky `index.php` sám, s rýchlym autoloaderom.
 *
 * BEZ premennej (holé `php artisan serve`, ladenie, snímka nesedí s mountom) sa
 * správa presne ako pôvodný router: zavolá `public/index.php`.
 *
 * Vetva so snímkou je kópia `public/index.php` (štyri príkazy). Že sa
 * nerozišli, stráži VendorSnapshotTest — po zmene `index.php` uprav aj tu.
 */
$publicPath = getcwd();

$uri = urldecode(
    parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? ''
);

// Statický súbor z `public/` podá vstavaný server sám (ako mod_rewrite).
//
// `is_file`, nie `file_exists` ako v routeri frameworku (review A8, 2. 12. 2026).
// Čo router vráti serveru (`return false`), to server obslúži SÁM a zapíše do
// výpisu kontajnera surový riadok s CELOU adresou vrátane `?token=…`:
//  - adresa začínajúca `//` (`//mcp?token=…`) — `parse_url` z nej cestu nevytiahne,
//    `$uri` je prázdne a `file_exists('public')` je pravda (zmerané: riadok
//    `[404]: POST //mcp?token=<hodnota>` v `docker compose logs app`);
//  - adresár (`/css?token=…`) — existuje, ale súbor to nie je, server vráti 404.
// Oboje teraz ide do Laravelu, ktorý vypíše len cestu (riadok `URI:` nižšie).
if ($uri !== '/' && $uri !== '' && is_file($publicPath.$uri)) {
    return false;
}

// Riadok, z ktorého `artisan serve` skladá svoj výpis požiadaviek — formát
// musí ostať zhodný s routerom frameworku.
$formattedDateTime = date('D M j H:i:s Y');

$requestMethod = $_SERVER['REQUEST_METHOD'];
$remoteAddress = $_SERVER['REMOTE_ADDR'].':'.$_SERVER['REMOTE_PORT'];

file_put_contents('php://stdout', "[$formattedDateTime] $remoteAddress [$requestMethod] URI: $uri\n");

$autoload = getenv('HADES_VENDOR_AUTOLOAD');

if (! is_string($autoload) || $autoload === '' || ! is_file($autoload)) {
    require_once $publicPath.'/index.php';

    return;
}

// --- odtiaľto kópia public/index.php, len s autoloaderom zo snímky ----------
define('LARAVEL_START', microtime(true));

if (file_exists($maintenance = __DIR__.'/storage/framework/maintenance.php')) {
    require $maintenance;
}

require $autoload;

/** @var Application $app */
$app = require_once __DIR__.'/bootstrap/app.php';

$app->handleRequest(Request::capture());
