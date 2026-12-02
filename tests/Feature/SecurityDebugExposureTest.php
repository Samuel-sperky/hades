<?php

namespace Tests\Feature;

use App\Http\Middleware\DirectLocalRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Debug výstup a vývojová trasa nesmú byť dostupné cez tunel (A5, 1. 12. 2026).
 *
 * `.env` má `APP_ENV=local` a `APP_DEBUG=true`, a tá istá appka je dostupná cez
 * ngrok → Caddy. Pred touto zmenou dostala chyba 500 cez tunel plnú debug
 * odpoveď (správa výnimky, trieda, súbor, riadok, trace; v HTML aj hlavičky
 * požiadavky vrátane `X-Hades-Ui-Token`, ktorý Caddy vkladá sám) a
 * `POST /debug/snapshot` zapisoval na disk bez session aj bez CSRF.
 *
 * Každý „cez tunel" test nižšie na starom kóde padá — odpoveď niesla detail.
 */
class SecurityDebugExposureTest extends TestCase
{
    /** Text výnimky, ktorý sa cez tunel nesmie objaviť v odpovedi. */
    private const DETAIL = 'tajny-detail-vynimky-7f3a';

    /** Súbory, ktoré test snímky zapísal — upracú sa v tearDown. */
    private array $written = [];

    protected function setUp(): void
    {
        parent::setUp();

        // ostrá konfigurácia stroja: debug zapnutý
        config(['app.debug' => true, 'cache.default' => 'array']);

        Route::middleware('web')->get('/_sec/boom', fn () => throw new RuntimeException(self::DETAIL));
        Route::middleware('api')->get('/api/_sec/boom', fn () => throw new RuntimeException(self::DETAIL));
    }

