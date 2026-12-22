<?php

namespace Tests\Feature\Api\V1;

use App\Models\Company;
use App\Models\DailySiteReport;
use App\Models\Project;
use App\Models\SitePhoto;
use App\Models\SitePhotoDerivative;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SitePhotosTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Company $otherCompany;

    private User $admin;

    private User $supervisor;

    private User $otherSupervisor;

    private User $client;

    private User $foreignAdmin;

    private Project $project;

    private Project $foreignProject;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->company = Company::factory()->create();
        $this->otherCompany = Company::factory()->create();
        $this->admin = $this->user($this->company, 'company_admin');
        $this->supervisor = $this->user($this->company, 'site_supervisor');
        $this->otherSupervisor = $this->user($this->company, 'site_supervisor');
        $this->client = $this->user($this->company, 'client');
        $this->foreignAdmin = $this->user($this->otherCompany, 'company_admin');
        $this->project = $this->makeProject($this->company, $this->admin, 'PHOTO-A');
        $this->foreignProject = $this->makeProject($this->otherCompany, $this->foreignAdmin, 'PHOTO-B');
        $this->attach($this->project, $this->supervisor, 'supervisor');
        $this->attach($this->project, $this->client, 'client');
    }

    public function test_admin_and_assigned_supervisor_upload_private_pending_randomly_named_photos(): void
    {
        foreach ([$this->admin, $this->supervisor] as $user) {
            $response = $this->withToken($this->token($user))->post($this->url(), $this->payload('unsafe/../../shell.php.jpg'))
                ->assertCreated()->assertJsonPath('data.approval_status', 'pending')->assertJsonPath('data.is_client_visible', false);
            $photo = $this->withinCompany($this->company, fn () => SitePhoto::findOrFail($response->json('data.id')));
            $this->assertSame($this->company->id, $photo->company_id);
            $this->assertSame($this->project->id, $photo->project_id);
            $this->assertSame($user->id, $photo->uploaded_by);
            $this->assertNotSame($photo->original_filename, $photo->stored_filename);
            $this->assertStringStartsWith("companies/{$this->company->id}/projects/{$this->project->id}/site-photos/", $photo->storage_path);
            Storage::disk('local')->assertExists($photo->storage_path);
            $this->app['auth']->forgetGuards();
        }
    }

    public function test_unassigned_supervisor_client_and_cross_company_user_cannot_upload(): void
    {
        $this->withToken($this->token($this->otherSupervisor))->post($this->url(), $this->payload())->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->client))->post($this->url(), $this->payload())->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->admin))->post("/api/v1/projects/{$this->foreignProject->id}/photos", $this->payload())->assertNotFound();
    }

    public function test_protected_fields_and_invalid_files_are_rejected_without_records(): void
    {
        $protected = array_merge($this->payload(), ['company_id' => $this->otherCompany->id, 'approval_status' => 'approved', 'is_client_visible' => true, 'storage_path' => 'public/x']);
        $this->withToken($this->token($this->admin))->post($this->url(), $protected)->assertUnprocessable()->assertJsonValidationErrors(['company_id', 'approval_status', 'is_client_visible', 'storage_path']);
        $this->withToken($this->token($this->admin))->post($this->url(), array_merge($this->payload(), ['photo' => UploadedFile::fake()->create('bad.svg', 10, 'image/svg+xml')]))->assertUnprocessable();
        $this->withToken($this->token($this->admin))->post($this->url(), array_merge($this->payload(), ['photo' => UploadedFile::fake()->create('bad.pdf', 10, 'application/pdf')]))->assertUnprocessable();
        $this->withToken($this->token($this->admin))->post($this->url(), array_merge($this->payload(), ['photo' => $this->imageFile('large.png', 10241 * 1024)]))->assertUnprocessable();
        $this->assertDatabaseCount('site_photos', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_batch_is_limited_validated_and_successful_upload_is_atomic(): void
    {
        $payload = ['photos' => [$this->imageFile('a.png'), $this->imageFile('b.png')], 'photo_date' => '2026-10-20', 'time_category' => 'afternoon'];
        $this->withToken($this->token($this->admin))->post($this->url().'/batch', $payload)->assertCreated()->assertJsonCount(2, 'data');
        $this->assertDatabaseCount('site_photos', 2);
        $this->assertCount(2, Storage::disk('local')->allFiles());
        $tooMany = collect(range(1, 11))->map(fn ($i) => $this->imageFile("x{$i}.png"))->all();
        $this->withToken($this->token($this->admin))->post($this->url().'/batch', ['photos' => $tooMany, 'photo_date' => '2026-10-20', 'time_category' => 'morning'])->assertUnprocessable();
        $this->withToken($this->token($this->admin))->post($this->url().'/batch', ['photos' => [$this->imageFile('ok.png'), UploadedFile::fake()->create('bad.svg', 1, 'image/svg+xml')], 'photo_date' => '2026-10-20', 'time_category' => 'morning'])->assertUnprocessable();
        $this->assertDatabaseCount('site_photos', 2);
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }

    public function test_gallery_details_and_files_enforce_client_visibility_project_and_safe_output(): void
    {
        $pending = $this->photo();
        $published = $this->photo(['approval_status' => 'approved', 'is_client_visible' => true]);
        $this->withToken($this->token($this->client))->getJson($this->url())->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $published->id);
        $this->withToken($this->token($this->client))->getJson($this->url()."/{$pending->id}")->assertNotFound();
        $this->withToken($this->token($this->client))->getJson($this->url()."/{$published->id}")->assertOk()->assertJsonMissingPath('data.storage_path')->assertJsonMissingPath('data.review_notes');
        $fileResponse = $this->withToken($this->token($this->client))->get($this->url()."/{$published->id}/file")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('private', $fileResponse->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $fileResponse->headers->get('Cache-Control'));
        $this->withToken($this->token($this->client))->get($this->url()."/{$pending->id}/file")->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', '')->getJson($this->url()."/{$published->id}/file")->assertUnauthorized();
        $this->withToken($this->token($this->admin))->getJson("/api/v1/projects/{$this->foreignProject->id}/photos/{$published->id}")->assertNotFound();
    }

    public function test_client_role_takes_precedence_for_photo_galleries_delivery_and_management(): void
    {
        $pending = $this->photo();
        $published = $this->photo(['approval_status' => 'approved', 'is_client_visible' => true]);
        $this->grantRole($this->admin, 'client');
        $this->withToken($this->token($this->admin));
        $url = $this->url()."/{$published->id}";
        $this->getJson('/api/v1/site-photos')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson($this->url())->assertNotFound();
        foreach (['', '/file', '/file/thumbnail', '/file/preview'] as $suffix) {
            $this->getJson($url.$suffix)->assertNotFound();
        }

        $this->attach($this->project, $this->admin, 'client');
        $this->getJson('/api/v1/site-photos')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson($this->url())->assertOk()->assertJsonPath('meta.total', 1);
        foreach (['', '/file', '/file/thumbnail', '/file/preview'] as $suffix) {
            $this->getJson($url.$suffix)->assertOk();
        }
        $this->postJson($this->url()."/{$pending->id}/review", ['action' => 'approve'])->assertForbidden();
        $this->patchJson($url, ['caption' => 'Denied'])->assertForbidden();
        $this->patchJson($url, ['daily_site_report_id' => 999999])->assertForbidden();
        $this->patchJson($url.'/visibility', ['is_client_visible' => false])->assertForbidden();
        $this->deleteJson($url)->assertForbidden();
    }

    public function test_metadata_ownership_review_visibility_and_soft_delete_workflow(): void
    {
        $own = $this->photo(['uploaded_by' => $this->supervisor->id]);
        $other = $this->photo(['uploaded_by' => $this->admin->id]);
        $this->withToken($this->token($this->supervisor))->patchJson($this->url()."/{$own->id}", ['caption' => 'Changed'])->assertOk();
        $this->withToken($this->token($this->supervisor))->patchJson($this->url()."/{$other->id}", ['caption' => 'No'])->assertForbidden();
        $this->withToken($this->token($this->supervisor))->postJson($this->url()."/{$own->id}/review", ['action' => 'approve'])->assertForbidden();
        $this->app['auth']->forgetGuards();
        $token = $this->token($this->admin);
        $this->withToken($token)->postJson($this->url()."/{$own->id}/review", ['action' => 'approve'])->assertOk()->assertJsonPath('data.is_client_visible', false);
        $this->withToken($token)->patchJson($this->url()."/{$own->id}/visibility", ['is_client_visible' => true])->assertOk();
        $this->withToken($token)->patchJson($this->url()."/{$own->id}/visibility", ['is_client_visible' => false])->assertOk();
        $this->withToken($token)->patchJson($this->url()."/{$other->id}/visibility", ['is_client_visible' => true])->assertUnprocessable();
        $this->withToken($token)->deleteJson($this->url()."/{$own->id}")->assertOk();
        $this->assertSoftDeleted('site_photos', ['id' => $own->id]);
        Storage::disk('local')->assertExists($own->storage_path);
        $this->withToken($token)->get($this->url()."/{$own->id}/file")->assertNotFound();
    }

    public function test_rejection_requires_notes_and_daily_report_links_are_tenant_project_scoped(): void
    {
        $photo = $this->photo();
        $token = $this->token($this->admin);
        $url = $this->url()."/{$photo->id}/review";
        $before = $this->photoRow($photo->id);
        $this->withToken($token);
        foreach ([[], ['review_notes' => null], ['review_notes' => " \t "], ['review_notes' => str_repeat('x', 5001)]] as $invalid) {
            $this->postJson($url, ['action' => 'reject'] + $invalid)->assertUnprocessable()->assertJsonValidationErrors('review_notes');
        }
        $this->assertSame($before, $this->photoRow($photo->id));
        $this->assertDatabaseMissing('activity_log', ['event' => 'site_photo.rejected']);
        $notes = str_repeat('x', 5000);
        $this->postJson($url, ['action' => 'reject', 'review_notes' => $notes])->assertOk()
            ->assertJsonPath('data.approval_status', 'rejected')->assertJsonPath('data.review_notes', $notes)
            ->assertJsonPath('data.reviewed_by', $this->admin->id);
        $foreignReport = $this->withinCompany($this->otherCompany, fn () => DailySiteReport::factory()->create(['company_id' => $this->otherCompany->id, 'project_id' => $this->foreignProject->id, 'created_by' => $this->foreignAdmin->id]));
        $this->withToken($token)->post($this->url(), array_merge($this->payload(), ['daily_site_report_id' => $foreignReport->id]))->assertUnprocessable()->assertJsonValidationErrors('daily_site_report_id');
    }

    public function test_daily_report_photo_listing_requires_visible_report_for_client_and_logs_are_safe(): void
    {
        $report = $this->withinCompany($this->company, fn () => DailySiteReport::factory()->create(['company_id' => $this->company->id, 'project_id' => $this->project->id, 'created_by' => $this->admin->id, 'status' => 'approved', 'is_client_visible' => false]));
        $photo = $this->photo(['daily_site_report_id' => $report->id, 'approval_status' => 'approved', 'is_client_visible' => true]);
        $url = "/api/v1/projects/{$this->project->id}/daily-reports/{$report->id}/photos";
        $this->withToken($this->token($this->client))->getJson($url)->assertNotFound();
        $this->withinCompany($this->company, fn () => $report->forceFill(['is_client_visible' => true])->save());
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->client))->getJson($url)->assertOk()->assertJsonPath('data.0.id', $photo->id);
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->admin))->patchJson($this->url()."/{$photo->id}", ['caption' => 'Logged'])->assertOk();
        $log = DB::table('activity_log')->latest('id')->first();
        $this->assertSame('site_photo.updated', $log->event);
        $this->assertStringNotContainsString('storage_path', strtolower($log->properties));
        $this->assertStringNotContainsString('token', strtolower($log->properties));
    }

    public function test_batch_storage_failure_cleans_new_originals_and_preserves_existing_photo(): void
    {
        $existing = $this->photo();
        $disk = Storage::disk('local');
        $faultingDisk = Mockery::mock($disk);
        $faultingDisk->shouldReceive('putFileAs')->once()->ordered()->andReturnUsing(
            function ($directory, $file, $name) use ($disk): string {
                $path = $disk->putFileAs($directory, $file, $name);
                $disk->assertExists($path);

                return $path;
            }
        );
        $faultingDisk->shouldReceive('putFileAs')->once()->ordered()->andReturnUsing(
            function ($directory, $file, $name) use ($disk): bool {
                // Model an adapter that leaves a partial original behind on failure.
                $disk->put($directory.'/'.$name, 'partial');

                return false;
            }
        );
        Storage::set('local', $faultingDisk);

        $this->withToken($this->token($this->admin))->post($this->url().'/batch', $this->batchPayload())
            ->assertInternalServerError();

        $this->assertFailedUploadPreservedExistingPhoto($existing, $disk);
    }

    public function test_batch_activity_failure_rolls_back_attempted_event_rows_and_originals(): void
    {
        $existing = $this->photo();
        $disk = Storage::disk('local');
        config(['app.debug' => true]);
        $beforeRollback = [];
        Activity::created(function (Activity $activity) use ($disk, &$beforeRollback): void {
            if ($activity->event === 'site_photo.batch_uploaded') {
                $files = $disk->allFiles();
                $beforeRollback = [
                    'files' => count($files),
                    'photos' => DB::table('site_photos')->count(),
                    'events' => DB::table('activity_log')->where('event', 'site_photo.batch_uploaded')->count(),
                ];
                throw new RuntimeException('Simulated failure while handling '.$files[0]);
            }
        });

        $response = $this->withToken($this->token($this->admin))->post($this->url().'/batch', $this->batchPayload())
            ->assertInternalServerError()
            ->assertJsonPath('message', 'The site photo upload could not be completed.');
        $this->assertSame(['files' => 3, 'photos' => 3, 'events' => 1], $beforeRollback);
        $this->assertStringNotContainsString('/site-photos/', json_encode($response->json(), JSON_UNESCAPED_SLASHES));

        $this->assertFailedUploadPreservedExistingPhoto($existing, $disk);
    }

    public function test_single_upload_audit_failure_rolls_back_the_row_and_cleans_the_new_original(): void
    {
        $existing = $this->photo();
        $disk = Storage::disk('local');
        $bytes = $disk->get($existing->storage_path);
        $faulted = false;
        Activity::created(function (Activity $activity) use ($disk, &$faulted): void {
            if ($activity->event === 'site_photo.uploaded') {
                $faulted = true;
                $this->assertDatabaseCount('site_photos', 2);
                $this->assertCount(2, $disk->allFiles());

                throw new RuntimeException('Simulated single-photo audit failure.');
            }
        });
        $this->withToken($this->token($this->admin))->post($this->url(), $this->payload())
            ->assertInternalServerError()->assertJsonPath('message', 'The site photo upload could not be completed.');

        $this->assertTrue($faulted);
        $this->assertFailedUploadPreservedExistingPhoto($existing, $disk);
        $this->assertSame($bytes, $disk->get($existing->storage_path));
    }

    public function test_stale_photo_reviews_and_uploader_metadata_update_are_rejected(): void
    {
        $photo = $this->photo(['uploaded_by' => $this->supervisor->id, 'caption' => 'Original caption']);
        $url = $this->url()."/{$photo->id}";
        $this->withToken($this->token($this->admin))->postJson($url.'/review', ['action' => 'approve'])->assertOk();
        $this->postJson($url.'/review', ['action' => 'approve'])
            ->assertUnprocessable()->assertJsonValidationErrors('approval_status');
        $this->postJson($url.'/review', ['action' => 'reject', 'review_notes' => 'Late rejection'])
            ->assertUnprocessable()->assertJsonValidationErrors('approval_status');

        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->supervisor))->patchJson($url, ['caption' => 'Stale caption'])->assertForbidden();
        $this->assertDatabaseHas('site_photos', [
            'id' => $photo->id, 'approval_status' => 'approved', 'caption' => 'Original caption',
            'reviewed_by' => $this->admin->id, 'is_client_visible' => false,
        ]);
        $this->assertSame(1, DB::table('activity_log')->where('event', 'site_photo.approved')->count());
        $this->assertDatabaseMissing('activity_log', ['event' => 'site_photo.rejected']);
        $this->assertDatabaseMissing('activity_log', ['event' => 'site_photo.updated']);
    }

    public function test_photo_mutations_reject_wrong_project_and_foreign_tenant(): void
    {
        $photo = $this->photo();
        $otherProject = $this->makeProject($this->company, $this->admin, 'PHOTO-C');
        $this->withToken($this->token($this->admin))
            ->postJson("/api/v1/projects/{$otherProject->id}/photos/{$photo->id}/review", ['action' => 'approve'])
            ->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->foreignAdmin))
            ->postJson($this->url()."/{$photo->id}/review", ['action' => 'approve'])->assertNotFound();
        $this->assertDatabaseHas('site_photos', ['id' => $photo->id, 'approval_status' => 'pending']);
        $this->assertDatabaseMissing('activity_log', ['event' => 'site_photo.approved']);
    }

    public function test_rejected_photo_is_corrected_resubmitted_and_reviewed_without_losing_original_or_history(): void
    {
        $report = $this->publishedReport();
        $uploaderToken = $this->token($this->supervisor);
        $adminToken = $this->token($this->admin);
        $id = $this->withToken($uploaderToken)->post($this->url(), $this->payload() + ['daily_site_report_id' => $report->id])
            ->assertCreated()->json('data.id');
        $url = $this->url()."/{$id}";
        $original = $this->photoRow($id);
        $disk = Storage::disk('local');
        $bytes = $disk->get($original['storage_path']);

        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)->postJson($url.'/review', ['action' => 'reject', 'review_notes' => 'Describe the completed work.'])
            ->assertOk()->assertJsonPath('data.approval_status', 'rejected');
        $rejection = DB::table('activity_log')->where('event', 'site_photo.rejected')->sole();
        $this->assertSame($this->admin->id, (int) $rejection->causer_id);
        $this->assertSame($id, (int) $rejection->subject_id);
        $this->assertNotNull($rejection->created_at);
        $this->assertSame('Describe the completed work.', json_decode($rejection->properties, true)['changes']['review_notes']);

        $this->app['auth']->forgetGuards();
        $this->withToken($uploaderToken)->patchJson($url, ['caption' => 'Footings complete', 'description' => 'North elevation'])
            ->assertOk()->assertJsonPath('data.approval_status', 'rejected')
            ->assertJsonPath('data.review_notes', 'Describe the completed work.')
            ->assertJsonPath('data.reviewed_by', $this->admin->id);
        $corrected = $this->photoRow($id);
        $this->assertSame(array_replace($original, [
            'caption' => 'Footings complete', 'description' => 'North elevation',
            'approval_status' => 'rejected', 'reviewed_by' => $this->admin->id,
            'reviewed_at' => $corrected['reviewed_at'], 'review_notes' => 'Describe the completed work.',
            'updated_at' => $corrected['updated_at'],
        ]), $corrected);

        $this->call('POST', $url.'/resubmit', server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: '{}')
            ->assertOk()->assertJsonPath('message', 'Photo resubmitted successfully.')
            ->assertJsonPath('data.id', $id)->assertJsonPath('data.uploader.id', $this->supervisor->id)
            ->assertJsonPath('data.daily_site_report_id', $report->id)->assertJsonPath('data.caption', 'Footings complete')
            ->assertJsonPath('data.approval_status', 'pending')->assertJsonPath('data.is_client_visible', false)
            ->assertJsonPath('data.reviewed_by', null)->assertJsonPath('data.reviewed_at', null)->assertJsonPath('data.review_notes', null)
            ->assertJsonMissingPath('data.storage_path')->assertJsonMissingPath('data.original_filename')->assertJsonMissingPath('data.stored_filename');
        $reset = $this->photoRow($id);
        $this->assertSame(array_replace($corrected, [
            'approval_status' => 'pending', 'is_client_visible' => 0,
            'reviewed_by' => null, 'reviewed_at' => null, 'review_notes' => null, 'updated_at' => $reset['updated_at'],
        ]), $reset);

        $event = DB::table('activity_log')->where('event', 'site_photo.resubmitted')->sole();
        $this->assertSame('site_photos', $event->log_name);
        $this->assertSame(SitePhoto::class, $event->subject_type);
        $this->assertSame($id, (int) $event->subject_id);
        $this->assertSame(User::class, $event->causer_type);
        $this->assertSame($this->supervisor->id, (int) $event->causer_id);
        $this->assertNotNull($event->created_at);
        $this->assertSame([
            'company_id' => $this->company->id, 'project_id' => $this->project->id, 'photo_id' => $id,
            'changes' => [
                'before' => ['approval_status' => 'rejected', 'is_client_visible' => false],
                'after' => ['approval_status' => 'pending', 'is_client_visible' => false],
            ],
        ], json_decode($event->properties, true));

        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)->patchJson($url.'/visibility', ['is_client_visible' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('is_client_visible');
        $this->postJson($url.'/review', ['action' => 'approve'])->assertOk()->assertJsonPath('data.review_notes', null)
            ->assertJsonPath('data.is_client_visible', false);
        $this->patchJson($url.'/visibility', ['is_client_visible' => true])->assertOk()->assertJsonPath('data.is_client_visible', true);
        $this->assertEquals($rejection, DB::table('activity_log')->where('id', $rejection->id)->first());
        $this->assertDatabaseCount('site_photos', 1);
        $this->assertSame($bytes, $disk->get($original['storage_path']));
        $this->assertSame([$original['storage_path']], $disk->allFiles());
    }

    public function test_admin_can_resubmit_unchanged_photos_with_or_without_an_uploader_using_an_empty_body(): void
    {
        $this->withToken($this->token($this->admin))->withHeader('Accept', 'application/json');
        foreach ([$this->supervisor->id, null] as $uploader) {
            $photo = $this->photo(['approval_status' => 'rejected', 'uploaded_by' => $uploader]);
            $this->post($this->url()."/{$photo->id}/resubmit")->assertOk()->assertJsonPath('data.approval_status', 'pending');
            $this->assertSame($uploader, $this->photoRow($photo->id)['uploaded_by']);
        }
    }

    public function test_resubmission_rejects_pending_approved_and_duplicate_requests_without_extra_writes(): void
    {
        $this->withToken($this->token($this->supervisor))->withHeader('Accept', 'application/json');
        foreach (['pending', 'approved', 'rejected'] as $status) {
            $photo = $this->photo(['approval_status' => $status, 'uploaded_by' => $this->supervisor->id]);
            $url = $this->url()."/{$photo->id}/resubmit";
            if ($status === 'rejected') {
                $this->post($url)->assertOk();
            }
            $before = $this->photoRow($photo->id);
            $bytes = Storage::disk('local')->get($photo->storage_path);
            $this->post($url)->assertUnprocessable()
                ->assertJsonPath('errors.approval_status.0', 'Only rejected photos can be resubmitted.');
            $this->assertSame($before, $this->photoRow($photo->id));
            $this->assertSame($bytes, Storage::disk('local')->get($photo->storage_path));
        }
        $this->assertSame(1, DB::table('activity_log')->where('event', 'site_photo.resubmitted')->count());
    }

    public function test_resubmission_authorization_and_scope_precede_workflow_validation(): void
    {
        $this->attach($this->project, $this->otherSupervisor, 'supervisor');
        $readOnly = $this->user($this->company, 'photo_viewer');
        $this->attach($this->project, $readOnly, 'supervisor');
        setPermissionsTeamId($this->company->id);
        try {
            $readOnly->givePermissionTo(Permission::findByName('photos.view', 'web'));
        } finally {
            setPermissionsTeamId(null);
        }
        $mixedAdmin = $this->user($this->company, 'company_admin');
        $this->grantRole($mixedAdmin, 'client');
        $unassigned = $this->user($this->company, 'site_supervisor');
        $suspended = $this->user($this->company, 'site_supervisor');
        $this->attach($this->project, $suspended, 'supervisor');
        $suspendedToken = $this->token($suspended);
        $suspended->forceFill(['status' => 'Suspended'])->save();
        $otherProject = $this->makeProject($this->company, $this->admin, 'PHOTO-WRONG');
        $photo = $this->photo(['approval_status' => 'rejected', 'uploaded_by' => $this->supervisor->id]);
        $withoutGrant = $this->photo(['approval_status' => 'rejected', 'uploaded_by' => $readOnly->id]);
        $unassignedPhoto = $this->photo(['approval_status' => 'rejected', 'uploaded_by' => $unassigned->id]);
        $orphan = $this->photo(['approval_status' => 'rejected', 'uploaded_by' => null]);
        $deleted = $this->photo(['approval_status' => 'rejected']);
        $this->withinCompany($this->company, fn () => $deleted->delete());
        $url = $this->url()."/{$photo->id}/resubmit";
        $before = DB::table('site_photos')->orderBy('id')->get()->all();

        foreach ([
            [$this->token($this->otherSupervisor), $url, 403],
            [$this->token($readOnly), $url, 403],
            [$this->token($readOnly), $this->url()."/{$withoutGrant->id}/resubmit", 403],
            [$this->token($this->client), $url, 403],
            [$this->token($mixedAdmin), $url, 404],
            [$this->token($this->supervisor), $this->url()."/{$orphan->id}/resubmit", 403],
            [$this->token($unassigned), $this->url()."/{$unassignedPhoto->id}/resubmit", 404],
            [$this->token($this->foreignAdmin), $url, 404],
            [$this->token($this->admin), "/api/v1/projects/{$otherProject->id}/photos/{$photo->id}/resubmit", 404],
            [$this->token($this->admin), $this->url().'/999999/resubmit', 404],
            [$this->token($this->admin), $this->url()."/{$deleted->id}/resubmit", 404],
            [$suspendedToken, $url, 403],
            ['', $url, 401],
        ] as [$token, $target, $status]) {
            $this->app['auth']->forgetGuards();
            $this->withToken($token)->withHeader('Accept', 'application/json')->post($target)->assertStatus($status)
                ->assertJsonMissingPath('errors.approval_status')->assertJsonMissingPath('errors.payload')->assertJsonMissingPath('data.approval_status');
        }

        $this->assertEquals($before, DB::table('site_photos')->orderBy('id')->get()->all());
        $this->assertDatabaseMissing('activity_log', ['event' => 'site_photo.resubmitted']);
    }

    public function test_resubmission_rejects_every_supplied_field_and_file_after_authorization(): void
    {
        $photo = $this->photo(['approval_status' => 'rejected']);
        $url = $this->url()."/{$photo->id}/resubmit";
        $before = $this->photoRow($photo->id);
        $this->withToken($this->token($this->admin))->withHeader('Accept', 'application/json');
        foreach ([
            ['unexpected' => 'value'], ['unexpected' => null], ['unexpected' => false], ['unexpected' => 0],
            ['unexpected' => ''], ['unexpected' => []], ['unexpected' => (object) []], ['caption' => 'Changed'],
            ['company_id' => $this->otherCompany->id], ['review_notes' => 'Changed'], ['is_client_visible' => false],
            ['storage_path' => 'somewhere'], ['correction_note' => null], [],
        ] as $payload) {
            $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('payload');
        }
        $this->post($url, ['caption' => ''])->assertUnprocessable()->assertJsonValidationErrors('payload');
        $this->post($url, ['photo' => $this->imageFile('unexpected.png')])->assertUnprocessable()->assertJsonValidationErrors('payload');
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->supervisor))->postJson($url, ['unexpected' => null])
            ->assertForbidden()->assertJsonMissingPath('errors.payload')->assertJsonMissingPath('errors.approval_status');
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->foreignAdmin))->postJson($url, ['unexpected' => null])
            ->assertNotFound()->assertJsonMissingPath('errors.payload')->assertJsonMissingPath('errors.approval_status');
        $this->assertSame($before, $this->photoRow($photo->id));
        $this->assertDatabaseMissing('activity_log', ['event' => 'site_photo.resubmitted']);
    }

    public function test_resubmitted_photo_stays_hidden_in_all_client_surfaces_when_the_report_is_published(): void
    {
        $report = $this->publishedReport();
        $reportBefore = DB::table('daily_site_reports')->find($report->id);
        $photo = $this->photo(['daily_site_report_id' => $report->id, 'approval_status' => 'rejected']);
        $published = $this->photo(['daily_site_report_id' => $report->id, 'approval_status' => 'approved', 'is_client_visible' => true]);
        $publishedBefore = $this->photoRow($published->id);
        $url = $this->url()."/{$photo->id}";
        $this->withToken($this->token($this->admin))->post($url.'/resubmit')->assertOk();
        $this->get($url.'/file')->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->client));
        $reportUrl = "/api/v1/projects/{$this->project->id}/daily-reports/{$report->id}";
        foreach ([$this->url(), '/api/v1/site-photos', $reportUrl.'/photos'] as $listUrl) {
            $this->getJson($listUrl)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $published->id);
        }
        $this->getJson($url)->assertNotFound();
        $this->getJson($url.'/file')->assertNotFound();
        $this->getJson($reportUrl)->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertEquals($reportBefore, DB::table('daily_site_reports')->find($report->id));
        $this->assertSame($publishedBefore, $this->photoRow($published->id));
    }

    public function test_audit_failure_rolls_back_resubmission_and_allows_a_later_request(): void
    {
        $photo = $this->photo(['daily_site_report_id' => $this->publishedReport()->id, 'caption' => 'Keep this caption']);
        $url = $this->url()."/{$photo->id}";
        $this->withToken($this->token($this->admin))->postJson($url.'/review', ['action' => 'reject', 'review_notes' => 'Original feedback'])->assertOk();
        // Exercise restoration of all workflow fields, including a legacy visibility value.
        DB::table('site_photos')->where('id', $photo->id)->update(['is_client_visible' => true]);
        $before = $this->photoRow($photo->id);
        $audit = DB::table('activity_log')->orderBy('id')->get()->all();
        $disk = Storage::disk('local');
        $bytes = $disk->get($photo->storage_path);
        $faulted = false;
        Activity::created(function (Activity $activity) use ($photo, &$faulted): void {
            if ($activity->event === 'site_photo.resubmitted' && ! $faulted) {
                $faulted = true;
                $this->assertDatabaseHas('activity_log', ['id' => $activity->id, 'event' => 'site_photo.resubmitted']);
                $this->assertSame('pending', $this->photoRow($photo->id)['approval_status']);

                throw new RuntimeException('Simulated resubmission audit failure.');
            }
        });
        $this->post($url.'/resubmit')->assertInternalServerError();
        $this->assertTrue($faulted);
        $this->assertSame($before, $this->photoRow($photo->id));
        $this->assertEquals($audit, DB::table('activity_log')->orderBy('id')->get()->all());
        $this->assertSame($bytes, $disk->get($photo->storage_path));
        $this->assertSame([$photo->storage_path], $disk->allFiles());

        $this->post($url.'/resubmit')->assertOk()->assertJsonPath('data.approval_status', 'pending');
        $this->assertSame(1, DB::table('activity_log')->where('event', 'site_photo.resubmitted')->count());
        $this->assertEquals($audit, DB::table('activity_log')->where('event', '!=', 'site_photo.resubmitted')->orderBy('id')->get()->all());
        $this->assertSame($bytes, $disk->get($photo->storage_path));
        $this->assertSame([$photo->storage_path], $disk->allFiles());
    }

    public function test_derivative_migration_preserves_legacy_photos_and_enforces_scoped_metadata(): void
    {
        $db = DB::connection();
        $this->assertSame('sqlite', $db->getDriverName());
        $this->assertSame(':memory:', $db->getDatabaseName());
        $this->assertSame('', $db->getPdo()->query('PRAGMA database_list')->fetch()['file']);
        $this->assertSame(1, (int) $db->getPdo()->query('PRAGMA foreign_keys')->fetchColumn());
        $migration = require database_path('migrations/2026_12_16_090000_create_site_photo_derivatives_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('site_photo_derivatives'));
        $photo = $this->photo(['approval_status' => 'approved', 'is_client_visible' => true]);
        $original = $this->photoRow($photo->id);
        $migration->up();
        $this->assertTrue(Schema::hasTable('site_photo_derivatives'));
        $this->assertSame($original, $this->photoRow($photo->id));
        $this->assertDatabaseCount('site_photo_derivatives', 0);

        $pending = $this->withinCompany($this->company, function () use ($photo): SitePhotoDerivative {
            $pending = new SitePhotoDerivative;
            $pending->forceFill(['variant' => SitePhotoDerivative::VARIANT_THUMBNAIL]);
            $photo->derivatives()->save($pending);
            $this->assertTrue($photo->derivatives()->sole()->is($pending));
            $this->assertTrue($pending->photo()->sole()->is($photo));

            return $pending->fresh();
        });
        $this->assertSame(SitePhotoDerivative::STATUS_PENDING, $pending->status);
        $this->assertSame(SitePhotoDerivative::PROCESSING_VERSION, $pending->processing_version);
        foreach (['disk', 'path', 'mime_type', 'size_bytes', 'width', 'height', 'failure_code'] as $field) {
            $this->assertNull($pending->{$field});
        }
        $this->withinCompany($this->otherCompany, function () use ($pending): void {
            $this->assertNull(SitePhotoDerivative::find($pending->id));
        });

        $preview = ['site_photo_id' => $photo->id, 'variant' => SitePhotoDerivative::VARIANT_PREVIEW];
        foreach ([
            [$preview + ['status' => 'unknown'], 'CHECK constraint failed'],
            [array_replace($preview, ['variant' => 'unknown']), 'CHECK constraint failed'],
            [array_replace($preview, ['variant' => SitePhotoDerivative::VARIANT_THUMBNAIL]), 'UNIQUE constraint failed'],
            [array_replace($preview, ['site_photo_id' => 999999]), 'FOREIGN KEY constraint failed'],
        ] as [$row, $error]) {
            try {
                DB::table('site_photo_derivatives')->insert($row);
                $this->fail('Expected derivative schema constraint failure.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString($error, $exception->getMessage());
            }
        }
        DB::table('site_photo_derivatives')->insert($preview + ['status' => SitePhotoDerivative::STATUS_FAILED]);
        $this->withinCompany($this->company, function () use ($photo): void {
            $this->assertSame(2, $photo->derivatives()->count());
            $photo->delete();
            $this->assertSame(0, $photo->derivatives()->count());
        });
        $this->assertDatabaseCount('site_photo_derivatives', 2);
        $deleted = $this->photoRow($photo->id);
        $migration->down();
        $this->assertFalse(Schema::hasTable('site_photo_derivatives'));
        $migration->up();
        $this->assertDatabaseCount('site_photo_derivatives', 0);
        $this->assertSame($deleted, $this->photoRow($photo->id));
    }

    public function test_protected_variants_stream_webp_with_generation_disabled_and_keep_original_endpoint_compatible(): void
    {
        config(['site_photos.derivatives_enabled' => false]);
        $report = $this->publishedReport();
        $photo = $this->photo(['daily_site_report_id' => $report->id]);
        $this->readyDerivative($photo, 'thumbnail');
        $this->readyDerivative($photo, 'preview');
        $original = Storage::disk('local')->get($photo->storage_path);
        $url = $this->url()."/{$photo->id}/file";
        $before = $this->deliveryState();
        $this->withToken($this->token($this->admin));

        DB::enableQueryLog();
        try {
            $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')
                ->assertHeader('Content-Length', (string) strlen($original))
                ->assertHeader('Content-Disposition', 'inline; filename="site-photo-'.$photo->id.'.png"')
                ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeaderMissing('X-Site-Photo-Variant');
            $this->assertSame($original, $response->streamedContent());
            $this->assertSame([], $this->derivativeQueries());

            foreach (['thumbnail', 'preview'] as $variant) {
                DB::flushQueryLog();
                $bytes = $this->derivativeBytes($variant);
                $response = $this->get($url.'/'.$variant)->assertOk()
                    ->assertHeader('Content-Type', 'image/webp')->assertHeader('Content-Length', (string) strlen($bytes))
                    ->assertHeader('Content-Disposition', 'inline; filename="site-photo-'.$photo->id.'-'.$variant.'.webp"')
                    ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Content-Type-Options', 'nosniff')
                    ->assertHeader('X-Site-Photo-Variant', $variant);
                $this->assertSame($bytes, $response->streamedContent());
                $queries = $this->derivativeQueries();
                $this->assertCount(1, $queries);
                $this->assertContains($variant, $queries[0]['bindings']);
            }
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertEquals($before, $this->deliveryState());
    }

    public function test_original_fallback_covers_legacy_rows_unusable_metadata_and_missing_files(): void
    {
        $photo = $this->photo();
        $url = $this->url()."/{$photo->id}/file/thumbnail";
        $original = Storage::disk('local')->get($photo->storage_path);
        $this->withToken($this->token($this->admin));
        $this->assertOriginalFallback($url, $photo, $original);
        foreach ([
            ['status' => 'pending', 'disk' => null, 'path' => null],
            ['status' => 'failed'],
            ['processing_version' => 2],
            ['disk' => 'public'],
            ['mime_type' => 'image/png'],
            ['width' => 0],
            ['height' => null],
            ['width' => 401],
            ['width' => 3],
            ['size_bytes' => 0],
            ['size_bytes' => 1],
        ] as $overrides) {
            $this->readyDerivative($photo, 'thumbnail', $overrides);
            $before = $this->deliveryState();
            $this->assertOriginalFallback($url, $photo, $original);
            $this->assertEquals($before, $this->deliveryState());
        }

        $path = $this->readyDerivative($photo, 'thumbnail');
        Storage::disk('local')->put($path, $original);
        $this->assertOriginalFallback($url, $photo, $original);
        Storage::disk('local')->delete($path);
        $this->assertOriginalFallback($url, $photo, $original);
        Storage::disk('local')->delete($photo->storage_path);
        $this->getJson($url)->assertNotFound();
        $this->readyDerivative($photo, 'thumbnail');
        $response = $this->get($url)->assertOk()->assertHeader('X-Site-Photo-Variant', 'thumbnail');
        $this->assertSame($this->derivativeBytes('thumbnail'), $response->streamedContent());
        $this->getJson($this->url()."/{$photo->id}/file")->assertNotFound();
    }

    public function test_variant_falls_back_before_migration_but_surfaces_unrelated_database_failure(): void
    {
        config(['site_photos.derivatives_enabled' => false]);
        $photo = $this->photo();
        $url = $this->url()."/{$photo->id}/file/preview";
        $this->withToken($this->token($this->admin));
        $migration = require database_path('migrations/2026_12_16_090000_create_site_photo_derivatives_table.php');
        $migration->down();
        try {
            $id = $this->post($this->url(), $this->payload())->assertCreated()->json('data.id');
            $this->post($this->url().'/batch', $this->batchPayload())->assertCreated()->assertJsonCount(2, 'data');
            $this->patchJson($this->url()."/{$id}", ['caption' => 'Original-only upload'])->assertOk();
            $this->postJson($this->url()."/{$id}/review", ['action' => 'approve'])->assertOk();
            $this->getJson($this->url())->assertOk()->assertJsonCount(4, 'data');
            $this->get($this->url()."/{$id}/file")->assertOk()->assertHeaderMissing('X-Site-Photo-Variant');
            $this->assertDatabaseCount('jobs', 0);
            $this->assertOriginalFallback($url, $photo, Storage::disk('local')->get($photo->storage_path));
            Schema::create('site_photo_derivatives', fn ($table) => $table->id());
            $this->withoutExceptionHandling();
            try {
                $this->get($url);
                $this->fail('The unrelated database failure should have propagated.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('no such column', $exception->getMessage());
            }
        } finally {
            $migration->down();
            $migration->up();
        }
    }

    public function test_variant_authorization_matches_the_original_and_precedes_derivative_lookup(): void
    {
        $visible = ['approval_status' => 'approved', 'is_client_visible' => true];
        $draftParent = $this->publishedReport();
        DB::table('daily_site_reports')->where('id', $draftParent->id)->update(['status' => 'draft', 'is_client_visible' => false]);
        $published = $this->photo($visible + ['daily_site_report_id' => $draftParent->id]);
        $this->readyDerivative($published, 'preview');
        $pending = $this->photo(['approval_status' => 'pending', 'is_client_visible' => true]);
        $rejected = $this->photo(['approval_status' => 'rejected', 'is_client_visible' => true]);
        $unpublished = $this->photo(['approval_status' => 'approved', 'is_client_visible' => false]);
        $deleted = $this->photo($visible);
        foreach ([$pending, $rejected, $unpublished, $deleted] as $photo) {
            $this->readyDerivative($photo, 'preview');
        }
        $this->withinCompany($this->company, fn () => $deleted->delete());
        $mixed = $this->user($this->company, 'company_admin');
        $this->grantRole($mixed, 'client');
        $viewer = $this->user($this->company, 'no_photo_view');
        $this->attach($this->project, $viewer, 'supervisor');
        $otherProject = $this->makeProject($this->company, $this->admin, 'PHOTO-VARIANT-OTHER');
        $publishedUrl = $this->url()."/{$published->id}/file";
        $this->getJson($publishedUrl.'/preview')->assertUnauthorized();
        $this->withToken($this->token($this->admin))->getJson($publishedUrl.'/original')->assertNotFound();

        DB::enableQueryLog();
        try {
            foreach ([
                [$this->client, $this->url()."/{$pending->id}/file"],
                [$this->client, $this->url()."/{$rejected->id}/file"],
                [$this->client, $this->url()."/{$unpublished->id}/file"],
                [$mixed, $this->url()."/{$pending->id}/file"],
                [$mixed, $publishedUrl],
                [$this->admin, $this->url()."/{$deleted->id}/file"],
                [$this->foreignAdmin, $publishedUrl],
                [$viewer, $publishedUrl],
                [$this->otherSupervisor, $publishedUrl],
                [$this->admin, "/api/v1/projects/{$otherProject->id}/photos/{$published->id}/file"],
            ] as [$user, $url]) {
                $this->app['auth']->forgetGuards();
                DB::flushQueryLog();
                $this->withToken($this->token($user))->getJson($url)->assertNotFound();
                $this->getJson($url.'/preview')->assertNotFound();
                $this->assertSame([], $this->derivativeQueries());
            }
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->attach($this->project, $mixed, 'client');
        foreach ([$this->client, $mixed] as $user) {
            $this->app['auth']->forgetGuards();
            $this->withToken($this->token($user));
            $response = $this->get($publishedUrl.'/preview')->assertOk()->assertHeader('X-Site-Photo-Variant', 'preview');
            $this->assertSame($this->derivativeBytes('preview'), $response->streamedContent());
        }
    }

    public function test_derivative_metadata_cannot_point_outside_its_private_photo_directory(): void
    {
        $photo = $this->photo();
        $otherPhoto = $this->photo();
        $otherPath = $this->readyDerivative($otherPhoto, 'thumbnail');
        $foreignPath = "companies/{$this->otherCompany->id}/projects/{$this->foreignProject->id}/site-photos/derivatives/{$photo->id}/1/".str_repeat('a', 32).'.webp';
        $disk = Storage::disk('local');
        $disk->put($foreignPath, $this->derivativeBytes('thumbnail'));
        $url = $this->url()."/{$photo->id}/file/thumbnail";
        $original = $disk->get($photo->storage_path);
        $this->withToken($this->token($this->admin));
        // Remove the other row while retaining its file so the disk/path unique index
        // does not mask the delivery-time scope checks.
        DB::table('site_photo_derivatives')->where('site_photo_id', $otherPhoto->id)->delete();
        foreach ([$foreignPath, $otherPath, $disk->path($foreignPath), 'companies/../'.$foreignPath] as $path) {
            $this->readyDerivative($photo, 'thumbnail', ['path' => $path]);
            $this->assertOriginalFallback($url, $photo, $original);
        }
    }

    public function test_original_only_photo_keeps_its_lifecycle_without_dispatch_when_generation_is_enabled(): void
    {
        $report = $this->publishedReport();
        $photo = $this->photo(['daily_site_report_id' => $report->id, 'uploaded_by' => $this->supervisor->id]);
        $reportRow = DB::table('daily_site_reports')->find($report->id);
        $original = $this->photoRow($photo->id);
        $disk = Storage::disk('local');
        $bytes = $disk->get($photo->storage_path);
        $hash = hash('sha256', $bytes);
        $url = $this->url()."/{$photo->id}";
        $admin = $this->token($this->admin);
        config(['site_photos.derivatives_enabled' => true]);

        $this->withToken($admin);
        foreach ([$this->url(), '/api/v1/site-photos', "/api/v1/projects/{$this->project->id}/daily-reports/{$report->id}/photos"] as $listing) {
            $this->getJson($listing)->assertOk()->assertJsonPath('data.0.id', $photo->id)->assertJsonMissingPath('data.0.derivatives');
        }
        $this->getJson($url)->assertOk()->assertJsonPath('data.id', $photo->id)->assertJsonMissingPath('data.derivatives');
        $this->assertSame($bytes, $this->get($url.'/file')->assertOk()->streamedContent());
        foreach (['thumbnail', 'preview'] as $variant) {
            $this->assertOriginalFallback($url.'/file/'.$variant, $photo, $bytes);
        }
        $this->assertSame($original, $this->photoRow($photo->id));
        $this->assertDatabaseCount('activity_log', 0);

        $this->postJson($url.'/review', ['action' => 'reject', 'review_notes' => 'Keep the original in the photo record.'])->assertOk();
        $rejection = DB::table('activity_log')->where('event', 'site_photo.rejected')->sole();
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->supervisor))->patchJson($url, ['caption' => 'Corrected'])->assertOk()
            ->assertJsonPath('data.review_notes', 'Keep the original in the photo record.');
        $this->post($url.'/resubmit')->assertOk()->assertJsonPath('data.approval_status', 'pending');
        $this->app['auth']->forgetGuards();
        $this->withToken($admin)->postJson($url.'/review', ['action' => 'approve'])->assertOk();
        $this->patchJson($url.'/visibility', ['is_client_visible' => true])->assertOk();
        $this->patchJson($url.'/visibility', ['is_client_visible' => false])->assertOk();
        $this->deleteJson($url)->assertOk();
        foreach (['/file', '/file/thumbnail', '/file/preview'] as $path) {
            $this->getJson($url.$path)->assertNotFound();
        }
        $final = $this->photoRow($photo->id);
        $this->assertSame(array_replace($original, [
            'caption' => 'Corrected', 'approval_status' => 'approved', 'reviewed_by' => $this->admin->id,
            'reviewed_at' => $final['reviewed_at'], 'updated_at' => $final['updated_at'], 'deleted_at' => $final['deleted_at'],
        ]), $final);
        $this->assertSoftDeleted('site_photos', ['id' => $photo->id]);
        $this->assertSame($hash, hash('sha256', $disk->get($photo->storage_path)));
        $this->assertEquals($reportRow, DB::table('daily_site_reports')->find($report->id));
        $this->assertEquals($rejection, DB::table('activity_log')->find($rejection->id));
        $this->assertDatabaseCount('site_photo_derivatives', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_mixed_variant_states_are_independent_and_ready_files_survive_photo_mutations_and_soft_delete(): void
    {
        $photo = $this->photo(['approval_status' => 'rejected', 'review_notes' => 'Historical feedback']);
        $disk = Storage::disk('local');
        $original = $disk->get($photo->storage_path);
        $url = $this->url()."/{$photo->id}";
        $this->withToken($this->token($this->admin));
        foreach ([
            ['pending', 'pending'], ['ready', 'pending'], ['ready', 'failed'],
            ['failed', 'ready'], ['failed', 'failed'],
        ] as [$thumbnailStatus, $previewStatus]) {
            $statuses = ['thumbnail' => $thumbnailStatus, 'preview' => $previewStatus];
            foreach ($statuses as $variant => $status) {
                $this->readyDerivative($photo, $variant, $status === 'ready'
                    ? [] : ['status' => $status, 'path' => null, 'disk' => null]);
            }
            $before = $this->deliveryState();
            foreach ($statuses as $variant => $status) {
                $variantUrl = $url.'/file/'.$variant;
                if ($status === 'ready') {
                    $response = $this->get($variantUrl)->assertOk()->assertHeader('X-Site-Photo-Variant', $variant)
                        ->assertHeader('Content-Type', 'image/webp');
                    $this->assertSame($this->derivativeBytes($variant), $response->streamedContent());
                } else {
                    $this->assertOriginalFallback($variantUrl, $photo, $original);
                }
            }
            $this->assertEquals($before, $this->deliveryState());
        }

        $paths = [];
        foreach (['thumbnail', 'preview'] as $variant) {
            $paths[$variant] = $this->readyDerivative($photo, $variant);
        }
        $ready = DB::table('site_photo_derivatives')->orderBy('id')->get()->all();
        $files = $disk->allFiles();
        config(['site_photos.derivatives_enabled' => true]);
        $this->patchJson($url, ['description' => 'Metadata only'])->assertOk();
        $this->post($url.'/resubmit')->assertOk();
        $this->deleteJson($url)->assertOk();
        $this->getJson($url.'/file')->assertNotFound();
        foreach ($paths as $variant => $path) {
            $this->getJson($url.'/file/'.$variant)->assertNotFound();
            $this->assertSame($this->derivativeBytes($variant), $disk->get($path));
        }
        $this->assertEquals($ready, DB::table('site_photo_derivatives')->orderBy('id')->get()->all());
        $this->assertSame($files, $disk->allFiles());
        $this->assertSame(hash('sha256', $original), hash('sha256', $disk->get($photo->storage_path)));
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_original_fallback_preserves_historical_formats_and_inputs_outside_worker_limits(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('GD is required to generate isolated historical-image fixtures.');
        }
        $encode = static function (int $width, int $height, string $format): string {
            $image = imagecreatetruecolor($width, $height);
            ob_start();
            ('image'.$format)($image);

            return ob_get_clean();
        };
        $webp = $this->derivativeBytes('thumbnail');
        $chunk = static fn (string $tag, string $data): string => $tag.pack('V', strlen($data)).$data.(strlen($data) % 2 ? "\0" : '');
        $frame = "\0\0\0\0\0\0\x01\0\0\x02\0\0\x64\0\0\0".substr($webp, 12);
        $animation = 'WEBP'.$chunk('VP8X', "\x02\0\0\0\x01\0\0\x02\0\0").$chunk('ANIM', str_repeat("\0", 6))
            .str_repeat($chunk('ANMF', $frame), 2);
        config(['site_photos.derivatives_enabled' => false]);
        $this->withToken($this->token($this->admin));
        foreach ([
            ['jpg', 'image/jpeg', $encode(24, 48, 'jpeg'), [24, 48]],
            ['png', 'image/png', $encode(8193, 2, 'png'), [8193, 2]],
            ['webp', 'image/webp', $webp, [2, 3]],
            ['webp', 'image/webp', 'RIFF'.pack('V', strlen($animation)).$animation, [2, 3]],
        ] as [$extension, $mime, $bytes, $dimensions]) {
            $this->assertSame($dimensions, array_slice(getimagesizefromstring($bytes), 0, 2));
            $id = $this->post($this->url(), ['photo' => UploadedFile::fake()->createWithContent('fixture.'.$extension, $bytes)] + $this->payload())
                ->assertCreated()->assertJsonPath('data.mime_type', $mime)->json('data.id');
            $photo = $this->withinCompany($this->company, fn () => SitePhoto::findOrFail($id));
            $url = $this->url()."/{$id}/file";
            $hash = hash('sha256', $bytes);
            $before = $this->deliveryState();
            foreach (['thumbnail', 'preview'] as $variant) {
                $this->assertOriginalFallback($url.'/'.$variant, $photo, $bytes, $extension);
            }
            $this->assertEquals($before, $this->deliveryState());
            $this->assertSame($hash, hash('sha256', Storage::disk('local')->get($photo->storage_path)));
        }
        $this->assertDatabaseCount('site_photo_derivatives', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    private function assertOriginalFallback(string $url, SitePhoto $photo, string $original, string $extension = 'png'): void
    {
        $response = $this->get($url)->assertOk()->assertHeader('Content-Type', $photo->mime_type)
            ->assertHeader('Content-Length', (string) strlen($original))
            ->assertHeader('Content-Disposition', 'inline; filename="site-photo-'.$photo->id.'.'.$extension.'"')
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Site-Photo-Variant', 'original');
        $this->assertSame($original, $response->streamedContent());
    }

    private function readyDerivative(SitePhoto $photo, string $variant, array $overrides = []): string
    {
        $path = "companies/{$photo->company_id}/projects/{$photo->project_id}/site-photos/derivatives/{$photo->id}/1/".bin2hex(random_bytes(16)).'.webp';
        $bytes = $this->derivativeBytes($variant);
        Storage::disk('local')->put($path, $bytes);
        [$width, $height] = $variant === 'thumbnail' ? [2, 3] : [3, 2];
        DB::table('site_photo_derivatives')->updateOrInsert(['site_photo_id' => $photo->id, 'variant' => $variant], $overrides + [
            'status' => 'ready', 'disk' => 'local', 'path' => $path, 'mime_type' => 'image/webp',
            'width' => $width, 'height' => $height, 'size_bytes' => strlen($bytes), 'processing_version' => 1,
        ]);

        return $path;
    }

    private function derivativeBytes(string $variant): string
    {
        return base64_decode($variant === 'thumbnail'
            ? 'UklGRiQAAABXRUJQVlA4IBgAAAAwAQCdASoCAAMAAUAmJaQAA3AA/v02aAA='
            : 'UklGRiQAAABXRUJQVlA4IBgAAAAwAQCdASoDAAIAAUAmJaQAA3AA/v02aAA=');
    }

    private function derivativeQueries(): array
    {
        return array_values(array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'site_photo_derivatives')));
    }

    private function deliveryState(): array
    {
        return array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->all(), [
            'site_photos', 'site_photo_derivatives', 'daily_site_reports', 'activity_log', 'jobs',
        ]);
    }

    private function photoRow(int $id): array
    {
        return (array) DB::table('site_photos')->where('id', $id)->sole();
    }

    private function publishedReport(): DailySiteReport
    {
        return $this->withinCompany($this->company, fn () => DailySiteReport::factory()->create([
            'company_id' => $this->company->id, 'project_id' => $this->project->id, 'created_by' => $this->admin->id,
            'status' => 'approved', 'is_client_visible' => true,
        ]));
    }

    private function batchPayload(): array
    {
        return [
            'photos' => [$this->imageFile('first.png'), $this->imageFile('second.png')],
            'photo_date' => '2026-10-20',
            'time_category' => 'morning',
        ];
    }

    private function assertFailedUploadPreservedExistingPhoto(SitePhoto $existing, FilesystemAdapter $disk): void
    {
        $this->assertDatabaseCount('site_photos', 1);
        $this->assertDatabaseHas('site_photos', ['id' => $existing->id, 'storage_path' => $existing->storage_path]);
        $this->assertSame([$existing->storage_path], $disk->allFiles());
        $this->assertDatabaseMissing('activity_log', ['event' => 'site_photo.batch_uploaded']);
        $this->assertDatabaseMissing('activity_log', ['event' => 'site_photo.uploaded']);
    }

    private function user(Company $company, string $role): User
    {
        $u = User::factory()->for($company)->create(['status' => 'Active']);
        $this->grantRole($u, $role);

        return $u;
    }

    private function makeProject(Company $c, User $u, string $code): Project
    {
        return $this->withinCompany($c, fn () => Project::factory()->for($c)->create(['created_by' => $u->id, 'currency' => $c->currency, 'code' => $code]));
    }

    private function attach(Project $p, User $u, string $type): void
    {
        $p->members()->attach($u->id, ['company_id' => $p->company_id, 'assignment_type' => $type, 'assigned_by' => $p->created_by, 'assigned_at' => now()]);
    }

    private function token(User $u): string
    {
        return $u->createToken('photo-test')->plainTextToken;
    }

    private function url(): string
    {
        return "/api/v1/projects/{$this->project->id}/photos";
    }

    private function payload(string $name = 'photo.png'): array
    {
        return ['photo' => $this->imageFile(basename($name)), 'caption' => 'Foundation', 'photo_date' => '2026-10-20', 'time_category' => 'morning'];
    }

    private function photo(array $attributes = []): SitePhoto
    {
        $file = $this->imageFile('stored.png');
        $name = uniqid().'.png';
        $path = "companies/{$this->company->id}/projects/{$this->project->id}/site-photos/{$name}";
        Storage::disk('local')->putFileAs(dirname($path), $file, $name);

        return $this->withinCompany($this->company, fn () => SitePhoto::forceCreate(array_merge(['company_id' => $this->company->id, 'project_id' => $this->project->id, 'uploaded_by' => $this->admin->id, 'photo_date' => '2026-10-20', 'time_category' => 'morning', 'original_filename' => 'stored.png', 'stored_filename' => $name, 'storage_disk' => 'local', 'storage_path' => $path, 'mime_type' => 'image/png', 'file_size' => 68, 'approval_status' => 'pending', 'is_client_visible' => false], $attributes)));
    }

    private function imageFile(string $name, ?int $bytes = null): UploadedFile
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        if ($bytes !== null && $bytes > strlen($png)) {
            $png .= str_repeat("\0", $bytes - strlen($png));
        }

        return UploadedFile::fake()->createWithContent($name, $png);
    }
}
