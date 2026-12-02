<?php

namespace Tests\Feature;

use App\Models\Activation;
use App\Models\Area;
use App\Models\Department;
use App\Models\Edge;
use App\Models\Node;
use App\Models\Tag;
use App\Services\GraphService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Tvar `GET /api/mind` (1. 12. 2026).
 *
 * Endpoint kŕmi plátno Grafu a do 1. 12. posielal plný `toApi()` tvar: 2 167 kB
 * za ~520 ms (scope live), z toho 1 434 kB hrany — a v nich 397 kB `created_at`
 * a 118 kB `auto`, ktoré na plátne nečíta nič. Odvtedy posiela len čítané polia
 * (1 520 kB ako objekty, 459 kB zbalený `?f=2`, oboje ~50 ms) a ETag z lacného
 * odtlačku (304 za ~13 ms).
 *
 * Čo tento súbor drží a prečo:
 *   1. ZOZNAM POLÍ je tu vypísaný natvrdo, nie cez konštanty služby. Je to
 *      zmluva s klientom: kto pole pridá alebo uberie, musí zmeniť aj tento test
 *      a pri tom sa pozrieť do `public/js/mind`. Opačný smer (klient začne čítať
 *      pole, ktoré server neposiela) nič nezhodí — `undefined` je v JS ticho —
 *      preto je tu aj hrubý strážca nad zdrojákmi klienta.
 *   2. HODNOTY čítaných polí sa rovnajú `payload()`, ktorý ďalej slúži
 *      /api/v1/graph. Ľahký tvar si výber uzlov, hidden-split aj poradie tagov
 *      počíta vlastnou cestou (bez modelov), takže zhoda nie je zadarmo.
 *   3. ZBALENÝ tvar sa rozbalí na tie isté riadky. Rozbaľovač tu je zrkadlo
 *      `unpackTable()` z public/js/mind/api.js.
 *   4. ETag: prítomný, 304 pri zhode, mení sa so zmenou grafu a NEVERÍ si tesne
 *      po zápise (`updated_at` má sekundovú presnosť).
 */
class GraphPayloadTest extends TestCase
{
    use RefreshDatabase;

    /** Polia uzla, ktoré číta klient (grep cez public/js/mind, 1. 12. 2026). */
    private const NODE_KEYS = [
        'id', 'type', 'layer_role', 'source', 'origin', 'area_id', 'department_id', 'label',
        'certainty', 'needs_review', 'tags', 'strength', 'last_activated_at', 'created_at', 'description',
    ];

    /** Polia hrany, ktoré číta klient. */
    private const EDGE_KEYS = ['id', 'source_id', 'target_id', 'weight', 'kind', 'relation'];

    /** Polia `toApi()`, ktoré /api/mind už neposiela. */
    private const DROPPED_NODE_KEYS = ['verified_at', 'source_file', 'pinned', 'heat'];

    private const DROPPED_EDGE_KEYS = ['auto', 'created_at'];

    private int $areaId;

