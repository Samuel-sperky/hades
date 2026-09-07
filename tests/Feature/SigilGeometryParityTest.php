<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Ručne prepísané markupy znaku v blade musia niesť **tie isté čísla** ako kánon
 * `SIGIL_NET` v `public/js/shared/sigil.js`.
 *
 * Prečo to nestačí mať zapísané ako riziko: statický blade musí SVG niesť priamo
 * (výmena v JS by ukázala stránku najprv bez znaku), takže výkres je v troch blade
 * **ručne prepísaný bajt na bajt**. Keď sa kánon zmení, blade si ticho nechá staré
 * súradnice — appka bude kresliť dva rôzne znaky a nič nespadne. Presne tento
 * rozchod postihol kruhový znak do 28. 8. 2026 (`hades-sigil-mini.svg` nesúhlasil
 * s master výkresom) a `console/render.js`, ktorý po prekreslení na sieť kreslil
 * prstenec ďalej — s triedou, ku ktorej už neexistovalo CSS pravidlo, takže zrod
 * tam bol MŔTVY.
 *
 * `build-mark.py` túto stranu **už drží štrukturálne** — jeho `class Net` kánon
 * z `sigil.js` parsuje, nekopíruje, a pri nezhode tvaru padá nahlas. Zápisy
 * v `KONTRAKT-SPRINT-3.md` §7.1 a `CLAUDE.md` hovorili o „troch nezávislých
 * výpočtoch"; v skutočnosti je python **derivát** jedného zdroja a nevynútené
 * kópie sú práve tie blade markupy. Tento test zatvára ich.
 *
 * Regex, nie JS engine — ten istý dôvod, aký si napísal python parser: `SIGIL_NET`
 * je tabuľka literálov. Keby ju niekto prepísal na výpočet, parser padne, a to je
 * správna reakcia: potom by tu bola potrebná druhá implementácia toho výpočtu.
 */
class SigilGeometryParityTest extends TestCase
{
    /** Nosiče, ktoré znak kreslia ručne. `errors/*` je zámerne mimo (vlastný výkres). */
    private const BLADES = [
        'resources/views/mind.blade.php',
        'resources/views/console.blade.php',
        'resources/views/chat.blade.php',
    ];

    /** @return array{core:array,nodes:array,edges:array,edgeSw:float,mini:array} */
    private function canon(): array
    {
        $js = file_get_contents(base_path('public/js/shared/sigil.js'));

        $this->assertSame(
            1,
            preg_match('/const SIGIL_NET = \{(.*?)\n\};/s', $js, $m),
            'V `shared/sigil.js` nie je tabuľka `SIGIL_NET` — parser meria nesprávny súbor '
            . 'alebo sa kánon prepísal na výpočet.'
        );
        $src = $m[1];

        $nums = function (string $chunk): array {
            preg_match_all('/-?\d+(?:\.\d+)?/', $chunk, $mm);

            return array_map('floatval', $mm[0]);
        };

        preg_match('/core:\s*\{([^}]*)\}/', $src, $c);
        $core = $nums($c[1]);

        preg_match('/nodes:\s*\[(.*?)\]/s', $src, $n);
        preg_match_all('/\{([^}]*)\}/', $n[1], $nn);
        $nodes = array_map($nums, $nn[1]);

        preg_match('/edges:\s*\[(.*?)\n {4}\]/s', $src, $e);
        preg_match_all('/\[([^\]]*)\]/', $e[1], $ee);
        $edges = array_map($nums, $ee[1]);

        preg_match('/mini:\s*\{([^}]*)\}/', $src, $mi);
        $mini = $nums($mi[1]);

        preg_match('/edgeSw:\s*([\d.]+)/', $src, $es);

        // Tvar kánonu je súčasťou kontraktu s kresbou (mind.css, blok ZROD ZNAKU).
        $this->assertCount(3, $core, 'core musí byť x, y, r');
        $this->assertCount(3, $nodes, 'kánon musí mať presne tri satelity');
        $this->assertCount(4, $edges, 'kánon musí mať štyri hrany (tri od jadra + chorda)');
        $this->assertCount(3, $mini, 'mini musí byť r, sw, gold');

        return ['core' => $core, 'nodes' => $nodes, 'edges' => $edges,
            'edgeSw' => (float) $es[1], 'mini' => $mini];
    }

    /**
     * `<svg>` bloky s triedou `bc-mark`, bez blade komentárov — tie tie isté triedy
     * citujú v zdôvodneniach a parser by ich počítal ako nosiče.
     *
     * @return list<array{file:string,svg:string}>
     */
    private function marks(): array
    {
        $out = [];
        foreach (self::BLADES as $rel) {
            $src = file_get_contents(base_path($rel));
            $src = preg_replace('/\{\{--.*?--\}\}/s', '', $src);
            preg_match_all('/<svg\b[^>]*class="[^"]*\bbc-mark\b[^"]*"[^>]*>(.*?)<\/svg>/s', $src, $m);
            foreach ($m[0] as $svg) {
                $out[] = ['file' => basename($rel), 'svg' => $svg];
            }
        }

        return $out;
    }

