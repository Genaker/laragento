<?php

namespace Tests\Feature;

use InvalidArgumentException;
use Laragento\DB;
use Laragento\Models\CatalogProductEntity;
use Tests\TestCase;

/** Laragento\DB: the models without a Laravel application */
class ConnectionTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/laragento-'.uniqid();
        mkdir($this->root.'/app/etc', recursive: true);
    }

    protected function tearDown(): void
    {
        @unlink($this->root.'/app/etc/env.php');
        rmdir($this->root.'/app/etc');
        rmdir($this->root.'/app');
        rmdir($this->root);
        parent::tearDown();
    }

    public function test_settings_of_magento(): void
    {
        $this->writeEnv(['host' => 'db:3307', 'dbname' => 'shop', 'username' => 'user', 'password' => 'pa$$', 'engine' => 'innodb'], 'm2_');

        $this->assertEquals([
            'driver' => 'mysql', 'host' => 'db', 'port' => 3307, 'database' => 'shop',
            'username' => 'user', 'password' => 'pa$$', 'prefix' => 'm2_',
        ], DB::paramsOfMagento($this->root.'/'));
    }

    public function test_postgres_socket_and_ip_version_6(): void
    {
        $this->writeEnv(['host' => 'db', 'engine' => 'postgresql']);
        $this->assertSame('pgsql', DB::paramsOfMagento($this->root)['driver']);

        $this->writeEnv(['host' => '/run/mysqld/mysqld.sock']);
        $this->assertSame('/run/mysqld/mysqld.sock', DB::paramsOfMagento($this->root)['unix_socket']);

        $this->writeEnv(['host' => '[::1]:3307']);
        $this->assertSame(['::1', 3307], array_values(array_intersect_key(
            array_replace(['host' => '', 'port' => 0], DB::paramsOfMagento($this->root)), ['host' => 1, 'port' => 1]
        )));
    }

    public function test_folder_that_is_not_a_shop(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DB::paramsOfMagento($this->root);
    }

    public function test_models_work_after_connecting(): void
    {
        $this->skipUnlessDatabaseReachable();
        $db = config('database.connections.'.config('database.default'));
        $this->writeEnv([
            'host' => $db['host'].':'.$db['port'], 'dbname' => $db['database'], 'username' => $db['username'],
            'password' => $db['password'], 'engine' => $db['driver'] === 'pgsql' ? 'postgresql' : 'innodb',
        ]);

        $capsule = DB::connectMagento($this->root);

        $this->assertSame($capsule->getConnection(), CatalogProductEntity::query()->getConnection());
        $this->assertGreaterThan(0, CatalogProductEntity::count());
    }

    private function writeEnv(array $connection, string $prefix = ''): void
    {
        $env = ['db' => ['table_prefix' => $prefix, 'connection' => ['default' => $connection]]];
        file_put_contents($this->root.'/app/etc/env.php', '<?php return '.var_export($env, true).';');
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($this->root.'/app/etc/env.php', true);
        }
    }
}
