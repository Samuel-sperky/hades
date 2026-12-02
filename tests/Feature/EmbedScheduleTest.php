<?php

namespace Tests\Feature;

use App\Exceptions\EmbeddingUnavailableException;
use App\Models\Area;
use App\Models\Node;
use App\Models\Tag;
use App\Services\EmbeddingService;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Vektorizácia ako PLÁNOVANÁ práca, nie ručný príkaz.
 *
 * `mind:embed` existoval od 19. 8. 2026, ale v pláne nebol — do 1. 12. nevznikol
 * ani jeden vektor a 655 z 3 211 uzlov semantický recall nevidel. Tieto testy
 * strážia presne to, čo vtedy chýbalo a čo plán od príkazu žiada navyše:
 *
 *  1. príkaz JE v pláne (priebežne s limitom + nočný prechod bez limitu),
 *  2. uzol bez vektora ho dostane v najbližšom behu, zmenený text sa prepočíta,
 *  3. vypnutá Ollama beh nezhodí, nestojí pokus za každý uzol a nezaplaví log,
 *  4. uzol, ktorý model odmieta, nezablokuje ostatné pod `--limit`,
 *  5. pokrytie je vidieť v dashboarde, aby sa to nemohlo ticho zopakovať.
 *
 * Model je fake (ako v EmbeddingServiceTest) — test nesmie merať inferenciu.
 */
class EmbedScheduleTest extends TestCase
{
    use RefreshDatabase;

    private const VECTOR = [1.0, 0.0, 0.0, 0.0];

    private Area $area;

    /** Vstupy, ktoré fake modelu dostal — poradie volaní je súčasť toho, čo testujeme. */
    private array $inputs = [];

    /** `needle => HTTP stav`: vstup s týmto textom dostane chybu. */
    private array $failing = [];