    /**
     * Plná sieť vs. stupeň `core`. Rozlišovateľ sú **hrany**, nie prítomnosť skupiny
     * `.bc-nodes`: stupeň `core` obaľuje svoj jediný prstenec do tej istej skupiny
     * (zmerané v `mind.blade.php`), takže „má skupinu" o stupni nehovorí nič. Štyri
     * `.bc-edge` má len plná sieť — pod 32 px sa hrany zlievajú a stupeň ich nekreslí.
     */
    private function isFullNet(string $svg): bool
    {
        return str_contains($svg, 'class="bc-edge"');
    }

    /** @return list<array{cx:float,cy:float,r:float,sw:float|null}> */
    private function circles(string $svg, string $class): array
    {
        preg_match_all('/<circle\b[^>]*class="'.$class.'"[^>]*>/', $svg, $m);
        $out = [];
        foreach ($m[0] as $tag) {
            preg_match('/\bcx="([\d.]+)"/', $tag, $cx);
            preg_match('/\bcy="([\d.]+)"/', $tag, $cy);
            preg_match('/\br="([\d.]+)"/', $tag, $r);
            preg_match('/stroke-width="([\d.]+)"/', $tag, $sw);
            $out[] = ['cx' => (float) $cx[1], 'cy' => (float) $cy[1], 'r' => (float) $r[1],
                'sw' => isset($sw[1]) ? (float) $sw[1] : null];
        }

        return $out;
    }

    public function test_every_carrier_is_found_and_has_one_core(): void
    {
        $marks = $this->marks();

        // KALIBRÁCIA: prázdny nález by nechal každý cyklus nižšie prejsť naprázdno
        // a test by bol zelený bez toho, aby čokoľvek zmeral.
        $this->assertGreaterThanOrEqual(
            4,
            count($marks),
            'Parser našiel '.count($marks).' nosičov `bc-mark` — čakám aspoň štyri (rail `/`, '
            .'hlavička `/console`, hlavička `/chat`, prázdny stav `/chat`). Menej znamená, '
            .'že sa zmenil markup a parser meria nesprávne.'
        );

        foreach ($marks as $mk) {
            $this->assertCount(
                1,
                $this->circles($mk['svg'], 'bc-core'),
                $mk['file'].': nosič musí mať presne jedno `.bc-core` — dve animácie nad tým '
                .'istým `transform` by sa bili.'
            );
        }
    }

    public function test_full_net_markup_matches_the_canon(): void
    {
        $canon = $this->canon();
        $seen = 0;

        foreach ($this->marks() as $mk) {
            if (! $this->isFullNet($mk['svg'])) {
                continue;
            }
            $seen++;
            $where = $mk['file'].' (plná sieť)';

            $nodes = $this->circles($mk['svg'], 'bc-node');
            $this->assertCount(3, $nodes, "$where: tri satelity");
            foreach ($canon['nodes'] as $i => $want) {
                $this->assertSame(
                    [$want[0], $want[1], $want[2]],
                    [$nodes[$i]['cx'], $nodes[$i]['cy'], $nodes[$i]['r']],
                    "$where: satelit #".($i + 1).' sa rozišiel s `SIGIL_NET.nodes`'
                );
                $this->assertSame($want[3], $nodes[$i]['sw'], "$where: obrys satelitu #".($i + 1));
            }

            $core = $this->circles($mk['svg'], 'bc-core')[0];
            $this->assertSame($canon['core'][2], $core['r'], "$where: polomer jadra");

            preg_match_all('/<path\b[^>]*class="bc-edge"[^>]*>/', $mk['svg'], $em);
            $this->assertCount(4, $em[0], "$where: štyri hrany");
            foreach ($em[0] as $i => $tag) {
                $this->assertStringContainsString(
                    'pathLength="100"',
                    $tag,
                    "$where: hrana #".($i + 1).' bez `pathLength="100"` — hrany sú rôzne dlhé '
                    .'(6,10–8,13), takže jedna dash hodnota by jednu dokreslila a ostatné '
                    .'zastavila v polovici.'
                );
                preg_match('/\bd="M([\d.]+) ([\d.]+)L([\d.]+) ([\d.]+)"/', $tag, $d);
                $this->assertNotEmpty($d, "$where: hrana #".($i + 1).' nemá čitateľné `d`');
                $this->assertSame(
                    $canon['edges'][$i],
                    [(float) $d[1], (float) $d[2], (float) $d[3], (float) $d[4]],
                    "$where: hrana #".($i + 1).' sa rozišla s `SIGIL_NET.edges`'
                );
            }
        }

        $this->assertGreaterThanOrEqual(1, $seen, 'Ani jeden nosič plnej siete — parser meria nesprávne.');
    }

