<?php

namespace Laragento;

use Illuminate\Database\Capsule\Manager as Capsule;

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

    /**
     * Connects with the settings of a Magento shop: Laragento\DB::connectMagento('/var/www/shop')
     *
     * @param string $root folder of the shop, the one with app/etc/env.php
     * @param array $params anything that must be different from env.php
     * @return \Illuminate\Database\Capsule\Manager
     */
    public static function connectMagento(string $root, array $params = [])
    {
        return static::connect($params + static::paramsOfMagento($root));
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
        $capsule->addConnection($params);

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