    private int $departmentId;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'hades.allow_brain_write' => false,
            'cache.default' => 'array',
        ]);

        // Pevný začiatok: testy ETagu posúvajú čas a potrebujú vedieť, odkiaľ.
        $this->travelTo(now()->startOfSecond());

        $this->areaId = Area::create(['name' => 'Vývoj / kód', 'slug' => 'vyvoj-kod', 'color' => '#03797e', 'angle' => 0])->id;
        Area::create(['name' => 'Biznis', 'slug' => 'biznis', 'color' => '#d8b878', 'angle' => 90]);
        $this->departmentId = Department::create(['area_id' => $this->areaId, 'name' => 'Backend', 'slug' => 'backend'])->id;
    }

    // ---- 1. zoznam polí ----------------------------------------------------

    public function test_nodes_and_edges_carry_exactly_the_fields_the_client_reads(): void
    {
        $this->seedGraph();

        $data = $this->getJson('/api/mind?scope=all')->assertOk()->json();

        $this->assertNotEmpty($data['nodes']);
        $this->assertNotEmpty($data['edges']);
        foreach ($data['nodes'] as $node) {
            $this->assertSame(self::NODE_KEYS, array_keys($node));
        }
        foreach ($data['edges'] as $edge) {
            $this->assertSame(self::EDGE_KEYS, array_keys($edge));
        }

        // Obálka: klient z nej číta name, state, ws, areas, departments.
        $this->assertSame(['name', 'scope', 'format', 'state', 'ws', 'areas', 'departments', 'nodes', 'edges'], array_keys($data));
        $this->assertSame(1, $data['format']);
        $this->assertSame(['id', 'name', 'slug', 'color', 'angle'], array_keys($data['areas'][0]));
        $this->assertSame(['id', 'area_id', 'name', 'slug'], array_keys($data['departments'][0]));
    }

    public function test_listing_never_carries_the_description(): void
    {
        $this->seedGraph();

        $nodes = $this->getJson('/api/mind?scope=all')->assertOk()->json('nodes');

        // Popis dotiahne detail (/api/nodes/{id}); v zozname je kľúč, ale vždy null.
        $this->assertSame([null], array_values(array_unique(array_column($nodes, 'description'))));
    }

    /**
     * Strážca opačného smeru: klient nesmie začať čítať pole, ktoré server
     * prestal posielať. Je hrubý (regex nad zdrojákom), ale lacný — a jediný,
     * ktorý si všimne `n.heat` pridané do render.js o pol roka.
     *
     * Hľadá sa `<premenná>.<pole>` v moduloch plátna (public/js/mind/*.js, bez
     * obrazoviek v screens/, ktoré majú vlastné endpointy). Známe výskyty, ktoré
     * NEčítajú graf, sú vymenované — s dôvodom.
     */
    public function test_canvas_modules_do_not_read_dropped_fields(): void
    {
        $allowed = [
            // odpoveď POST /api/nodes/{id}/verify (plný toApi()), nie uzol z grafu
            'controls.js' => ['fresh.verified_at', 'n.verified_at'],
            // stav okna z Electronu (`{ pinned, maximized, glass }`), nie uzol
            'bare.js' => ['s.pinned'],
        ];

        $files = glob(base_path('public/js/mind/*.js'));
        $this->assertGreaterThan(20, count($files), 'Glob nenašiel moduly plátna — strážca by nemeral nič.');

        $fields = implode('|', array_merge(self::DROPPED_NODE_KEYS, ['auto']));
        $found = [];
        foreach ($files as $file) {
            $name = basename($file);
            // komentáre preč: slovenské vety v nich obsahujú „.heat" (CSS triedy) a pod.
            $src = preg_replace('~/\*.*?\*/|(?<![:\'"])//[^\n]*~s', '', file_get_contents($file));

            preg_match_all('/(?<![\w$.])([A-Za-z_$][\w$]*)\.('.$fields.')\b(?!\s*\()/', $src, $m);
            foreach ($m[0] as $hit) {
                if (! in_array($hit, $allowed[$name] ?? [], true)) {
                    $found[] = $name.': '.$hit;
                }
            }

            // `created_at` čítajú uzly oprávnene; na hrane by to bol `e.` / `edge.`
            preg_match_all('/(?<![\w$.])(e|edge|ed|link|l)\.created_at\b/', $src, $m);
            foreach ($m[0] as $hit) {
                $found[] = $name.': '.$hit;
            }
        }

        $this->assertSame([], $found, 'Klient číta pole, ktoré /api/mind neposiela (GraphService::NODE_FIELDS / EDGE_FIELDS).');

        // Kalibrácia: ten istý regex pole, ktoré klient ČÍTA, nájsť musí — inak
        // by prázdny nález vyššie neznamenal nič.
        $all = implode("\n", array_map('file_get_contents', $files));
        $this->assertMatchesRegularExpression('/(?<![\w$.])[A-Za-z_$][\w$]*\.needs_review\b/', $all);
        $this->assertMatchesRegularExpression('/(?<![\w$.])[A-Za-z_$][\w$]*\.relation\b/', $all);
    }

    // ---- 2. hodnoty --------------------------------------------------------

    public function test_field_values_match_the_full_payload_in_both_scopes(): void
    {
        $this->seedGraph();
        $service = app(GraphService::class);

        foreach (['live', 'all'] as $scope) {
            $full = json_decode(json_encode($service->payload($scope)), true);
            $lean = $this->getJson('/api/mind?scope='.$scope)->assertOk()->json();

            $this->assertSame($scope, $lean['scope']);
            $this->assertSame(
                array_map(fn (array $n) => $this->only($n, self::NODE_KEYS), $full['nodes']),
                $lean['nodes'],
                "Uzly sa v scope {$scope} líšia od payload().",
            );
            $this->assertSame(
                array_map(fn (array $e) => $this->only($e, self::EDGE_KEYS), $full['edges']),
                $lean['edges'],
                "Hrany sa v scope {$scope} líšia od payload().",
            );
            $this->assertSame($full['name'], $lean['name']);
            $this->assertSame($full['state'], $lean['state']);
            $this->assertSame($full['ws'], $lean['ws']);
        }
    }

    public function test_seeded_graph_exercises_the_cases_the_lean_path_reimplements(): void
    {
        $ids = $this->seedGraph();

        $live = collect($this->getJson('/api/mind')->assertOk()->json('nodes'))->keyBy('id');
        $all = collect($this->getJson('/api/mind?scope=all')->assertOk()->json('nodes'))->keyBy('id');

        // scope: nepoužitý skill v 'live' nie je, v 'all' áno; zmazaný uzol nikde
        $this->assertFalse($live->has($ids['unusedSkill']));
        $this->assertTrue($all->has($ids['unusedSkill']));
        $this->assertFalse($all->has($ids['trashed']));

        // hidden-split podľa váženého náklonu väzieb
        $this->assertSame('hidden_in', $live[$ids['skillIn']]['layer_role']);
        $this->assertSame('hidden_out', $live[$ids['skillOut']]['layer_role']);

        // rola: stĺpec → meta → typ
        $this->assertSame('output', $live[$ids['roleColumn']]['layer_role']);
        $this->assertSame('core', $live[$ids['roleMeta']]['layer_role']);
        $this->assertSame('input', $live[$ids['memory']]['layer_role']);

        // tagy v poradí tags.id (nie abecedne, nie v poradí pripojenia)
        $this->assertSame(['zeta', 'alfa', 'mid'], $live[$ids['memory']]['tags']);
        $this->assertSame([], $live[$ids['project']]['tags']);

        // typy hodnôt, na ktoré sa klient spolieha
        $this->assertTrue($live[$ids['roleColumn']]['needs_review']);
        $this->assertFalse($live[$ids['memory']]['needs_review']);
        $this->assertNull($live[$ids['project']]['last_activated_at']);
        $this->assertSame(now()->subDays(3)->toIso8601String(), $live[$ids['memory']]['last_activated_at']);
        $this->assertSame($this->departmentId, $live[$ids['memory']]['department_id']);
        $this->assertNull($live[$ids['project']]['department_id']);

        // hrany len medzi vrátenými uzlami
        $liveEdges = $this->getJson('/api/mind')->json('edges');
        $allEdges = $this->getJson('/api/mind?scope=all')->json('edges');
        $this->assertCount(count($allEdges) - 1, $liveEdges);
        foreach ($liveEdges as $edge) {
            $this->assertTrue($live->has($edge['source_id']) && $live->has($edge['target_id']));
        }
    }

    public function test_query_count_does_not_grow_with_the_graph(): void
    {
        $this->seedGraph();
        $small = $this->countQueries(fn () => $this->getJson('/api/mind?scope=all&f=2')->assertOk());

        $previous = Node::query()->orderByDesc('id')->first();
        for ($i = 0; $i < 30; $i++) {
            $node = $this->node(['label' => 'rast '.$i]);
            $node->tags()->attach(Tag::forName('rast-'.$i)->id);
            Edge::create(['source_id' => $previous->id, 'target_id' => $node->id, 'weight' => 1.0, 'kind' => 'manual']);
            $previous = $node;
        }
        $big = $this->countQueries(fn () => $this->getJson('/api/mind?scope=all&f=2')->assertOk());

        $this->assertSame($small, $big, 'Počet dopytov /api/mind rastie s počtom uzlov (N+1).');
        $this->assertLessThanOrEqual(10, $big);
    }

    // ---- 3. zbalený tvar ---------------------------------------------------

    public function test_packed_format_decodes_to_the_same_rows(): void
    {
        $this->seedGraph();

        foreach (['live', 'all'] as $scope) {
            $plain = $this->getJson('/api/mind?scope='.$scope)->assertOk()->json();
            $packed = $this->getJson('/api/mind?scope='.$scope.'&f=2')->assertOk()->json();

            $this->assertSame(GraphService::PACKED_FORMAT, $packed['format']);
            $this->assertSame(2, $packed['format'], 'api.js si pýta f=2 (GRAPH_FORMAT) — zmena čísla je zmena klienta.');

            $this->assertSame(array_slice(self::NODE_KEYS, 0, -1), $packed['nodes']['cols']);
            $this->assertSame(['description' => null], $packed['nodes']['fill']);
            $this->assertSame(['last_activated_at', 'created_at'], $packed['nodes']['time']);
            $this->assertSame(self::EDGE_KEYS, $packed['edges']['cols']);

            $this->assertSame(
                $this->withUnixTimes($plain['nodes'], ['last_activated_at', 'created_at']),
                $this->unpack($packed['nodes']),
            );
            $this->assertSame($plain['edges'], $this->unpack($packed['edges']));

            foreach (['name', 'scope', 'state', 'ws', 'areas', 'departments'] as $key) {
                $this->assertSame($plain[$key], $packed[$key]);
            }
        }
    }

    public function test_packed_rows_reference_the_dictionary_by_index(): void
    {
        $this->seedGraph();

        $edges = $this->getJson('/api/mind?scope=all&f=2')->assertOk()->json('edges');

        $this->assertSame(['kind', 'relation'], array_keys($edges['dict']));
        $this->assertContains(null, $edges['dict']['relation'], 'null je bežná hodnota slovníka, nie diera.');

        $kindAt = array_search('kind', $edges['cols'], true);
        foreach ($edges['rows'] as $row) {
            $this->assertIsInt($row[$kindAt]);
            $this->assertArrayHasKey($row[$kindAt], $edges['dict']['kind']);
        }
    }

    /** Klient, ktorý si o zbalený tvar nepožiadal (alebo žiada neznámu verziu), dostane objekty. */
    public function test_only_the_known_format_number_switches_to_the_packed_shape(): void
    {
        $this->seedGraph();

        foreach (['', '&f=1', '&f=3', '&f=abc'] as $suffix) {
            $data = $this->getJson('/api/mind?scope=all'.$suffix)->assertOk()->json();

            $this->assertSame(1, $data['format'], "f='{$suffix}'");
            $this->assertArrayHasKey('id', $data['nodes'][0]);
            $this->assertArrayHasKey('source_id', $data['edges'][0]);
        }
    }

    /**
     * Klient musí vedieť čítať oba tvary: JS je živý hneď, PHP až po reštarte
     * kontajnera. Strážca nad zdrojákom — rozbaľovač sám sa overuje v prehliadači.
     */
    public function test_client_asks_for_the_packed_format_and_still_accepts_arrays(): void
    {
        $api = file_get_contents(base_path('public/js/mind/api.js'));

        $this->assertMatchesRegularExpression('/const GRAPH_FORMAT = '.GraphService::PACKED_FORMAT.';/', $api);
        $this->assertStringContainsString("'&f=' + GRAPH_FORMAT", $api);
        $this->assertStringContainsString('if (Array.isArray(table)) return table;', $api);

        // Jediné miesto, ktoré /api/mind volá, je fetchGraph() — inak by jedna
        // z ciest (štart, reload) dostala tabuľku a čítala ju ako pole.
        $callers = [];
        foreach (glob(base_path('public/js/mind/*.js')) as $file) {
            if (preg_match_all('~fetch\(\s*[\'"`]/api/mind\?~', file_get_contents($file), $m)) {
                $callers[basename($file)] = count($m[0]);
            }
        }
        $this->assertSame(['api.js' => 1], $callers);
    }

    // ---- 4. ETag -----------------------------------------------------------

    public function test_response_carries_a_weak_etag_and_asks_for_revalidation(): void
    {
        $this->seedGraph();
        $this->travel(10)->seconds();

        $res = $this->getJson('/api/mind')->assertOk();

        $this->assertMatchesRegularExpression('/^W\/"[0-9a-f]{32}"$/', (string) $res->headers->get('ETag'));
        // no-cache = „ulož, ale pred použitím sa opýtaj"; private = nie do zdieľanej cache
        $cacheControl = (string) $res->headers->get('Cache-Control');
        $this->assertStringContainsString('no-cache', $cacheControl);
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringNotContainsString('no-store', $cacheControl);
    }

    public function test_matching_if_none_match_returns_304_without_building_the_graph(): void
    {
        $this->seedGraph();
        $this->travel(10)->seconds();

        $first = $this->getJson('/api/mind?f=2')->assertOk();
        $etag = (string) $first->headers->get('ETag');

        $queries = $this->countQueries(function () use ($etag): void {
            $res = $this->withHeader('If-None-Match', $etag)->get('/api/mind?f=2');

            $res->assertStatus(304);
            $this->assertSame('', (string) $res->getContent());
            $this->assertSame($etag, $res->headers->get('ETag'));
            $this->assertStringContainsString('no-cache', (string) $res->headers->get('Cache-Control'));
        });

        // odtlačok + stav bdenia; graf (uzly, hrany, tagy, oblasti…) sa nestavia
        $this->assertLessThanOrEqual(3, $queries);
    }

    public function test_etag_comparison_is_weak_and_tolerates_proxy_suffixes(): void
    {
        $this->seedGraph();
        $this->travel(10)->seconds();

        $etag = (string) $this->getJson('/api/mind')->headers->get('ETag');
        $opaque = trim(substr($etag, 2), '"');

        // silný tvar, zoznam, prípona kódovania od reverznej proxy
        foreach (['"'.$opaque.'"', '"ine", W/"'.$opaque.'"', 'W/"'.$opaque.'-gzip"', '"'.$opaque.'-br"'] as $sent) {
            $this->withHeader('If-None-Match', $sent)->get('/api/mind')->assertStatus(304);
        }

        foreach (['W/"'.strrev($opaque).'"', '"'.$opaque.'x"', 'nezmysel'] as $sent) {
            $this->withHeader('If-None-Match', $sent)->get('/api/mind')->assertOk();
        }
    }

    public function test_etag_differs_by_scope_and_format(): void
    {
        $this->seedGraph();
        $this->travel(10)->seconds();

        $tags = [];
        foreach (['/api/mind', '/api/mind?scope=all', '/api/mind?f=2', '/api/mind?scope=all&f=2'] as $url) {
            $tags[$url] = (string) $this->getJson($url)->headers->get('ETag');
        }

        $this->assertCount(4, array_unique($tags));
        // ETag jedného tvaru nesmie dať 304 inému — telo by nesedelo
        $this->withHeader('If-None-Match', $tags['/api/mind'])->get('/api/mind?f=2')->assertOk();
        // …a opakovaná požiadavka dá ten istý
        $this->assertSame($tags['/api/mind'], (string) $this->getJson('/api/mind')->headers->get('ETag'));
    }

    public function test_etag_changes_with_every_kind_of_graph_change(): void
    {
        $ids = $this->seedGraph();

        $changes = [
            'premenovanie uzla' => fn () => Node::find($ids['memory'])->update(['label' => 'iné meno']),
            'nová hrana' => fn () => Edge::create(['source_id' => $ids['memory'], 'target_id' => $ids['project'], 'weight' => 1.0, 'kind' => 'manual']),
            'váha hrany' => fn () => Edge::query()->orderBy('id')->first()->increment('weight', 0.5),
            'zmazaná hrana' => fn () => Edge::query()->orderByDesc('id')->first()->delete(),
            'pripojený tag' => fn () => Node::find($ids['project'])->tags()->attach(Tag::forName('novy')->id),
            'výmena tagu pri rovnakom počte' => function () use ($ids) {
                $node = Node::find($ids['project']);
                $node->tags()->detach(Tag::forName('novy')->id);
                $node->tags()->attach(Tag::forName('zeta')->id);
            },
            'zmazaný uzol' => fn () => Node::find($ids['roleMeta'])->delete(),
            'aktivácia skillu (mení scope live)' => fn () => Activation::record(Node::find($ids['unusedSkill']), 'activate', 'test'),
            'premenovaná oblasť' => fn () => Area::find($this->areaId)->update(['name' => 'Vývoj']),
            'nové oddelenie' => fn () => Department::create(['area_id' => $this->areaId, 'name' => 'Frontend', 'slug' => 'frontend']),
        ];

        $this->travel(10)->seconds();
        $etag = (string) $this->getJson('/api/mind')->headers->get('ETag');

        foreach ($changes as $what => $change) {
            $change();
            $this->travel(10)->seconds();

            $res = $this->withHeader('If-None-Match', $etag)->get('/api/mind');
            $res->assertOk();
            $next = (string) $res->headers->get('ETag');
            $this->assertNotSame($etag, $next, "ETag sa nezmenil po: {$what}");

            // a hneď nato je graf opäť pokojný
            $this->withHeader('If-None-Match', $next)->get('/api/mind')->assertStatus(304);
            $etag = $next;
        }
    }

    /**
     * `updated_at` má presnosť na sekundu: dve zmeny toho istého uzla v jednej
     * sekunde majú rovnaký počet, max(id) aj max(updated_at). Klient, ktorý by
     * graf načítal medzi nimi, by na druhú zmenu dostával 304 donekonečna.
     * Preto sa odtlačku tesne po zápise neverí.
     */
    public function test_etag_is_never_reused_while_the_last_write_is_fresh(): void
    {
        $ids = $this->seedGraph();
        $this->travel(10)->seconds();

        Node::find($ids['memory'])->update(['label' => 'prvá zmena']);
        $between = $this->getJson('/api/mind')->assertOk();
        $etag = (string) $between->headers->get('ETag');
        $this->assertSame('prvá zmena', collect($between->json('nodes'))->firstWhere('id', $ids['memory'])['label']);

        // druhá zmena V TEJ ISTEJ sekunde — počty ani časy sa nepohli
        Node::find($ids['memory'])->update(['label' => 'druhá zmena']);

        $after = $this->withHeader('If-None-Match', $etag)->get('/api/mind');
        $after->assertOk();
        $this->assertSame('druhá zmena', collect($after->json('nodes'))->firstWhere('id', $ids['memory'])['label']);

        // …a platí to aj o sekundy neskôr: ETag z nepokojného okna sa už nezhodne
        $this->travel(10)->seconds();
        $settled = $this->withHeader('If-None-Match', $etag)->get('/api/mind');
        $settled->assertOk();
        $this->withHeader('If-None-Match', (string) $settled->headers->get('ETag'))->get('/api/mind')->assertStatus(304);
    }

    /** Stav bdenia sa mení časom, bez zápisu do DB — 304 by inak držala „bdie" navždy. */
    public function test_etag_changes_when_the_mind_falls_asleep(): void
    {
        $ids = $this->seedGraph();
        Activation::record(Node::find($ids['memory']), 'activate', 'test');
        $this->travel(10)->seconds();

        $awake = $this->getJson('/api/mind')->assertOk();
        $this->assertTrue($awake->json('state.awake'));
        $etag = (string) $awake->headers->get('ETag');
        $this->withHeader('If-None-Match', $etag)->get('/api/mind')->assertStatus(304);

        $this->travel((int) config('hades.awake_minutes') + 1)->minutes();

        $asleep = $this->withHeader('If-None-Match', $etag)->get('/api/mind');
        $asleep->assertOk();
        $this->assertFalse($asleep->json('state.awake'));
    }

    // ---- pomôcky -----------------------------------------------------------

    /**
     * Malý graf, v ktorom je každý prípad, ktorý si ľahký tvar počíta sám:
     * scope live (použitý vs nepoužitý skill), hidden-split oboma smermi, rola
     * zo stĺpca aj z meta, tagy mimo abecedy, null časy, zmazaný uzol.
     *
     * @return array<string, int> meno → id uzla
     */
    private function seedGraph(): array
    {
        // poradie vzniku tagov = poradie tags.id, schválne nie abecedné
        foreach (['zeta', 'alfa', 'mid'] as $name) {
            Tag::forName($name);
        }

        $core = $this->node(['type' => 'core', 'label' => 'Hades']);
        $project = $this->node(['type' => 'project', 'label' => 'Projekt', 'department_id' => null, 'last_activated_at' => null, 'certainty' => null]);
        $memory = $this->node(['label' => 'Spomienka', 'source' => 'session', 'origin' => 'session', 'last_activated_at' => now()->subDays(3)]);
        $memory->tags()->attach([Tag::forName('mid')->id, Tag::forName('zeta')->id, Tag::forName('alfa')->id]);

        $skillIn = $this->node(['type' => 'skill', 'label' => 'Skill k spomienkam']);
        $skillOut = $this->node(['type' => 'skill', 'label' => 'Skill k projektom']);
        $unusedSkill = $this->node(['type' => 'skill', 'label' => 'Nepoužitý skill']);
        Activation::record($skillIn, 'activate', 'test');
        Activation::record($skillOut, 'skill-used', 'test');
        Activation::record($unusedSkill, 'learn', 'test'); // 'learn' sa ako použitie neráta

        $roleColumn = $this->node(['label' => 'Rola zo stĺpca', 'layer_role' => 'output', 'needs_review' => true, 'certainty' => 'hypoteza']);
        $roleMeta = $this->node(['label' => 'Rola z meta', 'meta' => ['layer_role' => 'core', 'project' => 'x']]);

        $trashed = $this->node(['label' => 'Zmazaný']);

        $edges = [
            [$skillIn, $memory, 2.0, 'skill_mention', 'uses'],
            [$skillIn, $project, 1.0, 'manual', null],
            [$core, $skillOut, 3.0, 'manual', 'part_of'],
            [$memory, $skillOut, 1.5, 'co_activation', null],
            [$memory, $roleColumn, 0.42, 'similarity', null],
            [$roleMeta, $project, 1.0, 'wiki', null],
            [$unusedSkill, $memory, 1.0, 'manual', null],   // v scope live vypadne s uzlom
            [$trashed, $memory, 1.0, 'manual', null],       // vypadne vždy
        ];
        foreach ($edges as [$source, $target, $weight, $kind, $relation]) {
            Edge::create([
                'source_id' => $source->id, 'target_id' => $target->id,
                'weight' => $weight, 'kind' => $kind, 'relation' => $relation, 'auto' => $kind !== 'manual',
            ]);
        }

        $trashed->delete();

        return [
            'core' => $core->id, 'project' => $project->id, 'memory' => $memory->id,
            'skillIn' => $skillIn->id, 'skillOut' => $skillOut->id, 'unusedSkill' => $unusedSkill->id,
            'roleColumn' => $roleColumn->id, 'roleMeta' => $roleMeta->id, 'trashed' => $trashed->id,
        ];
    }

    private function node(array $attrs = []): Node
    {
        return Node::create(array_merge([
            'type' => 'memory',
            'area_id' => $this->areaId,
            'department_id' => $this->departmentId,
            'label' => 'Uzol '.uniqid(),
            'description' => 'popis, ktorý v zozname nesmie byť',
            'certainty' => 'overene',
            'strength' => 1.5,
            'needs_review' => false,
            'source_file' => 'memories/x.md',
            'pinned' => true,
            'verified_at' => now(),
            'last_activated_at' => now(),
        ], $attrs));
    }

    /** @param  list<string>  $keys */
    private function only(array $row, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = $row[$key];
        }

        return $out;
    }

    /**
     * Zrkadlo `unpackTable()` z public/js/mind/api.js — až na časy, ktoré tu
     * ostávajú v unix sekundách (JS z nich robí ISO reťazec s `Z`).
     *
     * @return list<array<string, mixed>>
     */
    private function unpack(array $table): array
    {
        $out = [];
        foreach ($table['rows'] as $row) {
            $object = [];
            foreach ($table['cols'] as $i => $col) {
                $value = $row[$i];
                if (isset($table['dict'][$col])) {
                    $value = $table['dict'][$col][$value];
                }
                $object[$col] = $value;
            }
            $out[] = $object + ($table['fill'] ?? []);
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $cols
     * @return list<array<string, mixed>>
     */
    private function withUnixTimes(array $rows, array $cols): array
    {
        foreach ($rows as $i => $row) {
            foreach ($cols as $col) {
                $rows[$i][$col] = $row[$col] === null ? null : strtotime($row[$col]);
            }
        }

        return $rows;
    }

    /** Počet SQL dopytov jedného behu (query log, nie DB::listen — viď PayloadPerformanceTest). */
    private function countQueries(callable $run): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $run();

        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
