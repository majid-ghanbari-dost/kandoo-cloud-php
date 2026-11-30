<?php

declare(strict_types=1);

namespace Kandoo\Cloud\Tests\Unit;

use PDO;
use Kandoo\Cloud\Tests\Support\DbTestCase;

/**
 * Shared hosting fires cron every minute; a run that is still deleting when the next one starts is
 * normal, not exceptional. Two pruners must not race, and the skipped run must not look like a
 * failure to whoever reads cron.log — an error line every busy minute trains people to ignore it.
 */
final class CronLockDatabaseTest extends DbTestCase
{
    public function testASecondRunSkipsWhileTheFirstHoldsTheLock(): void
    {
        /** @var PDO $pdo */
        $pdo = $this->db()->pdo();
        $this->assertSame(1, (int) $pdo->query("SELECT GET_LOCK('kandoo_cloud_cron', 0)")->fetchColumn(),
            'could not take the cron lock on the test connection');
        try {
            [$status, $output] = $this->runCron();
            $this->assertSame(0, $status, 'a skipped run must exit 0, not report a failure: '.$output);
            $this->assertStringContainsString('CRON SKIPPED', $output);
            $this->assertStringNotContainsString('retention {', $output, 'a skipped run must not claim it pruned');
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('kandoo_cloud_cron')");
        }

        [$status, $output] = $this->runCron();
        $this->assertSame(0, $status, 'cron failed once the lock was free: '.$output);
        $this->assertStringContainsString('retention {', $output);
        $this->assertStringNotContainsString('CRON SKIPPED', $output);
    }

    /** @return array{0:int,1:string} */
    private function runCron(): array
    {
        $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg(dirname(__DIR__, 2).'/bin/cron.php');
        $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        // null environment = inherit: KANDOO_CONFIG is already exported by CI and by RUN-LOCAL.
        $process = proc_open($command, $descriptors, $pipes, dirname(__DIR__, 2), null);
        $this->assertIsResource($process, 'could not start bin/cron.php');
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $stdout.$stderr];
    }
}
