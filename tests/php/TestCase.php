<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests;

use PDO;
use PHPUnit\Framework\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../public/includes/database.php';
        require_once __DIR__ . '/../../public/includes/security_headers.php';
        $this->tmpDir = sys_get_temp_dir() . '/sanctum-cal-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0775, true);
        putenv('CALENDAR_CRYPTO_KEY');
    }

    protected function tearDown(): void
    {
        calResetDb();
        putenv('CALENDAR_CRYPTO_KEY');
        foreach (glob($this->tmpDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tmpDir);
        parent::tearDown();
    }

    /** Fresh in-memory DB with schema applied. */
    protected function memDb(): PDO
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $db->exec('PRAGMA foreign_keys = ON');
        calEnsureSchema($db);
        return $db;
    }

    /** @return array{0:int,1:string,2:string} exit code, stdout, stderr */
    protected function runCli(array $args, array $env = []): array
    {
        $p = new \Symfony\Component\Process\Process(
            array_merge([PHP_BINARY, __DIR__ . '/../../tools/bootstrap-admin.php'], $args),
            null,
            array_merge(['CALENDAR_DB_PATH' => $this->tmpDir . '/cli.db'], $env)
        );
        $p->run();
        return [$p->getExitCode(), $p->getOutput(), $p->getErrorOutput()];
    }
}
