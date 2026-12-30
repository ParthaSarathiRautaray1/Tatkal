<?php

namespace Tests\Feature;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use RuntimeException;
use Tests\TestCase;

/**
 * Bookings are only correct under READ COMMITTED (M03 03.8), so every MySQL connection checks what the server gave it.
 *
 * The rest of the suite runs on SQLite, which has no isolation levels, so these tests talk to the real MySQL
 * from .env (DB_HOST / DB_PORT). They select no database and read no table, and are skipped when MySQL is not running.
 */
class IsolationLevelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $config = $this->mysqlConfig();

        try {
            new PDO("mysql:host={$config['host']};port={$config['port']}", $config['username'], $config['password'], [PDO::ATTR_TIMEOUT => 2]);
        } catch (PDOException $exception) {
            $this->markTestSkipped("MySQL at {$config['host']}:{$config['port']} is not running: {$exception->getMessage()}");
        }
    }

    public function test_the_app_connection_runs_read_committed(): void
    {
        $connection = $this->connect('isolation_app', []);

        $this->assertSame('READ-COMMITTED', $connection->selectOne('select @@session.transaction_isolation as level')->level);
    }

    public function test_a_connection_set_to_repeatable_read_is_refused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('runs REPEATABLE-READ, but bookings need READ COMMITTED');

        $this->connect('isolation_repeatable_read', ['isolation_level' => 'REPEATABLE READ']);
    }

    public function test_a_connection_without_the_setting_gets_the_server_default_and_is_refused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('bookings need READ COMMITTED');

        $this->connect('isolation_missing', ['isolation_level' => null]);
    }

    /**
     * A copy of the app's mysql connection with some settings changed. Connecting runs the check.
     *
     * @param  array<string, mixed>  $changes
     */
    private function connect(string $name, array $changes): Connection
    {
        config(["database.connections.{$name}" => array_merge($this->mysqlConfig(), $changes)]);

        return DB::connection($name);
    }

    /**
     * @return array<string, mixed>
     */
    private function mysqlConfig(): array
    {
        // phpunit.xml sets DB_DATABASE=:memory: for SQLite; no database is needed to ask for the isolation level.
        return array_merge(config('database.connections.mysql'), ['database' => '']);
    }
}
