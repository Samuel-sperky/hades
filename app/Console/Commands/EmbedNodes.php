<?php

namespace App\Console\Commands;

use App\Models\Node;
use App\Services\EmbeddingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Vektorizuje uzly siete lokálnym embedding modelom — dávkový beh pre semantický
 * recall.
 *
 * Default je `--stale`: vektorizuje len uzly bez vektora alebo s textom, ktorý sa
 * od poslednej vektorizácie zmenil. Plná sada je na CPU (žiadna použiteľná GPU)
 * beh na desiatky minút — namerané na bge-m3 v tomto kontejneri: 4,4 s prvé
 * volanie (načítanie modelu), potom ~260 ms na uzol, teda ~12 minút na 2 667
 * uzlov. Preto „prevektorizuj všetko" musí byť vedomé rozhodnutie (`--all`),
 * nie default.
 *
 * Beh je prerušiteľný. Každý uzol sa zapisuje samostatne, nič nie je v jednej
 * transakcii, takže Ctrl-C zastaví prácu a nezruší ju — ďalší `mind:embed`
 * pokračuje presne tam, kde sa skončilo.
 *
 * Od 1. 12. 2026 beží príkaz v pláne (`routes/console.php`: každých 10 minút
 * s `--limit`, raz za noc bez limitu). Dovtedy ho nespúšťal nikto: od 19. 8. sa
 * nevytvoril ani jeden vektor a 655 z 3 211 uzlov ho nemalo. Z plánu vyplývajú
 * tri veci, ktoré ručný jednorazový beh nepotreboval:
 *
 *  - **Jeden beh naraz**, aj ručný (zámok v cache). `withoutOverlapping` v pláne
 *    chráni len plánované behy medzi sebou.
 *  - **Vypnutá Ollama nie je chyba, ktorú treba kričať 144× denne.** Beh sa
 *    zastaví pri prvom nedostupnom volaní (nie pokus za každý čakajúci uzol) a
 *    do logu ide JEDEN riadok na výpadok, nie na beh.
 *  - **Uzol, ktorý model opakovane odmieta, nesmie zablokovať ostatné.** S
 *    `--limit` by rovnaké chybné uzly na začiatku radu zabrali celý limit v
 *    každom behu a nové uzly by sa k modelu nedostali nikdy. Naposledy chybné
 *    uzly preto idú na KONIEC radu.
 *
 * A štvrtá, ktorú plán žiada od NÁVRATOVÉHO KÓDU (`--scheduled`): `schedule:run`
 * z každého nenulového kódu spraví výnimku a pošle ju do logu aj so stack trace
 * (`ScheduleRunCommand`: „Scheduled command […] failed with exit code [1]“ — v
 * laravel.log je taký záznam z 12. 8. 2026 po `mind:rewire`, 22 riadkov). Bez
 * prepínača by teda vypnutá Ollama alebo jeden trvalo odmietaný uzol písali 22
 * riadkov každých 10 minút (144× denne), hoci príkaz sám napíše o výpadku jeden.
 * Plánovaný beh preto končí kódom 0 aj vtedy, keď model neodpovedal; čo sa stalo,
 * hovorí jeho vlastný riadok v logu a `last_run` v pokrytí. Ručný beh (bez
 * prepínača) vracia chybový kód ako doteraz — skript okolo neho sa má dozvedieť,
 * že nedobehol.
 */
class EmbedNodes extends Command
{
    /** Zámok jedného behu. */
    private const LOCK = 'mind-embed-run';

    /**
     * Po koľkých sekundách zámok vyprší sám, keď proces zomrie bez `finally`
     * (reštart kontajnera). Hodina: plný `--all` je na CPU ~14 minút pri 3 211
     * uzloch, takže živý beh pod ňu s rezervou vojde; mŕtvy beh zablokuje plán
     * najviac na hodinu a potom sa sám uvoľní.
     */
    private const LOCK_SECONDS = 3600;

    /** Príznak „výpadok modelu je už v logu" — drží, kým model znova neodpovie. */
    private const DOWN_KEY = 'mind-embed:down-logged';

    /** Uzly, ktoré model v poslednom čase odmietol (`node_id => chyba`). */
    private const FAILED_KEY = 'mind-embed:failed-nodes';

    /**
     * Ako dlho platia oba príznaky vyššie. Po 6 hodinách sa výpadok do logu
     * pripomenie znova (4 riadky denne namiesto 144) a odmietnutý uzol dostane
     * novú šancu v bežnom poradí.
     */
    private const MEMORY_SECONDS = 6 * 3600;

    protected $signature = 'mind:embed
        {--stale : Len uzly bez vektora alebo so zmeneným textom (default)}
        {--all : Prevektorizovať všetky uzly, aj nezmenené}
        {--limit= : Spracovať najviac N uzlov (zvyšok zostane na ďalší beh)}
        {--scheduled : Beh z plánu — výpadok modelu ani odmietnutý uzol nevracajú chybový kód (hlási ich log a pokrytie)}';

