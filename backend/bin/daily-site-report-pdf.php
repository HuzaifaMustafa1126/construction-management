<?php

// Private CLI worker. All authority is established by the parent; no database reads.
use App\Services\DailySiteReportPdfImageResolver;
use App\Services\DailySiteReportPdfPageNumbers;
use App\Services\DailySiteReportPdfWorkspace;
use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

if (PHP_SAPI !== 'cli' || $argc !== 2 || realpath($argv[1]) !== $argv[1]) {
    exit(1);
}
$workspace = $argv[1];
$resultPath = $workspace.DIRECTORY_SEPARATOR.'result.json';
$result = ['status' => 503];
$reserve = str_repeat(' ', 65536);
register_shutdown_function(static function () use (&$reserve, $resultPath): void {
    $reserve = null;
    $error = error_get_last();
    if ($error && $error['type'] === E_ERROR && str_contains($error['message'], 'Allowed memory size')) {
        @file_put_contents($resultPath, '{"status":422}');
    }
});
try {
    // Override bootstrap environment for this child only; no shared cache or database.
    foreach (['APP_CONFIG_CACHE' => $workspace.DIRECTORY_SEPARATOR.'config-cache.php',
        'LARAVEL_STORAGE_PATH' => $workspace, 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:',
        'DB_URL' => '(null)', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync'] as $key => $value) {
        putenv($key.'='.$value);
        $_ENV[$key] = $_SERVER[$key] = $value;
    }
    require dirname(__DIR__).'/vendor/autoload.php';
    $app = require dirname(__DIR__).'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $inputPath = $workspace.DIRECTORY_SEPARATOR.'input.json';
    $input = json_decode(file_get_contents($inputPath), true, 512, JSON_THROW_ON_ERROR);
    $limits = $input['limits'];
    config(['daily_site_report_pdf.limits' => $limits, 'filesystems.disks.local.root' => $input['local_root'],
        'view.compiled' => $workspace, 'dompdf.public_path' => $workspace,
        'dompdf.options.chroot' => [$workspace, base_path('vendor/dompdf/dompdf/lib/fonts')],
        'dompdf.options.temp_dir' => $workspace, 'dompdf.options.font_dir' => $workspace, 'dompdf.options.font_cache' => $workspace]);
    $start = hrtime(true);
    $images = app(DailySiteReportPdfImageResolver::class)->prepareSnapshot($input['images'], $workspace);
    $imageMs = (hrtime(true) - $start) / 1e6;
    abort_if(DailySiteReportPdfWorkspace::bytes($workspace) > $limits['workspace_bytes'], 422);
    $start = hrtime(true);
    $pdf = app('dompdf.wrapper')->loadView('pdf.daily-site-report', $input['data'] + ['photos' => $images['photos']]);
    $pdf->render();
    DailySiteReportPdfPageNumbers::apply($pdf->getDomPDF());
    $bytes = $pdf->output();
    abort_if(strlen($bytes) > $limits['pdf_bytes'] || DailySiteReportPdfWorkspace::bytes($workspace) + strlen($bytes) > $limits['workspace_bytes'], 422);
    $path = $workspace.DIRECTORY_SEPARATOR.'report.pdf';
    abort_unless(file_put_contents($path, $bytes) === strlen($bytes), 503);
    $result = ['status' => 200, 'image_ms' => $imageMs, 'render_ms' => (hrtime(true) - $start) / 1e6,
        'pages' => $pdf->getDomPDF()->getCanvas()->get_page_count(), 'php_peak_bytes' => memory_get_peak_usage(true),
        'normalized_pixels' => $images['pixels'], 'normalized_bytes' => $images['bytes'], 'pdf_bytes' => strlen($bytes)];
} catch (HttpExceptionInterface $exception) {
    $result = ['status' => $exception->getStatusCode() === 422 ? 422 : 503];
} catch (Throwable) {
    $result = ['status' => 503];
}
file_put_contents($resultPath, json_encode($result, JSON_THROW_ON_ERROR));
