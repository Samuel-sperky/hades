<?php

namespace Tests\Feature;

use App\Models\Node;
use App\Services\TranscriptIngestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Codex → Hades (1. 12. 2026). Relácie Codexu (`~/.codex/sessions/YYYY/MM/DD/
 * rollout-*.jsonl`) zapisuje mind:ingest rovnako ako transcripty Claude Code.
 * Fixtúra má tvar skutočného rollout súboru (session_meta, vložený
 * environment_context, item_completed položky); obsah je fiktívny.
 */
class CodexIngestTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private array $written = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/codex-'.uniqid());
        config([
            'hades.codex_sessions_path' => $this->root,
            'hades.transcripts_path' => $this->root.'-no-claude',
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

    private function rollout(string $id, array $lines): string
    {
        $dir = $this->root.'/2026/12/01';
        File::ensureDirectoryExists($dir);
        $path = $dir.'/rollout-2026-12-01T10-00-00-'.$id.'.jsonl';
        File::put($path, implode("\n", array_map(fn ($l) => json_encode($l, JSON_UNESCAPED_UNICODE), $lines))."\n");
        $this->written[] = 'summaries/sessions/codex-'.$id.'.md';

        return $path;
    }

    private function item(string $ts, array $item): array
    {
        return ['timestamp' => $ts, 'type' => 'event_msg', 'payload' => ['type' => 'item_completed', 'item' => $item]];
    }

    public function test_a_codex_session_becomes_a_session_node(): void
    {
        $id = '01a2309d-aaaa-7f73-a6e6-e038778570c2';
        $this->rollout($id, [
            ['timestamp' => '2026-12-01T10:00:00.000Z', 'type' => 'session_meta', 'payload' => [
                'id' => $id, 'cwd' => 'C:\\Users\\Ucet\\Documents\\Novinky do zľavy', 'git' => ['branch' => 'feat/batche'],
            ]],
            ['timestamp' => '2026-12-01T10:00:01.000Z', 'type' => 'response_item', 'payload' => [
                'type' => 'message', 'role' => 'user',
                'content' => [['type' => 'input_text', 'text' => "<environment_context>\n  <cwd>C:\\x</cwd>\n</environment_context>"]],
            ]],
            $this->item('2026-12-01T10:00:02.000Z', ['type' => 'UserMessage', 'content' => [
                ['type' => 'text', 'text' => 'Priprav evidenčnú tabuľku zľavových batchov pre vyhodnotenie.'],
            ]]),
            $this->item('2026-12-01T10:01:00.000Z', ['type' => 'CommandExecution', 'command' => [
                'pwsh.exe', '-Command', 'git commit -m "Add batch workbook"',
            ]]),
            $this->item('2026-12-01T10:02:00.000Z', ['type' => 'McpToolCall', 'server' => 'codex_apps', 'tool' => 'google_drive.search']),
            $this->item('2026-12-01T10:03:00.000Z', ['type' => 'FileChange', 'changes' => [
                'C:\\Users\\Ucet\\Documents\\Novinky do zľavy\\build.mjs' => ['type' => 'add', 'content' => '...'],
            ]]),
            $this->item('2026-12-01T10:04:00.000Z', ['type' => 'AgentMessage', 'content' => [
                ['type' => 'Text', 'text' => 'Hotovo: zošit build.mjs vytvára evidenciu batchov.'],
            ]]),
        ]);

        $stats = app(TranscriptIngestService::class)->ingestAll();

        $this->assertSame(1, $stats['created']);
        $node = Node::where('external_key', 'session:codex-'.$id)->firstOrFail();
        $this->assertSame('session', $node->source);
        $this->assertSame('codex', $node->meta['agent']);
        $this->assertSame('Novinky do zľavy', $node->meta['project']);
        $this->assertSame('feat/batche', $node->meta['git_branch']);
        // vložený environment_context NIE JE prompt človeka
        $this->assertSame(['Priprav evidenčnú tabuľku zľavových batchov pre vyhodnotenie.'], $node->meta['prompts']);
        $this->assertSame(1, $node->meta['tools']['Shell']);
        $this->assertSame(1, $node->meta['tools']['mcp__codex_apps__google_drive.search']);
        $this->assertSame(1, $node->meta['tools']['Edit']);
        $this->assertSame(['build.mjs'], $node->meta['files']);
        $this->assertNotEmpty($node->meta['commits']);
        $this->assertStringContainsString('Hotovo', $node->meta['final']);
        $this->assertSame('2026-12-01T10:00:00.000Z', $node->meta['started_at']);
    }

    public function test_a_subagent_thread_falls_back_to_user_messages_without_injected_context(): void
    {
        $id = '01a212c6-bbbb-7b43-a4a6-e609d327ccce';
        $this->rollout($id, [
            ['timestamp' => '2026-12-01T11:00:00.000Z', 'type' => 'session_meta', 'payload' => ['id' => $id, 'cwd' => '/work/eshop']],
            ['timestamp' => '2026-12-01T11:00:01.000Z', 'type' => 'response_item', 'payload' => [
                'type' => 'message', 'role' => 'user', 'content' => [
                    ['type' => 'input_text', 'text' => '# AGENTS.md instructions for /work/eshop'],
                    ['type' => 'input_text', 'text' => 'Zmapuj tabuľky objednávok a skladu v GitLabe.'],
                ],
            ]],
        ]);

        app(TranscriptIngestService::class)->ingestAll();

        $node = Node::where('external_key', 'session:codex-'.$id)->firstOrFail();
        $this->assertSame(['Zmapuj tabuľky objednávok a skladu v GitLabe.'], $node->meta['prompts']);
        $this->assertSame('codex', $node->meta['agent']);
    }

    public function test_a_guardian_review_thread_is_not_a_session(): void
    {
        $id = '01a212c6-eeee-71b0-bf42-cf11600f3c73';
        $this->rollout($id, [
            ['timestamp' => '2026-11-25T13:55:13.000Z', 'type' => 'session_meta', 'payload' => [
                'id' => $id, 'cwd' => '/work', 'parent_thread_id' => 'p',
                'source' => ['subagent' => ['other' => 'guardian']], 'thread_source' => 'guardian_review',
            ]],
            $this->item('2026-11-25T13:55:14.000Z', ['type' => 'UserMessage', 'content' => [
                ['type' => 'text', 'text' => 'The following is the Codex agent history whose request action you are assessing.'],
            ]]),
        ]);

        $stats = app(TranscriptIngestService::class)->ingestAll();

        $this->assertSame(0, $stats['created']);
        $this->assertFalse(Node::where('external_key', 'session:codex-'.$id)->exists());
    }

    public function test_attachment_manifests_and_retained_instructions_are_not_prompts(): void
    {
        $id = '01a2129f-ffff-78b3-ab33-6934c65937e7';
        $this->rollout($id, [
            ['timestamp' => '2026-11-25T13:13:20.000Z', 'type' => 'session_meta', 'payload' => ['id' => $id, 'cwd' => '/work', 'thread_source' => 'user']],
            $this->item('2026-11-25T13:13:21.000Z', ['type' => 'UserMessage', 'content' => [
                ['type' => 'text', 'text' => "# Files pasted by the user:\n\n## \"text\": C:\\x\\Vložený text.txt"],
            ]]),
            $this->item('2026-11-25T13:13:22.000Z', ['type' => 'UserMessage', 'content' => [
                ['type' => 'text', 'text' => ">>> RETAINED USER INSTRUCTIONS START\nHost: …"],
            ]]),
            $this->item('2026-11-25T13:13:23.000Z', ['type' => 'UserMessage', 'content' => [
                ['type' => 'text', 'text' => 'V správach v otvorenom chate len listuj a čítaj.'],
            ]]),
        ]);

        app(TranscriptIngestService::class)->ingestAll();

        $node = Node::where('external_key', 'session:codex-'.$id)->firstOrFail();
        $this->assertSame(['V správach v otvorenom chate len listuj a čítaj.'], $node->meta['prompts']);
    }

    public function test_an_empty_or_compacted_codex_file_is_skipped(): void
    {
        $id = '01a20c8d-cccc-7b72-971b-02a22f424334';
        $this->rollout($id, [
            ['timestamp' => '2026-11-24T08:55:09.000Z', 'type' => 'session_meta', 'payload' => ['id' => $id, 'cwd' => '/work']],
            ['timestamp' => '2026-11-24T08:55:10.000Z', 'type' => 'response_item', 'payload' => ['type' => 'compaction', 'encrypted_content' => 'x']],
        ]);

        $stats = app(TranscriptIngestService::class)->ingestAll();

        $this->assertSame(0, $stats['created']);
        $this->assertFalse(Node::where('external_key', 'session:codex-'.$id)->exists());
    }

    public function test_codex_is_off_when_the_path_is_empty(): void
    {
        config(['hades.codex_sessions_path' => '']);
        $this->rollout('01a2309d-dddd-7f73-a6e6-e038778570c2', [
            ['timestamp' => '2026-12-01T10:00:00.000Z', 'type' => 'session_meta', 'payload' => ['id' => 'x', 'cwd' => '/w']],
        ]);

        $this->assertSame([], app(TranscriptIngestService::class)->transcriptFiles());
    }
}
