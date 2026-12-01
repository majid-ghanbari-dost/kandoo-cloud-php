<?php

declare(strict_types=1);

namespace Kandoo\Cloud\Tests\Unit;

use Kandoo\Cloud\Config;
use Kandoo\Cloud\Operations\CronHeartbeat;
use Kandoo\Cloud\Tests\Support\DbTestCase;

/**
 * PHP-B / P-30: the host preflight must be honest in both directions — it passes on a correct
 * installation, and it FAILS (exit 1) when a deployment mistake is planted, e.g. a config file
 * inside the web root. It must also never print a secret value.
 *
 * Runs the real CLI against the CI database with FAKE credentials; no network. The only write is
 * the maintenance heartbeat stamp in setUp() — the row the gate reads, not state the test asserts on.
 */
final class PreflightTest extends DbTestCase
{
    /**
     * PB-S7: the gate now calls a heartbeat older than CronHeartbeat::MAX_AGE_SECONDS stale, and a long
     * CI job can drift past that between the cron smoke step and here. The test is about the gate's
     * logic, not about the age of a row an earlier step wrote, so the healthy premise is re-established
     * right before the CLI runs.
     */
    protected function setUp(): void
    {
        parent::setUp();
        (new CronHeartbeat($this->db()))->recordSuccess(time());
    }

    /** @param array<string,string> $extraEnv */
    private function runCli(array $arguments, array $extraEnv = []): array
    {
        $env = array_merge($_ENV, ['PATH' => (string) getenv('PATH'),
            'KANDOO_CONFIG' => Config::defaultPath()], $extraEnv);
        $command = array_merge([PHP_BINARY, dirname(__DIR__, 2).'/bin/preflight.php'], $arguments);
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $this->assertIsResource($process, 'preflight CLI must start');
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        return [proc_close($process), $output, $error];
    }

    public function testPassesOnAHealthyInstallationAndPrintsNoSecret(): void
    {
        [$status, $output, $error] = $this->runCli([]);
        $this->assertSame(0, $status, $output.$error);
        $this->assertStringContainsString('PREFLIGHT PASS', $output);
        foreach (['php', 'config', 'config_location', 'web_root', 'no_dumps_in_web_root', 'database', 'migrations', 'tables'] as $check) {
            $this->assertMatchesRegularExpression('/^PASS\s+'.$check.':/m', $output, 'check '.$check);
        }
        $this->assertStringContainsString('Passing preflight is not deploy approval', $output);
        // The backup directory is only checked when the operator names it.
        $this->assertStringNotContainsString('backup_dir', $output, 'no backup check without --backup-dir');
        // No configured secret may surface: not the DB password, not the OTP pepper.
        $secret = (string) (self::$config['db']['pass'] ?? '');
        if ($secret !== '') { $this->assertStringNotContainsString($secret, $output.$error, 'database password leaked'); }
        $pepper = (string) (self::$config['customer_auth']['otp_pepper'] ?? '');
        if ($pepper !== '') { $this->assertStringNotContainsString($pepper, $output.$error, 'OTP pepper leaked'); }
    }

    public function testStrictModeTurnsAnExistingWarningIntoFailure(): void
    {
        [$lenient, $output] = $this->runCli(['--json']);
        $this->assertSame(0, $lenient, $output);
        $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('PASS', $report['status']);
        $this->assertNotEmpty($report['checks']);
        if ((int) $report['warn'] === 0) {
            $this->markTestSkipped('CI configuration has no warnings to gate on');
        }
        [$status, $strictOutput, $error] = $this->runCli(['--strict']);
        $this->assertSame(1, $status, 'strict mode must fail while a warning remains: '.$strictOutput.$error);
        $this->assertStringContainsString('PREFLIGHT FAIL (0 fail', $strictOutput);
    }

