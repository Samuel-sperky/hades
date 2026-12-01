<?php
/**
 * Meranie endpointu BEZ siete a bez tokenu v príkaze: požiadavka ide priamo cez
 * HTTP kernel v tomto CLI procese (čerstvý kód — CLI nemá opcache, takže vidí
 * zmeny .php aj bez reštartu kontajnera). UI token si skript berie z configu a
 * nikdy ho nevypisuje.
 *
 *   docker compose exec -T app php tools/dev/probe.php GET "/api/mind?scope=live" [--times=3] [--body=400] [--json='{"a":1}']
 *
 * Výstup: status, časy v ms (prvý beh je studený), veľkosť tela, počet dopytov,
 * prípadne prvých N znakov tela. Čas je čas kernelu, nie siete ani workerov.
 */
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

[$method, $url] = [strtoupper($argv[1] ?? 'GET'), $argv[2] ?? '/up'];
$opt = [];
foreach (array_slice($argv, 3) as $a) {
    if (preg_match('/^--(\w+)=(.*)$/s', $a, $m)) {
        $opt[$m[1]] = $m[2];
    }
}
$times = max(1, (int) ($opt['times'] ?? 3));
$ms = [];
$res = null;
$queries = 0;
for ($i = 0; $i < $times; $i++) {
    Illuminate\Support\Facades\DB::flushQueryLog();
    Illuminate\Support\Facades\DB::enableQueryLog();
    $server = ['HTTP_ACCEPT' => 'application/json'];
    $content = null;
    if (isset($opt['json'])) {
        $server['CONTENT_TYPE'] = 'application/json';
        $content = $opt['json'];
    }
    $req = Illuminate\Http\Request::create($url, $method, [], [], [], $server, $content);
    $req->headers->set('X-Hades-Ui-Token', (string) config('hades.ui_token'));
    $t = microtime(true);
    $res = $kernel->handle($req);
    $ms[] = round((microtime(true) - $t) * 1000);
    $queries = count(Illuminate\Support\Facades\DB::getQueryLog());
}
$body = (string) $res->getContent();
printf("%s %s -> %d | %s ms | %.1f kB | %d dopytov\n", $method, $url, $res->getStatusCode(), implode('/', $ms), strlen($body) / 1024, $queries);
foreach (['ETag', 'Cache-Control', 'Content-Type'] as $h) {
    if ($res->headers->has($h)) {
        echo "  $h: ".$res->headers->get($h)."\n";
    }
}
if (isset($opt['body'])) {
    echo mb_substr($body, 0, max(0, (int) $opt['body']))."\n";
}
