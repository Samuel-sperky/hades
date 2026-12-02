<?php

namespace App\Services;

use App\Models\Activation;
use App\Models\Area;
use App\Models\Department;
use App\Models\Edge;
use App\Models\Node;
use DateTimeImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Zdroj pravdy pre graf vedomia — zdieľaný medzi interným /api/mind
 * (MindController) a externým /api/v1/graph (Api\GraphController), aby sa
 * logika (scope, hrany, hidden-split, stav) NEDUPLIKOVALA.
 *
 * Od 1. 12. 2026 má graf DVA tvary nad tým istým výberom uzlov a hrán:
 *   - `payload()`     — plný `toApi()` tvar. Je to kontrakt externého
 *                       /api/v1/graph a NEMENÍ SA (bit-za-bit).
 *   - `leanPayload()` — len polia, ktoré klient v `public/js/mind` naozaj číta;
 *                       obsluhuje interné /api/mind (plátno Grafu).
 * Dôvod: /api/mind vracal 2 166 kB za ~500 ms a 1 434 kB z toho boli hrany,
 * v ktorých 397 kB zabral `created_at` a 118 kB `auto` — polia, ktoré na plátne
 * nečíta nič. Čísla po zmene sú pri `leanPayload()`.
 */
class GraphService
{
    /** Verzia zbaleného (stĺpcového) tvaru — klient si ju pýta ako `?f=2`. */
    public const PACKED_FORMAT = 2;

    /**
     * Polia uzla, ktoré klient číta (grep cez `public/js/mind` 1. 12. 2026).
     * Oproti `Node::toApi()` chýbajú `verified_at`, `source_file`, `pinned` a
     * `heat` — nečíta ich žiadny modul (verified_at sa v controls.js len ZAPISUJE
     * po overení). `description` je v zozname vždy null (detail ho dotiahne cez
     * /api/nodes/{id}), preto nie je stĺpec, ale konštanta — viď NODE_FILL.
     * Poradie je poradie stĺpcov zbaleného tvaru; test ho drží.
     */
    public const NODE_FIELDS = [
        'id', 'type', 'layer_role', 'source', 'origin', 'area_id', 'department_id', 'label',
        'certainty', 'needs_review', 'tags', 'strength', 'last_activated_at', 'created_at',
    ];

    /** Polia, ktoré klient číta, ale v zozname majú pre každý uzol tú istú hodnotu. */
    public const NODE_FILL = ['description' => null];

    /**
     * Polia hrany, ktoré klient číta. `created_at` a `auto` nečíta nič:
     * kategóriu hrany určuje `relation` a `kind` (edges.js), hrúbku `weight`.
     */
    public const EDGE_FIELDS = ['id', 'source_id', 'target_id', 'weight', 'kind', 'relation'];

    /**
     * Zmena tohto čísla zneplatní všetky ETagy naraz. Zdvihni ho vždy, keď sa
     * zmení TVAR `leanPayload()` bez zmeny dát — odtlačok sa počíta z dát, nie
     * z tela odpovede, takže zmenu kódu sám nezbadá.
     */
    private const FINGERPRINT_REV = 1;

    /**
     * Ako dlho po poslednom zápise sa odtlačku neverí (viď `fingerprint()`).
     * Jedna sekunda je presnosť `updated_at`; druhá je rezerva na zápis, ktorý
     * si čas zobral na konci jednej sekundy a do DB dorazil až v ďalšej.
     */
    private const SETTLE_SECONDS = 2;

