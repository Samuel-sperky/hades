<?php

namespace Tests\Feature;

use App\Http\Controllers\McpController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Kontrakt /mcp OČAMI KLIENTA (A6, 1. 12. 2026).
 *
 * Prečo vedľa McpToolsTest: ten číta odpovede cez `->json()`, teda ako PHP polia,
 * a v PHP poli je `{}` aj `[]` to isté `[]`. Presne preto 103 dní nikto nevidel,
 * že `mind_today` posiela `"properties":[]` — testy boli zelené a pritom každý
 * skutočný klient (oficiálne MCP SDK, teda aj Claude Code) zahodil CELÝ zoznam
 * 21 nástrojov s „listing tools failed". Zápisy cez MCP klesli z 2–10 sessions
 * denne (do 20. 8. 2026 09:48) na nulu; commit s chybou je z 20. 8. 10:13.
 *
 * Tu sa preto číta SUROVÝ JSON dekódovaný na objekty (`json_decode` bez assoc),
 * kde je rozdiel medzi mapou a zoznamom vidieť, a validuje sa tak prísne ako
 * `ListToolsResultSchema` v SDK 1.32.
 */
class McpClientContractTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-mcp-token';

    /** Claude skladá meno ako `mcp__hades__<name>` a API berie najviac 64 znakov. */
    private const NAME_PATTERN = '/^[A-Za-z0-9_-]{1,52}$/';

    private const JSON_TYPES = ['string', 'integer', 'number', 'boolean', 'array', 'object'];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'hades.allow_brain_write' => false,
            'hades.mcp_token' => self::TOKEN,
            'cache.default' => 'array',
        ]);
    }

    /** Surový POST na /mcp — telo presne také, aké pošle klient. */
    private function send(string $body): TestResponse
    {
        return $this->call('POST', '/mcp', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.self::TOKEN,
            'CONTENT_TYPE' => 'application/json',
            // presne hlavička Streamable HTTP klienta
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
        ], $body);
    }

    private function rpc(string $method, ?array $params = null, int|string $id = 1): TestResponse
    {
        $message = ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method];
        if ($params !== null) {
            $message['params'] = $params === [] ? (object) [] : $params;
        }

        return $this->send(json_encode($message));
    }

    /** Odpoveď ako objekty: `{}` je stdClass, `[]` je array — rozdiel ostáva. */
    private function decoded(TestResponse $response): object
    {
        $decoded = json_decode((string) $response->getContent());
        $this->assertIsObject($decoded, 'odpoveď musí byť jeden JSON objekt');

        return $decoded;
    }

    /** @return list<object> */
    private function listedTools(): array
    {
        $body = $this->decoded($this->rpc('tools/list')->assertOk());
        $this->assertIsArray($body->result->tools ?? null, 'result.tools musí byť zoznam');

        return $body->result->tools;
    }

    // ---- handshake -----------------------------------------------------------

    public function test_handshake_initialize_then_initialized_then_tools_list(): void
    {
        $init = $this->rpc('initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => (object) [],
            'clientInfo' => ['name' => 'contract-test', 'version' => '1'],
        ], 0)->assertOk();

        $this->assertStringStartsWith('application/json', (string) $init->headers->get('Content-Type'));
        $body = $this->decoded($init);
        $this->assertSame('2.0', $body->jsonrpc);
        $this->assertSame(0, $body->id, 'id 0 je platné id a musí sa vrátiť ako 0, nie null');
        $this->assertSame('2025-06-18', $body->result->protocolVersion);
        $this->assertIsObject($body->result->capabilities);
        // `tools` musí byť objekt, inak klient usúdi, že server nástroje nemá
        $this->assertIsObject($body->result->capabilities->tools);
        $this->assertSame('hades', $body->result->serverInfo->name);
        $this->assertIsString($body->result->serverInfo->version);
        $this->assertIsString($body->result->instructions);

        // notifikácia: 202 a ŽIADNE telo (klient by ho inak skúšal čítať ako odpoveď)
        $notified = $this->send('{"jsonrpc":"2.0","method":"notifications/initialized"}');
        $notified->assertStatus(202);
        $this->assertSame('', (string) $notified->getContent());

        $list = $this->rpc('tools/list', null, 1)->assertOk();
        $this->assertStringStartsWith('application/json', (string) $list->headers->get('Content-Type'));
        $listed = $this->decoded($list);
        $this->assertSame('2.0', $listed->jsonrpc);
        $this->assertSame(1, $listed->id);
        $this->assertGreaterThanOrEqual(21, count($listed->result->tools));
        $this->assertFalse(property_exists($listed, 'error'));
    }

    public function test_initialize_negotiates_the_protocol_version(): void
    {
        foreach (['2024-11-05', '2025-03-26', '2025-06-18'] as $known) {
            $body = $this->decoded($this->rpc('initialize', ['protocolVersion' => $known]));
            $this->assertSame($known, $body->result->protocolVersion);
        }

        // Neznámu (novšiu) verziu server NEodmieta: ponúkne svoju najnovšiu a klient
        // sa rozhodne. Odmietnutie by odstrihlo každého klienta novšieho než server.
        foreach (['2025-11-25', '2099-01-01'] as $unknown) {
            $body = $this->decoded($this->rpc('initialize', ['protocolVersion' => $unknown]));
            $this->assertSame('2025-06-18', $body->result->protocolVersion);
        }
    }

    public function test_transport_edges_a_streamable_http_client_relies_on(): void
    {
        // GET = pokus o SSE stream. Server ho neponúka → 405 s Allow (klient to berie
        // ako „bez streamu", nie ako chybu spojenia).
        $get = $this->call('GET', '/mcp', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.self::TOKEN,
            'HTTP_ACCEPT' => 'text/event-stream',
        ]);
        $get->assertStatus(405);
        $this->assertStringContainsString('POST', (string) $get->headers->get('Allow'));

        // ukončenie session pri zatvorení klienta nesmie skončiť chybou
        $this->call('DELETE', '/mcp', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.self::TOKEN])
            ->assertStatus(204);

        // ping: result je `{}`, nie `[]`
        $ping = $this->rpc('ping', null, 'abc')->assertOk();
        $this->assertSame('{"jsonrpc":"2.0","id":"abc","result":{}}', (string) $ping->getContent());

        // dávka: odpoveď je zoznam a notifikácia v nej odpoveď nemá
        $batch = $this->send('[{"jsonrpc":"2.0","id":8,"method":"ping"},{"jsonrpc":"2.0","method":"notifications/initialized"}]')
            ->assertOk();
        $this->assertSame('[{"jsonrpc":"2.0","id":8,"result":{}}]', (string) $batch->getContent());

        // metóda, ktorú server v capabilities nesľubuje
        $unknown = $this->decoded($this->rpc('resources/list', null, 3)->assertOk());
        $this->assertSame(-32601, $unknown->error->code);
        $this->assertSame(3, $unknown->id);

        $parse = $this->decoded($this->send('{nope')->assertOk());
        $this->assertSame(-32700, $parse->error->code);
        $this->assertNull($parse->id);
    }

    // ---- to, čo sa 1. 12. 2026 opravilo ---------------------------------------

    public function test_a_response_sent_by_the_client_is_accepted_silently(): void
    {
        // Správa s `result` a bez `method` je odpoveď klienta. Predtým dostala
        // chybu -32601 s tým istým id, ktorú si klient mohol spárovať s vlastnou
        // rozpracovanou požiadavkou.
        $res = $this->send('{"jsonrpc":"2.0","id":9,"result":{}}');
        $res->assertStatus(202);
        $this->assertSame('', (string) $res->getContent());

        $res = $this->send('{"jsonrpc":"2.0","id":9,"error":{"code":-32603,"message":"x"}}');
        $res->assertStatus(202);
    }

    public function test_a_request_without_a_method_is_an_invalid_request(): void
    {
        $body = $this->decoded($this->send('{"jsonrpc":"2.0","id":9}')->assertOk());
        $this->assertSame(-32600, $body->error->code);
        $this->assertSame(9, $body->id);

        // metóda, ktorá nie je reťazec, nesmie spadnúť do interpolácie reťazca
        $body = $this->decoded($this->send('{"jsonrpc":"2.0","id":10,"method":["tools/list"]}')->assertOk());
        $this->assertSame(-32600, $body->error->code);
    }

    public function test_an_empty_payload_gets_an_answer_instead_of_silence(): void
    {
        // `{}` aj `[]` končili na 202 bez tela — klient čakajúci odpoveď čakal do
        // timeoutu. JSON-RPC 2.0: jedna chyba Invalid Request.
        foreach (['{}', '[]'] as $empty) {
            $body = $this->decoded($this->send($empty)->assertOk());
            $this->assertSame(-32600, $body->error->code, "telo {$empty}");
            $this->assertNull($body->id);
        }
    }

    // ---- kontrakt schém nástrojov ---------------------------------------------

    public function test_every_tool_definition_is_valid_for_a_strict_client(): void
    {
        $tools = $this->listedTools();
        $names = [];

        foreach ($tools as $i => $tool) {
            $this->assertIsObject($tool, "tools[{$i}] musí byť objekt");
            $name = $tool->name ?? null;
            $this->assertIsString($name, "tools[{$i}].name");
            $this->assertMatchesRegularExpression(self::NAME_PATTERN, $name);
            $names[] = $name;

            $this->assertIsString($tool->description ?? null, "{$name}.description");
            $this->assertNotSame('', trim($tool->description), "{$name}.description je prázdny");

            $this->assertTrue(property_exists($tool, 'inputSchema'), "{$name} nemá inputSchema");
            $schema = $tool->inputSchema;
            $this->assertIsObject($schema, "{$name}.inputSchema musí byť JSON objekt");
            $this->assertSame('object', $schema->type ?? null, "{$name}.inputSchema.type");

            // TOTO je riadok, na ktorom padal celý zoznam: `"properties":[]`.
            $this->assertIsObject(
                $schema->properties ?? null,
                "{$name}.inputSchema.properties musí byť JSON objekt ({}), nie zoznam ([]) — "
                    .'prázdne PHP pole treba zapísať ako (object) []'
            );

            $this->assertSchemaNode($schema, "{$name}.inputSchema");

            if (property_exists($tool, 'outputSchema')) {
                $this->assertIsObject($tool->outputSchema, "{$name}.outputSchema");
                $this->assertSame('object', $tool->outputSchema->type ?? null, "{$name}.outputSchema.type");
            }

            if (property_exists($tool, 'annotations')) {
                $this->assertIsObject($tool->annotations, "{$name}.annotations");
                foreach (['readOnlyHint', 'destructiveHint', 'idempotentHint', 'openWorldHint'] as $hint) {
                    if (property_exists($tool->annotations, $hint)) {
                        $this->assertIsBool($tool->annotations->{$hint}, "{$name}.annotations.{$hint}");
                    }
                }
                if (property_exists($tool->annotations, 'title')) {
                    $this->assertIsString($tool->annotations->title, "{$name}.annotations.title");
                }
            }

            $this->assertNoNulls($tool, $name);
        }

        $this->assertSame($names, array_values(array_unique($names)), 'mená nástrojov musia byť jedinečné');
    }

    /** Jeden uzol JSON Schema: typ, enum, items, vnorené properties, required. */
    private function assertSchemaNode(object $node, string $path): void
    {
        $this->assertContains($node->type ?? null, self::JSON_TYPES, "{$path}.type");

        if (property_exists($node, 'description')) {
            $this->assertIsString($node->description, "{$path}.description");
        }

        if (property_exists($node, 'enum')) {
            $this->assertIsArray($node->enum, "{$path}.enum musí byť zoznam");
            $this->assertNotSame([], $node->enum, "{$path}.enum je prázdny");
            $this->assertSame($node->enum, array_values(array_unique($node->enum)), "{$path}.enum má duplicity");
        }

        if ($node->type === 'array') {
            $this->assertIsObject($node->items ?? null, "{$path}.items musí byť schéma");
            $this->assertSchemaNode($node->items, "{$path}.items");
        }

        if (property_exists($node, 'properties')) {
            $this->assertIsObject($node->properties, "{$path}.properties musí byť JSON objekt");
            foreach (get_object_vars($node->properties) as $name => $property) {
                $this->assertIsObject($property, "{$path}.properties.{$name}");
                $this->assertSchemaNode($property, "{$path}.properties.{$name}");
            }
        }

        if (property_exists($node, 'required')) {
            $this->assertIsArray($node->required, "{$path}.required musí byť zoznam");
            $this->assertNotSame([], $node->required, "{$path}.required je prázdny — vypusti ho");
            $this->assertSame($node->required, array_values(array_unique($node->required)), "{$path}.required má duplicity");
            $known = array_keys(get_object_vars($node->properties ?? (object) []));
            foreach ($node->required as $name) {
                $this->assertIsString($name, "{$path}.required obsahuje ne-reťazec");
                $this->assertContains($name, $known, "{$path}.required menuje neexistujúcu vlastnosť {$name}");
            }
        }
    }

    /** `null` tam, kde klient čaká reťazec alebo objekt, je tá istá trieda chyby. */
    private function assertNoNulls(mixed $value, string $path): void
    {
        $this->assertNotNull($value, "{$path} je null");

        if (is_object($value) || is_array($value)) {
            foreach ((array) $value as $key => $child) {
                $this->assertNoNulls($child, "{$path}.{$key}");
            }
        }
    }

    public function test_the_guard_repairs_a_schema_written_the_php_way(): void
    {
        // Poistka pre ĎALŠÍ nástroj: definícia napísaná „po PHP" (prázdne pole,
        // chýbajúce properties, vnorený objekt, prázdne required) musí ku klientovi
        // odísť v platnom tvare. Bez clientSafeTools() tento test padá.
        $controller = new class extends McpController
        {
            protected function toolDefinitions(): array
            {
                return [
                    ['name' => 'no_args', 'description' => 'x', 'inputSchema' => ['type' => 'object', 'properties' => []]],
                    ['name' => 'no_properties', 'description' => 'x', 'inputSchema' => ['type' => 'object']],
                    ['name' => 'no_schema', 'description' => 'x'],
                    ['name' => 'nested', 'description' => 'x', 'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'filter' => ['type' => 'object', 'properties' => []],
                            'rows' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => []]],
                        ],
                        'required' => [],
                    ]],
                    ['name' => 'keyed_required', 'description' => 'x', 'inputSchema' => [
                        'type' => 'object',
                        'properties' => ['a' => ['type' => 'string']],
                        'required' => [3 => 'a'],
                    ]],
                ];
            }

            public function listed(): string
            {
                return json_encode(['tools' => $this->clientSafeTools()]);
            }
        };

        $tools = json_decode($controller->listed())->tools;

        foreach ($tools as $tool) {
            $this->assertIsObject($tool->inputSchema, $tool->name);
            $this->assertSame('object', $tool->inputSchema->type, $tool->name);
            $this->assertIsObject($tool->inputSchema->properties, "{$tool->name}: properties");
            $this->assertSchemaNode($tool->inputSchema, $tool->name);
        }

        $nested = $tools[3]->inputSchema;
        $this->assertIsObject($nested->properties->filter->properties);
        $this->assertIsObject($nested->properties->rows->items->properties);
        $this->assertFalse(property_exists($nested, 'required'), 'prázdne required sa vypúšťa');
        // pole s kľúčom 3 by sa inak zapísalo ako objekt {"3":"a"}
        $this->assertSame(['a'], $tools[4]->inputSchema->required);
    }

    public function test_every_listed_tool_is_dispatched_by_tools_call(): void
    {
        // Zoznam a `match` v callTool() sú dve ručne písané miesta. Nástroj, ktorý je
        // v zozname a nie v dispatchi, by klient ponúkol a každé volanie by zlyhalo.
        foreach ($this->listedTools() as $tool) {
            $body = $this->decoded(
                $this->rpc('tools/call', ['name' => $tool->name, 'arguments' => []])->assertOk()
            );

            $this->assertFalse(property_exists($body, 'error'), "{$tool->name}: protokolová chyba");
            $this->assertIsArray($body->result->content, "{$tool->name}: content musí byť zoznam");
            $this->assertSame('text', $body->result->content[0]->type);
            $this->assertIsString($body->result->content[0]->text);
            $this->assertIsBool($body->result->isError);
            $this->assertStringNotContainsString('Unknown tool', $body->result->content[0]->text, $tool->name);
        }
    }
}