    /** Model nedostupný ako celok (odmietnuté spojenie). */
    private bool $down = false;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'hades.embeddings.enabled' => true,
            'hades.embeddings.model' => 'fake-embed',
            'hades.embeddings.batch' => 2,
            'hades.console.ollama.host' => 'http://ollama.test:11434',
        ]);

        $this->area = Area::create([
            'name' => 'Vývoj & kód', 'slug' => 'vyvoj-kod', 'color' => '#03797e', 'angle' => 0,
        ]);

        Http::preventStrayRequests();

        // Jeden stub na celý test (druhý `Http::fake()` by ten prvý neprebil) —
        // správanie sa prepína vlastnosťami vyššie.
        Http::fake(function (Request $request) {
            $input = (string) ($request->data()['input'] ?? '');
            $this->inputs[] = strtok($input, "\n");

            if ($this->down) {
                return Http::failedConnection();
            }

            foreach ($this->failing as $needle => $status) {
                if (str_contains($input, (string) $needle)) {
                    return Http::response(['error' => 'chyba pre tento vstup'], $status);
                }
            }

            return Http::response(['embeddings' => [self::VECTOR]]);
        });
    }

    private function node(string $label, string $description = ''): Node
    {
        return Node::create([
            'type' => 'memory',
            'label' => $label,
            'description' => $description,
            'area_id' => $this->area->id,
            'strength' => 1,
        ]);
    }

    private function hasVector(Node $node): bool
    {
        return DB::table('node_embeddings')->where('node_id', $node->id)->exists();
    }

    /** @return array<int, Event> */
    private function embedEvents(): array
    {
        // plán sa číta z routes/console.php až pri štarte konzoly
        $this->app->make(Kernel::class)->all();

        return array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            fn (Event $event) => str_contains((string) $event->command, 'mind:embed'),
        ));
    }

    // ---- 1. plán ----------------------------------------------------------

    public function test_schedule_runs_embed_every_ten_minutes_with_a_limit_and_nightly_without(): void
    {
        $events = $this->embedEvents();

        $this->assertCount(2, $events, 'mind:embed musí byť v pláne dvakrát: priebežne a nočný prechod.');

        $limited = array_values(array_filter($events, fn (Event $e) => str_contains($e->command, '--limit=')));
        $full = array_values(array_filter($events, fn (Event $e) => ! str_contains($e->command, '--limit=')));

        $this->assertCount(1, $limited);
        $this->assertCount(1, $full);

        // priebežný beh: každých 10 minút, s limitom, len zastarané
        $this->assertSame('5-59/10 * * * *', $limited[0]->expression);
        $this->assertStringContainsString('--stale', $limited[0]->command);
        $this->assertMatchesRegularExpression('/--limit=[1-9]\d*/', $limited[0]->command);

        // nočný prechod: raz denne, bez limitu, nikdy --all (to by bolo ~14 minút CPU každú noc)
        $this->assertSame('0 5 * * *', $full[0]->expression);
        $this->assertStringContainsString('--stale', $full[0]->command);
        $this->assertStringNotContainsString('--all', $full[0]->command);

        foreach ($events as $event) {
            $this->assertTrue($event->withoutOverlapping, 'mind:embed sa nesmie prekryť sám so sebou.');
            // spoločný mutex: nočný a priebežný beh nesmú bežať naraz
            $this->assertSame('mind-embed', $event->mutexName());
            // bez prepínača by schedule:run z každého neúspešného behu spravil
            // výnimku so stack trace v logu (viď test nižšie)
            $this->assertStringContainsString('--scheduled', $event->command);
        }
    }

    /** Príkaz presne tak, ako ho má plán — bez cesty k php a artisan. */
    private function scheduledLine(bool $limited): string
    {
        foreach ($this->embedEvents() as $event) {
            if (str_contains($event->command, '--limit=') === $limited) {
                return strstr($event->command, 'mind:embed');
            }
        }

        $this->fail('mind:embed nie je v pláne.');
    }

    public function test_scheduled_runs_exit_zero_when_ollama_is_down_so_the_scheduler_does_not_report_an_exception(): void
    {
        // `ScheduleRunCommand` z nenulového kódu hádže „Scheduled command […]
        // failed with exit code [1]“ a píše ju do logu so stack trace — pri
        // desaťminútovom pláne 144× denne. Oba plánované behy preto musia počas
        // výpadku skončiť kódom 0; výpadok hlási ich vlastný JEDEN riadok.
        $this->node('Docker');
        $this->node('Laravel');

        $this->down = true;
        Log::spy();

        $this->artisan($this->scheduledLine(limited: true))
            ->expectsOutputToContain('Model je nedostupný')
            ->assertSuccessful();
        $this->artisan($this->scheduledLine(limited: false))->assertSuccessful();
        $this->artisan($this->scheduledLine(limited: true))->assertSuccessful();

        // tri behy = tri pokusy o spojenie, jeden riadok v logu, žiadny vektor
        $this->assertCount(3, $this->inputs);
        Log::shouldHaveReceived('warning')->once();
        Log::shouldNotHaveReceived('error');
        $this->assertSame(0, DB::table('node_embeddings')->count());

        // výpadok je napriek kódu 0 vidieť v pokrytí
        $last = app(EmbeddingService::class)->coverage()['last_run'];
        $this->assertSame(2, $last['remaining']);
        $this->assertStringContainsString('nedostupný', (string) $last['aborted']);

        // ručný beh (bez --scheduled) hlási neúspech kódom ako doteraz
        $this->artisan('mind:embed', ['--stale' => true])->assertFailed();
    }

    public function test_scheduled_run_exits_zero_when_the_model_rejects_a_node(): void
    {
        $broken = $this->node('Zlomený uzol');
        $docker = $this->node('Docker');

        // trvalo odmietaný uzol sa skúša v každom behu, kým čaká — nenulový kód
        // by teda plán zapisoval ako výnimku každých 10 minút
        $this->failing = ['Zlomený' => 500];
        Log::spy();

        $this->artisan($this->scheduledLine(limited: true))->assertSuccessful();
        $this->artisan($this->scheduledLine(limited: true))->assertSuccessful();

        $this->assertTrue($this->hasVector($docker));
        $this->assertFalse($this->hasVector($broken));
        // o chybe uzla vie log (raz) aj posledný beh
        Log::shouldHaveReceived('warning')->once();
        $this->assertSame(1, app(EmbeddingService::class)->coverage()['last_run']['failed']);

        $this->artisan('mind:embed', ['--stale' => true])->assertFailed();
    }

    public function test_nightly_embed_runs_before_rewire_which_reads_the_vectors(): void
    {
        $this->embedEvents();

        $at = function (string $needle): string {
            foreach ($this->app->make(Schedule::class)->events() as $event) {
                if (str_contains((string) $event->command, $needle) && ! str_contains($event->command, '--limit=')) {
                    [$minute, $hour] = explode(' ', $event->expression);

                    return sprintf('%02d:%02d', $hour, $minute);
                }
            }

            $this->fail("{$needle} nie je v pláne.");
        };

        $this->assertLessThan($at('mind:rewire'), $at('mind:embed'));
    }

    // ---- 2. nový a zmenený uzol -------------------------------------------

    public function test_a_node_without_a_vector_gets_one_on_the_next_run(): void
    {
        $node = $this->node('Docker', 'Kontejnery a rebuild.');
        $this->assertFalse($this->hasVector($node));

        // presne tak, ako to volá plán
        $this->artisan('mind:embed', ['--stale' => true, '--limit' => 60])->assertSuccessful();

        $this->assertTrue($this->hasVector($node));
        $this->assertSame(['Docker'], $this->inputs);

        // ďalší beh nad nezmenenou sieťou model vôbec nevolá
        $this->artisan('mind:embed', ['--stale' => true, '--limit' => 60])->assertSuccessful();
        $this->assertCount(1, $this->inputs);

        // uzol, ktorý pribudol medzi behmi, dostane vektor v tom ďalšom
        $later = $this->node('Laravel');
        $this->artisan('mind:embed', ['--stale' => true, '--limit' => 60])->assertSuccessful();

        $this->assertTrue($this->hasVector($later));
        $this->assertSame(['Docker', 'Laravel'], $this->inputs);
    }

    public function test_stale_run_refreshes_the_vector_when_any_embedded_part_of_the_text_changes(): void
    {
        $embeddings = app(EmbeddingService::class);
        $node = $this->node('Docker', 'Kontejnery a rebuild.');
        $other = $this->node('Laravel');

        $this->artisan('mind:embed', ['--stale' => true])->assertSuccessful();
        $this->assertSame([], $embeddings->staleNodeIds());

        $hash = fn () => DB::table('node_embeddings')->where('node_id', $node->id)->value('source_hash');
        $seen = [$hash()];

        // každá časť, ktorá ide do modelu, musí uzol označiť za zastaraný:
        // label, popis, tag, oblasť
        $changes = [
            'label' => fn () => $node->update(['label' => 'Docker Compose']),
            'description' => fn () => $node->update(['description' => 'Kontejnery, rebuild a siete.']),
            'tag' => fn () => $node->tags()->attach(Tag::firstOrCreate(['name' => 'docker'], ['slug' => 'docker'])),
            'area' => fn () => $node->update(['area_id' => Area::create([
                'name' => 'Infra', 'slug' => 'infra', 'color' => '#111111', 'angle' => 90,
            ])->id]),
        ];

        foreach ($changes as $what => $change) {
            $change();

            $this->assertSame([$node->id], $embeddings->staleNodeIds(), "Zmena „{$what}“ musí uzol označiť za zastaraný.");

            $calls = count($this->inputs);
            $this->artisan('mind:embed', ['--stale' => true])->assertSuccessful();

            // prepočítal sa len zmenený uzol, nie celý korpus
            $this->assertCount($calls + 1, $this->inputs, "Po zmene „{$what}“ sa má prepočítať jeden uzol.");
            $this->assertNotContains($hash(), $seen, "Po zmene „{$what}“ musí mať vektor nový odtlačok textu.");
            $seen[] = $hash();
            $this->assertSame([], $embeddings->staleNodeIds());
        }

        // stále jeden riadok na uzol; druhý uzol sa celý čas nedotkol modelu
        $this->assertSame(1, DB::table('node_embeddings')->where('node_id', $node->id)->count());
        $this->assertSame(1, count(array_keys($this->inputs, 'Laravel', true)));
        $this->assertTrue($this->hasVector($other));
    }

    public function test_activation_alone_does_not_make_a_vector_stale(): void
    {
        $node = $this->node('Docker');
        $this->artisan('mind:embed', ['--stale' => true])->assertSuccessful();

        // aktivácia mení `updated_at`, silu aj počítadlá — nie text. Keby sa
        // staleness riadila časom zmeny, každý recall by stál prevektorizáciu.
        $node->update(['strength' => 9, 'last_activated_at' => now()->addDay()]);
        $node->touch();

        $this->assertSame([], app(EmbeddingService::class)->staleNodeIds());
    }

    // ---- 3. vypnutá Ollama ------------------------------------------------

    public function test_ollama_down_does_not_throw_and_stops_after_the_first_attempt(): void
    {
        $this->node('Docker');
        $this->node('Laravel');
        $this->node('Redis');
        $this->node('Reverb');
        $this->node('Caddy');

        $this->down = true;
        Log::spy();

        // nesmie vyhodiť výnimku (plán by ju písal do logu so stack trace každých
        // 10 minút); neúspech hlási návratovým kódom
        $this->artisan('mind:embed', ['--stale' => true, '--limit' => 60])
            ->expectsOutputToContain('Model je nedostupný')
            ->assertFailed();

        // 5 čakajúcich uzlov, ale len JEDEN pokus o spojenie
        $this->assertCount(1, $this->inputs);
        $this->assertSame(0, DB::table('node_embeddings')->count());

        // druhý beh počas toho istého výpadku: znova jeden pokus, žiadny ďalší riadok v logu
        $this->artisan('mind:embed', ['--stale' => true, '--limit' => 60])->assertFailed();
        $this->assertCount(2, $this->inputs);

        Log::shouldHaveReceived('warning')->once();
        Log::shouldNotHaveReceived('error');

        // Ollama sa vráti → ďalší beh dorobí všetko, nič sa nestratilo
        $this->down = false;
        $this->artisan('mind:embed', ['--stale' => true, '--limit' => 60])->assertSuccessful();

        $this->assertSame(5, DB::table('node_embeddings')->count());
        $this->assertSame([], app(EmbeddingService::class)->staleNodeIds());
    }

    public function test_a_new_outage_after_recovery_is_logged_again(): void
    {
        $this->node('Docker');
        Log::spy();

        $this->down = true;
        $this->artisan('mind:embed')->assertFailed();

        $this->down = false;
        $this->artisan('mind:embed')->assertSuccessful();

        $this->node('Laravel');
        $this->down = true;
        $this->artisan('mind:embed')->assertFailed();

        // dva výpadky = dva riadky; brzda platí na výpadok, nie navždy
        Log::shouldHaveReceived('warning')->twice();
    }

    public function test_missing_model_stops_the_batch_like_an_unreachable_one(): void
    {
        $this->node('Docker');
        $this->node('Laravel');
        $this->node('Redis');

        // 404 = model nie je stiahnutý: ďalšie uzly by dopadli rovnako
        $this->failing = ['' => 404];

        $nodes = Node::query()->orderBy('id')->get();
        $stats = app(EmbeddingService::class)->embedNodes($nodes);

        $this->assertArrayHasKey('aborted', $stats);
        $this->assertStringContainsString('404', $stats['aborted']);
        $this->assertSame(0, $stats['failed'], 'Uzly, ktoré nikto neskúsil, nie sú chybné.');
        $this->assertCount(1, $this->inputs);
    }

    public function test_single_call_reports_an_unreachable_model_with_its_own_exception(): void
    {
        $this->down = true;

        // podtrieda RuntimeException — recall a bench, ktoré chytajú
        // RuntimeException/Throwable, sa správajú ako predtým
        $this->expectException(EmbeddingUnavailableException::class);

        app(EmbeddingService::class)->embedText('čokoľvek');
    }

    // ---- 4. odmietaný uzol nesmie zablokovať ostatné ----------------------

    public function test_a_node_the_model_keeps_rejecting_does_not_starve_the_rest_under_a_limit(): void
    {
        $broken = $this->node('Zlomený uzol');
        $docker = $this->node('Docker');
        $laravel = $this->node('Laravel');

        $this->failing = ['Zlomený' => 500];
        Log::spy();

        // limit 1 a chybný uzol je prvý v rade (najnižšie id)
        $this->artisan('mind:embed', ['--stale' => true, '--limit' => 1])->assertFailed();
        $this->assertSame(['Zlomený uzol'], $this->inputs);

        // ďalšie behy nesmú znova minúť celý limit na ten istý uzol
        $this->artisan('mind:embed', ['--stale' => true, '--limit' => 1])->assertSuccessful();
        $this->artisan('mind:embed', ['--stale' => true, '--limit' => 1])->assertSuccessful();

        $this->assertSame(['Zlomený uzol', 'Docker', 'Laravel'], $this->inputs);
        $this->assertTrue($this->hasVector($docker));
        $this->assertTrue($this->hasVector($laravel));

        // keď už čaká len on, skúsi sa znova — a do logu nejde druhý riadok za tú istú chybu
        $this->artisan('mind:embed', ['--stale' => true, '--limit' => 1])->assertFailed();
        $this->assertCount(4, $this->inputs);
        Log::shouldHaveReceived('warning')->once();

        // model ho začne brať → dostane vektor a z pamäte chýb vypadne
        $this->failing = [];
        $this->artisan('mind:embed', ['--stale' => true, '--limit' => 1])->assertSuccessful();
        $this->assertTrue($this->hasVector($broken));
    }

    public function test_an_outage_does_not_wipe_the_memory_of_rejected_nodes(): void
    {
        $this->node('Zlomený uzol');
        $docker = $this->node('Docker');
        $this->node('Laravel');

        $this->failing = ['Zlomený' => 500];
        Log::spy();

        $this->artisan('mind:embed', ['--stale' => true, '--limit' => 1])->assertFailed();
        $this->assertSame(['Zlomený uzol'], $this->inputs);

        // nočný beh BEZ limitu počas výpadku: rad je [Docker, Laravel, Zlomený],
        // zastaví sa na prvom. Zlomený uzol nikto neskúsil — jeho záznam musí ostať.
        $this->down = true;
        $this->artisan('mind:embed', ['--stale' => true])->assertFailed();
        $this->assertSame(['Zlomený uzol', 'Docker'], $this->inputs);

        // model je späť: limit sa nesmie znova minúť na známy chybný uzol
        $this->down = false;
        $this->artisan('mind:embed', ['--stale' => true, '--limit' => 1])->assertSuccessful();

        $this->assertSame(['Zlomený uzol', 'Docker', 'Docker'], $this->inputs);
        $this->assertTrue($this->hasVector($docker));
        // chyba uzla šla do logu raz (+ jeden riadok za výpadok), nie znova po návrate
        Log::shouldHaveReceived('warning')->twice();
    }

    public function test_one_rejected_input_does_not_stop_the_batch(): void
    {
        $this->node('Docker');
        $this->node('Zlomený uzol');
        $this->node('Laravel');

        // 500 je chyba JEDNÉHO vstupu (napr. NaN vo vektore), nie výpadok modelu
        $this->failing = ['Zlomený' => 500];

        $this->artisan('mind:embed', ['--stale' => true])->assertFailed();

        $this->assertCount(3, $this->inputs);
        $this->assertSame(2, DB::table('node_embeddings')->count());
    }

    // ---- jeden beh naraz --------------------------------------------------

    public function test_a_second_run_is_skipped_while_one_is_in_progress(): void
    {
        $node = $this->node('Docker');

        $lock = Cache::lock('mind-embed-run', 60);
        $this->assertTrue($lock->get());

        try {
            $this->artisan('mind:embed', ['--stale' => true])
                ->expectsOutputToContain('Iný mind:embed práve beží')
                ->assertSuccessful();
        } finally {
            $lock->release();
        }

        $this->assertSame([], $this->inputs);
        $this->assertFalse($this->hasVector($node));

        // po uvoľnení zámku beží normálne (a sám ho po sebe uvoľní)
        $this->artisan('mind:embed', ['--stale' => true])->assertSuccessful();
        $this->artisan('mind:embed', ['--stale' => true])->assertSuccessful();
        $this->assertTrue($this->hasVector($node));
    }

    // ---- 5. pokrytie ------------------------------------------------------

    public function test_coverage_counts_only_live_nodes_and_remembers_the_last_run(): void
    {
        $embeddings = app(EmbeddingService::class);

        $docker = $this->node('Docker');
        $deleted = $this->node('Zmazaný');
        $this->artisan('mind:embed', ['--stale' => true])->assertSuccessful();

        $this->node('Laravel');   // bez vektora
        $deleted->delete();        // soft delete: vektor v tabuľke ostáva

        $coverage = $embeddings->coverage();

        $this->assertSame(2, $coverage['nodes']);
        $this->assertSame(1, $coverage['with_vector'], 'Vektor zmazaného uzla sa do pokrytia nepočíta.');
        $this->assertSame(1, $coverage['without_vector']);
        $this->assertNotNull($coverage['newest_vector_at']);
        $this->assertEqualsWithDelta(0.0, $coverage['newest_vector_age_hours'], 0.1);

        $this->assertSame(2, $coverage['last_run']['embedded']);
        $this->assertSame(0, $coverage['last_run']['remaining']);
        $this->assertNull($coverage['last_run']['aborted']);

        // vek najnovšieho vektora rastie s časom — podľa neho je vidieť stojacu vektorizáciu
        $this->travel(50)->hours();
        $this->assertEqualsWithDelta(50.0, $embeddings->coverage()['newest_vector_age_hours'], 0.1);

        // výpadok je v poslednom behu vidieť aj bez čítania logu
        $this->down = true;
        $this->artisan('mind:embed', ['--stale' => true])->assertFailed();

        $last = $embeddings->coverage()['last_run'];
        $this->assertSame(1, $last['remaining']);
        $this->assertStringContainsString('nedostupný', (string) $last['aborted']);
        $this->assertTrue($this->hasVector($docker));
    }

    public function test_coverage_of_an_empty_corpus_has_no_newest_vector(): void
    {
        $coverage = app(EmbeddingService::class)->coverage();

        $this->assertSame(0, $coverage['nodes']);
        $this->assertSame(0, $coverage['without_vector']);
        $this->assertNull($coverage['newest_vector_at']);
        $this->assertNull($coverage['newest_vector_age_hours']);
        $this->assertNull($coverage['last_run']);
    }

    public function test_dashboard_exposes_embedding_coverage(): void
    {
        $this->node('Docker');
        $this->node('Laravel');
        $this->artisan('mind:embed', ['--stale' => true, '--limit' => 1])->assertSuccessful();

        $this->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonStructure(['embeddings' => [
                'enabled', 'model', 'nodes', 'with_vector', 'without_vector',
                'newest_vector_at', 'newest_vector_age_hours',
                'last_run' => ['at', 'embedded', 'failed', 'remaining', 'aborted', 'seconds'],
            ]])
            ->assertJsonPath('embeddings.nodes', 2)
            ->assertJsonPath('embeddings.with_vector', 1)
            ->assertJsonPath('embeddings.without_vector', 1)
            ->assertJsonPath('embeddings.last_run.remaining', 1);
    }
}
