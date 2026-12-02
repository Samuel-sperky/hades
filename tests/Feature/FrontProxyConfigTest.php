<?php

namespace Tests\Feature;

use App\Http\Middleware\DirectLocalRequest;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Zmluva o tom, čo stojí PRED appkou: `docker/Caddyfile` + `docker-compose.yml`.
 *
 * Od 1. 12. 2026 drží `127.0.0.1:8080` Caddy, nie `php artisan serve` (statické
 * súbory s ETag + revalidáciou a kompresia; zmerané: plocha Graf 2 655 kB →
 * 1 048 kB pri prvom a 67 kB pri druhom načítaní). Tým sa z konfiguračného
 * súboru stala časť bezpečnostného modelu aj časť správania konzoly, a ani
 * jedno z toho PHPUnit inak nevidí — chyba v Caddyfile neprejde žiadnym
 * testom appky a prejaví sa až na bežiacom stroji:
 *
 *  - lokálny vstup nemá heslo, takže smie počúvať LEN na loopbacku a nesmie
 *    za klienta vkladať `X-Hades-Ui-Token` (to robí iba verejný vstup, až za
 *    basic-auth);
 *  - „lokálne cez Caddy = lokálne": appka rozlišuje priamu požiadavku od
 *    tunelovej podľa hlavičiek proxy (`DirectLocalRequest`). Caddy ich pridáva
 *    sám, takže ich lokálny vstup musí odobrať — ale len tie, o ktorých si
 *    overil, že s nimi klient NEprišiel. Inak by sa dal tunel namierený na
 *    8080 vydávať za lokálneho klienta a dostal by debug stránku s tokenom;
 *  - prúd NDJSON z konzoly sa nesmie buffrovať ani komprimovať.
 *
 * Test číta skutočné súbory, nie ich opis. Skutočné správanie (304, veľkosti,
 * časy rámcov) sa meria na bežiacom stacku — postup je v CLAUDE.md, sekcia
 * „Docker a opcache".
 *
 * Kalibrácia je súčasť testu: parser, ktorý blok nenájde, by vrátil prázdny
 * reťazec a všetky „neobsahuje X" by potom prešli naprázdno. Preto `block()`
 * na chýbajúcom bloku padá.
 */
class FrontProxyConfigTest extends TestCase
{
    /** Hlavičky, ktoré Caddy 2.11 pridá požiadavke na upstream sám (zmerané echo upstreamom). */
    private const ADDED_BY_CADDY = ['via', 'x-forwarded-for', 'x-forwarded-host', 'x-forwarded-proto'];

    private function caddyfile(): string
    {
        // bez komentárov — pravidlá sa nesmú „splniť" vetou v komentári
        $lines = array_filter(
            explode("\n", str_replace("\r", '', (string) file_get_contents(base_path('docker/Caddyfile')))),
            fn (string $l) => ! str_starts_with(ltrim($l), '#'),
        );

        return implode("\n", $lines);
    }

    /**
     * Telo bloku najvyššej úrovne podľa jeho hlavičky (`:8080`, `(hades_static)`).
     * Caddyfile otvára blok riadkom končiacim `{` a zatvára samostatným `}`;
     * `{path}` a `{$VAR}` uprostred riadku bloky nie sú.
     */
    private function block(string $head): string
    {
        $out = [];
        $depth = 0;
        $inside = false;

        foreach (explode("\n", $this->caddyfile()) as $line) {
            $trim = trim($line);

            if (! $inside) {
                if ($depth === 0 && $trim === $head.' {') {
                    $inside = true;
                    $depth = 1;
                }

                continue;
            }

            if (str_ends_with($trim, '{')) {
                $depth++;
            } elseif ($trim === '}') {
                $depth--;

                if ($depth === 0) {
                    return implode("\n", $out);
                }
            }

            $out[] = $line;
        }

        $this->fail("Blok „{$head}“ v docker/Caddyfile nie je — parser alebo konfigurácia sa zmenili.");
    }

