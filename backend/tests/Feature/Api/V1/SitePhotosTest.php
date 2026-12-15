<?php

namespace Tests\Feature\Api\V1;

use App\Models\Company;
use App\Models\DailySiteReport;
use App\Models\Project;
use App\Models\SitePhoto;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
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
            [$this->token($mixedAdmin), $url, 403],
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
