<?php

namespace App\Jobs;

use App\Models\Company;
use App\Models\SitePhoto;
use App\Models\SitePhotoDerivative;
use App\Services\SitePhotoDerivativeFiles;
use App\Services\SitePhotoImageProcessor;
use App\Support\Tenancy\TenantContext;
use Closure;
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
        public readonly ?array $variants = null,
    ) {}

    public function backoff(): array
    {
        return [30, 120];
    }

    public static function forPhoto(SitePhoto $photo, ?array $variants = null): self
    {
        return new self($photo->company_id, $photo->project_id, $photo->id, SitePhotoDerivative::PROCESSING_VERSION, self::identity($photo), $variants);
    }

    public function displayName(): string
    {
        return self::class.":{$this->companyId}:{$this->projectId}:{$this->photoId}:{$this->processingVersion}";
    }

    public static function databaseQueue(): DatabaseQueue
    {
        $queue = Queue::connection('database');
        if (! $queue instanceof DatabaseQueue || (int) config('queue.connections.database.retry_after') <= self::TIMEOUT) {
            throw new RuntimeException('Unsafe site photo derivative queue configuration.');
        }

        return $queue;
    }

    public function dispatchAfterCommit(?Closure $onResult = null): void
    {
        DB::afterCommit(function () use ($onResult): void {
            $queued = false;
            try {
                self::databaseQueue()->pushOn(self::QUEUE, $this);
                $queued = true;
            } catch (Throwable $exception) {
                // The original is committed. Leave pending rows for reconciliation.
                rescue(fn () => Log::warning('Site photo derivative dispatch failed.', [
                    'company_id' => $this->companyId, 'project_id' => $this->projectId,
                    'photo_id' => $this->photoId, 'failure' => $exception::class,
                ]), report: false);
            }
            $onResult?->__invoke($queued);
        });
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
            foreach (array_keys(SitePhotoDerivativeFiles::EDGES) as $variant) {
                $derivative = (new SitePhotoDerivative)->forceFill(['variant' => $variant]);
                if ($photo->derivatives()->save($derivative) === false) {
                    throw new RuntimeException('Site photo derivative could not be queued for processing.');
                }
            }

            self::forPhoto($photo)->dispatchAfterCommit();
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
            ->whereIn('variant', $this->variants ?? array_keys(SitePhotoDerivativeFiles::EDGES))->get()
            ->reject(fn (SitePhotoDerivative $row) => $row->status === SitePhotoDerivative::STATUS_FAILED || SitePhotoDerivativeFiles::ready($photo, $row));
        if ($targets->isEmpty()) {
            return;
        }

        $directory = SitePhotoDerivativeFiles::directory($photo, $this->processingVersion);
        $relativePaths = [];
        try {
            $original = $disk->path($photo->storage_path);
            if (! $disk->exists($photo->storage_path)) {
                $results = array_fill_keys($targets->pluck('variant')->all(), ['failure_code' => 'source_missing']);
            } elseif (SitePhotoDerivativeFiles::privatePath($photo->storage_path) === null) {
                $results = array_fill_keys($targets->pluck('variant')->all(), ['failure_code' => 'source_unreadable']);
            } else {
                $disk->makeDirectory($directory);
                $destination = SitePhotoDerivativeFiles::privatePath($directory);
                $results = $destination !== null
                    ? $processor->process($original, array_fill_keys($targets->pluck('variant')->all(), $destination))
                    : array_fill_keys($targets->pluck('variant')->all(), ['failure_code' => 'storage_write_failed']);
            }

            foreach ($results as $variant => $result) {
                $path = $this->attemptPath($directory, $result['path'] ?? null);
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
                    if (SitePhotoDerivativeFiles::ready($photo, $row)) {
                        continue;
                    }
                    $result = $results[$row->variant];
                    $path = $relativePaths[$row->variant] ?? null;
                    if ($path !== null && ($result['variant'] ?? null) === $row->variant
                        && ($result['processing_version'] ?? null) === $this->processingVersion) {
                        $candidate = clone $row;
                        $candidate->forceFill([
                            'size_bytes' => $result['size_bytes'] ?? null, 'width' => $result['width'] ?? null, 'height' => $result['height'] ?? null,
                            'mime_type' => $result['mime_type'] ?? null,
                            'path' => $path, 'disk' => self::DISK, 'status' => SitePhotoDerivative::STATUS_READY,
                        ]);
                        if (SitePhotoDerivativeFiles::ready($photo, $candidate)) {
                            $candidate->forceFill(['failure_code' => null])->save();

                            continue;
                        }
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
        if (! $photo || SitePhotoDerivativeFiles::originalPath($photo) === null || ! hash_equals(self::identity($photo), $this->originalIdentity)) {
            return null;
        }

        return $photo;
    }

    public static function identity(SitePhoto $photo): string
    {
        return hash('sha256', json_encode([
            $photo->storage_disk, $photo->storage_path, $photo->stored_filename, $photo->mime_type, $photo->file_size,
        ], JSON_THROW_ON_ERROR));
    }

    private function attemptPath(string $directory, ?string $path): ?string
    {
        if ($path === null || ! preg_match('/\A[0-9a-f]{32}\.webp\z/', basename($path))) {
            return null;
        }
        $relative = $directory.'/'.basename($path);

        return SitePhotoDerivativeFiles::privatePath($relative) === $path ? $relative : null;
    }
}