    /** Lokálny vstup s rozbalenými `import`-mi (jedna úroveň snippetov stačí). */
    private function expanded(string $head): string
    {
        return (string) preg_replace_callback(
            '/^\s*import (\w+)\s*$/m',
            fn (array $m) => $this->block('('.$m[1].')'),
            $this->block($head),
        );
    }

    /** @return list<string> */
    private function publishedPorts(): array
    {
        $compose = (string) file_get_contents(base_path('docker-compose.yml'));
        preg_match_all('/^\s*-\s*"([^"\s]+:\d+)"\s*$/m', $compose, $m);

        // len položky `ports:` — bind-mounty majú cestu, nie číslo na konci
        return array_values(array_filter($m[1], fn (string $p) => preg_match('/:\d+:\d+$/', $p) === 1 || preg_match('/\}:\d+$/', $p) === 1));
    }

    public function test_every_published_port_is_bound_to_loopback_only(): void
    {
        $ports = $this->publishedPorts();

        $this->assertGreaterThanOrEqual(5, count($ports), 'Parser našiel podozrivo málo portov: '.implode(', ', $ports));

        foreach ($ports as $port) {
            $this->assertStringStartsWith('127.0.0.1:', $port, "Port „{$port}“ nie je viazaný na loopback — lokálny vstup nemá heslo.");
        }
    }

    public function test_caddy_holds_the_local_port_and_the_app_moves_aside(): void
    {
        $ports = $this->publishedPorts();

        // predvolené hodnoty: 8080 patrí Caddy, appka je priamo na 8088;
        // premenné existujú kvôli rollbacku jedným príkazom (komentár v compose)
        $this->assertContains('127.0.0.1:${HADES_FRONT_PORT:-8080}:8080', $ports);
        $this->assertContains('127.0.0.1:${HADES_APP_PORT:-8088}:8080', $ports);
        $this->assertContains('127.0.0.1:8095:8095', $ports);
        $this->assertContains('127.0.0.1:8081:8081', $ports, 'Reverb má zostať na vlastnom porte — stránka na 8080 sa naň pripája priamo.');
    }

    public function test_caddy_sees_only_the_public_directory_read_only(): void
    {
        $compose = (string) file_get_contents(base_path('docker-compose.yml'));

        $this->assertSame(1, preg_match('/^  caddy:\n(.*?)(?=^  \w[\w-]*:\n)/ms', $compose, $m), 'Služba caddy v docker-compose.yml nie je.');
        preg_match_all('/^\s*-\s*(\.[^\s#]*)\s*$/m', $m[1], $mounts);

        // `.env` ani `storage/` sa do kontajnera, ktorý podáva súbory, dostať nesmú
        $this->assertEqualsCanonicalizing(
            ['./docker/Caddyfile:/etc/caddy/Caddyfile:ro', './public:/srv/public:ro'],
            $mounts[1],
        );
    }

    public function test_local_listener_has_no_password_and_never_injects_the_ui_token(): void
    {
        $local = $this->expanded(':8080');

        $this->assertStringNotContainsString('basic_auth', $local);
        // hlavička sa smie vkladať len ZA basic-auth; tu by odomkla UI každému
        // procesu na stroji bez tokenu
        $this->assertStringNotContainsStringIgnoringCase('X-Hades-Ui-Token', $local);
        $this->assertStringNotContainsString('HADES_UI_TOKEN', $local);
        $this->assertStringNotContainsString('HADES_MCP_TOKEN', $local);
    }

