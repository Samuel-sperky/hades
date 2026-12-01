<?php

namespace App\Console\Commands;

use App\Services\TranscriptIngestService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class MindIngest extends Command
{
    protected $signature = 'mind:ingest
        {--all : Spracovať aj už zapísané sessions (aktualizuje len meta)}
        {--force-refresh : Jednorazová oprava — plný refresh existujúcich záznamov, prepíše manuálne úpravy labelov/oblastí (silu zachová)}';

    protected $description = 'Zapíše záznamy z Claude Code a Codex transcriptov do mozgu (bez modelu, čisto kódom)';

    public function handle(TranscriptIngestService $ingest): int
    {
        $force = (bool) $this->option('force-refresh');

        // Jeden ingest naraz — aj ručný beh. `withoutOverlapping` v routes/console.php
        // chráni len plánované behy medzi sebou; ručný `mind:ingest` (agent, človek)
        // popri plánovanom vytváral ten istý uzol dvakrát (Duplicate entry v logu).
        $lock = Cache::lock('mind-ingest-run', 1800);
        if (! $lock->get()) {
            $this->warn('Iný mind:ingest práve beží — tento beh sa vynecháva.');

            return self::SUCCESS;
        }

        try {
            $s = $ingest->ingestAll(
                onlyNew: ! $this->option('all') && ! $force,
                forceRefresh: $force,
            );
        } finally {
            $lock->release();
        }

        $this->info(sprintf(
            'Súbory: %d · nové: %d · aktualizované: %d · preskočené: %d · chyby: %d',
            $s['files'], $s['created'], $s['updated'], $s['skipped'], $s['errors'] ?? 0,
        ));

        return self::SUCCESS;
    }
}
