<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * `DICT` v `public/js/mind/urlstate.js` a kanonický slovník v
 * `docs/BRAND-HADES.md` §10 musia obsahovať **tie isté kľúče**.
 *
 * Tento test vznikol z nálezu, ktorý sa v tomto projekte zopakoval **trikrát**:
 * obrazovka postaví `writeUrl()` správne, slovník ten kľúč nemá a `writeUrl()`
 * neznámy kľúč **ticho zahodí** (`if (!e) continue`). UI teda funguje, adresa
 * stav nenesie a **nič nespadne** — nájde sa to len meraním `location.search`.
 * Prvý raz `kno`/`koo`/`smo` (31. 8. 2026, tri obrazovky naraz), druhý raz
 * `ruk`/`rud`, tretí raz jedenásť kľúčov v Sprinte 3.
 *
 * Manuál si po tretí raz predpísal disciplínu („nový kľúč dostane riadok v tom
 * istom commite"), ale sám bol päť dní stale: hlásil „41, úplný", kým `DICT`
 * mal 54. Disciplína teda zlyhala aj v zdroji pravdy. Preto je to odteraz test:
 * v tomto projekte platí „štrukturálne, nie disciplínou".
 *
 * Test **nečíta zoznam kľúčov zo zadania ani z tretieho miesta** — to by bola
 * štvrtá kópia tej istej pravdy. Číta obe strany, ktoré už existujú, a porovnáva
 * ich. Preto nemá čo zostarnúť.
 *
 * Kalibrácia je súčasť testu, nie poznámka: parser, ktorý nič nenájde, by vrátil
 * dve prázdne množiny a tie sa **rovnajú**. Zelený test by potom nemeral nič —
 * pasca, na ktorú tento projekt už raz naletel (`ScreenParityTest` má štvrtú
 * vrstvu z toho istého dôvodu).
 */
class UrlDictionaryParityTest extends TestCase
{
    /** Minimum, pod ktorým je nález parsera podozrivý, nie výsledok. */
    private const SANE_MIN = 40;

    /** @return list<string> */
    private function dictKeys(): array
    {
        $src = file_get_contents(base_path('public/js/mind/urlstate.js'));
        $start = strpos($src, 'const DICT = [');
        $this->assertNotFalse($start, 'V `urlstate.js` nie je `const DICT = [` — parser meria nesprávny súbor.');

        $end = strpos($src, "\n];", $start);
        $this->assertNotFalse($end, 'Blok `DICT` nie je uzavretý `];` — parser by čítal zvyšok súboru.');

        preg_match_all("/\bk:\s*'([^']+)'/", substr($src, $start, $end - $start), $m);

        return $m[1];
    }

    /** @return list<string> */
    private function manualKeys(): array
    {
        $doc = file_get_contents(base_path('docs/BRAND-HADES.md'));
        $start = strpos($doc, '### Kanonický slovník kľúčov');
        $this->assertNotFalse($start, 'V manuáli nie je sekcia „Kanonický slovník kľúčov".');

        $end = strpos($doc, '### Rezervované názvy', $start);
        $this->assertNotFalse($end, 'Sekcia slovníka nie je ohraničená — bez konca by test čítal aj cudzie tabuľky.');

        // Kľúč je prvá cela riadka tabuľky: `| `dng` | …`.
        preg_match_all('/^\|\s*`([a-z0-9]+)`/m', substr($doc, $start, $end - $start), $m);

        return $m[1];
    }

    public function test_dict_and_manual_carry_the_same_keys(): void
    {
        $dict = $this->dictKeys();
        $manual = $this->manualKeys();

        // KALIBRÁCIA: dve prázdne množiny sú si rovné, takže bez tohto by
        // rozbitý parser dal zelený test, ktorý nemeria nič.
        $this->assertGreaterThanOrEqual(
            self::SANE_MIN,
            count($dict),
            'Parser `DICT` našiel ' . count($dict) . ' kľúčov — to je nález parsera, nie stav kódu.'
        );
        $this->assertGreaterThanOrEqual(
            self::SANE_MIN,
            count($manual),
            'Parser manuálu našiel ' . count($manual) . ' kľúčov — pravdepodobne sa zmenil formát tabuľky.'
        );

        sort($dict);
        sort($manual);

        $this->assertSame(
            $dict,
            $manual,
            "Slovník kľúčov URL sa rozišiel.\n"
            . 'V `DICT`, chýba v manuáli: ' . (implode(' ', array_diff($dict, $manual)) ?: '—') . "\n"
            . 'V manuáli, chýba v `DICT`: ' . (implode(' ', array_diff($manual, $dict)) ?: '—') . "\n"
            . 'Nový pohľadový stav potrebuje riadok v `public/js/mind/urlstate.js` `DICT` '
            . 'AJ v `docs/BRAND-HADES.md` §10 — inak `writeUrl()` kľúč ticho zahodí.'
        );
    }

    public function test_keys_are_distinct_and_avoid_reserved_names(): void
    {
        $dict = $this->dictKeys();

        $this->assertSame(
            count($dict),
            count(array_unique($dict)),
            'Dva rovnaké kľúče v `DICT`: ' . implode(' ', array_diff_assoc($dict, array_unique($dict)))
        );

        // Manuál §10 to deklaruje ako invariant; `token` je hlavička UI okruhu
        // a `screen` bol starý kľúč, ktorý desktop shell posielal do adresy.
        foreach (['token', 'k', 'screen'] as $reserved) {
            $this->assertNotContains(
                $reserved,
                $dict,
                "Kľúč `$reserved` je rezervovaný (manuál §10) a v `DICT` byť nesmie."
            );
        }
    }

    /**
     * Dokazuje, že porovnanie vyššie naozaj padne, keď sa strany rozídu.
     * Bez tejto vrstvy nevieme, či je test zelený preto, že stav je dobrý,
     * alebo preto, že nemeria.
     */
    public function test_comparison_detects_a_deliberate_divergence(): void
    {
        $dict = $this->dictKeys();
        $manual = $this->manualKeys();

        $brokenManual = array_values(array_diff($manual, [$dict[0]]));

        sort($dict);
        sort($brokenManual);

        $this->assertNotSame(
            $dict,
            $brokenManual,
            'Odobranie jedného kľúča z manuálu zostalo nezpozorované — porovnanie nemeria.'
        );
    }
}