    public function test_local_listener_strips_only_the_proxy_headers_it_checked_were_absent(): void
    {
        $local = $this->block(':8080');

        preg_match_all('/^\s*header_up -([\w-]+)\s*$/m', $local, $removed);
        $removed = array_map('strtolower', $removed[1]);

        $this->assertSame(1, preg_match('/@direct \{\n(.*?)\n\t\}/s', $local, $m), 'Matcher @direct chýba.');
        preg_match_all('/^\s*not header ([\w-]+) \*\s*$/m', $m[1], $guarded);
        $guarded = array_map('strtolower', $guarded[1]);

        // 1) čo Caddy pridá, to lokálny vstup odoberie — inak by lokálny klient
        //    vyzeral ako tunel a prišiel by o debug výstup
        $this->assertEqualsCanonicalizing(self::ADDED_BY_CADDY, $removed);

        // 2) fail-closed: nič sa neodoberá bez toho, aby matcher overil, že
        //    s tým klient neprišiel (tunel namierený na 8080 hlavičky nesie)
        $this->assertEqualsCanonicalizing($removed, $guarded);

        // 3) odoberá sa len vo vetve @direct; záložná vetva hlavičky necháva
        $this->assertSame(1, preg_match('/handle @direct \{\n(.*?)\n\t\}\n\thandle \{\n(.*?)\n\t\}/s', $local, $branches), 'Vetvy @direct / ostatné sa nedajú prečítať.');
        $this->assertStringContainsString('header_up -Via', $branches[1]);
        $this->assertStringNotContainsString('header_up', $branches[2]);
    }

    public function test_request_shape_of_the_local_listener_counts_as_local_for_the_app(): void
    {
        // Presne to, čo appka dostane od lokálneho vstupu (zmerané echo upstreamom):
        // Host tak, ako ho poslal prehliadač, REMOTE_ADDR = Caddy v docker sieti,
        // žiadna hlavička proxy.
        $viaCaddy = Request::create('http://127.0.0.1:8080/', 'GET', server: ['REMOTE_ADDR' => '172.19.0.8']);
        $this->assertTrue(DirectLocalRequest::matches($viaCaddy));

        // Klient, ktorý prišiel s vlastnou hlavičkou proxy, ide záložnou vetvou:
        // Caddy mu ich prepíše svojimi a appka ho za lokálneho nepovažuje.
        $forwarded = Request::create('http://127.0.0.1:8080/', 'GET', server: [
            'REMOTE_ADDR' => '172.19.0.8',
            'HTTP_X_FORWARDED_FOR' => '172.19.0.1',
            'HTTP_X_FORWARDED_PROTO' => 'http',
            'HTTP_X_FORWARDED_HOST' => '127.0.0.1:8080',
            'HTTP_VIA' => '1.1 Caddy',
        ]);
        $this->assertFalse(DirectLocalRequest::matches($forwarded));
    }

    public function test_public_listener_keeps_basic_auth_in_front_of_everything_it_serves(): void
    {
        $tunnel = $this->block(':8095');

        // jediné dve vetvy bez hesla: MCP s tokenom v adrese a 404 pre OAuth sondy
        preg_match_all('/^\thandle( @\w+)? \{\n(.*?)\n\t\}$/ms', $tunnel, $handles, PREG_SET_ORDER);
        $this->assertCount(4, $handles, 'Počet vetiev verejného vstupu sa zmenil — prejdi ich a uprav test vedome.');

        foreach ($handles as [$all, $matcher, $body]) {
            $matcher = trim($matcher);

            if ($matcher === '@mcp_token') {
                $this->assertStringNotContainsString('hades_static', $body);

                continue;
            }

            if ($matcher === '@oauth_probe') {
                $this->assertSame('respond 404', trim($body));

                continue;
            }

            $this->assertStringContainsString('import tunnel_auth', $body, "Vetva „handle {$matcher}“ verejného vstupu nemá basic-auth.");
        }

        // statické súbory aj kompresia sú vo vetve s heslom, nie na úrovni vstupu
        $this->assertSame(0, preg_match('/^\timport hades_(static|encode)$/m', $tunnel));
        $this->assertStringContainsString('basic_auth', $this->block('(tunnel_auth)'));
    }

