<?php

namespace App\Console\Commands;

use App\Jobs\GenerateSitePhotoDerivatives;
use App\Models\Company;
use App\Models\Project;
use App\Models\SitePhoto;
use App\Models\SitePhotoDerivative;
use App\Services\SitePhotoDerivativeFiles;
use App\Services\SitePhotoDerivativeQueue;
use App\Support\Tenancy\TenantContext;
use FilesystemIterator;
use Illuminate\Console\Command;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ReconcileSitePhotoDerivatives extends Command
{
    protected $signature = 'site-photos:reconcile-derivatives
        {--company= : Company ID}
        {--project= : Optional project ID within the company}
        {--limit= : Maximum photo directories examined, from 1 to 500}
        {--batch-size=25 : Photo page size, from 1 to 100}
        {--after-id=0 : Resume after this photo ID}
        {--entry-limit=1000 : Maximum directory entries examined, from 1 to 10000}
        {--directory-photo= : Inspect just this photo directory, even without a photo row. Requires a project}';

    protected $description = 'Inspect private site photo derivative references and files without modifying them';

    public function handle(TenantContext $tenant): int
    {
        $tenant->clear();
        try {
            return $this->inspect($tenant);
        } catch (Throwable) {
            $this->error('Reconciliation could not establish a reliable inspection result.');

            return self::FAILURE;
        } finally {
            $tenant->clear();
        }
    }

    private function inspect(TenantContext $tenant): int
    {
        $companyId = $this->integer('company');
        $project = $this->option('project') === null ? null : $this->integer('project');
        $only = $this->option('directory-photo') === null ? null : $this->integer('directory-photo');
        $limit = $this->integer('limit', max: 500);
        $batch = $this->integer('batch-size', max: 100);
        $cursor = $this->integer('after-id', min: 0);
        $entries = $this->integer('entry-limit', max: 10000);
        if (in_array(false, [$companyId, $project, $only, $limit, $batch, $cursor, $entries], true)
            || ($only !== null && ($project === null || $cursor !== 0))) {
            $this->error('Supply a company and bounded numeric options. Inspecting a single directory requires a project and no resume cursor.');

            return self::INVALID;
        }
        $company = Company::query()->useWritePdo()->where('status', Company::STATUS_ACTIVE)->find($companyId);
        if (! $company) {
            $this->error('Select an existing active company.');

            return self::INVALID;
        }
        if (! Schema::hasTable('site_photo_derivatives')) {
            $this->error('Apply the site photo derivative migration before reconciliation.');

            return self::FAILURE;
        }

        return $tenant->run($company, function () use ($companyId, $project, $only, $limit, $batch, $cursor, $entries): int {
            if ($project !== null && ! Project::withTrashed()->useWritePdo()->whereKey($project)->exists()) {
                $this->error('The project is unavailable in the selected company.');

                return self::INVALID;
            }
            if ($only !== null && SitePhoto::withTrashed()->useWritePdo()->whereKey($only)->where('project_id', '<>', $project)->exists()) {
                $this->error('The photo is unavailable in the selected project.');

                return self::INVALID;
            }

            return $this->scan($companyId, $project, $only, $limit, $batch, $cursor, $entries);
        });
    }

    private function integer(string $option, int $min = 1, int $max = PHP_INT_MAX): int|false
    {
        return filter_var($this->option($option), FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
    }

    private function scan(int $company, ?int $project, ?int $only, int $limit, int $batch, int $cursor, int $entries): int
    {
        $counts = array_fill_keys([
            'Directories inspected', 'Entries inspected', 'Derivative files inspected', 'Metadata rows inspected',
            'Referenced usable', 'Referenced invalid', 'Missing referenced files', 'Invalid metadata rows',
            'Retained historical', 'Recently unreferenced', 'Potentially active', 'Stale orphan candidates', 'Unsafe or unknown',
        ], 0);
        $partial = null;
        try {
            $queue = GenerateSitePhotoDerivatives::databaseQueue();
        } catch (Throwable) {
            $queue = null;
        }
        $age = max(3600, 3 * (int) config('queue.connections.database.retry_after') + 30 + 120 + GenerateSitePhotoDerivatives::TIMEOUT);
        $cutoff = time() - $age;
        $query = SitePhoto::withTrashed()->useWritePdo()
            ->whereHas('project', fn ($query) => $query->withTrashed())
            ->when($project !== null, fn ($query) => $query->where('project_id', $project))->orderBy('id');
        while ($counts['Directories inspected'] < $limit) {
            $size = min($batch, $limit - $counts['Directories inspected']);
            $photos = $only === null ? (clone $query)->where('id', '>', $cursor)->limit($size)->get()
                : [(clone $query)->find($only)];
            foreach ($photos as $photo) {
                $id = $photo?->id ?? $only;
                $projectId = $photo?->project_id ?? $project;
                $prefix = "companies/$company/projects/$projectId/site-photos/derivatives/$id";
                $counts['Directories inspected']++;
                if (! $this->inspectDirectory($prefix, $photo, $company, $projectId, $id, $queue, $cutoff, $entries, $counts)) {
                    $partial = $id;

                    break 2;
                }
                $cursor = $id;
            }
            if ($only !== null || count($photos) < $size) {
                break;
            }
        }
        $exhausted = $partial === null && ($only !== null || ! (clone $query)->where('id', '>', $cursor)->exists());
        $this->line('Mode: READ ONLY');
        $this->line("Company: $company");
        $this->line('Project: '.($project ?? 'all within company'));
        foreach ($counts as $label => $count) {
            $this->line("$label: $count");
        }
        $this->line('Files deleted: 0');
        $this->line("Resume cursor: $cursor");
        $this->line('Scope exhausted: '.($exhausted ? 'yes' : 'no'));
        if ($partial !== null) {
            $this->line("Directory not fully inspected: photo $partial");
        }

        return self::SUCCESS;
    }

    private function inspectDirectory(string $prefix, ?SitePhoto $photo, int $company, int $project, int $id, ?DatabaseQueue $queue, int $cutoff, int $limit, array &$counts): bool
    {
        // The parent was tenant/project scoped including soft-deleted photos. Read its retained rows directly on the writer.
        $rows = $photo === null ? collect() : DB::table('site_photo_derivatives')->useWritePdo()
            ->where('site_photo_id', $id)->get()->map(fn ($row) => (new SitePhotoDerivative)->newFromBuilder((array) $row));
        foreach ($rows as $row) {
            $counts['Metadata rows inspected']++;
            if ($row->path === null && $row->status !== SitePhotoDerivative::STATUS_READY) {
                continue;
            }
            $valid = $row->disk === 'local' && $row->path !== null && $row->processing_version >= 0
                && preg_match('~\A'.preg_quote($prefix, '~').'/'.$row->processing_version.'/[0-9a-f]{32}\.webp\z~', $row->path);
            $file = $valid ? $this->entryPath($row->path) : false;
            if ($file === null) {
                $counts['Missing referenced files']++;
            } elseif ($file === false || ! is_file($file) || ! is_readable($file)
                || ($row->status === SitePhotoDerivative::STATUS_READY && ! $photo->trashed()
                    && $row->processing_version === SitePhotoDerivative::PROCESSING_VERSION && ! SitePhotoDerivativeFiles::ready($photo, $row))) {
                $counts['Invalid metadata rows']++;
            }
        }

        $root = $this->entryPath($prefix);
        if ($root === null) {
            return true;
        }
        if ($root === false || ! is_dir($root) || ! is_readable($root)) {
            $counts['Unsafe or unknown']++;

            return false;
        }
        $queueChecked = false;
        $possiblyActive = true;
        foreach (new FilesystemIterator($root) as $version) {
            if (! $this->countEntry($limit, $counts)) {
                return false;
            }
            $name = $version->getFilename();
            $path = preg_match('/\A[0-9]+\z/', $name) ? $this->entryPath($prefix.'/'.$name) : false;
            if (! is_string($path) || ! is_dir($path) || ! is_readable($path)) {
                $counts['Unsafe or unknown']++;

                continue;
            }
            foreach (new FilesystemIterator($path) as $entry) {
                if (! $this->countEntry($limit, $counts)) {
                    return false;
                }
                $filename = $entry->getFilename();
                $relative = "$prefix/$name/$filename";
                $file = preg_match('/\A[0-9a-f]{32}\.webp\z/', $filename) ? $this->entryPath($relative) : false;
                if (! is_string($file) || ! is_file($file) || ! is_readable($file)) {
                    $counts['Unsafe or unknown']++;

                    continue;
                }
                $counts['Derivative files inspected']++;
                $row = $rows->firstWhere('path', $relative);
                if ($row && $row->disk === 'local') {
                    $label = $photo->trashed() || $row->processing_version < SitePhotoDerivative::PROCESSING_VERSION
                        ? 'Retained historical' : (SitePhotoDerivativeFiles::ready($photo, $row) ? 'Referenced usable' : 'Referenced invalid');
                } elseif (DB::table('site_photo_derivatives')->useWritePdo()->where('disk', 'local')->where('path', $relative)->exists()) {
                    // A malformed pointer can cross scope. Preserve it without printing the owning metadata.
                    $label = 'Referenced invalid';
                } else {
                    if (! $queueChecked) {
                        $possiblyActive = SitePhotoDerivativeQueue::outstandingWork($company, $project, $id, $queue) !== null;
                        $queueChecked = true;
                    }
                    $mtime = @filemtime($file);
                    $label = match (true) {
                        $possiblyActive => 'Potentially active',
                        $mtime === false || $mtime > time() => 'Unsafe or unknown',
                        $mtime >= $cutoff => 'Recently unreferenced',
                        default => 'Stale orphan candidates',
                    };
                }
                $counts[$label]++;
            }
        }

        return true;
    }

    private function countEntry(int $limit, array &$counts): bool
    {
        if ($counts['Entries inspected'] >= $limit) {
            return false;
        }
        $counts['Entries inspected']++;

        return true;
    }

    /** Return null for a missing entry, false for an unsafe or indeterminate path. */
    private function entryPath(string $relative): string|false|null
    {
        $root = realpath(Storage::disk('local')->path(''));
        if ($root === false || ! is_readable($root)) {
            return false;
        }
        $path = rtrim($root, '/\\');
        foreach (explode('/', $relative) as $part) {
            if (! is_dir($path) || ! is_readable($path)) {
                return false;
            }
            $path .= DIRECTORY_SEPARATOR.$part;
            clearstatcache(true, $path);
            if (is_link($path)) {
                return false;
            }
            $actual = realpath($path);
            if ($actual !== $path) {
                return $actual === false && @lstat($path) === false ? null : false;
            }
        }

        return $path;
    }
}