    /** A backup directory inside public/ is the runbook's most expensive mistake: every archive is downloadable. */
    public function testBackupDirectoryInsideTheWebRootIsAFailure(): void
    {
        $root = sys_get_temp_dir().'/kandoo-preflight-bk-'.bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($root.'/public/backups', 0700, true));
        $config = (string) file_get_contents(Config::defaultPath());
        try {
            file_put_contents($root.'/public/index.php', "<?php echo 'ok';");
            file_put_contents($root.'/config.php', $config);
            chmod($root.'/config.php', 0600);
            [$status, $output, $error] = $this->runCli(['--backup-dir='.$root.'/public/backups'],
                ['KANDOO_APP_ROOT' => $root, 'KANDOO_CONFIG' => $root.'/config.php']);
            $this->assertSame(1, $status, 'a backup directory in the web root must fail: '.$output.$error);
            $this->assertMatchesRegularExpression('/^FAIL\s+backup_dir:.*INSIDE the web root/m', $output);
            // …and the same directory outside the tree passes, so the check is not just "always red".
            $outside = sys_get_temp_dir().'/kandoo-preflight-safe-'.bin2hex(random_bytes(6));
            $this->assertTrue(mkdir($outside, 0700));
            try {
                [$status, $output, $error] = $this->runCli(['--backup-dir='.$outside],
                    ['KANDOO_APP_ROOT' => $root, 'KANDOO_CONFIG' => $root.'/config.php']);
                $this->assertMatchesRegularExpression('/^PASS\s+backup_dir:/m', $output, 'outside tree: '.$output.$error);
            } finally {
                rmdir($outside);
            }
        } finally {
            @unlink($root.'/config.php');
            @unlink($root.'/public/index.php');
            @rmdir($root.'/public/backups');
            @rmdir($root.'/public');
            @rmdir($root);
        }
    }

    /**
     * The kernel hides throwables and logs nothing (§6.6) — a property that only holds while PHP
     * itself is quiet. With display_errors on, a fatal prints paths and code into the response, and
     * with log_errors off a PHP-level failure leaves no record anywhere. Production must refuse the
     * first outright; both must be visible in the report.
     */
    public function testPhpRuntimeExposureIsCheckedAgainstProduction(): void
    {
        $config = static::$config;
        $config['env'] = 'production';
        $config['base_url'] = 'https://invoice.TEST-example.invalid';
        // Config::validate refuses the bypass outside development/testing; the CI config sets it.
        unset($config['replication_auth_bypass']);
        $directory = sys_get_temp_dir().'/kandoo-preflight-prod-'.bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($directory, 0700));
        $configPath = $directory.'/config.php';
        try {
            file_put_contents($configPath, "<?php\nreturn ".var_export($config, true).";\n");
            chmod($configPath, 0600);
            $env = array_merge($_ENV, ['PATH' => (string) getenv('PATH'), 'KANDOO_CONFIG' => $configPath,
                'KANDOO_APP_ROOT' => dirname(__DIR__, 2)]);
            $command = [PHP_BINARY, '-d', 'display_errors=1', '-d', 'expose_php=1', '-d', 'log_errors=0',
                dirname(__DIR__, 2).'/bin/preflight.php'];
            $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
            $this->assertIsResource($process, 'preflight CLI must start');
            fclose($pipes[0]);
            $output = (string) stream_get_contents($pipes[1]);
            $error = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]);
            $status = proc_close($process);
            $this->assertSame(1, $status, 'display_errors in production must fail the preflight: '.$output.$error);
            $this->assertMatchesRegularExpression('/^FAIL\s+display_errors:/m', $output);
            $this->assertMatchesRegularExpression('/^WARN\s+log_errors:/m', $output);
            $this->assertMatchesRegularExpression('/^WARN\s+expose_php:/m', $output);
        } finally {
            @unlink($configPath);
            @rmdir($directory);
        }
    }

    public function testConfigInsideTheWebRootIsAFailure(): void
    {
        $directory = sys_get_temp_dir().'/kandoo-preflight-'.bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($directory.'/public', 0700, true));
        try {
            file_put_contents($directory.'/public/index.php', "<?php echo 'ok';");
            file_put_contents($directory.'/public/config.php', '<?php return [];');
            [$status, $output, $error] = $this->runCli([], ['KANDOO_APP_ROOT' => $directory,
                'KANDOO_CONFIG' => $directory.'/public/config.php']);
            $this->assertSame(1, $status, 'planted config.php must fail the preflight: '.$output.$error);
            $this->assertMatchesRegularExpression('/^FAIL\s+web_root:/m', $output);
            $this->assertMatchesRegularExpression('/^FAIL\s+config_location:.*INSIDE the web root/m', $output);
        } finally {
            @unlink($directory.'/public/index.php');
            @unlink($directory.'/public/config.php');
            @rmdir($directory.'/public');
            @rmdir($directory);
        }
    }
}
