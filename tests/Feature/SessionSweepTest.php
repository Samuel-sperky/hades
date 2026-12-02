<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Upratovanie relácií mimo dopytu (review A8, 2. 12. 2026).
 *
 * Súborový driver pri upratovaní prejde celý `storage/framework/sessions` cez
 * bind-mount z Windows. Kým ho spúšťala lotéria frameworku (2 zo 100 dopytov),
 * platil to náhodný dopyt: zmerané 3,7 s nad 1 518 súbormi namiesto ~20 ms.
 * Oprava má dve polovice a jedna bez druhej je chyba:
 *  - lotéria vypnutá → žiadny dopyt neupratuje,
 *  - `mind:reap-sessions` v pláne → vypršané relácie sa mažú ďalej, len v noci.
 * Lotéria bez príkazu = priečinok rastie donekonečna; príkaz bez vypnutej
 * lotérie = špička ostáva.
 */
class SessionSweepTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/hades-session-sweep-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    public function test_no_request_ever_sweeps_sessions(): void
    {
        // StartSession upratuje, keď random_int(1, $lottery[1]) <= $lottery[0]
        $lottery = config('session.lottery');

        $this->assertSame(0, $lottery[0], 'Lotéria upratovania relácií musí byť 0 — inak 2 % dopytov prejde celý priečinok relácií cez mount (~3 s).');
        $this->assertGreaterThan(0, $lottery[1]);
    }

    public function test_sweep_is_scheduled_nightly_so_expired_sessions_still_go_away(): void
    {
        // plán sa číta z routes/console.php až pri štarte konzoly
        $this->app->make(Kernel::class)->all();

        $events = array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            fn (Event $event) => str_contains((string) $event->command, 'mind:reap-sessions'),
        ));

        $this->assertCount(1, $events, 'Bez plánovaného upratovania by pri vypnutej lotérii relácie nikdy nezmizli.');
        // raz denne, v nočnom bloku
        $this->assertMatchesRegularExpression('/^\d+ [0-5] \* \* \*$/', $events[0]->expression);
        $this->assertTrue($events[0]->withoutOverlapping);
    }

    public function test_sweep_removes_only_sessions_older_than_the_lifetime(): void
    {
        config([
            'session.driver' => 'file',
            'session.files' => $this->dir,
            'session.lifetime' => 60, // minút
        ]);

        File::put($this->dir.'/expired', 'a:0:{}');
        File::put($this->dir.'/fresh', 'a:0:{}');
        File::put($this->dir.'/almost', 'a:0:{}');
        touch($this->dir.'/expired', time() - 61 * 60);
        touch($this->dir.'/almost', time() - 55 * 60);

        $this->artisan('mind:reap-sessions')
            ->expectsOutputToContain('zmazaných 1')
            ->assertExitCode(0);

        $this->assertFileDoesNotExist($this->dir.'/expired');
        $this->assertFileExists($this->dir.'/fresh');
        $this->assertFileExists($this->dir.'/almost', 'Relácia mladšia než lehota sa nesmie zmazať.');
    }

    public function test_sweep_is_harmless_for_a_driver_without_files(): void
    {
        config(['session.driver' => 'array']);

        $this->artisan('mind:reap-sessions')
            ->expectsOutputToContain('zmazaných 0')
            ->assertExitCode(0);
    }

    public function test_a_failing_sweep_does_not_fail_the_scheduler(): void
    {
        // priečinok, ktorý neexistuje: Finder v gc() hodí výnimku
        config([
            'session.driver' => 'file',
            'session.files' => $this->dir.'/missing',
        ]);

        $this->artisan('mind:reap-sessions')->assertExitCode(0);
    }
}
