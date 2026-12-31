<?php

namespace Laragento;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Laragento\Connection\MySqlConnection;
use Laragento\Connection\PostgresConnection;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ResourceConnection;

/**
 * Class DB
 */
class DB
{
    /**
     * @var array
     */
    protected static $baseParams = [
        'driver' => 'mysql',
        'host' => 'localhost',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'prefix' => '',
    ];

    /** The content of Magento's app/etc/env.php; see connectMagento() for a connection with it */
    public static function getMageConfig($path = false) {
        if ($path !== false) {
            return include $path;
        }
        return false;
    }

    /** These parameters are about Laravel, not about the database */
    private const OPTIONS = ['events' => true, 'global' => true, 'log' => true];

    /**
     * Connects to the database of a Magento shop: Laragento\DB::connectMagento('/var/www/shop')
     *
     * Inside this shop, when Magento has started, its open connection is used: both see the same transaction.
     * In any other script, or with settings of the database in $params, a new connection is opened.
     *
     * @param string $root folder of the shop, the one with app/etc/env.php
     * @param array $params anything that must be different from env.php
     * @return \Illuminate\Database\Capsule\Manager
     */
    public static function connectMagento(string $root, array $params = [])
    {
        $env = static::getMageConfig("{$root}/app/etc/env.php");
        if (is_string($env['crypt']['key'] ?? null)) {
            Modules\Tokens::make()->useKey($env['crypt']['key']);
        }
        if (!array_diff_key($params, self::OPTIONS) && static::isInside($root)) {
            return static::useConnection(ObjectManager::getInstance()->get(ResourceConnection::class), $params);
        }

        return static::connect($params + static::paramsOfMagento($root));
    }

    /** Has Magento started in this process, and is it the shop in this folder? */
    private static function isInside(string $root): bool
    {
        if (!defined('BP') || realpath(BP) !== realpath($root) || !class_exists(ObjectManager::class, false)) {
            return false;
        }
        try {
            return (bool) ObjectManager::getInstance();
        } catch (\RuntimeException $e) {
            return false;
        }
    }

    /**
     * Puts the models on a connection that Magento already has
     *
     * @param \Magento\Framework\App\ResourceConnection $resource
     * @param array $params events, global, log
     * @return \Illuminate\Database\Capsule\Manager
     */
    public static function useConnection(ResourceConnection $resource, array $params = [])
    {
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'magento']);
        $capsule->getDatabaseManager()->extend('magento', static function () use ($resource): Connection {
            $magento = $resource->getConnection();
            $pdo = $magento->getConnection();
            $driver = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
            [$class, $database] = match ($driver) {
                'mysql' => [MySqlConnection::class, 'SELECT DATABASE()'],
                'pgsql' => [PostgresConnection::class, 'SELECT current_database()'],
                default => throw new \RuntimeException("Laravel has no queries for the database driver {$driver}"),
            };

            return (new $class($pdo, (string) $magento->fetchOne($database), (string) $resource->getTablePrefix(), [
                'name' => 'default',
                'driver' => $driver,
                'charset' => $driver === 'pgsql' ? 'utf8' : static::$baseParams['charset'],
                'collation' => static::$baseParams['collation'],
            ]))->setMagentoConnection($magento);
        });

        return static::boot($capsule, $params);
    }

    /**
     * Settings of the database from app/etc/env.php, in the form that Laravel needs
     */
    public static function paramsOfMagento(string $root): array
    {
        $file = rtrim($root, '/') . '/app/etc/env.php';
        if (!is_file($file)) {
            throw new \InvalidArgumentException("There is no file {$file}");
        }
        $env = include $file;
        $db = $env['db']['connection']['default'] ?? null;
        if (!is_array($db)) {
            throw new \InvalidArgumentException("There is no default connection in {$file}");
        }
        $isPostgres = str_contains(strtolower((string) ($db['engine'] ?? '')), 'postgres');
        $params = [
            'driver' => $isPostgres ? 'pgsql' : 'mysql',
            'database' => $db['dbname'] ?? '',
            'username' => $db['username'] ?? '',
            'password' => $db['password'] ?? '',
            'prefix' => $env['db']['table_prefix'] ?? '',
        ];
        $host = (string) ($db['host'] ?? 'localhost');
        if (str_starts_with($host, '/')) {
            return $params + ($isPostgres ? ['host' => $host] : ['unix_socket' => $host]);
        }
        // "host:3307", "[::1]:3307" or only the host
        if (preg_match('/^(\[.+\]|[^:]+):(\d+)$/', $host, $parts)) {
            $params['port'] = (int) $parts[2];
            $host = $parts[1];
        } elseif (isset($db['port'])) {
            $params['port'] = (int) $db['port'];
        }

        return $params + ['host' => trim($host, '[]')];
    }

    /**
     * @param array $params
     * @return \Illuminate\Database\Capsule\Manager
     */
    public static function connect(array $params)
    {
        $capsule = new Capsule();

        $params = array_merge(static::$baseParams, $params);
        if ($params['driver'] === 'pgsql' && $params['charset'] === 'utf8mb4') {
            $params['charset'] = 'utf8';
        }
        if (in_array($params['driver'], ['mysql', 'mariadb'], true)) {
            // Magento does the same: MySQL changes the times of its columns "timestamp" to the time zone of the connection
            $params += ['timezone' => '+00:00'];
        }
        $capsule->addConnection($params);

        return static::boot($capsule, $params);
    }

    private static function boot(Capsule $capsule, array $params): Capsule
    {
        if (isset($params['events'])) {
            $capsule->setEventDispatcher(new \Illuminate\Events\Dispatcher());
        }
        if (isset($params['global'])) {
            $capsule->setAsGlobal();
        }

        $capsule->bootEloquent();

        if (isset($params['log'])) {
            $capsule->getConnection()->enableQueryLog();
        }

        return $capsule;
    }
}
