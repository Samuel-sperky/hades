<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Denna zaloha vedomia + rotacia (drzi poslednych 14 dni).
// Fail-safe: dump ide najprv do temp suboru a do backups/ sa presunie len ak nie je
// prazdny; heslo cez MYSQL_PWD namiesto argv (-p), aby nesvietilo v process liste.
Schedule::exec(
    'MYSQL_PWD=hades mariadb-dump -h mariadb -uhades hades > /tmp/hades-backup.sql'
    .' && [ -s /tmp/hades-backup.sql ]'
    .' && mv /tmp/hades-backup.sql /var/www/html/backups/hades-$(date +\%F).sql'
    .' && find /var/www/html/backups -name "hades-*.sql" -mtime +14 -delete'
)->dailyAt('03:00')->onFailure(fn () => \Log::error('Hades backup zlyhal'));

// Automaticke zapisovanie zaznamov zo sessions (bez modelu) — priebezne kazdych 10 minut,
// plny prechod v noci. Oba ingesty zdielaju rovnaky mutex, aby nikdy nebezali naraz.
Schedule::command('mind:ingest')
    ->everyTenMinutes()
    ->name('mind-ingest')
    ->withoutOverlapping(30)
    ->createMutexNameUsing(fn () => 'mind-ingest');
Schedule::command('mind:ingest --all')
    ->dailyAt('03:35')
    ->name('mind-ingest')
    ->withoutOverlapping(30)
    ->createMutexNameUsing(fn () => 'mind-ingest');

// Brain-indexer: indexuje ľudsky písané .md „mozgy" (skills/memory/externé) do
// siete ako origin=brain uzly. Priebežne kazdych 10 minut (withoutOverlapping
// bráni prekrytiu SEBA SAMÉHO), plný nocný prechod o 03:25 (PRED mind:ingest --all
// o 03:35). Zdieľa zámok 'brain-sync' cez BrainSyncService (UI/API/writer sa serializujú).
Schedule::command('mind:brain-sync')
    ->everyTenMinutes()
    ->name('mind-brain-sync')
    ->withoutOverlapping(30)
    ->createMutexNameUsing(fn () => 'mind-brain-sync');
Schedule::command('mind:brain-sync')
    ->dailyAt('03:25')
    ->name('mind-brain-sync')
    ->withoutOverlapping(30)
    ->createMutexNameUsing(fn () => 'mind-brain-sync');

// Vektory pre semantickú vetvu recallu (bge-m3 cez Ollamu). Príkaz existoval od
// 19. 8. 2026, ale v pláne NEBOL: do 1. 12. sa nevytvoril ani jeden vektor a 655
// z 3 211 živých uzlov (20 %) semantický recall nevidel.
//
// Priebežne každých 10 minút, posunuté o 5 minút za mind:ingest a mind:brain-sync
// (tie uzly vytvárajú v :00, :10 …), takže nový uzol má vektor do ~5–15 minút.
// `--limit=60`: jeden beh nesmie zabrať Ollamu, ktorú používa aj konzola —
// namerané 1. 12. 2026: 60 uzlov = 24 s so studeným modelom (396 ms/uzol),
// 12 s so zahriatym (200 ms/uzol); beh bez práce = 0,9 s (hash textu 3 211 uzlov).
// Nočný prechod BEZ limitu o 05:00 dorovná, čo sa cez deň nestihlo (väčší import,
// vypnutá Ollama) a čo desaťminútový beh odsunul na koniec radu — a beží PRED
// mind:rewire (05:10), ktorý vektory číta pri stavbe similarity hrán. Uzly
// nepridáva ani nemaže, takže poradie voči automerge/sync-memory rewire neohrozí.
//
// Oba behy zdieľajú mutex (ako ingest), príkaz má navyše vlastný zámok aj proti
// ručnému behu. Vypnutá Ollama = beh skončí pri prvom volaní (spojenie do 5 s)
// a do logu ide jeden riadok na výpadok, nie na beh.
// `--scheduled` je toho druhá polovica: schedule:run z nenulového návratového kódu
// robí výnimku so stack trace v logu (22 riadkov, viď záznam z 12. 8. 2026 po
// mind:rewire) — bez prepínača by to pri výpadku bolo 144× denne. S ním plánovaný
// beh končí kódom 0 a výpadok hlási svoj jeden riadok + `embeddings.last_run`
// v /api/dashboard.
Schedule::command('mind:embed --stale --limit=60 --scheduled')
    ->cron('5-59/10 * * * *')
    ->name('mind-embed')
    ->withoutOverlapping(30)
    ->createMutexNameUsing(fn () => 'mind-embed');
Schedule::command('mind:embed --stale --scheduled')
    ->dailyAt('05:00')
    ->timezone('Europe/Bratislava')
    ->name('mind-embed')
    ->withoutOverlapping(30)
    ->createMutexNameUsing(fn () => 'mind-embed');