    protected $description = 'Vektorizuje uzly siete embedding modelom pre semantický recall';

    public function handle(EmbeddingService $embeddings): int
    {
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);

        if (! $lock->get()) {
            $this->warn('Iný mind:embed práve beží — tento beh sa vynecháva.');

            return self::SUCCESS;
        }

        try {
            return $this->embed($embeddings);
        } finally {
            $lock->release();
        }
    }

    private function embed(EmbeddingService $embeddings): int
    {
        $all = (bool) $this->option('all');

        if (! $embeddings->enabled()) {
            // Explicitné zavolanie príkazu je zámer, takže nebrzdíme — ale vektory
            // by bez zapnutej vetvy nikto nečítal a to treba povedať nahlas.
            $this->warn('hades.embeddings.enabled je vypnuté — vektory sa zapíšu, ale recall ich nepoužije.');
        }

        $this->line("Model: {$embeddings->model()}");

        $started = microtime(true);
        $known = $this->knownFailures();
        $ids = $this->failedLast($embeddings->staleNodeIds($all), $known);
        $pending = count($ids);

        if ($pending === 0) {
            $this->info('Niet čo vektorizovať — všetky uzly majú aktuálny vektor.');
            $embeddings->rememberRun([
                'embedded' => 0, 'failed' => 0, 'remaining' => 0, 'aborted' => null,
                'seconds' => round(microtime(true) - $started, 1),
            ]);

            return self::SUCCESS;
        }

        $total = $pending;
        $limit = (int) $this->option('limit');

        if ($limit > 0 && $limit < $total) {
            $ids = array_slice($ids, 0, $limit);
            $this->line("Na spracovanie: {$limit} z {$total} uzlov (--limit).");
            $total = $limit;
        } else {
            $this->line("Na spracovanie: {$total} uzlov.");
        }

        $batch = max(1, (int) config('hades.embeddings.batch', 16));
        $stats = ['embedded' => 0, 'skipped' => 0, 'failed' => 0];
        $errors = [];
        $aborted = null;
        // Uzly, ktoré sa k modelu naozaj DOSTALI. Nie je to to isté ako `$ids`:
        // pri výpadku sa dávka zastaví na prvom uzle a zvyšok radu nikto neskúsil.
        $attempted = [];

        $bar = $this->output->createProgressBar($total);
        $bar->start();

        foreach (array_chunk($ids, $batch) as $chunk) {
            // `whereIn` poradie nedrží — zoradíme späť podľa radu, inak by sa
            // „naposledy chybné na koniec" vnútri dávky stratilo
            $order = array_flip($chunk);
            $nodes = Node::query()
                ->with(['tags:id,name', 'area:id,name', 'department:id,name'])
                ->whereIn('id', $chunk)
                ->get()
                ->sortBy(fn (Node $node) => $order[$node->id] ?? PHP_INT_MAX)
                ->values();

            $result = $embeddings->embedNodes($nodes, $all, function (Node $node) use ($bar, &$attempted) {
                $attempted[] = (int) $node->id;
                $bar->advance();
            });

            $stats['embedded'] += $result['embedded'];
            $stats['skipped'] += $result['skipped'];
            $stats['failed'] += $result['failed'];
            $errors += $result['errors'];

            if (isset($result['aborted'])) {
                $aborted = $result['aborted'];

                break;
            }

            // uzol medzičasom zmazaný z iného behu sa v `get()` nevráti — bar by
            // inak nikdy nedošiel do konca
            $bar->advance(count($chunk) - $nodes->count());
        }

        $aborted === null ? $bar->finish() : $bar->clear();
        $this->newLine(2);

        $seconds = microtime(true) - $started;
        $remaining = max(0, $pending - $stats['embedded'] - $stats['skipped']);

        $this->table(
            ['vektorizované', 'preskočené', 'chybné', 'zostáva', 'čas'],
            [[
                $stats['embedded'], $stats['skipped'], $stats['failed'], $remaining,
                sprintf('%.1f s', $seconds).($stats['embedded'] > 0
                    ? sprintf(' (%d ms/uzol)', (int) round($seconds * 1000 / $stats['embedded']))
                    : ''),
            ]],
        );

        $embeddings->rememberRun([
            'embedded' => $stats['embedded'],
            'failed' => $stats['failed'],
            'remaining' => $remaining,
            'aborted' => $aborted,
            'seconds' => round($seconds, 1),
        ]);

        $this->rememberFailures($known, $attempted, $errors);

        if ($stats['embedded'] > 0) {
            // model práve odpovedal, takže prípadný výpadok sa skončil — ďalší
            // výpadok má znova nárok na svoj jeden riadok v logu
            $this->forget(self::DOWN_KEY);

            Log::info(sprintf(
                'mind:embed: vektorizovaných %d uzlov za %.1f s, chybných %d, zostáva %d.',
                $stats['embedded'], $seconds, $stats['failed'], $remaining,
            ));
        }

        if ($aborted !== null) {
            $this->warn("Model je nedostupný — beh sa zastavil: {$aborted}");
            $this->line("Čaká {$remaining} uzlov; hotové vektory zostali zapísané a ďalší beh pokračuje.");

            if ($this->firstTime(self::DOWN_KEY)) {
                Log::warning("mind:embed: embedding model je nedostupný, čaká {$remaining} uzlov — {$aborted}");
            }

            return $this->failureCode();
        }

        if ($errors !== []) {
            $this->newLine();
            $this->error('Chyby (prvých 5):');

            foreach (array_slice($errors, 0, 5, true) as $nodeId => $message) {
                $this->line("  uzol #{$nodeId}: {$message}");
            }

            $this->newLine();
            $this->warn('Hotové vektory zostali zapísané — opakovaný `mind:embed` dorobí len zvyšok.');

            // do logu len uzly, ktoré zlyhali PRVÝ raz: ten istý odmietnutý uzol
            // by inak písal riadok každých 10 minút
            $new = array_diff_key($errors, $known);

            if ($new !== []) {
                Log::warning(sprintf(
                    'mind:embed: %d uzlov sa nepodarilo vektorizovať (uzol #%d: %s).',
                    count($new), array_key_first($new), reset($new),
                ));
            }

            return $this->failureCode();
        }

        return self::SUCCESS;
    }

    /**
     * Kód behu, ktorý nedobehol čistý (výpadok modelu, odmietnutý uzol). Z plánu
     * 0 — nenulový kód by `schedule:run` zapísal ako výnimku so stack trace pri
     * každom behu (viď hlavičku triedy); ručne 1.
     */
    private function failureCode(): int
    {
        return $this->option('scheduled') ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Naposledy chybné uzly presunie na koniec radu, poradie ostatných nemení.
     *
     * @param  array<int, int>  $ids
     * @param  array<int, string>  $known
     * @return array<int, int>
     */
    private function failedLast(array $ids, array $known): array
    {
        if ($known === []) {
            return $ids;
        }

        $fresh = [];
        $failed = [];

        foreach ($ids as $id) {
            if (isset($known[$id])) {
                $failed[] = $id;
            } else {
                $fresh[] = $id;
            }
        }

        return array_merge($fresh, $failed);
    }

    /**
     * Po behu: uzly, ktoré prešli modelom bez chyby, z pamäte chýb vypadnú,
     * nové chyby pribudnú. Uzly, na ktoré sa pre limit alebo výpadok nedostalo,
     * si svoj záznam nechávajú — preto `$attempted` musí byť zoznam uzlov, ktoré
     * model naozaj dostal, nie celý rad behu: nočný beh bez limitu počas výpadku
     * by inak pamäť chýb vymazal a odmietaný uzol by sa po návrate modelu znova
     * postavil na začiatok radu (a znova napísal svoj riadok do logu).
     *
     * @param  array<int, string>  $known
     * @param  array<int, int>  $attempted
     * @param  array<int, string>  $errors
     */
    private function rememberFailures(array $known, array $attempted, array $errors): void
    {
        $next = array_diff_key($known, array_flip($attempted)) + $errors;

        // pamäť chýb je optimalizácia poradia, nie pravda o sieti — strop, aby
        // systémová chyba (každý uzol zlyhá) nenapísala do cache tisíce správ
        $next = array_slice($next, 0, 500, true);

        try {
            if ($next === []) {
                Cache::forget(self::FAILED_KEY);
            } elseif ($next != $known) {
                // `!=` zámerne: rovnaké páry v inom poradí sú tá istá pamäť.
                // Nezmenená sa NEPREPISUJE, aby jej lehota bežala od prvej
                // chyby — inak by trvalo odmietaný uzol nikdy nedostal novú šancu.
                Cache::put(self::FAILED_KEY, $next, self::MEMORY_SECONDS);
            }
        } catch (\Throwable) {
            // výpadok cache nesmie zhodiť vektorizáciu
        }
    }

    /** @return array<int, string> */
    private function knownFailures(): array
    {
        try {
            $known = Cache::get(self::FAILED_KEY, []);
        } catch (\Throwable) {
            return [];
        }

        return is_array($known) ? $known : [];
    }

    /** True len pri prvom volaní v okne {@see MEMORY_SECONDS} — brzda opakovaných riadkov v logu. */
    private function firstTime(string $key): bool
    {
        try {
            return Cache::add($key, 1, self::MEMORY_SECONDS);
        } catch (\Throwable) {
            return true;
        }
    }

    private function forget(string $key): void
    {
        try {
            Cache::forget($key);
        } catch (\Throwable) {
            // len príznak pre log
        }
    }
}
