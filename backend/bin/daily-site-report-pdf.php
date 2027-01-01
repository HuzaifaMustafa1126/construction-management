<?php

// Private CLI worker. All authority is established by the parent; no database reads.
use App\Services\DailySiteReportPdfIcons;
use App\Services\DailySiteReportPdfImageResolver;
use App\Services\DailySiteReportPdfPageNumbers;
use App\Services\DailySiteReportPdfWorkspace;
use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

if (PHP_SAPI !== 'cli' || $argc !== 4 || realpath($argv[1]) !== $argv[1] || ! preg_match('/\A[a-f0-9]{64}\z/', $argv[2])) {
    exit(1);
}
$workspace = $argv[1];
$result = ['status' => 503];
$reserve = str_repeat(' ', 65536);
register_shutdown_function(static function () use (&$reserve): void {
    $reserve = null;
    $error = error_get_last();
    if ($error && $error['type'] === E_ERROR && str_contains($error['message'], 'Allowed memory size')) {
        fwrite(STDOUT, '{"status":422}');
    }
});
try {
    $inputPath = $workspace.DIRECTORY_SEPARATOR.'input.json';
    $limit = filter_var($argv[3], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => PHP_INT_MAX - 1]]);
    $size = realpath($inputPath) === $inputPath && ! is_link($inputPath) && is_file($inputPath)
        ? @filesize($inputPath)
        : false;
    $manifest = $limit !== false && $size !== false && $size > 0 && $size <= $limit
        ? @file_get_contents($inputPath, length: $size + 1)
        : false;
    if (! is_string($manifest) || strlen($manifest) !== $size || ! hash_equals($argv[2], hash('sha256', $manifest))) {
        throw new RuntimeException('PDF workspace input is unavailable.');
    }
    $input = json_decode($manifest, true, 512, JSON_THROW_ON_ERROR);
    unset($manifest);
    // A path below the script file cannot resolve to a pre-existing config cache.
    // Keep the child isolated from the application's database and storage.
    foreach (['APP_CONFIG_CACHE' => __FILE__.DIRECTORY_SEPARATOR.'config-cache.php',
        'LARAVEL_STORAGE_PATH' => $workspace, 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:',
        'DB_URL' => '(null)', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync'] as $key => $value) {
        putenv($key.'='.$value);
        $_ENV[$key] = $_SERVER[$key] = $value;
    }
    require dirname(__DIR__).'/vendor/autoload.php';
    $app = require dirname(__DIR__).'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $limits = $input['limits'];
    config(['daily_site_report_pdf.limits' => $limits, 'filesystems.disks.local.root' => $input['local_root'],
        'view.compiled' => $workspace, 'dompdf.public_path' => $workspace,
        'dompdf.options.chroot' => [$workspace, base_path('vendor/dompdf/dompdf/lib/fonts')],
        'dompdf.options.temp_dir' => $workspace, 'dompdf.options.font_dir' => $workspace, 'dompdf.options.font_cache' => $workspace]);
    $start = hrtime(true);
    $images = app(DailySiteReportPdfImageResolver::class)->prepareSnapshot($input['images'], $workspace);
    $logo = null;
    $asset = $input['logo'] ?? null;
    if ($asset && ($input['presentation']['settings']['header']['show_logo'] ?? false)) {
        $png = base64_decode($asset['png'], true);
        $pixels = $asset['width'] * $asset['height'];
        if ($png && $limits['normalized_pixels'] >= $images['pixels'] + $pixels
            && $limits['normalized_bytes'] >= $images['bytes'] + strlen($png)
            && DailySiteReportPdfWorkspace::bytes($workspace) + strlen($png) <= $limits['workspace_bytes']) {
            $file = $workspace.DIRECTORY_SEPARATOR.'branding.png';
            DailySiteReportPdfWorkspace::writeNewFile($file, $png);
            $scale = min(32 / $asset['width'], 16 / $asset['height']);
            $logo = ['path' => $file, 'width' => $asset['width'] * $scale, 'height' => $asset['height'] * $scale];
            $images['pixels'] += $pixels;
            $images['bytes'] += strlen($png);
        }
        unset($asset, $png, $input['logo']);
    }
    $imageMs = (hrtime(true) - $start) / 1e6;
    abort_if(DailySiteReportPdfWorkspace::bytes($workspace) > $limits['workspace_bytes'], 422);
    $start = hrtime(true);
    $pdf = app('dompdf.wrapper')->loadView('pdf.daily-site-report', $input['data'] + ['logo' => $logo, 'photos' => $images['photos'], 'presentation' => $input['presentation'] ?? null]);
    DailySiteReportPdfIcons::register($pdf->getDomPDF());
    $pdf->render();
    DailySiteReportPdfPageNumbers::apply($pdf->getDomPDF(), $input['presentation'] ?? null);
    $bytes = $pdf->output();
    abort_if(strlen($bytes) > $limits['pdf_bytes'] || DailySiteReportPdfWorkspace::bytes($workspace) + strlen($bytes) > $limits['workspace_bytes'], 422);
    $path = $workspace.DIRECTORY_SEPARATOR.'report.pdf';
    DailySiteReportPdfWorkspace::writeNewFile($path, $bytes);
    $result = ['status' => 200, 'image_ms' => $imageMs, 'render_ms' => (hrtime(true) - $start) / 1e6,
        'pages' => $pdf->getDomPDF()->getCanvas()->get_page_count(), 'php_peak_bytes' => memory_get_peak_usage(true),
        'normalized_pixels' => $images['pixels'], 'normalized_bytes' => $images['bytes'], 'pdf_bytes' => strlen($bytes),
        'pdf_digest' => hash('sha256', $bytes)];
} catch (HttpExceptionInterface $exception) {
    $result = ['status' => $exception->getStatusCode() === 422 ? 422 : 503];
} catch (Throwable) {
    $result = ['status' => 503];
}
fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR));
