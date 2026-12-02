<?php

namespace App\Console\Commands;

use App\Models\Node;
use App\Services\MindService;
use App\Services\TranscriptIngestService;
use Illuminate\Console\Command;

/**
 * A7 — oprava labelov session uzlov, ktoré hygiena označila ako raw-prompt.
 *
 * Mení LEN uzly so source='session', ktoré noiseOf() vyhodnotí ako raw-prompt,
 * a LEN label (nikdy popis, hrany, silu). Ručne premenované uzly sa nedotknú
 * samy: ručný názov, ktorý nevyzerá ako prompt, noiseOf() neoznačí.
 * Bez --force iba vypíše náhľad starý → nový.
 *
 *   php artisan mind:retitle-sessions          (náhľad)
 *   php artisan mind:retitle-sessions --force  (zapíše)
 */
class MindRetitleSessions extends Command
{
    protected $signature = 'mind:retitle-sessions
        {--force : Skutočne zapíše nové labely (bez neho iba náhľad)}';

    protected $description = 'Prepíše label session uzlov označených raw-prompt podľa aktuálnych pravidiel titulku';

    public function handle(MindService $mind, TranscriptIngestService $ingest): int
    {
        $changed = 0;
        $skipped = 0;

        Node::query()->where('source', 'session')->orderBy('id')->each(
            function (Node $node) use ($mind, $ingest, &$changed, &$skipped): void {
                if ($mind->noiseOf($node) !== 'raw-prompt') {
                    return;
                }

                $new = $ingest->titleForSessionNode($node);
                if ($new === '' || $new === $node->label) {
                    $skipped++;

                    return;
                }

                $this->line(sprintf('[%d] "%s"  →  "%s"', $node->id, $node->label, $new));
                if ($this->option('force')) {
                    $node->forceFill(['label' => $new])->save();
                }
                $changed++;
            }
        );

        $this->info(($this->option('force') ? 'Zapísané: ' : 'Náhľad (nič sa nezapísalo): ').$changed
            .' uzlov, bez zmeny: '.$skipped);

        return self::SUCCESS;
    }
}
