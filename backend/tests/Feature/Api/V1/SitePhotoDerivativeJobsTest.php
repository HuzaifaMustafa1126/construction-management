<?php

namespace Tests\Feature\Api\V1;

use App\Jobs\GenerateSitePhotoDerivatives;
use App\Models\Company;
use App\Models\Project;
use App\Models\SitePhoto;
use App\Models\SitePhotoDerivative;
use App\Models\User;
use App\Services\SitePhotoImageProcessor;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SitePhotoDerivativeJobsTest extends TestCase
{
    private Company $company;

    private Project $project;

    private string $backfillOutput;

    protected function setUp(): void
    {
        parent::setUp();
        $db = DB::connection();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('sqlite', $db->getDriverName());
        $this->assertSame(':memory:', $db->getDatabaseName());
        $this->assertSame('', $db->getPdo()->query('PRAGMA database_list')->fetch()['file']);
        $this->assertSame(1, (int) $db->getPdo()->query('PRAGMA foreign_keys')->fetchColumn());
        // A separate in-memory connection per test provides genuine commit boundaries.
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        Storage::fake('local');
        config([
            'site_photos.derivatives_enabled' => true,
            'queue.default' => 'sync',
            'queue.connections.database.connection' => 'sqlite',
            'queue.connections.database.table' => 'jobs',
            'queue.connections.database.retry_after' => 90,
        ]);
        [$this->company, $this->project] = $this->actingCompany();
    }

    public function test_disabled_upload_retains_original_behavior(): void
    {
        config(['site_photos.derivatives_enabled' => false]);
        $this->upload();
        $this->assertDatabaseCount('site_photos', 1);
        $this->assertDatabaseCount('site_photo_derivatives', 0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_single_upload_waits_for_outer_commit_and_real_worker_processes_both_variants_once(): void
    {
        $id = DB::transaction(function (): int {
            $id = $this->upload();
            $this->assertPending($id);
            $this->assertDatabaseCount('jobs', 0);
            $this->assertCount(1, Storage::disk('local')->allFiles());

            return $id;
        });
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseHas('jobs', ['queue' => GenerateSitePhotoDerivatives::QUEUE, 'attempts' => 0]);
        $job = $this->queuedJob();
        $this->assertSame($id, $job->photoId);
        $photo = DB::table('site_photos')->find($id);
        $hash = hash('sha256', Storage::disk('local')->get($photo->storage_path));
        $audit = DB::table('activity_log')->get()->all();
        $this->work();
        $paths = $this->readyPaths($id);
        $this->assertCount(2, $paths);
        foreach ($paths as $path) {
            Storage::disk('local')->assertExists($path);
            $this->assertStringStartsWith("companies/{$this->company->id}/projects/{$this->project->id}/site-photos/derivatives/{$id}/1/", $path);
        }
        $this->assertEquals($photo, DB::table('site_photos')->find($id));
        $this->assertEquals($audit, DB::table('activity_log')->get()->all());
        $this->assertSame($hash, hash('sha256', Storage::disk('local')->get($photo->storage_path)));
        $this->assertDatabaseCount('jobs', 0);
        $this->assertFalse(app(TenantContext::class)->hasCompany());

        $processor = $this->mock(SitePhotoImageProcessor::class);
        $processor->shouldNotReceive('process');
        app()->call([$job, 'handle']);
        $this->assertSame($paths, $this->readyPaths($id));
        $this->assertCount(3, Storage::disk('local')->allFiles());
    }

    public function test_batch_dispatches_one_database_job_per_photo_and_rollback_discards_pending_rows_and_callbacks(): void
    {
        SitePhotoDerivative::created(function (): void {
            $this->assertDatabaseCount('site_photo_derivatives', 1);
            $this->assertDatabaseCount('jobs', 0);

            throw new RuntimeException('Synthetic derivative insert failure.');
        });
        $this->post($this->url().'/batch', $this->batch())->assertInternalServerError();
        $this->assertDatabaseCount('site_photos', 0);
        $this->assertDatabaseCount('site_photo_derivatives', 0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseMissing('activity_log', ['event' => 'site_photo.batch_uploaded']);
        $this->assertSame([], Storage::disk('local')->allFiles());
        SitePhotoDerivative::flushEventListeners();

        DB::beginTransaction();
        $this->post($this->url().'/batch', $this->batch())->assertCreated();
        $this->assertDatabaseCount('site_photo_derivatives', 4);
        $this->assertDatabaseCount('jobs', 0);
        DB::rollBack();
        $this->assertDatabaseCount('site_photo_derivatives', 0);
        $this->assertDatabaseCount('jobs', 0);

        $this->post($this->url().'/batch', $this->batch())->assertCreated()->assertJsonCount(2, 'data');
        $this->assertDatabaseCount('site_photo_derivatives', 4);
        $this->assertDatabaseCount('jobs', 2);
        $photoIds = DB::table('jobs')->orderBy('id')->get()->map(fn ($row) => $this->decodeJob($row->payload)->photoId)->all();
        $this->assertSame(DB::table('site_photos')->orderBy('id')->pluck('id')->all(), $photoIds);
    }

    public function test_sync_configuration_leaves_committed_upload_recoverable_without_running_the_processor(): void
    {
        config(['queue.connections.database.driver' => 'sync']);
        $this->mock(SitePhotoImageProcessor::class)->shouldNotReceive('process');
        $this->assertPending($this->upload());
        $this->assertDatabaseCount('jobs', 0);
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_dispatch_failure_leaves_committed_upload_recoverable(): void
    {
        config(['queue.connections.database.driver' => 'database', 'queue.connections.database.table' => 'unavailable_jobs']);
        $id = $this->upload();
        $this->assertPending($id);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertCount(1, Storage::disk('local')->allFiles());
        Storage::disk('local')->assertExists(DB::table('site_photos')->find($id)->storage_path);
        $this->assertDatabaseHas('activity_log', ['subject_id' => $id, 'event' => 'site_photo.uploaded']);
    }

    public function test_partial_success_retries_only_pending_variant_with_bounded_database_queue_backoff(): void
    {
        $id = $this->upload();
        $calls = [];
        $processor = $this->mock(SitePhotoImageProcessor::class);
        $processor->shouldReceive('process')->times(3)->andReturnUsing(function (string $original, array $directories) use (&$calls): array {
            $calls[] = array_keys($directories);
            $real = (new SitePhotoImageProcessor)->process($original, array_intersect_key($directories, ['thumbnail' => true]));

            return $real + ['preview' => ['failure_code' => 'storage_write_failed']];
        });
        $this->work();
        $paths = $this->readyPaths($id);
        $this->assertCount(1, $paths);
        foreach ([30, 120] as $index => $delay) {
            $row = DB::table('jobs')->sole();
            $this->assertSame($index + 1, $row->attempts);
            $this->assertGreaterThanOrEqual($delay - 2, $row->available_at - time());
            $this->assertLessThanOrEqual($delay, $row->available_at - time());
            DB::table('jobs')->where('id', $row->id)->update(['available_at' => time() - 1]);
            $this->work();
        }
        $this->assertSame(['preview'], $calls[1]);
        $this->assertSame(['preview'], $calls[2]);
        $this->assertSame($paths, $this->readyPaths($id));
        $this->assertDatabaseHas('site_photo_derivatives', [
            'site_photo_id' => $id, 'variant' => 'preview', 'status' => 'failed', 'failure_code' => 'storage_write_failed',
        ]);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_invalid_identity_and_deleted_photo_are_skipped_and_tenants_do_not_leak(): void
    {
        $deleted = $this->upload();
        $job = $this->queuedJob();
        $this->withinCompany($this->company, fn () => SitePhoto::findOrFail($deleted)->delete());
        $mock = $this->mock(SitePhotoImageProcessor::class);
        $mock->shouldNotReceive('process');
        app()->call([$job, 'handle']);
        $live = $this->upload();
        $job = $this->queuedJob(latest: true);
        [$other, $otherProject] = $this->actingCompany();
        $tenant = app(TenantContext::class);
        $tenant->establish($other);
        foreach ([
            new GenerateSitePhotoDerivatives($other->id, $job->projectId, $live, 1, $job->originalIdentity),
            new GenerateSitePhotoDerivatives($job->companyId, $otherProject->id, $live, 1, $job->originalIdentity),
            new GenerateSitePhotoDerivatives($job->companyId, $job->projectId, $live, 1, str_repeat('0', 64)),
        ] as $invalid) {
            app()->call([$invalid, 'handle']);
            $this->assertFalse($tenant->hasCompany());
        }
        $this->app->forgetInstance(SitePhotoImageProcessor::class);
        $secondId = $this->upload($otherProject);
        $this->work();
        $this->work();
        $this->assertCount(2, $this->readyPaths($live));
        $this->assertFalse($tenant->hasCompany());
        $this->work();
        $this->assertCount(2, $this->readyPaths($secondId));
        $this->assertFalse($tenant->hasCompany());
        $this->assertPending($deleted);
    }

    public function test_permanent_failures_stop_and_late_failures_preserve_a_competing_ready_result(): void
    {
        $id = $this->upload();
        $job = $this->queuedJob();
        $mock = $this->mock(SitePhotoImageProcessor::class);
        $mock->shouldReceive('process')->once()->andReturn([
            'thumbnail' => ['failure_code' => 'unsupported_animation'], 'preview' => ['failure_code' => 'unsupported_animation'],
        ]);
        $this->work();
        app()->call([$job, 'handle']);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame(2, DB::table('site_photo_derivatives')->where('site_photo_id', $id)->where('failure_code', 'unsupported_animation')->count());

        $competingId = $this->upload();
        $competingJob = $this->queuedJob();
        $late = new class($competingJob) extends SitePhotoImageProcessor
        {
            public function __construct(private GenerateSitePhotoDerivatives $winner) {}

            public function process(string $originalPath, array $outputDirectories): array
            {
                $this->winner->handle(new TenantContext, new SitePhotoImageProcessor);

                return parent::process($originalPath, array_intersect_key($outputDirectories, ['thumbnail' => true]))
                    + ['preview' => ['failure_code' => 'decode_failed']];
            }
        };
        // Simulate a competing publication between the outer worker's reads and writes.
        $tenant = app(TenantContext::class);
        $competingJob->handle($tenant, $late);
        $this->assertCount(2, $this->readyPaths($competingId));
        $this->assertDatabaseMissing('site_photo_derivatives', ['site_photo_id' => $competingId, 'failure_code' => 'decode_failed']);
        $this->assertCount(4, Storage::disk('local')->allFiles());
    }

    public function test_failed_metadata_publication_removes_only_the_current_attempt_files(): void
    {
        $olderId = $this->upload();
        $this->work();
        $olderFiles = Storage::disk('local')->allFiles();
        $id = $this->upload();
        $job = $this->queuedJob();
        $before = Storage::disk('local')->allFiles();
        SitePhotoDerivative::saved(function (SitePhotoDerivative $row): void {
            if ($row->status === 'ready') {
                throw new RuntimeException('Synthetic metadata publication failure.');
            }
        });
        try {
            app()->call([$job, 'handle']);
            $this->fail('Expected a publication failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Site photo derivative metadata could not be committed.', $exception->getMessage());
        }
        $this->assertFalse(app(TenantContext::class)->hasCompany());
        $this->assertPending($id);
        $this->assertCount(2, $this->readyPaths($olderId));
        $this->assertSame($before, Storage::disk('local')->allFiles());
        foreach ($olderFiles as $path) {
            Storage::disk('local')->assertExists($path);
        }
    }

    public function test_soft_deletion_during_generation_prevents_publication_and_preserves_the_original(): void
    {
        $id = $this->upload();
        $job = $this->queuedJob();
        $before = Storage::disk('local')->allFiles();
        $processor = $this->mock(SitePhotoImageProcessor::class);
        $processor->shouldReceive('process')->once()->andReturnUsing(function (string $original, array $directories) use ($id): array {
            $results = (new SitePhotoImageProcessor)->process($original, $directories);
            $this->assertArrayHasKey('path', $results['thumbnail']);
            $this->assertArrayHasKey('path', $results['preview']);
            SitePhoto::findOrFail($id)->delete();

            return $results;
        });
        app()->call([$job, 'handle']);
        $this->assertSoftDeleted('site_photos', ['id' => $id]);
        $this->assertPending($id);
        $this->assertSame($before, Storage::disk('local')->allFiles());
    }

    public function test_backfill_validates_scope_bounds_schema_and_activation_before_writing(): void
    {
        $id = $this->historicalPhoto();
        [, $otherProject] = $this->actingCompany();
        foreach ([
            ['--company' => null], ['--company' => 999999], ['--project' => $otherProject->id],
            ['--limit' => null], ['--limit' => 501], ['--batch-size' => 101], ['--after-id' => -1],
        ] as $options) {
            app(TenantContext::class)->establish($this->company);
            $this->assertSame(2, $this->backfill($options));
            $this->assertFalse(app(TenantContext::class)->hasCompany());
        }
        config(['site_photos.derivatives_enabled' => false]);
        $this->assertSame(1, $this->backfill());
        $this->assertStringContainsString('requires enabled derivative processing', $this->backfillOutput);
        $before = $this->backfillState();
        $this->assertSame(0, $this->backfill(['--dry-run' => true]));
        $this->assertStringContainsString('Photos eligible: 1', $this->backfillOutput);
        $this->assertStringContainsString("Resume cursor: $id", $this->backfillOutput);
        $this->assertEquals($before, $this->backfillState());
        Schema::drop('site_photo_derivatives');
        $this->assertSame(1, $this->backfill(['--dry-run' => true]));
        $this->assertStringContainsString('migration must be applied', $this->backfillOutput);
    }

    public function test_backfill_scan_limit_counts_ineligible_photos_and_cursor_resumes_within_tenant(): void
    {
        $unsafe = $this->historicalPhoto();
        $first = $this->historicalPhoto();
        $deleted = $this->historicalPhoto();
        $second = $this->historicalPhoto();
        DB::table('site_photos')->where('id', $unsafe)->update(['storage_path' => '../outside.png']);
        $this->withinCompany($this->company, fn () => SitePhoto::findOrFail($deleted)->delete());
        [, $otherProject] = $this->actingCompany();
        $outside = $this->historicalPhoto($otherProject);
        $before = $this->backfillState();
        $this->assertSame(0, $this->backfill(['--limit' => 2, '--batch-size' => 1, '--dry-run' => true]));
        $this->assertStringContainsString('Photos scanned: 2', $this->backfillOutput);
        $this->assertStringContainsString('Photos eligible: 1', $this->backfillOutput);
        $this->assertStringContainsString('Skip reason original_unusable: 1', $this->backfillOutput);
        $this->assertStringContainsString("Resume cursor: $first", $this->backfillOutput);
        $this->assertEquals($before, $this->backfillState());
        $this->assertSame(0, $this->backfill(['--after-id' => $first]));
        $this->assertStringContainsString('Photos scanned: 1', $this->backfillOutput);
        $this->assertStringContainsString('Scan exhausted: yes', $this->backfillOutput);
        $this->assertSame($second, $this->queuedJob()->photoId);
        $this->assertDatabaseCount('site_photo_derivatives', 2);
        $this->assertDatabaseMissing('site_photo_derivatives', ['site_photo_id' => $outside]);
        $this->assertFalse(app(TenantContext::class)->hasCompany());
    }

    public function test_backfill_prepares_only_missing_old_or_unusable_variants_and_keeps_ready_and_newer_rows(): void
    {
        $id = $this->upload();
        $this->work();
        $ready = DB::table('site_photo_derivatives')->where('site_photo_id', $id)->where('variant', 'thumbnail')->sole();
        $oldPreview = DB::table('site_photo_derivatives')->where('site_photo_id', $id)->where('variant', 'preview')->sole();
        DB::table('site_photo_derivatives')->where('id', $oldPreview->id)->delete();
        $this->assertSame(0, $this->backfill());
        $this->assertSame(['preview'], $this->queuedJob()->variants);
        $this->assertStringContainsString('Variants prepared: 1', $this->backfillOutput);
        $this->assertEquals($ready, DB::table('site_photo_derivatives')->find($ready->id));
        Storage::disk('local')->assertExists($oldPreview->path);
        $this->work();

        $preview = DB::table('site_photo_derivatives')->where('site_photo_id', $id)->where('variant', 'preview')->sole();
        DB::table('site_photo_derivatives')->where('id', $ready->id)->update(['processing_version' => 2]);
        Storage::disk('local')->delete($preview->path);
        $this->assertSame(0, $this->backfill());
        $this->assertSame(['preview'], $this->queuedJob()->variants);
        $this->assertDatabaseHas('site_photo_derivatives', ['id' => $ready->id, 'processing_version' => 2, 'path' => $ready->path]);
        $this->work();
        $current = DB::table('site_photo_derivatives')->find($preview->id);
        DB::table('site_photo_derivatives')->where('id', $preview->id)->update(['processing_version' => 0]);
        $this->assertSame(0, $this->backfill());
        $this->assertSame(['preview'], $this->queuedJob()->variants);
        $this->assertDatabaseHas('site_photo_derivatives', ['id' => $preview->id, 'processing_version' => 1, 'path' => null]);
        Storage::disk('local')->assertExists($current->path);
        Storage::disk('local')->assertExists($ready->path);
    }

    public function test_backfill_defers_live_delayed_reserved_and_unknown_queue_work_and_recovers_stale_pending(): void
    {
        $id = $this->upload();
        $this->agePending($id);
        $job = DB::table('jobs')->sole();
        foreach ([
            ['available_at' => time() - 10, 'reserved_at' => null],
            ['available_at' => time() + 120, 'reserved_at' => null],
            ['available_at' => time() - 10, 'reserved_at' => time() - 1],
            ['available_at' => time() - 10, 'reserved_at' => time() - 91],
        ] as $queueState) {
            DB::table('jobs')->where('id', $job->id)->update($queueState);
            $this->assertSame(0, $this->backfill());
            $this->assertStringContainsString('Skip reason outstanding_job: 1', $this->backfillOutput);
            $this->assertDatabaseCount('jobs', 1);
        }
        $oldPayload = json_decode($job->payload, true);
        $oldPayload['displayName'] = GenerateSitePhotoDerivatives::class;
        DB::table('jobs')->where('id', $job->id)->update(['payload' => json_encode($oldPayload)]);
        $this->assertSame(0, $this->backfill());
        $this->assertStringContainsString('Skip reason queue_state_uncertain: 1', $this->backfillOutput);
        DB::table('jobs')->where('id', $job->id)->delete();
        $this->assertSame(0, $this->backfill());
        $this->assertSame(['thumbnail', 'preview'], $this->queuedJob()->variants);
        $this->assertSame(0, $this->backfill());
        $this->assertStringContainsString('recent_or_untracked_pending', $this->backfillOutput);
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_backfill_retry_failed_only_claims_known_transient_failures(): void
    {
        $id = $this->upload();
        DB::table('jobs')->delete();
        $other = $this->historicalPhoto();
        $this->failVariant($id, 'thumbnail', 'storage_write_failed');
        $this->failVariant($id, 'preview', 'unsupported_animation');
        foreach (['thumbnail' => 'unclassified', 'preview' => 'gd_unavailable'] as $variant => $code) {
            DB::table('site_photo_derivatives')->insert(['site_photo_id' => $other, 'variant' => $variant, 'status' => 'failed', 'failure_code' => $code]);
        }
        $before = $this->backfillState();
        $this->assertSame(0, $this->backfill());
        $this->assertStringContainsString('retry_failed_required', $this->backfillOutput);
        $this->assertEquals($before, $this->backfillState());
        $this->assertSame(0, $this->backfill(['--retry-failed' => true]));
        $this->assertSame(['thumbnail'], $this->queuedJob()->variants);
        $this->assertStringContainsString('worker_runtime_unverified', $this->backfillOutput);
        $this->assertStringContainsString('unknown_failure', $this->backfillOutput);
        $this->assertStringContainsString('permanent_failure', $this->backfillOutput);
        $this->assertDatabaseHas('site_photo_derivatives', ['site_photo_id' => $id, 'variant' => 'preview', 'status' => 'failed']);
    }

    public function test_backfill_dispatch_follows_commit_and_failed_dispatch_leaves_original_and_audit_for_recovery(): void
    {
        $id = $this->historicalPhoto();
        $before = $this->backfillState();
        Event::listen(JobQueueing::class, function (JobQueueing $event) use ($id): void {
            if ($event->queue === GenerateSitePhotoDerivatives::QUEUE) {
                $this->assertSame(0, DB::transactionLevel());
                $this->assertPending($id);
            }
        });
        DB::statement("CREATE TRIGGER reject_backfill_job BEFORE INSERT ON jobs BEGIN SELECT RAISE(FAIL, 'synthetic failure'); END");
        $this->assertSame(1, $this->backfill());
        $this->assertStringContainsString('Jobs dispatched: 0', $this->backfillOutput);
        $this->assertStringContainsString('Failures: 1', $this->backfillOutput);
        $this->assertPending($id);
        $this->assertDatabaseCount('jobs', 0);
        $after = $this->backfillState();
        $this->assertEquals($before['photos'], $after['photos']);
        $this->assertEquals($before['audit'], $after['audit']);
        $this->assertSame($before['files'], $after['files']);
        DB::statement('DROP TRIGGER reject_backfill_job');
        $this->agePending($id);
        $this->assertSame(0, $this->backfill());
        $this->assertStringContainsString('Jobs dispatched: 1', $this->backfillOutput);
        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_backfill_rechecks_identity_and_competing_publication_under_the_lock(): void
    {
        $deleted = $this->historicalPhoto();
        $changed = $this->historicalPhoto();
        $published = $this->upload();
        $this->work();
        $readyPaths = $this->readyPaths($published);
        DB::table('site_photo_derivatives')->where('site_photo_id', $published)->update(['status' => 'pending', 'updated_at' => now()->subMinutes(16)]);
        SitePhoto::retrieved(function (SitePhoto $photo) use ($deleted, $changed, $published): void {
            if (DB::transactionLevel() === 0 && $photo->id === $deleted) {
                DB::table('site_photos')->where('id', $deleted)->update(['deleted_at' => now()]);
            }
            if (DB::transactionLevel() === 0 && $photo->id === $changed) {
                DB::table('site_photos')->where('id', $changed)->update(['file_size' => $photo->file_size + 1]);
            }
            if (DB::transactionLevel() === 0 && $photo->id === $published) {
                DB::table('site_photo_derivatives')->where('site_photo_id', $published)->update(['status' => 'ready']);
            }
        });
        $this->assertSame(0, $this->backfill());
        $this->assertStringContainsString('Skip reason photo_changed: 2', $this->backfillOutput);
        $this->assertStringContainsString('Skip reason valid_ready: 2', $this->backfillOutput);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('site_photo_derivatives', 2);
        $this->assertSame($readyPaths, $this->readyPaths($published));
    }

    public function test_reconciliation_classifies_files_and_retained_references_without_mutating_state(): void
    {
        $id = $this->upload();
        $this->work();
        $historical = $this->upload();
        $this->work();
        $this->withinCompany($this->company, fn () => SitePhoto::findOrFail($historical)->delete());
        $disk = Storage::disk('local');
        $files = DB::table('site_photo_derivatives')->where('site_photo_id', $id)->pluck('path', 'variant');
        DB::table('site_photo_derivatives')->where('site_photo_id', $id)->where('variant', 'thumbnail')->update(['status' => 'pending']);
        DB::table('site_photo_derivatives')->where('site_photo_id', $id)->where('variant', 'preview')->update(['status' => 'failed']);
        $prefix = dirname($files['thumbnail']);
        $this->orphanOutput($prefix, 'a', false);
        $this->orphanOutput($prefix, 'b', true);
        $disk->put($prefix.'/unexpected.txt', 'synthetic');
        config(['site_photos.derivatives_enabled' => false]);
        $before = $this->backfillState();
        $this->assertSame(0, Artisan::call('site-photos:reconcile-derivatives', ['--company' => $this->company->id, '--limit' => 20]));
        $output = Artisan::output();
        foreach (['Referenced invalid: 2', 'Retained historical: 2', 'Recently unreferenced: 1', 'Stale orphan candidates: 1', 'Unsafe or unknown: 1', 'Files deleted: 0'] as $line) {
            $this->assertStringContainsString($line, $output);
        }
        $this->assertEquals($before, $this->backfillState());
        $this->assertFalse(app(TenantContext::class)->hasCompany());

        DB::table('site_photo_derivatives')->where('site_photo_id', $id)->where('variant', 'preview')
            ->update(['path' => $prefix.'/'.str_repeat('f', 32).'.webp']);
        DB::table('site_photo_derivatives')->where('site_photo_id', $id)->where('variant', 'thumbnail')->update(['status' => 'ready']);
        DB::table('site_photo_derivatives')->where('site_photo_id', $historical)->update(['processing_version' => 0]);
        $this->artisan('site-photos:reconcile-derivatives', ['--company' => $this->company->id, '--limit' => 20])
            ->expectsOutput('Referenced usable: 1')->expectsOutput('Missing referenced files: 1')->assertSuccessful();
    }

    public function test_reconciliation_respects_scope_limits_resume_and_outstanding_jobs(): void
    {
        $id = $this->upload();
        $next = $this->historicalPhoto();
        [, $other] = $this->actingCompany();
        $base = ['--company' => $this->company->id, '--limit' => 1];
        foreach ([['--company' => null], ['--company' => 99999], ['--project' => $other->id], ['--limit' => 501]] as $invalid) {
            $this->artisan('site-photos:reconcile-derivatives', $invalid + $base)->assertExitCode(2);
        }
        $root = "companies/{$this->company->id}/projects/{$this->project->id}/site-photos/derivatives";
        $this->orphanOutput("$root/$id/1", 'a', true);
        DB::table('jobs')->update(['available_at' => time() + 120]);
        foreach ([null, time() - 100] as $reserved) {
            DB::table('jobs')->update(['reserved_at' => $reserved]);
            $this->artisan('site-photos:reconcile-derivatives', $base)->expectsOutput('Potentially active: 1')
                ->expectsOutput("Resume cursor: $id")->expectsOutput('Scope exhausted: no')->assertSuccessful();
        }
        DB::table('jobs')->update(['payload' => 'unverifiable']);
        $this->orphanOutput("$root/$next/1", 'b', true);
        $this->artisan('site-photos:reconcile-derivatives', $base + ['--after-id' => $id])
            ->expectsOutput('Potentially active: 1')->expectsOutput("Resume cursor: $next")->expectsOutput('Scope exhausted: yes')->assertSuccessful();
        $this->artisan('site-photos:reconcile-derivatives', $base + ['--entry-limit' => 1])
            ->expectsOutput('Entries inspected: 1')->expectsOutput('Resume cursor: 0')
            ->expectsOutput("Directory not fully inspected: photo $id")->assertSuccessful();

        $absent = 999999;
        $this->orphanOutput("$root/$absent/1", 'c', true);
        DB::table('jobs')->delete();
        $this->artisan('site-photos:reconcile-derivatives', $base + ['--project' => $this->project->id, '--directory-photo' => $absent])
            ->expectsOutput('Metadata rows inspected: 0')->expectsOutput('Stale orphan candidates: 1')->assertSuccessful();
        Schema::drop('site_photo_derivatives');
        $this->artisan('site-photos:reconcile-derivatives', $base)->assertExitCode(1);
    }

    public function test_reconciliation_never_traverses_a_linked_version_directory(): void
    {
        $id = $this->historicalPhoto();
        $disk = Storage::disk('local');
        $root = "companies/{$this->company->id}/projects/{$this->project->id}/site-photos/derivatives/$id";
        $this->orphanOutput('isolated-outside', 'a', true);
        $disk->makeDirectory($root);
        $link = $disk->path("$root/1");
        $target = $disk->path('isolated-outside');
        if (PHP_OS_FAMILY === 'Windows') {
            $process = new Process([
                'powershell.exe', '-NoProfile', '-NonInteractive', '-Command',
                'New-Item -ItemType Junction -Path $env:S577_LINK -Target $env:S577_TARGET -ErrorAction Stop | Out-Null',
            ], env: ['S577_LINK' => $link, 'S577_TARGET' => $target]);
            $created = $process->run() === 0;
        } else {
            $created = @symlink($target, $link);
        }
        if (! $created) {
            $this->markTestSkipped('This process could not create a filesystem link.');
        }
        try {
            $this->artisan('site-photos:reconcile-derivatives', ['--company' => $this->company->id, '--limit' => 1])
                ->expectsOutput('Derivative files inspected: 0')->expectsOutput('Unsafe or unknown: 1')->assertSuccessful();
        } finally {
            PHP_OS_FAMILY === 'Windows' ? rmdir($link) : unlink($link);
        }
        $disk->assertExists('isolated-outside/'.str_repeat('a', 32).'.webp');
    }

    private function orphanOutput(string $directory, string $name, bool $old): void
    {
        $disk = Storage::disk('local');
        $path = $directory.'/'.str_repeat($name, 32).'.webp';
        $disk->put($path, 'synthetic attempt output');
        if ($old) {
            touch($disk->path($path), time() - 7200);
        }
    }

    private function backfill(array $options = []): int
    {
        $status = Artisan::call('site-photos:backfill-derivatives', $options + ['--company' => $this->company->id, '--limit' => 20]);
        $this->backfillOutput = Artisan::output();

        return $status;
    }

    private function historicalPhoto(?Project $project = null): int
    {
        config(['site_photos.derivatives_enabled' => false]);
        try {
            return $this->upload($project);
        } finally {
            config(['site_photos.derivatives_enabled' => true]);
        }
    }

    private function agePending(int $id): void
    {
        DB::table('site_photo_derivatives')->where('site_photo_id', $id)->update(['updated_at' => now()->subMinutes(16)]);
    }

    private function failVariant(int $id, string $variant, string $code): void
    {
        DB::table('site_photo_derivatives')->where('site_photo_id', $id)->where('variant', $variant)
            ->update(['status' => 'failed', 'failure_code' => $code]);
    }

    private function backfillState(): array
    {
        $disk = Storage::disk('local');

        return [
            'photos' => DB::table('site_photos')->orderBy('id')->get()->all(),
            'variants' => DB::table('site_photo_derivatives')->orderBy('id')->get()->all(),
            'audit' => DB::table('activity_log')->orderBy('id')->get()->all(),
            'jobs' => DB::table('jobs')->orderBy('id')->get()->all(),
            'files' => array_map(fn ($file) => [$file, hash('sha256', $disk->get($file))], $disk->allFiles()),
            'directories' => $disk->allDirectories(),
        ];
    }

    private function actingCompany(): array
    {
        $company = Company::factory()->create();
        $admin = User::factory()->for($company)->create(['status' => 'Active']);
        $this->grantRole($admin, 'company_admin');
        $project = $this->withinCompany($company, fn () => Project::factory()->for($company)->create(['created_by' => $admin->id]));
        $this->app['auth']->forgetGuards();
        $this->withToken($admin->createToken('derivative-test')->plainTextToken);

        return [$company, $project];
    }

    private function url(?Project $project = null): string
    {
        return '/api/v1/projects/'.($project ?? $this->project)->id.'/photos';
    }

    private function upload(?Project $project = null): int
    {
        return $this->post($this->url($project), $this->metadata() + ['photo' => $this->image()])
            ->assertCreated()->assertJsonMissingPath('data.derivatives')->json('data.id');
    }

    private function batch(): array
    {
        return $this->metadata() + ['photos' => [$this->image(), $this->image()]];
    }

    private function metadata(): array
    {
        return ['photo_date' => '2026-12-16', 'time_category' => 'morning'];
    }

    private function image(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('fixture.png', base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
        ));
    }

    private function assertPending(int $id): void
    {
        foreach (['thumbnail', 'preview'] as $variant) {
            $this->assertDatabaseHas('site_photo_derivatives', [
                'site_photo_id' => $id, 'variant' => $variant, 'status' => 'pending', 'processing_version' => 1, 'path' => null,
            ]);
        }
    }

    private function readyPaths(int $id): array
    {
        return DB::table('site_photo_derivatives')->where('site_photo_id', $id)->where('status', 'ready')->orderBy('id')->pluck('path')->all();
    }

    private function queuedJob(bool $latest = false): GenerateSitePhotoDerivatives
    {
        return $this->decodeJob(DB::table('jobs')->orderBy('id', $latest ? 'desc' : 'asc')->first()->payload);
    }

    private function decodeJob(string $payload): GenerateSitePhotoDerivatives
    {
        return unserialize(json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['data']['command'], [
            'allowed_classes' => [GenerateSitePhotoDerivatives::class],
        ]);
    }

    private function work(): void
    {
        app('queue.worker')->runNextJob('database', GenerateSitePhotoDerivatives::QUEUE, new WorkerOptions(sleep: 0));
    }
}