    /**
     * Postaví celý graf payload. ?scope určuje rozsah:
     *   - 'live' (default) — len „živé" uzly: jadro + projekty + spomienky PLUS
     *     skilly s reálnou aktiváciou ('activate'/'skill-used');
     *   - 'all' — všetky uzly.
     * Hrany sa vždy vracajú len medzi vrátenými uzlami. Listing bez popisu.
     *
     * @return array<string, mixed>
     */
    public function payload(string $scope = 'live'): array
    {
        $scope = $scope === 'all' ? 'all' : 'live';

        // `with('tags')` je tu POVINNÉ, nie kozmetika: Node::toApi() si tagy pri
        // nenaloženej relácii dotiahne sám, čiže mapovanie 2200 uzlov znamenalo
        // 2200 SELECTov (merané: 1093 dopytov / 499 ms len na tagy). Poradie tagov
        // to nemení — o to sa stará explicitné radenie v toApi().
        $query = Node::query()->with('tags');

        if ($scope === 'live') {
            $usedSkillIds = Activation::query()
                ->whereIn('kind', ['activate', 'skill-used'])
                ->distinct()
                ->pluck('node_id')
                ->all();

            $query->where(function ($q) use ($usedSkillIds) {
                $q->where('type', '!=', 'skill')
                    ->orWhereIn('id', $usedSkillIds);
            });
        }

        $nodes = $query->get();

        // Filtrovanie hrán patrí do SQL, nie do PHP: Edge::all() zhydratovalo
        // všetkých 8271 modelov a 5303 z nich vzápätí zahodilo (scope 'live'
        // vracia 2968). Merané na živých dátach: 77 ms → 45 ms, výstup bajtovo
        // rovnaký. `orderBy('id')` je tam preto, aby poradie hrán nezáviselo od
        // toho, ktorý index si optimalizátor vyberie pre whereIn — doteraz ho
        // dával PK sken a payload je bit-za-bit kontrakt.
        $nodeIds = $nodes->modelKeys();

        $edges = Edge::query()
            ->whereIn('source_id', $nodeIds)
            ->whereIn('target_id', $nodeIds)
            ->orderBy('id')
            ->get();

        $hiddenSplit = $this->deriveHiddenSplit($nodes, $edges);

        return [
            'name' => config('hades.name'),
            'scope' => $scope,
            'state' => $this->state(),
            'ws' => [
                'key' => config('broadcasting.connections.reverb.key'),
                'host' => config('hades.public_ws_host'),
                'port' => config('hades.public_ws_port'),
            ],
            'areas' => Area::orderBy('angle')->get(),
            'departments' => Department::all(),
            'nodes' => $nodes->map(function (Node $node) use ($hiddenSplit) {
                $api = $node->toApi();
                if (isset($hiddenSplit[$node->id])) {
                    $api['layer_role'] = $hiddenSplit[$node->id];
                }
                $api['description'] = null;

                return $api;
            }),
            'edges' => $edges->map->toApi(),
        ];
    }