// Nocna reorganizacia štruktúry, tyzdenny suhrn v nedelu.
Schedule::command('mind:reorganize')->dailyAt('03:50');
Schedule::command('mind:digest')->weeklyOn(0, '04:00');

// Mesačná archivácia starých session záznamov (starších ako 90 dní)
Schedule::command('mind:archive-old')->monthlyOn(1, '04:30');

// Nočná údržba vedomia — beží AŽ PO ingeste (03:35 --all). Každý job má VLASTNÝ
// mutex (withoutOverlapping bráni len prekrytiu SEBA SAMÉHO cez dni ak by zamrzol)
// — zámerne NEzdieľame mutex, lebo ten by pri dlhom rewire spôsobil PRESKOČENIE
// decay/cleanup v tú noc, nie ich zaradenie.
//
// PORADIE JE ZÁVÄZNÉ: mind:rewire je POSLEDNÝ, lebo je jediný dlhobežiaci
// (~O(n²), pri 2 587 uzloch cez 55 minút) a drží si kolekciu uzlov v pamäti od
// svojho štartu. Keď bežal PRVÝ (04:05), mind:automerge mu o 04:45 spod rúk
// zmazal zlúčené uzly a rewire o 05:01 padol na FK constraint — similarity hrany
// sa nedogenerovali, kým cleanup/prune ich ďalej mazali, takže sieť sa rozpadala
// (17 207 → 7 877 hrán). Všetko, čo maže alebo pridáva uzly, teda ide PRED rewire.
// Druhá poistka je kontrola existencie uzla v MindService::connect().
$nightly = fn (string $command, string $at) => Schedule::command($command)
    ->dailyAt($at)
    ->timezone('Europe/Bratislava')
    ->withoutOverlapping(60);

$nightly('mind:automerge', '04:05');          // D5/E7 — zlúčenie takmer identických uzlov (MAŽE uzly)
$nightly('mind:decay', '04:15');              // D2 — zabúdanie neaktívnych uzlov/hrán
$nightly('mind:cleanup-edges', '04:25');      // A9 — prerušenie zabudnutých synapsií
$nightly('mind:prune-coactivation', '04:35'); // prerezanie koincidenčného hairballu (skóre < 0.08)
$nightly('mind:prune-tags', '04:40');         // A11 — tagy bez väzby na uzol
$nightly('mind:prune-telemetry', '04:42');    // A12 — staré sync_runs a stopy po čítaní
$nightly('mind:sync-memory', '04:45');        // Claude memory → Hades (PRIDÁVA uzly)
$nightly('mind:export-memory', '04:55');      // Hades → Claude memory
$nightly('mind:rewire', '05:10');             // A3 — backfill similarity synapsií (najťažší, POSLEDNÝ)

// Týždenný projektový roll-up (nedeľa), vlastný mutex.
Schedule::command('mind:rollup')
    ->weeklyOn(0, '05:15')
    ->timezone('Europe/Bratislava')
    ->withoutOverlapping(60);

// Log behov konzoly: uzavrie behy, ktoré zostali visieť v stave `running` po smrti
// procesu (reštart kontejnera, spadnutý PHP worker) — `finally` v RunController
// vtedy nezbehne. Nie v nočnom bloku, ale každých 10 minút: obrazovka Runy
// zobrazuje `running` ako „beží práve teraz", takže mŕtvy beh tam nesmie svietiť
// do rána. Zaparkované behy (`waiting`) sa nezametajú — čakajú na človeka.
Schedule::command('mind:reap-runs')
    ->everyTenMinutes()
    ->withoutOverlapping(10);

// Prílohy chatu: zametie osirelé priečinky po zmazaných vláknach a rozpracované
// nahrávky, ktoré nikto nepriradil k správe. Nie v desaťminútovom bloku ako
// `mind:reap-runs` — osirelý súbor nikoho neklame, len zaberá miesto, takže raz
// za noc stačí. `withoutOverlapping`, pretože prechod ide po disku.
Schedule::command('mind:reap-attachments')
    ->dailyAt('04:20')
    ->timezone('Europe/Bratislava')
    ->withoutOverlapping(30);

// Vypršané relácie: upratovanie, ktoré do 2. 12. 2026 robil framework lotériou
// v 2 zo 100 dopytov. Pri súborovom driveri prejde celý storage/framework/sessions
// cez mount — zmerané 3,7 s nad 1 518 súbormi, na dopyte, ktorý má trvať 20 ms.
// Lotéria je preto vypnutá (config/session.php) a to isté `gc()` beží raz za noc
// tu, kde na výsledok nikto nečaká. Maže len relácie staršie než `session.lifetime`.
Schedule::command('mind:reap-sessions')
    ->dailyAt('04:22')
    ->timezone('Europe/Bratislava')
    ->withoutOverlapping(30);