    public function test_static_files_are_an_extension_allowlist_with_revalidation(): void
    {
        $static = $this->block('(hades_static)');

        $this->assertSame(1, preg_match('/^\s*path (.+)$/m', $static, $m));
        $patterns = preg_split('/\s+/', trim($m[1]));

        $this->assertGreaterThanOrEqual(8, count($patterns));

        foreach ($patterns as $pattern) {
            // len `*.prípona` — žiadne `*`, žiadny adresár, žiadne PHP ani dotfiles
            $this->assertMatchesRegularExpression('/^\*\.[a-z0-9]+$/', $pattern);
            $this->assertNotContains($pattern, ['*.php', '*.phtml', '*.phar', '*.env', '*.htaccess', '*.html']);
        }

        $this->assertStringContainsString('method GET HEAD', $static);
        $this->assertStringContainsString('root /srv/public', $static);
        // súbory nemajú hash v mene (žiadny build), takže dlhá cache by podala
        // staré JS; `no-cache` = uložiť, ale pri každom načítaní sa opýtať (304)
        $this->assertSame(1, preg_match('/^\s*header Cache-Control no-cache$/m', $static));
        $this->assertStringNotContainsString('max-age', $static);
        $this->assertStringNotContainsString('immutable', $static);
    }

    public function test_streams_are_neither_buffered_nor_compressed(): void
    {
        $upstream = $this->block('(hades_upstream)');
        $this->assertSame(1, preg_match('/^\s*flush_interval -1$/m', $upstream));

        // každá cesta na appku, po ktorej chodí konzola, má okamžitý flush
        foreach ([':8080', ':8095'] as $site) {
            $body = $this->block($site);
            preg_match_all('/reverse_proxy app:8080 \{\n(.*?)\n\t+\}/s', $body, $proxies);
            $this->assertNotEmpty($proxies[1], "Vstup {$site} nemá žiadnu cestu na appku s blokom nastavení.");

            foreach ($proxies[1] as $proxy) {
                $this->assertStringContainsString('import hades_upstream', $proxy, "Cesta na appku vo vstupe {$site} nemá flush_interval -1.");
            }
        }

        // žiadny časový limit, ktorý by prestrihol beh agenta trvajúci minúty
        foreach (['response_header_timeout', 'read_timeout', 'write_timeout', 'stream_timeout'] as $limit) {
            $this->assertStringNotContainsString($limit, $this->caddyfile());
        }

        $encode = $this->block('(hades_encode)');
        preg_match_all('/^\s*header Content-Type (\S+)$/m', $encode, $types);

        $this->assertGreaterThanOrEqual(5, count($types[1]));
        $this->assertContains('application/json*', $types[1]);
        $this->assertContains('text/css*', $types[1]);

        foreach ($types[1] as $type) {
            // `text/*` by vzalo aj `text/event-stream`
            $this->assertNotSame('text/*', $type);
            $this->assertStringNotContainsString('event-stream', $type);
            $this->assertStringNotContainsString('ndjson', $type);
        }

        // MCP ide bajt po bajte ako pred Caddy
        $this->assertSame(1, preg_match('/^\s*@compressible not path \/mcp$/m', $encode));
        $this->assertSame(1, preg_match('/^\s*encode @compressible \{$/m', $encode));
    }

    public function test_both_listeners_send_the_hardening_headers_and_hide_the_php_version(): void
    {
        // Review A8: pred zmenou niesla každá odpoveď appky `X-Powered-By: PHP/8.4.x`
        // a žiadna `X-Content-Type-Options` ani `Referrer-Policy` — na appke
        // tunelovanej von. Snippet musí byť na úrovni VSTUPU, nie vo vetve:
        // inak by ho nedostali statické súbory alebo cesta MCP.
        $headers = $this->block('(hades_headers)');

        $this->assertSame(1, preg_match('/^\s*X-Content-Type-Options nosniff$/m', $headers));
        $this->assertSame(1, preg_match('/^\s*Referrer-Policy (same-origin|no-referrer|strict-origin-when-cross-origin)$/m', $headers));
        $this->assertSame(1, preg_match('/^\s*-X-Powered-By$/m', $headers));
        // hlavičky ODPOVEDE: token UI ani nič z požiadavky sem nepatrí
        $this->assertStringNotContainsStringIgnoringCase('token', $headers);

        foreach ([':8080', ':8095'] as $site) {
            $this->assertSame(
                1,
                preg_match('/^\timport hades_headers$/m', $this->block($site)),
                "Vstup {$site} nemá spoločné hlavičky odpovede na úrovni vstupu.",
            );
        }
    }
}