    /**
     * Ľahký graf pre plátno (/api/mind): ten istý výber uzlov a hrán ako
     * `payload()`, ale len polia, ktoré klient číta, a bez Eloquent modelov.
     *
     * Prečo bez modelov: `payload()` hydratuje každú hranu do modelu a každý čas
     * prevádza cez Carbon; pri 9 920 hranách a 1 627 uzloch (scope live, 1. 12.)
     * to bolo ~500 ms a pri scope all pretieklo 128 MB už pri štvrtom behu
     * v jednom procese. Uzly navyše ťahali `meta` (spolu 1,58 MB) a `description`
     * len preto, aby sa z nich nič neposlalo. Tu idú z DB len čítané stĺpce.
     *
     * Dva tvary nad tými istými hodnotami:
     *   - $packed = false — pole objektov (`toApi()` mínus nečítané polia). Tento
     *     tvar dostane klient, ktorý si o nič nepožiadal, teda aj karta
     *     prehliadača otvorená pred nasadením: nič, čo číta, mu nechýba.
     *   - $packed = true  — stĺpcový tvar `{cols, dict, time, fill, rows}`: názvy
     *     polí raz, opakované reťazce (type, kind, source…) ako index do
     *     slovníka, časy ako unix sekundy. Rozbaľuje ho `unpackTable()`
     *     v public/js/mind/api.js. Posiela sa LEN na `?f=2`, lebo starý klient
     *     by ho nevedel čítať.
     *
     * Merané 1. 12. 2026 cez tools/dev/probe.php (teplý kernel, živé dáta:
     * live 1 628 uzlov / 9 924 hrán, all 3 212 / 15 291):
     *
     *   tvar                      live                 all
     *   payload() (pred zmenou)   2 167 kB · ~520 ms   3 594 kB · ~890 ms
     *   leanPayload() objekty     1 520 kB ·  ~50 ms   2 568 kB ·  ~70 ms
     *   leanPayload() zbalený       459 kB ·  ~48 ms     771 kB ·  ~65 ms
     *
     * 8 dopytov bez ohľadu na veľkosť grafu. Hodnoty čítaných polí sú zhodné
     * s `payload()` na všetkých uzloch aj hranách oboch scope (0 rozdielov) —
     * drží to GraphPayloadTest.
     *
     * @return array<string, mixed>
     */
    public function leanPayload(string $scope = 'live', bool $packed = false): array
    {
        $scope = $scope === 'all' ? 'all' : 'live';

        // toBase() necháva globálny scope SoftDeletes, len nevyrába modely.
        $query = Node::query()->toBase()->select([
            'id', 'type', 'layer_role', 'source', 'origin', 'area_id', 'department_id', 'label',
            'certainty', 'needs_review', 'strength', 'last_activated_at', 'created_at',
            // layerRole() pozná aj override v meta; celé `meta` kvôli tomu ťahať netreba
            'meta->layer_role as meta_layer_role',
        ]);

        if ($scope === 'live') {
            $query->where(function ($q) {
                $q->where('type', '!=', 'skill')
                    ->orWhereIn('id', Activation::query()->toBase()
                        ->select('node_id')
                        ->whereIn('kind', ['activate', 'skill-used']));
            });
        }

        // Poradie podľa id je to, čo `payload()` dostáva od PK skenu; tu je
        // vypísané, lebo poddopyt na aktivácie by plán vedel zmeniť a poradie
        // uzlov je na plátne poradie kreslenia.
        $rows = $query->orderBy('id')->get();

        $ids = [];
        $typeOf = [];
        $roleOf = [];
        $hidden = [];
        $roleOfType = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $ids[] = $id;
            $typeOf[$id] = $row->type;

            // rovnaké poradie prednosti ako Node::layerRole(): stĺpec → meta → typ
            $explicit = is_string($row->layer_role) && $row->layer_role !== ''
                ? $row->layer_role
                : (is_string($row->meta_layer_role) && $row->meta_layer_role !== '' ? $row->meta_layer_role : null);
            $role = $explicit
                ?? ($roleOfType[$row->type] ??= (new Node(['type' => $row->type]))->layerRole());

            $roleOf[$id] = $role;
            if ($role === 'hidden') {
                $hidden[] = $id;
            }
        }

        // whereIntegerInRaw: zoznam id ide do SQL ako čísla, nie ako 2× 1 627
        // väzieb — presne to robí aj eager-load Eloquentu.
        $edges = Edge::query()->toBase()
            ->select(self::EDGE_FIELDS)
            ->whereIntegerInRaw('source_id', $ids)
            ->whereIntegerInRaw('target_id', $ids)
            ->orderBy('id')
            ->get();

        foreach ($this->splitHidden($typeOf, $hidden, $edges) as $id => $role) {
            $roleOf[$id] = $role;
        }

        // Tagy jedným dopytom; radenie podľa tags.id je to isté, čo drží toApi().
        $tagsOf = [];
        $tagRows = DB::table('node_tag')
            ->join('tags', 'tags.id', '=', 'node_tag.tag_id')
            ->whereIntegerInRaw('node_tag.node_id', $ids)
            ->orderBy('tags.id')
            ->get(['node_tag.node_id', 'tags.name']);
        foreach ($tagRows as $tag) {
            $tagsOf[(int) $tag->node_id][] = $tag->name;
        }

