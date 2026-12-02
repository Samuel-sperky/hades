<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Upratovanie vypršaných relácií MIMO dopytu.
 *
 * Do 2. 12. 2026 ho robil framework sám, lotériou 2 zo 100 dopytov
 * (`config/session.php`). Pri súborovom driveri to znamená prejsť celý
 * `storage/framework/sessions` cez bind-mount z Windows — a platil to dopyt,
 * ktorému lotéria padla: zmerané 2. 12. 2026 nad 1 518 súbormi 3,7 s (o pár
 * hodín skôr 2,9 s nad 1 908) na dopyte, ktorý má trvať 20 ms. To je tá
 * „zriedkavá špička ~3 s“ z docker/php/php.ini; A/B 150 + 150 dopytov:
 * lotéria 2/100 → 3 špičky, lotéria 0/100 → žiadna.
 *
 * Lotéria je preto vypnutá (`[0, 100]`) a to isté upratovanie — tá istá metóda
 * `gc()` toho istého handlera, tá istá lehota `session.lifetime` — beží raz za
 * noc tu, v kontajneri `scheduler`, kde na výsledok nikto nečaká. Maže sa presne
 * to, čo predtým: relácie staršie než lehota (30 dní). Nič iné.
 *
 * Driver bez vlastného upratovania (redis, cookie, array) vráti z `gc()` nulu,
 * takže príkaz je bezpečný aj po prípadnom prechode na `SESSION_DRIVER=redis`.
 */
class MindReapSessions extends Command
{
    protected $signature = 'mind:reap-sessions';

    protected $description = 'Zmaže vypršané relácie (náhrada za lotériu upratovania v dopyte)';

    public function handle(SessionManager $sessions): int
    {
        $lifetime = max(1, (int) config('session.lifetime')) * 60;
        $started = microtime(true);

        try {
            $removed = (int) $sessions->driver()->getHandler()->gc($lifetime);
        } catch (Throwable $e) {
            // Z plánu vždy kód 0: `schedule:run` robí z nenulového kódu výnimku so
            // stack trace (viď EmbedNodes). Čo sa stalo, povie tento jeden riadok.
            Log::warning('mind:reap-sessions: upratovanie relácií zlyhalo — '.$e->getMessage());
            $this->warn('Upratovanie relácií zlyhalo: '.$e->getMessage());

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Vypršané relácie: zmazaných %d za %.1f s (lehota %d min, driver %s).',
            $removed,
            microtime(true) - $started,
            $lifetime / 60,
            (string) config('session.driver'),
        ));

        return self::SUCCESS;
    }
}
