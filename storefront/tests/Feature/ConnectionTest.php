<?php

namespace Tests\Feature;

use App\Providers\StoreProvider;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

/** DB_PERSISTENT: the connection to the database stays open for the next request */
class ConnectionTest extends TestCase
{
    public function test_times_are_in_utc_as_magento_writes_them(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            // the columns have no time zone there
            $this->assertStringContainsString('without time zone', collect(DB::getSchemaBuilder()->getColumns('sales_order'))->firstWhere('name', 'created_at')['type']);

            return;
        }
        $this->assertSame('+00:00', DB::scalar('select @@session.time_zone'));
    }

    public function test_it_is_on_for_postgres_and_off_for_mysql_until_somebody_decides()
    {
        foreach ([null, ''] as $nothing) {
            $this->assertTrue((new StoreProvider($this->app))->isPersistent('pgsql', $nothing));
            $this->assertFalse((new StoreProvider($this->app))->isPersistent('mysql', $nothing));
        }
        $this->assertFalse((new StoreProvider($this->app))->isPersistent('pgsql', false));
        $this->assertFalse((new StoreProvider($this->app))->isPersistent('pgsql', 'off'));
        $this->assertTrue((new StoreProvider($this->app))->isPersistent('mysql', true));
        $this->assertTrue((new StoreProvider($this->app))->isPersistent('mysql', 'on'));
    }

    public function test_the_setting_reaches_the_connection()
    {
        $options = 'database.connections.'.config('database.default').'.options';
        foreach ([true, false] as $wanted) {
            config(['store.persistent' => $wanted, $options => []]);
            (new StoreProvider($this->app))->register();
            $this->assertSame($wanted, config($options)[PDO::ATTR_PERSISTENT] ?? false);
        }
    }

    public function test_redis_has_databases_of_the_store_alone()
    {
        $this->assertSame([10, 11], [config('database.redis.cache.database'), config('database.redis.default.database')]);
        config(['store.redis' => ['cache' => 5, 'default' => 6]]);
        (new StoreProvider($this->app))->register();
        $this->assertSame([5, 6], [config('database.redis.cache.database'), config('database.redis.default.database')]);
    }

    /** A request that has died in the middle of its work must not give it to the next visitor */
    public function test_an_open_transaction_does_not_come_to_the_next_request()
    {
        $path = 'laragento/test/'.uniqid();
        $first = $this->connect();
        $server = $this->server($first);
        $first->beginTransaction();
        $first->table('core_config_data')->insert(['scope' => 'default', 'scope_id' => 0, 'path' => $path, 'value' => '1']);
        // the end of the request without commit and without rollback
        DB::purge('next');
        unset($first);

        $second = $this->connect();
        $this->assertSame($server, $this->server($second), 'It must be the same connection, or the test checks nothing');
        $this->assertFalse($second->getPdo()->inTransaction());
        $this->assertFalse($second->table('core_config_data')->where('path', $path)->exists());
        DB::purge('next');
    }

    private function connect(): Connection
    {
        $params = config('database.connections.'.config('database.default'));
        config(['database.connections.next' => ['options' => [PDO::ATTR_PERSISTENT => true] + ($params['options'] ?? [])] + $params]);

        return DB::connection('next');
    }

    private function server(Connection $connection): int
    {
        return (int) $connection->scalar($connection->getDriverName() === 'pgsql' ? 'select pg_backend_pid()' : 'select connection_id()');
    }
}
