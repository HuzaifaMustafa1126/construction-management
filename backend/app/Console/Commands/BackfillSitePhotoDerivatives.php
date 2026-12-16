<?php

namespace App\Console\Commands;

use App\Jobs\GenerateSitePhotoDerivatives;
use App\Models\Company;
use App\Models\Project;
use App\Models\SitePhoto;
use App\Models\SitePhotoDerivative;
use App\Services\SitePhotoDerivativeFiles;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class BackfillSitePhotoDerivatives extends Command
{
    protected $signature = 'site-photos:backfill-derivatives
        {--company= : Active company ID}
        {--project= : Optional project ID within the company}
        {--limit= : Maximum photos examined, from 1 to 500}
        {--batch-size=25 : Page size, from 1 to 100}
        {--after-id=0 : Resume after this photo ID}
        {--dry-run : Inspect without preparing or dispatching work}
        {--retry-failed : Retry recognized transient failures}';

    protected $description = 'Prepare bounded site photo derivative backfill and recover abandoned pending work';

    private const MAX_QUEUE_ROWS = 1000;

    private const TRANSIENT = ['source_unreadable', 'storage_write_failed', 'storage_cleanup_failed'];

    private const PERMANENT = [
        'unsupported_format', 'unsupported_animation', 'invalid_image', 'decode_failed',
        'source_size_exceeded', 'dimension_limit_exceeded', 'pixel_limit_exceeded',
    ];

    public function handle(TenantContext $tenant): int
    {
        $tenant->clear();
        try {
            return $this->runBackfill($tenant);
        } catch (Throwable $exception) {
            rescue(fn () => Log::warning('Site photo backfill could not complete.', [
                'failure' => $exception::class,
            ]), report: false);
            $this->error('Site photo backfill could not complete. See operational logs.');

            return self::FAILURE;
        } finally {
            $tenant->clear();
        }
    }

    private function runBackfill(TenantContext $tenant): int
    {
        $companyId = $this->integerOption('company', 1);
        $projectId = $this->option('project') === null ? null : $this->integerOption('project', 1);
        $limit = $this->integerOption('limit', 1, 500);
        $batchSize = $this->integerOption('batch-size', 1, 100);
        $cursor = $this->integerOption('after-id', 0);
        $dryRun = $this->option('dry-run');

        if ($companyId === false || $projectId === false || $limit === false || $batchSize === false || $cursor === false) {
            $this->error('Supply a positive company ID and a limit from 1 to 500. Check the project, batch size, and cursor values.');

            return self::INVALID;
        }
        if (! Schema::hasTable('site_photo_derivatives')) {
            $this->error('The site photo derivative migration must be applied before backfill inspection.');

            return self::FAILURE;
        }
        if (! $dryRun && (! config('site_photos.derivatives_enabled') || DB::transactionLevel() !== 0)) {
            $this->error('Write mode requires enabled derivative processing and an independent transaction boundary.');

            return self::FAILURE;
        }
        $company = Company::query()->where('status', Company::STATUS_ACTIVE)->find($companyId);
        if (! $company) {
            $this->error('Select an existing active company.');

            return self::INVALID;
        }

        return $tenant->run($company, function () use ($companyId, $projectId, $limit, $batchSize, $cursor, $dryRun): int {
            if ($projectId !== null && ! Project::query()->whereKey($projectId)->exists()) {
                $this->error('The project is unavailable in the selected company.');

                return self::INVALID;
            }
            try {
                $queue = GenerateSitePhotoDerivatives::databaseQueue();
            } catch (Throwable) {
                if (! $dryRun) {
                    $this->error('Write mode requires the asynchronous database queue with a safe reservation timeout.');

                    return self::FAILURE;
                }
                $queue = null;
            }
            if (! $dryRun && ! $queue->getDatabase()->getSchemaBuilder()->hasTable(config('queue.connections.database.table'))) {
                $this->error('The configured database jobs table is unavailable.');

                return self::FAILURE;
            }

            return $this->scan($companyId, $projectId, $limit, $batchSize, $cursor, $dryRun, $queue);
        });
    }

    private function integerOption(string $name, int $minimum, int $maximum = PHP_INT_MAX): int|false
    {
        return filter_var($this->option($name), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $minimum, 'max_range' => $maximum],
        ]);
    }

    private function scan(int $companyId, ?int $projectId, int $limit, int $batchSize, int $cursor, bool $dryRun, ?DatabaseQueue $queue): int
    {
        $query = SitePhoto::query()->whereHas('project')
            ->when($projectId !== null, fn ($query) => $query->where('project_id', $projectId))->orderBy('id');
        $counts = ['scanned' => 0, 'eligible' => 0, 'skipped' => 0, 'prepared' => 0, 'queued' => 0, 'failures' => 0];
        $reasons = [];
        $reservation = (int) config('queue.connections.database.retry_after');
        $cutoff = now()->subSeconds(max(900, 3 * $reservation + 30 + 120 + GenerateSitePhotoDerivatives::TIMEOUT));
        $exhausted = false;
        while ($counts['scanned'] < $limit) {
            $size = min($batchSize, $limit - $counts['scanned']);
            $photos = (clone $query)->where('id', '>', $cursor)->limit($size)->get();
            foreach ($photos as $photo) {
                $cursor = $photo->id;
                $counts['scanned']++;
                try {
                    $result = $dryRun
                        ? $this->plan($photo, $cutoff, $queue)
                        : $this->prepare($photo, $cutoff, $queue);
                    $counts[$result['variants'] === [] ? 'skipped' : 'eligible']++;
                    if (! $dryRun && $result['variants'] !== []) {
                        $counts['prepared'] += count($result['variants']);
                        $counts[$result['queued'] ? 'queued' : 'failures']++;
                    }
                    foreach ($result['reasons'] as $reason) {
                        $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
                    }
                } catch (Throwable $exception) {
                    $counts['failures']++;
                    rescue(fn () => Log::warning('Site photo backfill candidate could not be prepared.', [
                        'photo_id' => $photo->id, 'company_id' => $companyId, 'failure' => $exception::class,
                    ]), report: false);
                }
            }
            if ($photos->count() < $size) {
                $exhausted = true;

                break;
            }
        }
        $this->line('Mode: '.($dryRun ? 'DRY RUN' : 'EXECUTE'));
        $this->line("Company: $companyId");
        $this->line('Project: '.($projectId ?? 'all within company'));
        foreach (['scanned' => 'Photos scanned', 'eligible' => 'Photos eligible', 'skipped' => 'Photos skipped',
            'prepared' => 'Variants prepared', 'queued' => 'Jobs dispatched', 'failures' => 'Failures'] as $key => $label) {
            $this->line("$label: {$counts[$key]}");
        }
        ksort($reasons);
        foreach ($reasons as $reason => $count) {
            $this->line("Skip reason $reason: $count");
        }
        $this->line("Resume cursor: $cursor");
        // Probe only for a later ID without examining another candidate.
        $exhausted = $exhausted || ! (clone $query)->where('id', '>', $cursor)->exists();
        $this->line('Scan exhausted: '.($exhausted ? 'yes' : 'no'));

        return $counts['failures'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function prepare(SitePhoto $snapshot, \DateTimeInterface $cutoff, DatabaseQueue $queue): array
    {
        $queued = false;
        $result = DB::transaction(function () use ($snapshot, $cutoff, $queue, &$queued): array {
            $photo = SitePhoto::query()->where('project_id', $snapshot->project_id)->whereHas('project')
                ->lockForUpdate()->find($snapshot->id);
            if (! $photo || ! hash_equals(GenerateSitePhotoDerivatives::identity($snapshot), GenerateSitePhotoDerivatives::identity($photo))) {
                return ['variants' => [], 'reasons' => ['photo_changed']];
            }
            $plan = $this->plan($photo, $cutoff, $queue, lock: true);
            foreach ($plan['variants'] as $variant => $row) {
                $row ??= (new SitePhotoDerivative)->forceFill(['variant' => $variant]);
                $row->forceFill([
                    'status' => SitePhotoDerivative::STATUS_PENDING, 'processing_version' => SitePhotoDerivative::PROCESSING_VERSION,
                    'failure_code' => null, 'path' => null, 'disk' => null, 'mime_type' => null,
                    'size_bytes' => null, 'width' => null, 'height' => null, 'updated_at' => now(),
                ]);
                if ($photo->derivatives()->save($row) === false) {
                    throw new RuntimeException('Site photo derivative preparation failed.');
                }
            }
            if ($plan['variants'] !== []) {
                GenerateSitePhotoDerivatives::forPhoto($photo, array_keys($plan['variants']))
                    ->dispatchAfterCommit(static function (bool $success) use (&$queued): void {
                        $queued = $success;
                    });
            }

            return $plan;
        }, attempts: 3);

        return $result + ['queued' => $queued];
    }

    private function plan(SitePhoto $photo, \DateTimeInterface $cutoff, ?DatabaseQueue $queue, bool $lock = false): array
    {
        $relative = SitePhotoDerivativeFiles::originalPath($photo);
        $original = $relative === null ? null : SitePhotoDerivativeFiles::privatePath($relative);
        $mime = match (pathinfo($relative ?? '', PATHINFO_EXTENSION)) {
            'jpg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => null,
        };
        if ($original === null || $mime !== $photo->mime_type || $photo->file_size < 1
            || ! is_file($original) || ! is_readable($original) || @filesize($original) !== $photo->file_size) {
            return ['variants' => [], 'reasons' => ['original_unusable']];
        }

        $rows = $photo->derivatives()->orderBy('id')->when($lock, fn ($relation) => $relation->lockForUpdate())->get()->keyBy('variant');
        $variants = [];
        $reasons = [];
        foreach (array_keys(SitePhotoDerivativeFiles::EDGES) as $variant) {
            $row = $rows->get($variant);
            $reason = $this->skipReason($photo, $row, $cutoff);
            if ($reason === null) {
                $variants[$variant] = $row;
            } else {
                $reasons[] = $reason;
            }
        }
        if ($variants !== [] && ($queueReason = $this->outstandingWork($photo, $queue)) !== null) {
            return ['variants' => [], 'reasons' => [...$reasons, $queueReason]];
        }

        return ['variants' => $variants, 'reasons' => $reasons];
    }

    private function skipReason(SitePhoto $photo, ?SitePhotoDerivative $row, \DateTimeInterface $cutoff): ?string
    {
        if (! $row) {
            return null;
        }
        if ($row->processing_version > SitePhotoDerivative::PROCESSING_VERSION) {
            return 'newer_version';
        }
        if ($row->status === SitePhotoDerivative::STATUS_FAILED) {
            return match (true) {
                in_array($row->failure_code, self::PERMANENT, true) => 'permanent_failure',
                in_array($row->failure_code, ['gd_unavailable', 'codec_unavailable'], true) => 'worker_runtime_unverified',
                ! in_array($row->failure_code, self::TRANSIENT, true) => 'unknown_failure',
                default => $this->option('retry-failed') ? null : 'retry_failed_required',
            };
        }
        if ($row->status === SitePhotoDerivative::STATUS_PENDING) {
            return $row->updated_at === null || $row->updated_at->greaterThan($cutoff) ? 'recent_or_untracked_pending' : null;
        }

        return SitePhotoDerivativeFiles::ready($photo, $row) ? 'valid_ready' : null;
    }

    private function outstandingWork(SitePhoto $photo, ?DatabaseQueue $queue): ?string
    {
        if ($queue === null) {
            return 'queue_state_uncertain';
        }
        try {
            $rows = $queue->getDatabase()->table(config('queue.connections.database.table'))->useWritePdo()
                ->where('queue', GenerateSitePhotoDerivatives::QUEUE)->orderBy('id')->limit(self::MAX_QUEUE_ROWS + 1)->pluck('payload');
        } catch (Throwable) {
            return 'queue_state_uncertain';
        }
        if ($rows->count() > self::MAX_QUEUE_ROWS) {
            return 'queue_state_uncertain';
        }
        $type = GenerateSitePhotoDerivatives::class;
        $pattern = '~\A'.preg_quote($type, '~').':([1-9][0-9]*):([1-9][0-9]*):([1-9][0-9]*):([1-9][0-9]*)\z~';
        $uncertain = false;
        foreach ($rows as $payload) {
            $data = json_decode($payload, true, 16);
            $name = $data['displayName'] ?? null;
            if (($data['data']['commandName'] ?? null) !== $type || ! is_string($name) || ! preg_match($pattern, $name, $parts)) {
                $uncertain = true;

                continue;
            }
            if ([$parts[1], $parts[2], $parts[3]] === [(string) $photo->company_id, (string) $photo->project_id, (string) $photo->id]) {
                return 'outstanding_job';
            }
        }

        return $uncertain ? 'queue_state_uncertain' : null;
    }
}
