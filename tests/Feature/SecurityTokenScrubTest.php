<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthenticateMcp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Token z adresy (`?token=`) sa po overení nesmie dostať ďalej (A5, 1. 12. 2026).
 *
 * Klient Claude Code mal server zapísaný ako `/mcp?token=…`. Guard token
 * potrebuje raz, na porovnanie; všetko za ním ho už len môže zapísať — debug
 * stránka aj JSON chyba ukazujú `fullUrl()`, a jeden budúci `Log::info(fullUrl)`
 * by ho poslal do `laravel.log`. Pred touto zmenou videl kontrolér za guardom
 * token v `query()`, vo `fullUrl()` aj v `REQUEST_URI`.
 *
 * Prijatie hlavičky `Authorization: Bearer` samotné overuje `AuthenticateMcpTest`;
 * tu je len dôkaz, že cesta hlavičkou nepotrebuje v adrese nič.
 */
class SecurityTokenScrubTest extends TestCase
{
    private const MCP_TOKEN = 'test-mcp-token-0f9e8d7c';

    protected function setUp(): void
    {
        parent::setUp();

        config(['hades.mcp_token' => self::MCP_TOKEN, 'cache.default' => 'array']);

        // čo vidí kód ZA guardom — to isté, čo by videl kontrolér, log alebo debug stránka
        $seen = fn (Request $request) => response()->json([
            'query' => $request->query(),
            'input' => $request->all(),
            'full_url' => $request->fullUrl(),
            'uri' => $request->getUri(),
            'query_string' => $request->server('QUERY_STRING'),
            'request_uri' => $request->server('REQUEST_URI'),
        ]);

        Route::middleware(['api', AuthenticateMcp::class])->get('/_sec/behind-mcp', $seen);
        Route::middleware(['api', 'auth.ui'])->get('/api/_sec/behind-ui', $seen);
    }

    public function test_mcp_query_token_is_not_visible_behind_the_guard(): void
    {
        $response = $this->getJson('/_sec/behind-mcp?token='.self::MCP_TOKEN.'&scope=live')->assertOk();

        $this->assertStringNotContainsString(self::MCP_TOKEN, $response->getContent());
        // ostatné parametre zostávajú — čistí sa token, nie adresa
        $response->assertJsonPath('query', ['scope' => 'live']);
        $response->assertJsonPath('query_string', 'scope=live');
        $this->assertStringEndsWith('/_sec/behind-mcp?scope=live', $response->json('full_url'));
    }

    public function test_mcp_query_token_alone_leaves_a_clean_address(): void
    {
        $response = $this->getJson('/_sec/behind-mcp?token='.self::MCP_TOKEN)->assertOk();

        $this->assertStringNotContainsString('token', $response->getContent());
        $response->assertJsonPath('query', []);
        $this->assertStringEndsWith('/_sec/behind-mcp', $response->json('full_url'));
        $this->assertStringEndsWith('/_sec/behind-mcp', $response->json('request_uri'));
    }

    public function test_wrong_query_token_is_still_rejected(): void
    {
        // čistenie nesmie zmeniť overenie: zlý token = 401, nie „token zmizol, pusti"
        $this->getJson('/_sec/behind-mcp?token=nespravny')->assertStatus(401);
        $this->getJson('/_sec/behind-mcp')->assertStatus(401);
    }

    public function test_bearer_header_needs_nothing_in_the_address(): void
    {
        $response = $this->withHeaders(['Authorization' => 'Bearer '.self::MCP_TOKEN])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])
            ->assertOk();

        $this->assertStringNotContainsString(self::MCP_TOKEN, $response->getContent());
    }

    public function test_ui_query_token_is_not_visible_behind_the_guard_on_api(): void
    {
        // /api/* sa po odomknutí nepresmerúva (fetch by presmerovanie ticho nasledoval),
        // takže tam token v adrese zostával celú požiadavku
        $this->flushHeaders();

        $response = $this->getJson('/api/_sec/behind-ui?token='.self::UI_TOKEN.'&q=x')->assertOk();

        $this->assertStringNotContainsString(self::UI_TOKEN, $response->getContent());
        $response->assertJsonPath('query', ['q' => 'x']);
    }
}