        $nodeRows = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $nodeRows[] = [
                $id,
                $row->type,
                $roleOf[$id],
                $row->source,
                $row->origin,
                $row->area_id === null ? null : (int) $row->area_id,
                $row->department_id === null ? null : (int) $row->department_id,
                $row->label,
                $row->certainty,
                (bool) $row->needs_review,
                $tagsOf[$id] ?? [],
                (float) $row->strength,
                $this->unixTime($row->last_activated_at),
                $this->unixTime($row->created_at),
            ];
        }

        $edgeRows = [];
        foreach ($edges as $edge) {
            $edgeRows[] = [
                (int) $edge->id,
                (int) $edge->source_id,
                (int) $edge->target_id,
                (float) $edge->weight,
                $edge->kind,
                $edge->relation,
            ];
        }

        $nodeTimes = ['last_activated_at', 'created_at'];

        return [
            'name' => config('hades.name'),
            'scope' => $scope,
            'format' => $packed ? self::PACKED_FORMAT : 1,
            'state' => $this->state(),
            'ws' => [
                'key' => config('broadcasting.connections.reverb.key'),
                'host' => config('hades.public_ws_host'),
                'port' => config('hades.public_ws_port'),
            ],
            // created_at / updated_at oblastí a oddelení klient nečíta (176 oddelení
            // = 30,5 kB, z toho ~17 kB boli tieto dva časy).
            'areas' => Area::orderBy('angle')->get(['id', 'name', 'slug', 'color', 'angle']),
            'departments' => Department::all(['id', 'area_id', 'name', 'slug']),
            'nodes' => $packed
                ? $this->pack(self::NODE_FIELDS, $nodeRows, ['type', 'layer_role', 'source', 'origin', 'certainty', 'needs_review'], $nodeTimes, self::NODE_FILL)
                : $this->unpacked(self::NODE_FIELDS, $nodeRows, $nodeTimes, self::NODE_FILL),
            'edges' => $packed
                ? $this->pack(self::EDGE_FIELDS, $edgeRows, ['kind', 'relation'])
                : $this->unpacked(self::EDGE_FIELDS, $edgeRows),
        ];
    }

    /**
     * Lacný odtlačok stavu grafu pre ETag — z počtov a posledných zmien, NIE
     * z hashu tela (to by znamenalo graf najprv celý postaviť, čiže 304 by
     * neušetrila nič). Jeden dopyt so skalárnymi poddopytmi + stav vedomia.
     *
     * Merané 1. 12. 2026: odtlačok ~5 ms; celá odpoveď 304 ~13 ms, 0 B a
     * 2 dopyty — oproti ~50 ms a 459 kB pri 200 (pred zmenou ~520 ms a 2 167 kB).
     *
     * Čo doň vstupuje a prečo:
     *   - uzly, hrany, oblasti, oddelenia, tagy: počet + max(id) + max(updated_at)
     *     (soft-delete uzla posúva updated_at, zmazaná hrana mení počet);
     *   - node_tag: pivot nemá časy, preto počet + Σ(node_id·tag_id) — zachytí
     *     aj výmenu jedného tagu za iný pri rovnakom počte;
     *   - aktivácie: rozhodujú o tom, ktoré skilly patria do scope 'live';
     *   - stav bdenia: `awake` sa mení ČASOM, bez zápisu do DB;
     *   - scope, tvar, meno a adresa websocketu — sú v tele odpovede.
     * Odtlačok berie celé tabuľky, nie len výber scope: je teda prísnejší, než
     * treba (zbytočná 200 pri zmene mimo výberu), nikdy miernejší.
     *
     * `updated_at` má presnosť na sekundu, takže dve zmeny toho istého riadku
     * v jednej sekunde majú rovnaký odtlačok — a klient, ktorý by načítal graf
     * medzi nimi, by na druhú zmenu dostával 304 donekonečna. Preto platí to, čo
     * HTTP hovorí o Last-Modified: kým je posledná zmena mladšia než
     * SETTLE_SECONDS, odtlačok dostane soľ a nikdy sa nezopakuje (odpoveď je
     * vždy 200 a jej ETag sa už s ničím nezhodne). Stojí to pár zbytočných 200
     * tesne po zápise; 304 má slúžiť pokojnému grafu, nie grafu uprostred zmeny.
     *
     * Slepá škvrna, ktorá ostáva: zápis, ktorý obíde Eloquent a nepohne
     * `updated_at` (`DB::table('edges')->update(…)`). Taký dnes v app/ nie je —
     * váhy a silu mení `$model->increment()`, ktorý čas posúva. Kto taký zápis
     * pridá, musí posunúť `updated_at`, inak prehliadač dostane 304 na starý graf.
     */
    public function fingerprint(string $scope = 'live', bool $packed = false): string
    {
        $row = (array) DB::selectOne(
            'select'
            .' (select count(*) from nodes) as n_count, (select max(id) from nodes) as n_max, (select max(updated_at) from nodes) as n_upd,'
            .' (select count(*) from edges) as e_count, (select max(id) from edges) as e_max, (select max(updated_at) from edges) as e_upd,'
            .' (select count(*) from areas) as a_count, (select max(id) from areas) as a_max, (select max(updated_at) from areas) as a_upd,'
            .' (select count(*) from departments) as d_count, (select max(id) from departments) as d_max, (select max(updated_at) from departments) as d_upd,'
            .' (select count(*) from tags) as t_count, (select max(updated_at) from tags) as t_upd,'
            .' (select count(*) from node_tag) as nt_count, (select sum(node_id * tag_id) from node_tag) as nt_sum,'
            .' (select count(*) from activations) as act_count, (select max(id) from activations) as act_max'
        );

        $lastWrite = max($row['n_upd'] ?? '', $row['e_upd'] ?? '', $row['a_upd'] ?? '', $row['d_upd'] ?? '', $row['t_upd'] ?? '');
        $settled = $lastWrite === ''
            || $this->unixTime((string) $lastWrite) < now()->getTimestamp() - self::SETTLE_SECONDS;

        return md5(json_encode([
            self::FINGERPRINT_REV,
            // hrtime rastie monotónne — dve volania v tom istom procese ani po sebe nedajú rovnakú soľ
            $settled ? null : [hrtime(true), random_int(0, PHP_INT_MAX)],
            $scope === 'all' ? 'all' : 'live',
            $packed ? self::PACKED_FORMAT : 1,
            array_map(fn ($v) => $v === null ? null : (string) $v, $row),
            $this->state(),
            config('hades.name'),
            config('broadcasting.connections.reverb.key'),
            config('hades.public_ws_host'),
            config('hades.public_ws_port'),
        ]));
    }

    /**
     * Stav vedomia (awake + posledná aktivita) — zdieľané aj v grafe.
     *
     * @return array{awake: bool, last_activity_at: ?string}
     */
    public function state(): array
    {
        $lastActivation = Activation::latest('created_at')->first();
        $awake = $lastActivation
            && $lastActivation->created_at->gt(now()->subMinutes(config('hades.awake_minutes')));

        return [
            'awake' => (bool) $awake,
            'last_activity_at' => $lastActivation?->created_at->toIso8601String(),
        ];
    }

    /**
     * Spresní vrstvovú rolu skill-uzlov z coarse 'hidden' na 'hidden_in' /
     * 'hidden_out' podľa VÁŽENÉHO náklonu ich väzieb (memory vs core/project).
     * Semantika zhodná s pôvodným MindController::deriveHiddenSplit.
     *
     * @param  Collection<int, Node>  $nodes
     * @param  Collection<int, Edge>  $edges
     * @return array<int, string> node_id → 'hidden_in' | 'hidden_out'
     */
    private function deriveHiddenSplit(Collection $nodes, Collection $edges): array
    {
        $typeOf = [];
        $hidden = [];
        foreach ($nodes as $node) {
            $typeOf[$node->id] = $node->type;
            if ($node->layerRole() === 'hidden') {
                $hidden[] = $node->id;
            }
        }

        return $this->splitHidden($typeOf, $hidden, $edges);
    }

    /**
     * Jadro hidden-splitu nad obyčajnými poľami, aby ho vedel použiť aj
     * `leanPayload()`, ktorý modely nevyrába. Hrana je čokoľvek s vlastnosťami
     * source_id, target_id, weight (model aj holý riadok z DB).
     *
     * @param  array<int, string>  $typeOf  node_id → type (všetky vrátené uzly)
     * @param  list<int>  $hidden  id uzlov s rolou 'hidden'
     * @param  iterable<int, object>  $edges
     * @return array<int, string> node_id → 'hidden_in' | 'hidden_out'
     */
    private function splitHidden(array $typeOf, array $hidden, iterable $edges): array
    {
        if ($hidden === []) {
            return [];
        }

        $inW = [];
        $outW = [];
        $inC = [];
        $outC = [];
        foreach ($hidden as $id) {
            $inW[$id] = 0.0;
            $outW[$id] = 0.0;
            $inC[$id] = 0;
            $outC[$id] = 0;
        }

        foreach ($edges as $edge) {
            $weight = (float) $edge->weight;
            foreach ([[$edge->source_id, $edge->target_id], [$edge->target_id, $edge->source_id]] as [$self, $other]) {
                if (! array_key_exists($self, $inW)) {
                    continue;
                }
                $otherType = $typeOf[$other] ?? null;
                if ($otherType === 'memory') {
                    $inW[$self] += $weight;
                    $inC[$self]++;
                } elseif ($otherType === 'core' || $otherType === 'project') {
                    $outW[$self] += $weight;
                    $outC[$self]++;
                }
            }
        }

        $roles = [];
        $unresolved = [];
        foreach ($inW as $id => $in) {
            $out = $outW[$id];
            if ($in > $out) {
                $roles[$id] = 'hidden_in';
            } elseif ($out > $in) {
                $roles[$id] = 'hidden_out';
            } elseif ($inC[$id] > $outC[$id]) {
                $roles[$id] = 'hidden_in';
            } elseif ($outC[$id] > $inC[$id]) {
                $roles[$id] = 'hidden_out';
            } else {
                $unresolved[] = $id;
            }
        }

        sort($unresolved);
        foreach ($unresolved as $i => $id) {
            $roles[$id] = ($i % 2 === 0) ? 'hidden_in' : 'hidden_out';
        }

        return $roles;
    }

    /**
     * Stĺpcový tvar tabuľky: názvy polí raz (`cols`), riadky ako polia hodnôt.
     * Stĺpce z $dictCols sa nahradia indexom do `dict[stĺpec]` (hodnoty v poradí
     * prvého výskytu; null a bool sú bežné hodnoty slovníka). Stĺpce z $timeCols
     * už nesú unix sekundy; `time` klientovi hovorí, že z nich má spraviť ISO
     * reťazec. `fill` sú polia s rovnakou hodnotou pre každý riadok.
     *
     * @param  list<string>  $cols
     * @param  list<list<mixed>>  $rows
     * @param  list<string>  $dictCols
     * @param  list<string>  $timeCols
     * @param  array<string, mixed>  $fill
     * @return array<string, mixed>
     */
    private function pack(array $cols, array $rows, array $dictCols = [], array $timeCols = [], array $fill = []): array
    {
        $dict = [];
        foreach ($dictCols as $col) {
            $i = array_search($col, $cols, true);
            $seen = [];
            $values = [];
            foreach ($rows as $r => $row) {
                $value = $row[$i];
                $key = $value === null ? "\0null" : (is_bool($value) ? "\0".(int) $value : (string) $value);
                if (! isset($seen[$key])) {
                    $seen[$key] = count($values);
                    $values[] = $value;
                }
                $rows[$r][$i] = $seen[$key];
            }
            $dict[$col] = $values;
        }

        $table = ['cols' => $cols];
        if ($dict !== []) {
            $table['dict'] = $dict;
        }
        if ($timeCols !== []) {
            $table['time'] = $timeCols;
        }
        if ($fill !== []) {
            $table['fill'] = $fill;
        }
        $table['rows'] = $rows;

        return $table;
    }

    /**
     * Tie isté riadky ako pole objektov (tvar pre klienta bez `?f=2`): časy ako
     * ISO 8601 presne v tvare `toIso8601String()`, konštantné polia pripojené.
     *
     * @param  list<string>  $cols
     * @param  list<list<mixed>>  $rows
     * @param  list<string>  $timeCols
     * @param  array<string, mixed>  $fill
     * @return list<array<string, mixed>>
     */
    private function unpacked(array $cols, array $rows, array $timeCols = [], array $fill = []): array
    {
        $timeAt = array_keys(array_intersect($cols, $timeCols));
        $out = [];
        foreach ($rows as $row) {
            foreach ($timeAt as $i) {
                $row[$i] = $row[$i] === null ? null : date('Y-m-d\TH:i:sP', $row[$i]);
            }
            $out[] = array_combine($cols, $row) + $fill;
        }

        return $out;
    }

    /**
     * Čas z DB ('Y-m-d H:i:s' v časovej zóne appky — tak ho číta aj Eloquent)
     * na unix sekundy. Natívne, bez Carbonu: hodnôt je 2× toľko čo uzlov.
     */
    private function unixTime(?string $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $at = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value) ?: new DateTimeImmutable($value);

        return $at->getTimestamp();
    }
}
