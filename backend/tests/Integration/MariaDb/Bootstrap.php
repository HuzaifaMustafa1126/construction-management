<?php

use Illuminate\Contracts\Console\Kernel;
use Spatie\Activitylog\Models\Activity;

function bootstrapMariaDb(string $directory): array
{
    $schema = 'construction_management_s5_testing';
    if (getenv('S5_MARIADB_OPT_IN') !== '1' || getenv('APP_ENV') !== 'testing'
        || getenv('DB_DATABASE') !== $schema || getenv('DB_CONNECTION') !== 'mysql'
        || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_PORT') !== '3306'
        || getenv('DB_URL') || getenv('DB_SOCKET') || ! getenv('DB_USERNAME')) {
        throw new RuntimeException('Explicit opt-in and isolated loopback configuration are required.');
    }

    $temp = realpath(sys_get_temp_dir());
    $actualDirectory = realpath($directory);
    if ($temp === false || $actualDirectory === false
        || dirname($actualDirectory) !== $temp || ! preg_match('/^s5-mariadb-[a-f0-9]{24}$/D', basename($actualDirectory))) {
        throw new RuntimeException('The worker directory must be an isolated temporary directory.');
    }

    foreach ([
        'LARAVEL_STORAGE_PATH' => $actualDirectory.'/storage',
        'CACHE_STORE' => 'array',
        'SESSION_DRIVER' => 'array',
        'QUEUE_CONNECTION' => 'sync',
        'DB_QUEUE_CONNECTION' => 'mysql',
        'DB_QUEUE_TABLE' => 'jobs',
        'DB_QUEUE_RETRY_AFTER' => '90',
        'ACTIVITY_LOGGER_ENABLED' => 'true',
        'ACTIVITY_LOGGER_DB_CONNECTION' => 'mysql',
        'SITE_PHOTO_DERIVATIVES_ENABLED' => 'false',
        'MAIL_MAILER' => 'array',
        'FILESYSTEM_DISK' => 'local',
        'APP_DEBUG' => 'false',
        'LOG_CHANNEL' => 'single',
        'APP_KEY' => 'base64:MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=',
    ] as $key => $value) {
        putenv($key.'='.$value);
        $_ENV[$key] = $_SERVER[$key] = $value;
    }

    require_once 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->useEnvironmentPath($actualDirectory);
    if ($app->configurationIsCached()) {
        throw new RuntimeException('Cached Laravel configuration is unsupported.');
    }
    $app->make(Kernel::class)->bootstrap();
    $db = $app['db']->connection();
    if (! $app->environment('testing') || $db->getDriverName() !== 'mysql'
        || $db->getDatabaseName() !== $schema || $db->getConfig('host') !== '127.0.0.1'
        || (int) $db->getConfig('port') !== 3306 || $db->getConfig('url') || $db->getConfig('unix_socket')
        || $db->getConfig('read') || $db->getConfig('write') || (new Activity)->getConnection() !== $db
        || config('queue.connections.database.connection') !== 'mysql'
        || config('queue.connections.database.table') !== 'jobs'
        || config('queue.connections.database.retry_after') !== 90
        || config('filesystems.default') !== 'local'
        || config('filesystems.disks.local.root') !== storage_path('app/private')
        || config('filesystems.disks.public.root') !== storage_path('app/public')
        || ! str_starts_with(storage_path(), $actualDirectory.'/')) {
        throw new RuntimeException('Resolved Laravel configuration failed isolation.');
    }

    $server = $db->selectOne('SELECT DATABASE() AS db, VERSION() AS version, CONNECTION_ID() AS cid, @@datadir AS datadir');
    $writer = $db->selectOne('SELECT DATABASE() AS db, CONNECTION_ID() AS cid', [], false);
    if ($writer->db !== $schema || $writer->cid !== $server->cid || config('cache.default') !== 'array' || config('session.driver') !== 'array' || ! config('activitylog.enabled')) {
        throw new RuntimeException('Reader, writer or isolated services failed verification.');
    }
    $expectedData = realpath((string) getenv('S5_XAMPP_DATA_DIR'));
    $resolvedData = realpath($server->datadir);
    if ($server->db !== $schema || ! str_contains($server->version, 'MariaDB') || ! $expectedData || ! $resolvedData
        || ! preg_match('~/xampp/mysql/data$~i', str_replace('\\', '/', $expectedData))
        || strcasecmp($resolvedData, $expectedData) !== 0) {
        throw new RuntimeException('Resolved server is not the authorized local XAMPP MariaDB instance.');
    }
    $actual = $db->table('migrations')->orderBy('migration')->pluck('migration')->all();
    $expected = array_map(fn ($path) => basename($path, '.php'), glob('database/migrations/*.php'));
    sort($expected);
    $engines = $db->select("SELECT DISTINCT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'");
    // Pin the ordered basenames independently of the files and the database.
    $inventoryHash = hash('sha256', implode("\n", $expected));
    if (count($expected) !== 56 || $inventoryHash !== 'e37bf941b645848013ab70a2e0c06e6017540d74ad2f569440db45d0c6a27a8e'
        || $actual !== $expected || array_column($engines, 'engine') !== ['InnoDB']) {
        throw new RuntimeException('Expected the complete 56-migration InnoDB testing schema.');
    }

    return [$app, $db, $server];
}

function workerPhp(): array
{
    return getenv('S5_MARIADB_GD') === '1' ? [PHP_BINARY, '-d', 'extension=gd'] : [PHP_BINARY];
}
