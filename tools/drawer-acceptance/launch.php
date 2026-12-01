<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;

const ACCEPTANCE_ENV = 'drawer_acceptance';
const ACCEPTANCE_SCHEMA = 'construction_drawer_acceptance';

function pathKey(string $path): string
{
    return strtolower(str_replace('\\', '/', $path));
}

function requireDirectory(string $path, string $expected): string
{
    $resolved = realpath($path);
    if ($resolved === false || !is_dir($resolved) || pathKey($resolved) !== pathKey($expected)) {
        throw new RuntimeException('storage-path');
    }

    return $resolved;
}

function rejectReparsePoints(string $root): void
{
    // Check Windows junctions as well as file-system symlinks in the full path.
    $script = '$ErrorActionPreference = "Stop"; $item = Get-Item -Force -LiteralPath '
        ."'".str_replace("'", "''", $root)."'; "
        .'while ($null -ne $item) { '
        .'if ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) { exit 1 }; '
        .'$item = $item.Parent }; exit 0';
    $command = base64_encode(mb_convert_encoding($script, 'UTF-16LE', 'UTF-8'));
    $process = proc_open(
        ['powershell.exe', '-NoProfile', '-NonInteractive', '-EncodedCommand', $command],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        null,
        ['bypass_shell' => true],
    );
    if (!is_resource($process)) {
        throw new RuntimeException('reparse-check');
    }
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException('reparse-check');
    }
}

function setLauncherEnvironment(string $name, string $value): void
{
    putenv("$name=$value");
    $_ENV[$name] = $_SERVER[$name] = $value;
}

$http = PHP_SAPI === 'cli-server';
$diagnostics = fopen('php://stderr', 'wb');
ini_set('display_errors', '0');

try {
    $backend = dirname(__DIR__, 2).'/backend';
    $runtime = __DIR__.'/runtime';
    $storage = $runtime.'/storage';
    $private = $storage.'/app/private';
    $uploads = $runtime.'/upload-tmp';
    $cache = $runtime.'/cache';
    $requestedStorage = getenv('DRAWER_ACCEPTANCE_STORAGE');

    requireDirectory($runtime, $runtime);
    requireDirectory($requestedStorage === false ? $storage : $requestedStorage, $storage);
    requireDirectory($private, $private);
    requireDirectory($uploads, $uploads);
    requireDirectory($cache, $cache);
    requireDirectory((string) ini_get('upload_tmp_dir'), $uploads);
    if (!is_writable($uploads) || !is_writable($private)) {
        throw new RuntimeException('storage-permissions');
    }
    $checkedPaths = [$private, $uploads, $cache];
    if ($http) {
        $documentRoot = $runtime.'/www';
        requireDirectory((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), $documentRoot);
        $checkedPaths[] = $documentRoot;
    }
    foreach ($checkedPaths as $path) {
        rejectReparsePoints($path);
    }
    $normal = realpath($backend.'/storage/app/private');
    if ($normal === false || str_starts_with(pathKey($private).'/', pathKey($normal).'/')
        || str_starts_with(pathKey($normal).'/', pathKey($private).'/')) {
        throw new RuntimeException('normal-storage-overlap');
    }

    $environmentFile = $runtime.'/.env.drawer_acceptance';
    if (!is_file($environmentFile) || pathKey((string) realpath($environmentFile)) !== pathKey($environmentFile)
        || is_link($environmentFile)) {
        throw new RuntimeException('environment-file');
    }
    setLauncherEnvironment('APP_ENV', ACCEPTANCE_ENV);
    foreach (['CONFIG', 'SERVICES', 'PACKAGES', 'ROUTES', 'EVENTS'] as $kind) {
        $path = $cache.'/'.strtolower($kind).'.php';
        if (is_link($path) || (file_exists($path) && pathKey((string) realpath($path)) !== pathKey($path))) {
            throw new RuntimeException('cache-path');
        }
        setLauncherEnvironment('APP_'.$kind.'_CACHE', $path);
    }

    require $backend.'/vendor/autoload.php';
    $app = require $backend.'/bootstrap/app.php';
    $app->useEnvironmentPath($runtime)->loadEnvironmentFrom('.env.drawer_acceptance');
    $app->useStoragePath($storage);
    $app->addAbsoluteCachePathPrefix(substr($cache, 0, 3));
    if (pathKey($app->getCachedConfigPath()) !== pathKey($cache.'/config.php') || $app->configurationIsCached()) {
        throw new RuntimeException('configuration-cache');
    }

    $app->afterBootstrapping(LoadConfiguration::class, static function ($app): void {
        $config = $app['config'];
        $default = $config->get('database.default');
        $database = $config->get("database.connections.$default", []);
        if ($config->get('app.env') !== ACCEPTANCE_ENV) {
            throw new RuntimeException('application-environment');
        }
        if (($database['database'] ?? null) !== ACCEPTANCE_SCHEMA || !empty($database['url'])) {
            throw new RuntimeException('database-configuration');
        }
    });
    $app->make(Kernel::class)->bootstrap();
    if (!$app->environment(ACCEPTANCE_ENV) || $app['config']->get('app.env') !== ACCEPTANCE_ENV
        || $app->make('config_loaded_from_cache')) {
        throw new RuntimeException('application-environment');
    }

    requireDirectory($app->storagePath(), $storage);
    requireDirectory((string) $app['config']->get('filesystems.disks.local.root'), $private);
    if ($app['config']->get('filesystems.disks.local.driver') !== 'local') {
        throw new RuntimeException('filesystem-driver');
    }

    $connection = $app['db']->connection();
    $settings = $connection->getConfig();
    if (!in_array($settings['driver'] ?? null, ['mysql', 'mariadb'], true)
        || ($settings['database'] ?? null) !== ACCEPTANCE_SCHEMA
        || ($settings['host'] ?? null) !== '127.0.0.1'
        || (int) ($settings['port'] ?? 0) !== 3306
        || !empty($settings['unix_socket']) || isset($settings['read']) || isset($settings['write'])) {
        throw new RuntimeException('database-configuration');
    }
    $database = $connection->selectOne('SELECT DATABASE() AS db, VERSION() AS version, @@port AS port', [], false);
    if ($database?->db !== ACCEPTANCE_SCHEMA || stripos($database->version, 'MariaDB') === false
        || (int) $database->port !== 3306) {
        throw new RuntimeException('database-connection');
    }

    fwrite($diagnostics, ($http ? 'HTTP' : 'CLI').' preflight OK: '.json_encode([
        'environment' => $app->environment(),
        'database' => $database->db,
        'storage' => $storage,
        'local_disk' => $private,
        'upload_tmp_dir' => $uploads,
        'cached_configuration' => false,
    ], JSON_THROW_ON_ERROR).PHP_EOL);
} catch (Throwable $error) {
    $reason = get_class($error) === RuntimeException::class
        && preg_match('/^[a-z-]+$/D', $error->getMessage())
        ? $error->getMessage() : 'bootstrap-or-connection';
    fwrite($diagnostics, 'Drawer acceptance preflight rejected: '.$reason.PHP_EOL);
    if (!$http) {
        exit(1);
    }
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Acceptance environment unavailable.';
    return;
}

if ($http) {
    if (getenv('DRAWER_ACCEPTANCE_SERVE') === '1') {
        $app->handleRequest(Request::capture());
    } else {
        http_response_code(204);
    }
}
