<?php

namespace Tests\Feature;

use App\Services\TranscriptIngestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

/**
 * A7 — názvy session uzlov.
 *
 * Audit 6.8.2026 označil „surový prompt ako uzol" za najčastejší vzorec odpadu.
 * Overenie 12.8.2026 ukázalo, že tie uzly nevznikajú z mind_learn, ale z ingestu
 * transcriptov: každý taký uzol mal source='session'. smartTitle() brala prvú
 * vetu prvého promptu doslova a orezala ju na 60 znakov, takže z požiadavky
 * „Potrebujem postaviť chat ako je Claude / Chatgpt a zároveň…" vznikol názov
 * uzla useknutý uprostred myšlienky.
 *
 * Fallback `<projekt> — práca <dátum>` bol vždy použiteľný; problém bol, že sa
 * naň nikdy nedostalo.
 */
class TranscriptTitleTest extends TestCase
{
    use RefreshDatabase;

    private function title(array $prompts, string $project = 'AI-mind'): string
    {
        $method = new ReflectionMethod(TranscriptIngestService::class, 'smartTitle');
        $method->setAccessible(true);

        return $method->invoke(app(TranscriptIngestService::class), [
            'prompts' => $prompts,
            'project' => $project,
            'started_at' => '2026-08-12 10:00:00',
        ]);
    }

    private function fallback(string $project = 'AI-mind'): string
    {
        return $project.' — práca 12.8.2026';
    }

    public function test_a_truncated_fragment_is_not_used_as_a_title(): void
    {
        // reálny uzol 2603
        $title = $this->title(['Potrebujem postaviť chat ako je Claude / Chatgpt a zároveň nemať duplicity v databaze na hades a aura ai']);

        $this->assertSame($this->fallback(), $title);
        $this->assertStringNotContainsString('Potrebujem', $title);
    }

    public function test_a_short_request_is_not_used_as_a_title(): void
    {
        // reálny uzol 2609 — 51 znakov, teda sa ani neorezáva
        $this->assertSame(
            $this->fallback(),
            $this->title(['potrebujem vylepšíť dizajn hades pošli mi screenshot'])
        );
    }

    public function test_a_request_in_the_middle_of_a_sentence_is_caught_too(): void
    {
        $this->assertSame(
            $this->fallback(),
            $this->title(['vypol sa počítač potrebujem obnoviť tunnel'])
        );
    }

    public function test_a_real_topic_is_still_used(): void
    {
        $this->assertSame(
            'Migrácia databázy na MariaDB 11.4',
            $this->title(['Migrácia databázy na MariaDB 11.4'])
        );
    }

    public function test_the_first_usable_prompt_wins(): void
    {
        $title = $this->title([
            'potrebujem to opraviť',                 // požiadavka → preskoč
            'ok',                                    // krátke → preskoč
            'Refaktor ingestu transcriptov',         // téma → ber
        ]);

        $this->assertSame('Refaktor ingestu transcriptov', $title);
    }

    public function test_fallback_is_scoped_by_project_so_two_projects_do_not_collide(): void
    {
        $a = $this->title(['potrebujem pomoc'], 'AI-mind');
        $b = $this->title(['potrebujem pomoc'], 'aura-ai');

        $this->assertNotSame($a, $b);
    }

    /**
     * Reálne labely session uzlov z hygieny 1. 12. 2026 (trieda raw-prompt).
     * Každý z nich bol prvý prompt session a každý má skončiť na fallbacku.
     *
     * @return array<string, array{0: string}>
     */
    public static function rawPromptLabels(): array
    {
        return [
            '2856' => ['Pouťi mcp hades skontroluj kde sme skončili a spusit mi to'],
            '2913' => ['Background (from the session that started this one): Projekt sperky-analytics'],
            '2961' => ['len mi to vyber z db do xlxs'],
            '3039' => ['vytiahni mi z db Nov Dec 2025 2024'],
            '3098' => ['Task (from the session that started this one): Background (from the session'],
            '3208' => ['potrbeujem z sperky core vytiahnut pravidla kuponov'],
            '3231' => ['neee nemožeš MR len mi opiš problem'],
            '3329' => ['porebujem cez mcp gitlab pripraviť podklady k porade s IT'],
            '3474' => ['v spravach co mam otvorený chat len listuj acitaj'],
            '3479' => ['a ukáž mi beh ktorý by sedel nakrivku'],
            'windsor' => ['windsor je spusteny'],
            '2961b' => ['Hotovo, pokračuj'],
            '3208b' => ['Spustené, pokračuj'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('rawPromptLabels')]
    public function test_real_raw_prompt_labels_fall_back(string $prompt): void
    {
        $this->assertSame($this->fallback(), $this->title([$prompt]));
    }

    public function test_a_continuation_header_is_skipped_for_the_next_prompt_topic(): void
    {
        $this->assertSame(
            'Refaktor ingestu transcriptov',
            $this->title([
                'Background (from the session that started this one): Hades je trvalá pamäť',
                'Refaktor ingestu transcriptov',
            ])
        );
    }

    public function test_a_title_that_only_looks_like_an_imperative_is_kept(): void
    {
        // „Oprava" je podstatné meno (názov), „oprav" je rozkaz
        $this->assertSame('Oprava importu zliav', $this->title(['Oprava importu zliav']));
        $this->assertSame('Matica zliav × obrátka', $this->title(['Matica zliav × obrátka']));
    }

    public function test_a_question_or_truncated_sentence_is_not_a_title(): void
    {
        $this->assertSame($this->fallback(), $this->title(['Ako nasadiť Hades na server?']));
        $this->assertSame($this->fallback(), $this->title(['Projekt aktuálna vetva:']));
    }
}