    public function test_core_step_markup_matches_the_mini_canon(): void
    {
        $canon = $this->canon();
        [$miniR, $miniSw, $miniGold] = $canon['mini'];
        $seen = 0;

        foreach ($this->marks() as $mk) {
            if ($this->isFullNet($mk['svg'])) {
                continue;
            }
            $seen++;
            $where = $mk['file'].' (stupeň core)';

            $nodes = $this->circles($mk['svg'], 'bc-node');
            $this->assertCount(1, $nodes, "$where: stupeň core je jeden prstenec");
            $this->assertSame($miniR, $nodes[0]['r'], "$where: polomer prstenca = `mini.r`");
            $this->assertSame($miniSw, $nodes[0]['sw'], "$where: obrys prstenca = `mini.sw`");

            $core = $this->circles($mk['svg'], 'bc-core')[0];
            $this->assertSame($miniGold, $core['r'], "$where: polomer jadra = `mini.gold`");
        }

        $this->assertGreaterThanOrEqual(3, $seen, 'Čakám aspoň tri nosiče stupňa core (tri hlavičky).');
    }

    /**
     * Favicon chybových stránok musí byť bajt na bajt ten istý data-URI ako
     * v `partials/brand-icons.blade.php`.
     *
     * `errors/layout.blade.php` si drží **vlastnú kópiu** a je to zámer: je to
     * samostatný dokument, ktorý appka vydáva, keď je zamknutá — `mind.css` sem
     * nedosiahne, má vlastný `:root`, a vtiahnuť partial by doňho pribalilo aj
     * `manifest`, `apple-touch-icon` a `theme-color`, ktoré 401 nepotrebuje.
     *
     * Tá kópia ale **nie je ničím krytá**: `PAGE_BLADES` v `build-mark.py` obsahuje
     * len `mind`, `console` a `chat`, takže `assert_partial_is_only_truth()` na
     * `errors/*` nedosiahne. Generátor prepíše partial, chybová stránka zostane
     * v starých farbách a nič nepadne — presne to, pred čím jeho vlastný docblock
     * varuje („práve tak driftol znak predtým, než mal generátora"). Tento test je
     * teda tá chýbajúca stráž; otvorená otázka „zjednotiť vs. ponechať" zo Sprintu 2
     * sa tým uzatvára na **ponechať a pripnúť**.
     */
    public function test_error_page_favicon_matches_the_canonical_partial(): void
    {
        $re = '/<link rel="icon" href="([^"]+)">/';

        $partial = file_get_contents(base_path('resources/views/partials/brand-icons.blade.php'));
        $errors = file_get_contents(base_path('resources/views/errors/layout.blade.php'));

        $this->assertSame(1, preg_match($re, $partial, $a),
            '`partials/brand-icons.blade.php` nemá `<link rel="icon">` — parser meria nesprávny súbor.');
        $this->assertSame(1, preg_match($re, $errors, $b),
            '`errors/layout.blade.php` nemá `<link rel="icon">` — chybové stránky by boli bez ikony.');

        // KALIBRÁCIA: dva prázdne reťazce sú si rovné, takže bez tohto by rozbitý
        // parser test nechal zelený bez toho, aby čokoľvek porovnal.
        $this->assertGreaterThan(100, strlen($a[1]), 'data-URI partialu je podozrivo krátky.');

        $this->assertSame(
            $a[1],
            $b[1],
            'Favicon chybových stránok sa rozišiel s kanonickým partialom. Riadok v partiali '
            .'prepisuje generátor (`patch_icon_partial` v `tools/brand/build-mark.py`), ale na '
            .'`errors/layout.blade.php` jeho stráž nedosiahne — po každom behu generátora '
            .'prepíš aj tú kópiu.'
        );
    }

    /**
     * `.bc-nodes` musí mať TROCH satelitov ako svoje JEDINÉ deti: dobehy 80/160 ms
     * visia na `:nth-child(2)` a `(3)`, a jadro do skupiny nepatrí — má vlastnú,
     * dlhšiu dráhu a `:nth-child` by mu ju rozhodil. Je to kontrakt s `mind.css`,
     * nie kozmetika, a jeho porušenie je tiché.
     */
    public function test_satellite_group_carries_exactly_three_children(): void
    {
        $seen = 0;
        foreach ($this->marks() as $mk) {
            if (! preg_match('/<g class="bc-nodes">(.*?)<\/g>/s', $mk['svg'], $g)) {
                continue;
            }
            $seen++;
            $want = $this->isFullNet($mk['svg']) ? 3 : 1;
            $children = preg_match_all('/<\w+/', $g[1]);
            $this->assertSame(
                $want,
                $children,
                $mk['file'].": `.bc-nodes` má $children detí, nie $want — pri plnej sieti visia "
                .'dobehy 80/160 ms na `:nth-child(2)`/`(3)`, takže štvrté dieťa ich rozhodí; '
                .'jadro do skupiny nepatrí nikdy (má vlastnú, dlhšiu dráhu).'
            );
            $this->assertSame(
                $want,
                preg_match_all('/class="bc-node"/', $g[1]),
                $mk['file'].': v `.bc-nodes` smú byť len `.bc-node` — jadro ani nič iné.'
            );
        }
        $this->assertGreaterThanOrEqual(1, $seen, 'Ani jedna skupina `.bc-nodes` — parser meria nesprávne.');
    }
}
