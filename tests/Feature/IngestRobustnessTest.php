<?php

namespace Tests\Feature;

use App\Models\Node;
use App\Services\TranscriptIngestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

/**
 * Chyby zápisu relácií nájdené kontrolou 1. 12. 2026 (storage/logs, mind:hygiene):
 *
 *  1. `Duplicate entry 'session:…'` — ručný mind:ingest popri plánovanom vytvoril
 *     ten istý uzol dvakrát; výnimka zhodila CELÝ beh (16× od 3. 11.).
 *  2. Relácia z git worktree dostala projekt podľa strojového názvu worktree
 *     („determined-feynman-0a7d06") namiesto repozitára (59 projektových uzlov).
 *  3. Obnovená relácia Claude Code nesie sessionId pôvodnej — prepisovala jej uzol.
 *  4. Codex sa nikdy nepreskočil (iný kľúč v ingestAll a v ingestFile), takže sa
 *     každý súbor zapisoval každých 10 minút znova.
 *
 * Obsah fixtúr je fiktívny.
 */
class IngestRobustnessTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private array $written = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/ingest-'.uniqid());
        config([
            'hades.transcripts_path' => $this->root.'/claude',
            'hades.codex_sessions_path' => $this->root.'/codex',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        foreach ($this->written as $rel) {
            @unlink(base_path($rel));
        }
        parent::tearDown();
    }

    private function claude(string $file, string $sessionId, string $cwd, string $prompt): string
    {
        $dir = $this->root.'/claude/'.preg_replace('/[^A-Za-z0-9]/', '-', $cwd);
        File::ensureDirectoryExists($dir);
        $path = $dir.'/'.$file.'.jsonl';
        $lines = [
            ['sessionId' => $sessionId, 'cwd' => $cwd, 'timestamp' => '2026-12-01T09:00:00.000Z', 'type' => 'user'],
            ['type' => 'queue-operation', 'operation' => 'enqueue', 'content' => $prompt, 'timestamp' => '2026-12-01T09:00:01.000Z'],
        ];
        File::put($path, implode("\n", array_map('json_encode', $lines))."\n");
        $this->written[] = 'summaries/sessions/'.$file.'.md';

        return $path;
    }

    private function uuid(int $n): string
    {
        return sprintf('aaaaaaaa-bbbb-4ccc-8ddd-%012d', $n);
    }

    public function test_a_worktree_session_belongs_to_its_repository(): void
    {
        $id = $this->uuid(1);
        $this->claude($id, $id, 'C:\\Aura\\ovl-da-zliav\\.claude\\worktrees\\determined-feynman-0a7d06', 'Uprav filter zliav podľa kategórie v ovládači.');

        app(TranscriptIngestService::class)->ingestAll();

        $this->assertSame('ovl-da-zliav', Node::where('external_key', 'session:'.$id)->firstOrFail()->meta['project']);
    }

    public function test_a_resumed_session_gets_its_own_node_instead_of_overwriting_the_original(): void
    {
        $orig = $this->uuid(2);
        $resumed = $this->uuid(3);
        $this->claude($orig, $orig, '/work/eshop', 'Pôvodná úloha: zmapuj tabuľky skladu v e-shope.');
        // obnovená relácia: nový súbor, ale prvé riadky nesú sessionId pôvodnej
        $this->claude($resumed, $orig, '/work/eshop', 'Pokračovanie: navrhni indexy pre tabuľku skladu.');

        app(TranscriptIngestService::class)->ingestAll();

        $this->assertSame(['Pôvodná úloha: zmapuj tabuľky skladu v e-shope.'], Node::where('external_key', 'session:'.$orig)->firstOrFail()->meta['prompts']);
        $this->assertSame(['Pokračovanie: navrhni indexy pre tabuľku skladu.'], Node::where('external_key', 'session:'.$resumed)->firstOrFail()->meta['prompts']);
    }

    public function test_one_failing_file_does_not_stop_the_run(): void
    {
        $bad = $this->uuid(4);
        $good = $this->uuid(5);
        $this->claude($bad, $bad, '/work/a', 'Tento súbor pri zápise zlyhá na chybe databázy.');
        $this->claude($good, $good, '/work/b', 'Tento súbor sa má zapísať napriek chybe pred ním.');

        $svc = new class extends TranscriptIngestService
        {
            public function ingestFile(string $path, bool $forceRefresh = false): ?string
            {
                if (str_contains($path, 'aaaaaaaa-bbbb-4ccc-8ddd-000000000004')) {
                    throw new RuntimeException('simulovaná chyba');
                }

                return parent::ingestFile($path, $forceRefresh);
            }
        };

        $stats = $svc->ingestAll();

        $this->assertSame(1, $stats['errors']);
        $this->assertSame(1, $stats['created']);
        $this->assertTrue(Node::where('external_key', 'session:'.$good)->exists());
    }

    public function test_a_node_created_concurrently_is_updated_instead_of_crashing(): void
    {
        $id = $this->uuid(6);
        $path = $this->claude($id, $id, '/work/eshop', 'Súbeh dvoch ingestov nad tou istou reláciou.');

        // Súbeh: kým tento ingest uzol zakladá, ten druhý ho práve vložil.
        $raced = false;
        Node::creating(function (Node $n) use (&$raced, $id) {
            if (! $raced && $n->external_key === 'session:'.$id) {
                $raced = true;
                DB::table('nodes')->insert([
                    'external_key' => 'session:'.$id, 'type' => 'memory', 'source' => 'session',
                    'label' => 'vložil iný beh', 'strength' => 1, 'meta' => json_encode(['session_id' => $id]),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        $result = app(TranscriptIngestService::class)->ingestFile($path);

        $this->assertTrue($raced);
        $this->assertSame('updated', $result);
        $this->assertSame(1, Node::where('external_key', 'session:'.$id)->count());
        $this->assertSame(1, Node::where('external_key', 'session:'.$id)->first()->meta['prompt_count']);
    }

    public function test_an_unchanged_codex_file_is_skipped_on_the_next_run(): void
    {
        $id = '01a2309d-1111-7f73-a6e6-e038778570c2';
        $dir = $this->root.'/codex/2026/12/01';
        File::ensureDirectoryExists($dir);
        $lines = [
            ['timestamp' => '2026-12-01T10:00:00.000Z', 'type' => 'session_meta', 'payload' => ['id' => $id, 'cwd' => '/work', 'thread_source' => 'user']],
            ['timestamp' => '2026-12-01T10:00:01.000Z', 'type' => 'event_msg', 'payload' => ['type' => 'item_completed', 'item' => [
                'type' => 'UserMessage', 'content' => [['type' => 'text', 'text' => 'Skontroluj, koľko dopytov dnes odišlo do Windsoru.']],
            ]]],
        ];
        File::put($dir.'/rollout-2026-12-01T10-00-00-'.$id.'.jsonl', implode("\n", array_map('json_encode', $lines))."\n");
        $this->written[] = 'summaries/sessions/codex-'.$id.'.md';
        $svc = app(TranscriptIngestService::class);

        $this->assertSame(1, $svc->ingestAll()['created']);
        $this->travel(5)->minutes();
        $second = $svc->ingestAll();

        $this->assertSame(0, $second['updated']);
        $this->assertSame(1, $second['skipped']);
    }

    public function test_a_second_ingest_waits_for_the_running_one(): void
    {
        $lock = Cache::lock('mind-ingest-run', 60);
        $this->assertTrue($lock->get());

        $this->artisan('mind:ingest')
            ->expectsOutputToContain('Iný mind:ingest práve beží')
            ->assertSuccessful();

        $lock->release();
    }
}
