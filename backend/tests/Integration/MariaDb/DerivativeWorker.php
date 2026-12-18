<?php

use App\Jobs\GenerateSitePhotoDerivatives;
use App\Models\SitePhotoDerivative;
use App\Services\SitePhotoImageProcessor;
use App\Support\Tenancy\TenantContext;

function runDerivativeWorker($app, $db, $server, $prefix, $side, array $job): void
{
    config(['site_photos.derivatives_enabled' => true, 'queue.connections.database.connection' => 'mysql',
        'queue.connections.database.table' => 'jobs', 'queue.connections.database.retry_after' => 90]);
    file_put_contents($prefix.$side.'.connection', (string) $server->cid);
    $tenant = $app->make(TenantContext::class);
    $processor = new class($db, $job, $prefix, $side) extends SitePhotoImageProcessor
    {
        public array $outputs = [];

        public array $variants = [];

        public function __construct(private $db, private array $job, private string $prefix, private string $side) {}

        public function process(string $originalPath, array $outputDirectories): array
        {
            if ($this->db->transactionLevel() !== 0) {
                throw new RuntimeException('GD ran inside a transaction.');
            }
            $this->variants = array_keys($outputDirectories);
            $failure = $this->job['processor_failure'] ?? null;
            $results = parent::process($originalPath, $failure ? array_diff_key($outputDirectories, ['preview' => true]) : $outputDirectories);
            if ($failure && isset($outputDirectories['preview'])) {
                $results['preview'] = ['failure_code' => $failure];
            }
            $this->outputs = array_column($results, 'path');
            file_put_contents($this->prefix.$this->side.'.generated', json_encode($this->outputs, JSON_THROW_ON_ERROR));
            if ($this->job['pause_generated'] ?? false) {
                waitFor(fn () => ready($this->prefix.'.continue'), 'generated output release', 60);
            }

            return $results;
        }
    };
    $app->instance(SitePhotoImageProcessor::class, $processor);
    if ($job['publication_fault'] ?? false) {
        SitePhotoDerivative::saved(function () {
            throw new RuntimeException('Injected publication rollback.');
        });
    }
    if ($job['cleanup_read_fault'] ?? false) {
        $db->beforeExecuting(function ($sql) {
            if (str_contains(strtolower($sql), 'select exists') && str_contains($sql, 'site_photo_derivatives') && str_contains($sql, 'path')) {
                throw new RuntimeException('Injected unavailable writer reference check.');
            }
        });
    }
    $status = 200;
    $output = '';
    try {
        switch ($job['derivative_operation']) {
            case 'generate':
                $generation = new GenerateSitePhotoDerivatives(...$job['arguments']);
                $generation->handle($tenant, $processor);
                if (isset($job['next_arguments'])) {
                    if ($tenant->hasCompany()) {
                        throw new RuntimeException('Tenant leaked between jobs.');
                    }
                    (new GenerateSitePhotoDerivatives(...$job['next_arguments']))->handle($tenant, $processor);
                }
                break;
            case 'reconcile':
                $snapshot = fn () => [$db->table('site_photo_derivatives')->orderBy('id')->get()->toJson(), $db->table('jobs')->orderBy('id')->get()->toJson(), collect(Storage::disk('local')->allFiles())->mapWithKeys(fn ($path) => [$path => hash('sha256', Storage::disk('local')->get($path))])->all()];
                $before = $snapshot();
                $status = Artisan::call('site-photos:reconcile-derivatives', $job['options']) === 0 ? 200 : 500;
                $output = Artisan::output();
                if ($snapshot() !== $before) {
                    throw new RuntimeException('Reconciliation modified database or files.');
                }
                break;
            case 'backfill':
                $status = Artisan::call('site-photos:backfill-derivatives', $job['options']) === 0 ? 200 : 500;
                $output = Artisan::output();
                break;
            case 'queue':
                // Never reserve unrelated jobs, even on the dedicated queue.
                $rows = $db->table('jobs')->where('queue', GenerateSitePhotoDerivatives::QUEUE)->get();
                if ($rows->count() !== 1 || (int) $rows->first()->id !== $job['job_id']
                    || json_decode($rows->first()->payload, true)['displayName'] !== $job['display_name']) {
                    throw new RuntimeException('Unexpected dedicated queue contents.');
                }
                $status = Artisan::call('queue:work', ['connection' => 'database', '--queue' => GenerateSitePhotoDerivatives::QUEUE,
                    '--once' => true, '--sleep' => 0, '--timeout' => 30, '--tries' => 3]) === 0 ? 200 : 500;
                $output = Artisan::output();
                if ((int) config('queue.connections.database.retry_after') !== 90 || GenerateSitePhotoDerivatives::TIMEOUT !== 30) {
                    throw new RuntimeException('Unexpected worker settings.');
                }
                $probe = imagecreatetruecolor(8, 8);
                foreach (['jpeg', 'png', 'webp'] as $codec) {
                    $file = $prefix.'.'.$codec;
                    $encode = 'image'.$codec;
                    $decode = 'imagecreatefrom'.$codec;
                    if (! $encode($probe, $file) || ! $decode($file) instanceof GdImage) {
                        throw new RuntimeException('Codec round trip failed.');
                    }
                    unlink($file);
                }
                break;
            default:
                throw new RuntimeException('Unknown derivative operation.');
        }
    } catch (Throwable $exception) {
        $status = 500;
        $output = $exception->getMessage();
    }
    $result = ['status' => $status, 'cid' => $server->cid, 'outputs' => $processor->outputs,
        'variants' => $processor->variants, 'tenant_cleared' => ! $tenant->hasCompany(), 'output' => $output,
        'runtime' => ['binary' => PHP_BINARY, 'ini' => php_ini_loaded_file(), 'gd' => gd_info(),
            'exif' => extension_loaded('exif'), 'fileinfo' => extension_loaded('fileinfo'),
            'pcntl' => extension_loaded('pcntl'), 'memory' => ini_get('memory_limit')]];
    file_put_contents($prefix.$side.'.result.tmp', json_encode($result, JSON_THROW_ON_ERROR));
    rename($prefix.$side.'.result.tmp', $prefix.$side.'.result');
}