    protected function tearDown(): void
    {
        foreach ($this->written as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    // ---- JSON chyba (/api/*, /mcp) ------------------------------------------------

    public function test_direct_local_request_still_gets_debug_details(): void
    {
        // lokálny vývoj nesmie oslepnúť: priama požiadavka má detail ako doteraz
        $this->getJson('/api/_sec/boom')
            ->assertStatus(500)
            ->assertJsonPath('message', self::DETAIL)
            ->assertJsonPath('exception', RuntimeException::class)
            ->assertJsonStructure(['file', 'line', 'trace']);
    }

    public function test_request_through_proxy_gets_no_debug_details_in_json(): void
    {
        $response = $this->withHeaders(['X-Forwarded-For' => '203.0.113.9'])
            ->getJson('/api/_sec/boom')
            ->assertStatus(500);

        $this->assertSame(['message' => 'Server Error'], $response->json());
        $this->assertStringNotContainsString(self::DETAIL, $response->getContent());
    }

    // ---- HTML chyba (dashboard, chat, konzola) ------------------------------------

    public function test_request_through_proxy_gets_no_debug_page(): void
    {
        // Caddy na verejnej ceste pridáva X-Forwarded-* a vkladá UI token
        $tunneled = $this->withHeaders([
            'X-Forwarded-For' => '203.0.113.9',
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'hades.example.ngrok.app',
        ])->get('/_sec/boom')->assertStatus(500)->getContent();

        $this->assertStringNotContainsString(self::DETAIL, $tunneled);
        $this->assertStringNotContainsString('RuntimeException', $tunneled);
        $this->assertStringNotContainsString(self::UI_TOKEN, $tunneled, 'Debug stránka by vypísala hlavičky požiadavky vrátane UI tokenu.');
        $this->assertStringNotContainsString(base_path(), $tunneled);
        $this->assertStringNotContainsString(str_replace('/', '\\/', base_path()), $tunneled);
    }

    public function test_tunnel_host_without_forwarding_headers_gets_no_debug_details(): void
    {
        // tunel namierený rovno na 8080 s vypnutými hlavičkami: prezradí ho Host
        $response = $this->getJson('http://hades.example.ngrok.app/api/_sec/boom')->assertStatus(500);

        $this->assertSame(['message' => 'Server Error'], $response->json());
    }

    public function test_public_remote_address_gets_no_debug_details(): void
    {
        $response = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20'])
            ->getJson('/api/_sec/boom')
            ->assertStatus(500);

        $this->assertSame(['message' => 'Server Error'], $response->json());
    }

    public function test_http_error_without_own_view_shows_no_trace_through_proxy(): void
    {
        // 418 nemá `errors/418.blade.php`, takže pri debug=true by Laravel
        // vykreslil debug stránku aj pre obyčajnú HTTP výnimku
        Route::middleware('web')->get('/_sec/teapot', fn () => abort(418, self::DETAIL));

        $tunneled = $this->withHeaders(['X-Forwarded-For' => '203.0.113.9'])
            ->get('/_sec/teapot')->assertStatus(418)->getContent();

        $this->assertStringNotContainsString('HttpException', $tunneled);
        $this->assertStringNotContainsString(base_path(), $tunneled);
    }

    public function test_debug_is_never_switched_on_by_the_rule(): void
    {
        // pravidlo vie debug len vypnúť — vypnutý debug nezapne ani priama požiadavka
        config(['app.debug' => false]);

        $this->assertSame(['message' => 'Server Error'], $this->getJson('/api/_sec/boom')->assertStatus(500)->json());
    }

    // ---- pravidlo samotné ---------------------------------------------------------

    public static function requests(): array
    {
        return [
            'priamy localhost z brány docker siete' => [true, 'http://localhost:8080/', ['REMOTE_ADDR' => '172.19.0.1']],
            'priamy 127.0.0.1' => [true, 'http://127.0.0.1:8080/', ['REMOTE_ADDR' => '127.0.0.1']],
            'Caddy: X-Forwarded-For' => [false, 'http://localhost:8080/', ['REMOTE_ADDR' => '172.19.0.2', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9']],
            'Caddy: len X-Forwarded-Proto' => [false, 'http://localhost:8080/', ['REMOTE_ADDR' => '172.19.0.2', 'HTTP_X_FORWARDED_PROTO' => 'https']],
            'RFC 7239 Forwarded' => [false, 'http://localhost:8080/', ['REMOTE_ADDR' => '172.19.0.2', 'HTTP_FORWARDED' => 'for=203.0.113.9']],
            'Via' => [false, 'http://localhost:8080/', ['REMOTE_ADDR' => '172.19.0.2', 'HTTP_VIA' => '1.1 caddy']],
            'hlavička ngroku' => [false, 'http://localhost:8080/', ['REMOTE_ADDR' => '172.19.0.1', 'HTTP_NGROK_TRACE_ID' => 'abc']],
            'doména tunela v Host' => [false, 'http://hades.example.ngrok.app/', ['REMOTE_ADDR' => '172.19.0.1']],
            'verejná adresa klienta' => [false, 'http://localhost:8080/', ['REMOTE_ADDR' => '198.51.100.20']],
            'IPv4 v IPv6 obale s verejnou adresou' => [false, 'http://localhost:8080/', ['REMOTE_ADDR' => '::ffff:198.51.100.20']],
            'verejná IPv6' => [false, 'http://localhost:8080/', ['REMOTE_ADDR' => '2a00:1450:4014:80e::200e']],
            'nezmysel namiesto adresy' => [false, 'http://localhost:8080/', ['REMOTE_ADDR' => 'unix:']],
            'chýbajúca adresa klienta' => [false, 'http://localhost:8080/', ['REMOTE_ADDR' => '']],
        ];
    }

    #[DataProvider('requests')]
    public function test_direct_local_rule(bool $expected, string $url, array $server): void
    {
        $request = Request::create($url, 'GET', [], [], [], $server);

        $this->assertSame($expected, DirectLocalRequest::matches($request));
    }

    // ---- POST /debug/snapshot -----------------------------------------------------

    /**
     * Trasa sa registruje len v `local` env, testy bežia v `testing`. Súbor trás
     * preto načítame ešte raz s prostredím `local` — presne to, čo robí ostrý stroj.
     */
    private function registerLocalOnlyRoutes(): void
    {
        $this->app['env'] = 'local';
        Route::middleware('web')->group(base_path('routes/web.php'));
        $this->app['env'] = 'testing';
    }

    private function snapshot(string $name): TestResponse
    {
        $this->written[] = storage_path("app/{$name}.png");

        return $this->post('/debug/snapshot', [
            'name' => $name,
            'image' => 'data:image/png;base64,'.base64_encode('nie-je-png'),
        ]);
    }

    public function test_debug_snapshot_is_not_reachable_through_the_tunnel(): void
    {
        $this->registerLocalOnlyRoutes();
        $name = 'sec-test-tunnel-'.bin2hex(random_bytes(4));

        // presne ako cez Caddy: UI token v hlavičke (default z TestCase) + X-Forwarded-*
        $this->withHeaders(['X-Forwarded-For' => '203.0.113.9', 'X-Forwarded-Proto' => 'https'])
            ->snapshot($name)
            ->assertStatus(404);

        $this->assertFileDoesNotExist(storage_path("app/{$name}.png"));
    }

    public function test_debug_snapshot_needs_an_unlocked_session_even_locally(): void
    {
        $this->registerLocalOnlyRoutes();
        $name = 'sec-test-locked-'.bin2hex(random_bytes(4));

        // lokálny proces alebo cudzia stránka v prehliadači: bez tokenu, bez session
        $this->flushHeaders();
        $this->snapshot($name)->assertStatus(401);

        $this->assertFileDoesNotExist(storage_path("app/{$name}.png"));
    }

    public function test_debug_snapshot_still_works_for_the_owner_locally(): void
    {
        $this->registerLocalOnlyRoutes();
        $name = 'sec-test-owner-'.bin2hex(random_bytes(4));

        $this->snapshot($name)->assertOk()->assertJson(['saved' => true]);

        $this->assertSame('nie-je-png', file_get_contents(storage_path("app/{$name}.png")));
    }
}
