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
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class SitePhotoDerivativeJobsTest extends TestCase
{
    private Company $company;

    private Project $project;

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
