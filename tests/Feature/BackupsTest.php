<?php

namespace Tests\Feature;

use App\Modules\Watching\Backups;
use App\Modules\Watching\Fault;
use Tests\TestCase;

final class BackupsTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir().'/reports-'.bin2hex(random_bytes(6));
        mkdir($this->folder);
        config(['poshora.watch.backup' => $this->folder]);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->folder.'/*') ?: []);
        rmdir($this->folder);
        parent::tearDown();
    }

    /** @param  array<string, int>  $ages  seconds */
    private function written(array $ages): void
    {
        foreach ($ages as $name => $age) {
            file_put_contents("$this->folder/$name", (time() - $age)."\n");
        }
    }

    /** @return list<string> */
    private function late(): array
    {
        return array_map(fn (Fault $fault) => $fault->name, Backups::late());
    }

    public function test_a_backup_that_runs_is_quiet(): void
    {
        $this->written(['begun' => 9000000, 'copied' => 400, 'base' => 80000, 'cleaned' => 80000, 'practiced' => 2500000]);
        $this->assertSame([], $this->late());
    }

    public function test_each_part_that_stops_is_told(): void
    {
        $this->written(['begun' => 9000000, 'copied' => 1000, 'base' => 110000, 'cleaned' => 300000, 'practiced' => 3100000]);
        $this->assertSame(['backup.copied', 'backup.base', 'backup.cleaned', 'backup.practiced'], $this->late());
        // Only the copy outside is worth waking somebody for.
        $this->assertSame([true, false, false, false], array_map(fn (Fault $fault) => $fault->urgent, Backups::late()));
    }

    public function test_a_backup_that_never_began_is_told_and_a_new_server_gets_its_time(): void
    {
        $this->assertCount(4, $this->late());
        $this->written(['begun' => 300]);
        $this->assertSame([], $this->late());
        $this->written(['begun' => 1200]);
        $this->assertSame(['backup.copied'], $this->late());
    }

    public function test_a_broken_report_is_not_taken_for_a_good_one(): void
    {
        $this->written(['begun' => 9000000, 'base' => 10, 'cleaned' => 10, 'practiced' => 10]);
        file_put_contents("$this->folder/copied", "soon\n");
        $this->assertSame(['backup.copied'], $this->late());
    }

    public function test_where_there_is_no_backup_nobody_is_called(): void
    {
        config(['poshora.watch.backup' => '']);
        $this->assertSame([], Backups::late());
    }
}
