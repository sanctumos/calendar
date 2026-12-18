<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Integration;

use GuzzleHttp\Client;
use SanctumCalendar\Tests\TestCase;
use Symfony\Component\Process\Process;

final class HealthApiTest extends TestCase
{
    private ?Process $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
        parent::tearDown();
    }

    private function start(string $dbPath): Client
    {
        $port = random_int(40001, 60000);
        $this->server = new Process(
            [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', __DIR__ . '/../../../public'],
            null,
            ['CALENDAR_DB_PATH' => $dbPath]
        );
        $this->server->start();
        $client = new Client(['base_uri' => "http://127.0.0.1:$port", 'http_errors' => false, 'timeout' => 5]);
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            try {
                $client->get('/api/health.php');
                return $client;
            } catch (\Throwable) {
                usleep(100000);
            }
        }
        $this->fail('server did not start');
    }

    public function testHealthOk(): void
    {
        $client = $this->start($this->tmpDir . '/health.db');
        $res = $client->get('/api/health.php');
        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringContainsString('application/json', $res->getHeaderLine('Content-Type'));
        $this->assertSame('nosniff', $res->getHeaderLine('X-Content-Type-Options'));
        $this->assertSame('SAMEORIGIN', $res->getHeaderLine('X-Frame-Options'));
        $this->assertSame('same-origin', $res->getHeaderLine('Referrer-Policy'));
        $this->assertSame('no-store', $res->getHeaderLine('Cache-Control'));
        $j = json_decode((string)$res->getBody(), true);
        $this->assertTrue($j['success']);
        $this->assertSame('ok', $j['status']);
        $this->assertSame('ok', $j['db']);
        $this->assertSame('1.0.0', $j['version']);
        $this->assertSame('ok', $j['data']['status']);
        $this->assertSame('ok', $j['data']['db']);
        $this->assertSame('1.0.0', $j['data']['version']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $j['data']['time_utc']);
    }

    public function testHealthReports503WhenDbUnavailable(): void
    {
        // A directory path cannot be opened as a SQLite database.
        $client = $this->start($this->tmpDir);
        $res = $client->get('/api/health.php');
        $this->assertSame(503, $res->getStatusCode());
        $j = json_decode((string)$res->getBody(), true);
        $this->assertFalse($j['success']);
        $this->assertSame('error', $j['db']);
    }
}
