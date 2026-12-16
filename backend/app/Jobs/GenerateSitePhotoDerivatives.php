<?php

namespace App\Jobs;

use App\Models\Company;
use App\Models\SitePhoto;
use App\Models\SitePhotoDerivative;
use App\Services\SitePhotoImageProcessor;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class GenerateSitePhotoDerivatives implements ShouldQueue
{
    use Queueable;

    private const DISK = 'local';

    private const VARIANT_EDGES = [
        SitePhotoDerivative::VARIANT_THUMBNAIL => 400,
        SitePhotoDerivative::VARIANT_PREVIEW => 1600,
    ];

    private const RETRYABLE = [
        'source_unreadable', 'storage_write_failed', 'storage_cleanup_failed',
    ];

    private const FAILURE_CODES = [
        'source_missing', 'source_unreadable', 'source_size_exceeded', 'unsupported_format',
        'unsupported_animation', 'invalid_image', 'dimension_limit_exceeded', 'pixel_limit_exceeded',
        'gd_unavailable', 'codec_unavailable', 'decode_failed', 'resize_failed', 'encode_failed',
        'output_validation_failed', 'storage_write_failed', 'storage_cleanup_failed',
    ];

    public const QUEUE = 'site-photos';

    public const TIMEOUT = 30;

    public int $tries = 3;

    public int $timeout = self::TIMEOUT;

    public function __construct(
        public readonly int $companyId,
        public readonly int $projectId,
        public readonly int $photoId,
        public readonly int $processingVersion,
        public readonly string $originalIdentity,
    ) {}

    public function backoff(): array
    {
        return [30, 120];
    }

    /** Register one job per uploaded photo inside the original upload transaction. */
    public static function scheduleUploads(iterable $photos): void
    {
        if (! config('site_photos.derivatives_enabled')) {
            return;
        }
        if (! Schema::hasTable('site_photo_derivatives')) {
            rescue(fn () => Log::warning('Site photo derivative schema is unavailable.'), report: false);

            return;
        }

        foreach ($photos as $photo) {
            foreach (array_keys(self::VARIANT_EDGES) as $variant) {
                $derivative = (new SitePhotoDerivative)->forceFill(['variant' => $variant]);
                if ($photo->derivatives()->save($derivative) === false) {
                    throw new RuntimeException('Site photo derivative could not be queued for processing.');
                }
            }

            $job = new self($photo->company_id, $photo->project_id, $photo->id, SitePhotoDerivative::PROCESSING_VERSION, self::identity($photo));
            DB::afterCommit(function () use ($job): void {
                try {
                    $queue = Queue::connection('database');
                    if (! $queue instanceof DatabaseQueue || (int) config('queue.connections.database.retry_after') <= self::TIMEOUT) {
                        throw new RuntimeException('Unsafe site photo derivative queue configuration.');
                    }
                    $queue->pushOn(self::QUEUE, $job);
                } catch (Throwable $exception) {
                    // The original is committed. Leave pending rows for reconciliation.
                    rescue(fn () => Log::warning('Site photo derivative dispatch failed.', [
                        'company_id' => $job->companyId, 'project_id' => $job->projectId,
                        'photo_id' => $job->photoId, 'failure' => $exception::class,
                    ]), report: false);
                }
            });
        }
    }

    public function handle(TenantContext $tenant, SitePhotoImageProcessor $processor): void
    {
        $tenant->clear();
        try {
            if (! config('site_photos.derivatives_enabled') || $this->processingVersion !== SitePhotoDerivative::PROCESSING_VERSION) {
                return;
            }
            $company = Company::query()->where('status', Company::STATUS_ACTIVE)->find($this->companyId);
            if ($company) {
                $tenant->run($company, fn () => $this->process($processor));
            }
        } finally {
            $tenant->clear();
        }
    }

    private function process(SitePhotoImageProcessor $processor): void
    {
        $photo = $this->photo();
        if (! $photo) {
            return;
        }
        $disk = Storage::disk(self::DISK);
        $targets = $photo->derivatives()->where('processing_version', $this->processingVersion)
            ->whereIn('variant', array_keys(self::VARIANT_EDGES))->get()
            ->reject(fn (SitePhotoDerivative $row) => $row->status === SitePhotoDerivative::STATUS_FAILED || $this->ready($row));
        if ($targets->isEmpty()) {
            return;
        }

        $directory = $this->directory();
        $relativePaths = [];
        try {
            $original = $disk->path($photo->storage_path);
            if (! $disk->exists($photo->storage_path)) {
                $results = array_fill_keys($targets->pluck('variant')->all(), ['failure_code' => 'source_missing']);
            } elseif ($this->privatePath($photo->storage_path) === null) {
                $results = array_fill_keys($targets->pluck('variant')->all(), ['failure_code' => 'source_unreadable']);
            } else {
                $disk->makeDirectory($directory);
                $destination = $this->privatePath($directory);
                $results = $destination !== null
                    ? $processor->process($original, array_fill_keys($targets->pluck('variant')->all(), $destination))
                    : array_fill_keys($targets->pluck('variant')->all(), ['failure_code' => 'storage_write_failed']);
            }

            foreach ($results as $variant => $result) {
                $path = $this->attemptPath($result['path'] ?? null);
                if ($path !== null) {
                    $relativePaths[$variant] = $path;
                }
            }
            if ($this->publish($results, $relativePaths)) {
                throw new RuntimeException('Site photo derivatives have retryable failures.');
            }
        } finally {
            foreach ($relativePaths as $path) {
                try {
                    // Use an unscoped primary read so soft deletion cannot hide a committed pointer.
                    if (! DB::table('site_photo_derivatives')->useWritePdo()->where('disk', self::DISK)->where('path', $path)->exists()
                        && $disk->exists($path) && ! $disk->delete($path)) {
                        throw new RuntimeException('Derivative cleanup failed.');
                    }
                } catch (Throwable) {
                    rescue(fn () => Log::warning('Site photo derivative cleanup needs reconciliation.', ['photo_id' => $this->photoId]), report: false);
                }
            }
        }
    }

    private function publish(array $results, array $relativePaths): bool
    {
        try {
            return DB::transaction(function () use ($results, $relativePaths): bool {
                $photo = $this->photo(lock: true);
                if (! $photo) {
                    return false;
                }
                $retry = false;
                foreach ($photo->derivatives()->where('processing_version', $this->processingVersion)
                    ->whereIn('variant', array_keys($results))->orderBy('id')->lockForUpdate()->get() as $row) {
                    if ($this->ready($row)) {
                        continue;
                    }
                    $result = $results[$row->variant];
                    $path = $relativePaths[$row->variant] ?? null;
                    if ($path !== null && $this->validOutput($row->variant, $path, $result)) {
                        $row->forceFill([
                            'disk' => self::DISK, 'path' => $path, 'mime_type' => 'image/webp',
                            'size_bytes' => $result['size_bytes'], 'width' => $result['width'], 'height' => $result['height'],
                            'status' => SitePhotoDerivative::STATUS_READY, 'failure_code' => null,
                        ])->save();

                        continue;
                    }
                    $code = $result['failure_code'] ?? 'output_validation_failed';
                    if (! in_array($code, self::FAILURE_CODES, true)) {
                        $code = 'output_validation_failed';
                    }
                    $pending = in_array($code, self::RETRYABLE, true) && $this->attempts() < $this->tries;
                    $row->forceFill([
                        'disk' => null, 'path' => null, 'mime_type' => null, 'size_bytes' => null, 'width' => null, 'height' => null,
                        'status' => $pending ? SitePhotoDerivative::STATUS_PENDING : SitePhotoDerivative::STATUS_FAILED,
                        'failure_code' => $code,
                    ])->save();
                    $retry = $retry || $pending;
                }

                return $retry;
            }, attempts: 3);
        } catch (Throwable) {
            throw new RuntimeException('Site photo derivative metadata could not be committed.');
        }
    }

    private function photo(bool $lock = false): ?SitePhoto
    {
        $photo = SitePhoto::query()->where('project_id', $this->projectId)->whereHas('project')
            ->when($lock, fn ($query) => $query->lockForUpdate())->find($this->photoId);
        $prefix = "companies/{$this->companyId}/projects/{$this->projectId}/site-photos/";
        if (! $photo || $photo->storage_disk !== self::DISK || ! preg_match('/\A[a-zA-Z0-9_-]+\.(?:jpg|png|webp)\z/', $photo->stored_filename)
            || $photo->storage_path !== $prefix.$photo->stored_filename || ! hash_equals(self::identity($photo), $this->originalIdentity)) {
            return null;
        }

        return $photo;
    }

    private static function identity(SitePhoto $photo): string
    {
        return hash('sha256', json_encode([
            $photo->storage_disk, $photo->storage_path, $photo->stored_filename, $photo->mime_type, $photo->file_size,
        ], JSON_THROW_ON_ERROR));
    }

    private function directory(): string
    {
        return "companies/{$this->companyId}/projects/{$this->projectId}/site-photos/derivatives/{$this->photoId}/{$this->processingVersion}";
    }

    private function privatePath(string $relative): ?string
    {
        $disk = Storage::disk(self::DISK);
        $root = realpath($disk->path(''));
        $target = realpath($disk->path($relative));
        $expected = rtrim($root ?: '', '/\\').DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);

        return $root !== false && $target === $expected ? $target : null;
    }

    private function attemptPath(?string $path): ?string
    {
        if ($path === null || ! preg_match('/\A[0-9a-f]{32}\.webp\z/', basename($path))) {
            return null;
        }
        $relative = $this->directory().'/'.basename($path);

        return $this->privatePath($relative) === $path ? $relative : null;
    }

    private function ready(SitePhotoDerivative $row): bool
    {
        return $row->status === SitePhotoDerivative::STATUS_READY && $row->disk === self::DISK && $row->path !== null
            && $this->validOutput($row->variant, $row->path, $row->attributesToArray());
    }

    private function validOutput(string $variant, string $path, array $result): bool
    {
        $disk = Storage::disk(self::DISK);
        $edge = self::VARIANT_EDGES[$variant];
        $fullPath = $disk->path($path);

        return ($result['variant'] ?? null) === $variant && ($result['processing_version'] ?? null) === $this->processingVersion
            && ($result['mime_type'] ?? null) === 'image/webp'
            && ($result['size_bytes'] ?? 0) > 0 && ($result['width'] ?? 0) > 0 && ($result['height'] ?? 0) > 0
            && max($result['width'], $result['height']) <= $edge
            && $this->attemptPath(realpath($fullPath) ?: null) === $path
            && $disk->size($path) === $result['size_bytes'];
    }
}
