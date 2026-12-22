<?php

namespace Tests\Feature\Api\V1;

use App\Models\Company;
use App\Models\DailySiteReport;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class DailySiteReportsTest extends TestCase
{
    use RefreshDatabase;

    private Company $companyA;

    private Company $companyB;

    private User $adminA;

    private User $reviewerA;

    private User $adminB;

    private User $supervisorA;

    private User $otherSupervisorA;

    private User $clientA;

    private Project $projectA;

    private Project $projectB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->companyA = Company::factory()->create();
        $this->companyB = Company::factory()->create();
        $this->adminA = $this->user($this->companyA, 'company_admin');
        $this->reviewerA = $this->user($this->companyA, 'company_admin');
        $this->adminB = $this->user($this->companyB, 'company_admin');
        $this->supervisorA = $this->user($this->companyA, 'site_supervisor');
        $this->otherSupervisorA = $this->user($this->companyA, 'site_supervisor');
        $this->clientA = $this->user($this->companyA, 'client');
        $this->projectA = $this->project($this->companyA, $this->adminA, 'A-001');
        $this->projectB = $this->project($this->companyB, $this->adminB, 'B-001');
        $this->attach($this->projectA, $this->supervisorA, 'supervisor');
        $this->attach($this->projectA, $this->clientA, 'client');
    }

    public function test_admin_and_assigned_supervisor_create_drafts_with_server_ownership_and_totals(): void
    {
        $response = $this->withToken($this->token($this->adminA))->postJson($this->collectionUrl(), $this->payload('2026-10-19'))
            ->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.is_client_visible', false)
            ->assertJsonPath('data.total_workers_present', 23);
        $this->assertDatabaseHas('daily_site_reports', [
            'id' => $response->json('data.id'), 'company_id' => $this->companyA->id,
            'project_id' => $this->projectA->id, 'created_by' => $this->adminA->id,
        ]);

        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->supervisorA))->postJson($this->collectionUrl(), $this->payload('2026-10-20'))
            ->assertCreated()->assertJsonPath('data.total_workers_present', 23);
    }

    public function test_unassigned_supervisor_client_and_cross_company_project_cannot_create(): void
    {
        $this->withToken($this->token($this->otherSupervisorA))->postJson($this->collectionUrl(), $this->payload())->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->clientA))->postJson($this->collectionUrl(), $this->payload())->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->adminA))->postJson(
            "/api/v1/projects/{$this->projectB->id}/daily-reports", $this->payload(),
        )->assertNotFound();
    }

    public function test_creation_rejects_protected_fields_and_conflicting_total(): void
    {
        $this->withToken($this->token($this->adminA))->postJson($this->collectionUrl(), array_merge($this->payload(), [
            'company_id' => $this->companyB->id, 'project_id' => $this->projectB->id,
            'created_by' => $this->adminB->id, 'status' => 'approved', 'is_client_visible' => true,
            'total_workers_present' => 999, 'reviewed_by' => $this->adminA->id,
            'reviewed_at' => now()->toIso8601String(), 'review_notes' => 'Injected',
        ]))->assertUnprocessable()->assertJsonValidationErrors([
            'company_id', 'project_id', 'created_by', 'status', 'is_client_visible',
            'total_workers_present', 'reviewed_by', 'reviewed_at', 'review_notes',
        ]);
    }

    public function test_workforce_progress_and_active_date_validation_are_enforced(): void
    {
        $token = $this->token($this->adminA);
        $this->withToken($token)->postJson($this->collectionUrl(), array_merge($this->payload(), [
            'workers' => [['worker_type' => 'mason', 'workers_present' => -1]],
            'progress_percentage' => 101,
        ]))->assertUnprocessable()->assertJsonValidationErrors(['workers.0.workers_present', 'progress_percentage']);
        $this->withToken($token)->postJson($this->collectionUrl(), array_merge($this->payload(), ['workers' => [
            ['worker_type' => 'mason', 'workers_present' => 1], ['worker_type' => 'mason', 'workers_present' => 2],
        ]]))->assertUnprocessable()->assertJsonValidationErrors(['workers.1.worker_type']);
        $this->withToken($token)->postJson($this->collectionUrl(), $this->payload('2026-10-19'))->assertCreated();
        $this->withToken($token)->postJson($this->collectionUrl(), $this->payload('2026-10-19'))
            ->assertUnprocessable()->assertJsonValidationErrors(['report_date']);
    }

    public function test_admin_and_assigned_supervisor_list_reports_but_unassigned_supervisor_gets_not_found(): void
    {
        $report = $this->report($this->projectA, $this->supervisorA, ['report_date' => '2026-10-19']);
        $this->report($this->projectB, $this->adminB, ['report_date' => '2026-10-19']);
        foreach ([$this->adminA, $this->supervisorA] as $user) {
            $this->withToken($this->token($user))->getJson($this->collectionUrl().'?date=2026-10-19&search=Daily')
                ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $report->id);
            $this->app['auth']->forgetGuards();
        }
        $this->withToken($this->token($this->otherSupervisorA))->getJson($this->collectionUrl())->assertNotFound();
    }

    public function test_client_list_exposes_only_approved_visible_reports_without_hidden_counts(): void
    {
        $this->report($this->projectA, $this->supervisorA, ['report_date' => '2026-10-16', 'status' => 'draft']);
        $this->report($this->projectA, $this->supervisorA, ['report_date' => '2026-10-17', 'status' => 'submitted']);
        $this->report($this->projectA, $this->supervisorA, ['report_date' => '2026-10-18', 'status' => 'changes_required']);
        $this->report($this->projectA, $this->supervisorA, ['report_date' => '2026-10-19', 'status' => 'approved', 'is_client_visible' => false]);
        $visible = $this->report($this->projectA, $this->supervisorA, ['report_date' => '2026-10-20', 'status' => 'approved', 'is_client_visible' => true]);

        $this->withToken($this->token($this->clientA))->getJson($this->collectionUrl())
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $visible->id)
            ->assertJsonMissingPath('data.0.review_notes');
    }

    public function test_report_details_enforce_company_project_and_client_visibility(): void
    {
        $report = $this->report($this->projectA, $this->supervisorA);
        $foreign = $this->report($this->projectB, $this->adminB);
        $this->withToken($this->token($this->adminA))->getJson($this->reportUrl($report))->assertOk();
        $this->withToken($this->token($this->adminA))->getJson($this->reportUrl($foreign))->assertNotFound();
        $this->withToken($this->token($this->adminA))->getJson(
            "/api/v1/projects/{$this->projectB->id}/daily-reports/{$report->id}",
        )->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->clientA))->getJson($this->reportUrl($report))->assertNotFound();
        $this->setReportState($report, ['status' => 'approved', 'is_client_visible' => true, 'review_notes' => 'Internal']);
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->clientA))->getJson($this->reportUrl($report))
            ->assertOk()->assertJsonMissingPath('data.review_notes');
    }

    public function test_client_role_takes_precedence_for_report_lists_details_and_management(): void
    {
        $draft = $this->report($this->projectA, $this->supervisorA);
        $published = $this->report($this->projectA, $this->supervisorA, [
            'report_date' => '2026-10-20', 'status' => 'approved', 'is_client_visible' => true,
            'temperature' => '22.5', 'issues' => 'Internal issue', 'general_notes' => 'Internal notes',
        ]);
        $this->withToken($this->token($this->adminA))->getJson($this->reportUrl($published))
            ->assertOk()->assertJsonPath('data.issues', 'Internal issue');
        $this->app['auth']->forgetGuards();
        $this->grantRole($this->adminA, 'client');
        $this->withToken($this->token($this->adminA));
        $this->getJson('/api/v1/daily-reports')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson($this->reportUrl($published))->assertNotFound();

        $this->attach($this->projectA, $this->adminA, 'client');
        $this->getJson('/api/v1/daily-reports')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonMissingPath('data.0.creator');
        $this->getJson($this->collectionUrl())->assertOk()->assertJsonPath('data.0.temperature', '22.5')
            ->assertJsonMissingPath('data.0.issues');
        $this->getJson($this->reportUrl($draft))->assertNotFound();
        $url = $this->reportUrl($published);
        $response = $this->getJson($url)->assertOk()->assertJsonPath('data.temperature', '22.5');
        foreach (['issues', 'delays', 'delay_reason', 'general_notes', 'safety_notes', 'visitor_notes', 'activities', 'materials', 'total_man_hours', 'creator', 'submitted_by', 'submitted_at', 'reviewed_by', 'reviewed_at', 'review_notes'] as $field) {
            $response->assertJsonMissingPath("data.{$field}");
        }
        $this->getJson($url.'/history')->assertForbidden();
        $this->patchJson($url.'/visibility', ['is_client_visible' => false])->assertForbidden();
        $this->deleteJson($url)->assertForbidden();
    }

    public function test_supervisor_edits_only_own_draft_or_changes_required_report(): void
    {
        $own = $this->report($this->projectA, $this->supervisorA);
        $other = $this->report($this->projectA, $this->otherSupervisorA, ['report_date' => '2026-10-20']);
        $token = $this->token($this->supervisorA);
        $this->withToken($token)->patchJson($this->reportUrl($own), ['title' => 'Updated'])->assertOk();
        $this->withToken($token)->patchJson($this->reportUrl($other), ['title' => 'No'])->assertForbidden();
        $this->setReportState($own, ['status' => 'changes_required']);
        $this->withToken($token)->patchJson($this->reportUrl($own), ['title' => 'Corrected'])->assertOk();
        foreach (['submitted', 'approved'] as $status) {
            $this->setReportState($own, ['status' => $status]);
            $this->withToken($token)->patchJson($this->reportUrl($own), ['title' => 'Locked'])->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->clientA))->patchJson($this->reportUrl($own), ['title' => 'No'])->assertNotFound();
    }

    public function test_workforce_update_recalculates_total_and_invalid_update_is_atomic(): void
    {
        $report = $this->report($this->projectA, $this->supervisorA);
        $this->addWorker($report, 'mason', 2);
        $this->withinCompany($this->companyA, fn () => $report->update(['total_workers_present' => 2]));
        $token = $this->token($this->supervisorA);
        $this->withToken($token)->patchJson($this->reportUrl($report), ['workers' => [
            ['worker_type' => 'helper', 'workers_present' => 5], ['worker_type' => 'electrician', 'workers_present' => 3],
        ]])->assertOk()->assertJsonPath('data.total_workers_present', 8);
        $this->withToken($token)->patchJson($this->reportUrl($report), ['title' => 'Should not save', 'workers' => [
            ['worker_type' => 'helper', 'workers_present' => -1],
        ]])->assertUnprocessable();
        $this->assertNotSame('Should not save', $report->fresh()->title);
        $this->assertSame(8, $report->fresh()->total_workers_present);
        $this->assertDatabaseCount('daily_site_report_workers', 2);
    }

    public function test_draft_and_changes_required_can_submit_but_other_states_cannot(): void
    {
        $report = $this->report($this->projectA, $this->supervisorA);
        $token = $this->token($this->supervisorA);
        $this->withToken($token)->postJson($this->reportUrl($report).'/submit')->assertOk()
            ->assertJsonPath('data.status', 'submitted');
        $this->withToken($token)->postJson($this->reportUrl($report).'/submit')->assertUnprocessable();
        $this->setReportState($report, ['status' => 'changes_required', 'review_notes' => 'Fix']);
        $this->withToken($token)->postJson($this->reportUrl($report).'/submit')->assertOk()
            ->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.review_notes', null);
        $this->setReportState($report, ['status' => 'approved']);
        $this->withToken($token)->postJson($this->reportUrl($report).'/submit')->assertUnprocessable();
    }

    public function test_reviewer_can_approve_or_request_changes_and_notes_are_required(): void
    {
        $approve = $this->report($this->projectA, $this->supervisorA, ['status' => 'submitted']);
        $changes = $this->report($this->projectA, $this->supervisorA, ['report_date' => '2026-10-20', 'status' => 'submitted']);
        $token = $this->token($this->reviewerA);
        $this->withToken($token)->postJson($this->reportUrl($approve).'/review', ['action' => 'approve'])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $this->withToken($token)->postJson($this->reportUrl($changes).'/review', ['action' => 'request_changes'])
            ->assertUnprocessable()->assertJsonValidationErrors(['review_notes']);
        $this->withToken($token)->postJson($this->reportUrl($changes).'/review', [
            'action' => 'request_changes', 'review_notes' => 'Correct workforce.',
        ])->assertOk()->assertJsonPath('data.status', 'changes_required');
    }

    public function test_supervisor_client_and_creator_cannot_review(): void
    {
        $report = $this->report($this->projectA, $this->supervisorA, ['status' => 'submitted']);
        foreach ([$this->supervisorA, $this->clientA] as $user) {
            $this->withToken($this->token($user))->postJson($this->reportUrl($report).'/review', ['action' => 'approve'])
                ->assertStatus($user->is($this->clientA) ? 404 : 403);
            $this->app['auth']->forgetGuards();
        }
        $own = $this->report($this->projectA, $this->adminA, ['report_date' => '2026-10-20', 'status' => 'submitted']);
        $this->withToken($this->token($this->adminA))->postJson($this->reportUrl($own).'/review', ['action' => 'approve'])
            ->assertForbidden();
    }

    public function test_only_admin_can_control_visibility_and_only_approved_can_be_published(): void
    {
        $report = $this->report($this->projectA, $this->supervisorA, ['status' => 'submitted']);
        $token = $this->token($this->reviewerA);
        $this->withToken($token)->patchJson($this->reportUrl($report).'/visibility', ['is_client_visible' => true])
            ->assertUnprocessable();
        $this->setReportState($report, ['status' => 'approved']);
        $this->withToken($token)->patchJson($this->reportUrl($report).'/visibility', ['is_client_visible' => true])
            ->assertOk()->assertJsonPath('data.is_client_visible', true);
        $this->withToken($token)->patchJson($this->reportUrl($report).'/visibility', ['is_client_visible' => false])
            ->assertOk()->assertJsonPath('data.is_client_visible', false);
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->clientA))->patchJson($this->reportUrl($report).'/visibility', ['is_client_visible' => true])
            ->assertNotFound();
    }

    public function test_admin_soft_deletes_report_while_workforce_and_history_remain(): void
    {
        $report = $this->report($this->projectA, $this->supervisorA);
        $this->addWorker($report, 'mason', 2);
        $this->withToken($this->token($this->adminA))->deleteJson($this->reportUrl($report))->assertOk();
        $this->assertSoftDeleted('daily_site_reports', ['id' => $report->id]);
        $this->assertDatabaseHas('daily_site_report_workers', ['daily_site_report_id' => $report->id]);
        $this->withToken($this->token($this->adminA))->getJson($this->reportUrl($report))->assertNotFound();
        $this->app['auth']->forgetGuards();
        $newId = $this->withToken($this->token($this->supervisorA))
            ->postJson($this->collectionUrl(), $this->payload($report->report_date->toDateString()))->assertCreated()->json('data.id');
        $this->assertNotSame($report->id, $newId);
        $this->deleteJson($this->collectionUrl()."/{$newId}")->assertForbidden();
    }

    public function test_activity_logs_workflow_without_secrets_and_tenant_context_does_not_leak(): void
    {
        $report = $this->report($this->projectA, $this->supervisorA);
        $this->withToken($this->token($this->supervisorA))->postJson($this->reportUrl($report).'/submit')->assertOk();
        $log = DB::table('activity_log')->latest('id')->first();
        $this->assertSame('site_report.submitted', $log->event);
        $this->assertStringContainsString('company_id', $log->properties);
        $this->assertStringNotContainsString('password', strtolower($log->properties));
        $this->assertStringNotContainsString('token', strtolower($log->properties));
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->adminB))->getJson($this->collectionUrl())->assertNotFound();
    }

    public function test_duplicate_date_from_database_is_a_create_validation_error(): void
    {
        $existing = $this->report($this->projectA, $this->supervisorA);
        // Force the conflict after request validation, exercising the actual database index.
        DailySiteReport::creating(function (DailySiteReport $report) use ($existing): void {
            $report->report_date = $existing->getRawOriginal('report_date');
        });

        $this->withToken($this->token($this->supervisorA))->postJson($this->collectionUrl(), $this->payload('2026-10-20'))
            ->assertUnprocessable()->assertJsonValidationErrors('report_date');
        $this->assertDatabaseCount('daily_site_reports', 1);
        $this->assertDatabaseCount('daily_site_report_workers', 0);
        $this->assertDatabaseMissing('activity_log', ['event' => 'site_report.created']);
    }

    public function test_duplicate_date_from_database_is_an_update_validation_error(): void
    {
        $existing = $this->report($this->projectA, $this->supervisorA);
        $edited = $this->report($this->projectA, $this->supervisorA, ['report_date' => '2026-10-20']);
        $this->addWorker($edited, 'mason', 2);
        DailySiteReport::updating(function (DailySiteReport $report) use ($existing): void {
            $report->report_date = $existing->getRawOriginal('report_date');
        });

        $this->withToken($this->token($this->supervisorA))->patchJson($this->reportUrl($edited), [
            'report_date' => '2026-10-21', 'workers' => [['worker_type' => 'helper', 'workers_present' => 5]],
        ])->assertUnprocessable()->assertJsonValidationErrors('report_date');
        $this->assertSame('2026-10-20', $edited->fresh()->report_date->toDateString());
        $this->assertDatabaseHas('daily_site_report_workers', ['daily_site_report_id' => $edited->id, 'worker_type' => 'mason', 'workers_present' => 2]);
        $this->assertDatabaseCount('daily_site_report_workers', 1);
        $this->assertDatabaseMissing('activity_log', ['event' => 'site_report.updated']);
    }

    public function test_unrelated_database_constraint_errors_are_not_date_validation_errors(): void
    {
        $existing = $this->report($this->projectA, $this->supervisorA);
        DailySiteReport::creating(function (DailySiteReport $report) use ($existing): void {
            if ($report->title === 'Duplicate primary key') {
                $report->id = $existing->id;
            } else {
                $report->project_id = -1;
            }
        });

        $token = $this->token($this->supervisorA);
        foreach (['Duplicate primary key', 'Foreign key failure'] as $title) {
            $this->withToken($token)->postJson($this->collectionUrl(), [
                ...$this->payload('2026-10-20'), 'title' => $title,
            ])->assertInternalServerError();
        }
        $this->assertDatabaseCount('daily_site_reports', 1);
        $this->assertDatabaseCount('daily_site_report_workers', 0);
        $this->assertDatabaseMissing('activity_log', ['event' => 'site_report.created']);
    }

    public function test_workforce_and_report_update_roll_back_when_logging_fails(): void
    {
        $report = $this->report($this->projectA, $this->supervisorA, ['total_workers_present' => 2]);
        $this->addWorker($report, 'mason', 2);
        Activity::created(function (Activity $activity): void {
            if ($activity->event === 'site_report.updated') {
                throw new RuntimeException('Simulated activity log failure.');
            }
        });

        $this->withToken($this->token($this->supervisorA))->patchJson($this->reportUrl($report), [
            'title' => 'New title', 'workers' => [['worker_type' => 'helper', 'workers_present' => 5]],
        ])->assertInternalServerError();
        $this->assertDatabaseHas('daily_site_reports', ['id' => $report->id, 'title' => $report->title, 'total_workers_present' => 2]);
        $this->assertDatabaseHas('daily_site_report_workers', ['daily_site_report_id' => $report->id, 'worker_type' => 'mason', 'workers_present' => 2]);
        $this->assertDatabaseCount('daily_site_report_workers', 1);
        $this->assertDatabaseMissing('activity_log', ['event' => 'site_report.updated']);
    }

    public function test_repeated_report_actions_are_rejected_without_duplicate_events(): void
    {
        $report = $this->report($this->projectA, $this->supervisorA);
        $url = $this->reportUrl($report);
        $supervisorToken = $this->token($this->supervisorA);
        $this->withToken($supervisorToken)->postJson($url.'/submit')->assertOk();
        $this->postJson($url.'/submit')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->patchJson($url, ['title' => 'Stale draft edit'])->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->reviewerA))->postJson($url.'/review', ['action' => 'approve'])->assertOk();
        $this->postJson($url.'/review', ['action' => 'approve'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->postJson($url.'/review', ['action' => 'request_changes', 'review_notes' => 'Late review'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->app['auth']->forgetGuards();
        $this->withToken($supervisorToken)->patchJson($url, ['title' => 'Stale approved edit'])->assertForbidden();
        $this->assertDatabaseHas('daily_site_reports', ['id' => $report->id, 'title' => $report->title, 'status' => 'approved', 'reviewed_by' => $this->reviewerA->id]);
        $this->assertSame(1, DB::table('activity_log')->where('event', 'site_report.submitted')->count());
        $this->assertSame(1, DB::table('activity_log')->where('event', 'site_report.approved')->count());
        $this->assertDatabaseMissing('activity_log', ['event' => 'site_report.changes_requested']);
        $this->assertDatabaseMissing('activity_log', ['event' => 'site_report.updated']);
    }

    public function test_report_review_and_publication_use_separate_authorization(): void
    {
        $role = $this->grantRole($this->otherSupervisorA, 'report_reviewer');
        $role->givePermissionTo('daily_reports.approve');
        $this->attach($this->projectA, $this->otherSupervisorA, 'supervisor');
        $report = $this->report($this->projectA, $this->supervisorA, ['status' => 'submitted']);
        $changes = $this->report($this->projectA, $this->supervisorA, ['report_date' => '2026-10-20', 'status' => 'submitted']);
        $publish = $this->report($this->projectA, $this->supervisorA, ['report_date' => '2026-10-21', 'status' => 'submitted']);
        $url = $this->reportUrl($report);

        $this->withToken($this->token($this->otherSupervisorA))->postJson($url.'/review', [
            'action' => 'approve', 'publish_to_clients' => true,
        ])->assertForbidden();
        $this->assertDatabaseHas('daily_site_reports', [
            'id' => $report->id, 'status' => 'submitted', 'is_client_visible' => false, 'reviewed_by' => null, 'reviewed_at' => null,
        ]);
        $this->assertDatabaseMissing('activity_log', ['event' => 'site_report.approved']);

        $this->postJson($url.'/review', ['action' => 'approve', 'publish_to_clients' => false])
            ->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.is_client_visible', false);
        $this->patchJson($url.'/visibility', ['is_client_visible' => true])->assertForbidden();
        $this->postJson($this->reportUrl($changes).'/review', ['action' => 'request_changes', 'review_notes' => 'Recheck.'])
            ->assertOk()->assertJsonPath('data.status', 'changes_required')->assertJsonPath('data.is_client_visible', false);
        $this->app['auth']->forgetGuards();

        $this->withToken($this->token($this->adminA))->postJson($this->reportUrl($publish).'/review', [
            'action' => 'approve', 'publish_to_clients' => true,
        ])->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.is_client_visible', true);
        $this->assertSame(2, DB::table('activity_log')->where('event', 'site_report.approved')->count());
    }

    public function test_create_date_conflicts_are_only_visible_to_authorized_creators(): void
    {
        $this->report($this->projectA, $this->supervisorA);
        $before = $this->workflowState();
        $this->postJson($this->collectionUrl(), $this->payload())->assertUnauthorized();

        $viewer = $this->user($this->companyA, 'project_manager');
        $this->attach($this->projectA, $viewer, 'member');
        foreach ([[$this->otherSupervisorA, 404], [$this->adminB, 404], [$viewer, 403]] as [$actor, $status]) {
            $this->app['auth']->forgetGuards();
            $this->withToken($this->token($actor));
            $responses = [];
            foreach (['2026-10-19', '2026-10-20'] as $date) {
                $responses[] = $this->postJson($this->collectionUrl(), $this->payload($date))->assertStatus($status)
                    ->assertJsonMissingPath('errors.report_date')->json();
            }
            $this->assertSame($responses[0], $responses[1]);
        }

        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->supervisorA))->postJson($this->collectionUrl(), $this->payload())
            ->assertUnprocessable()->assertJsonValidationErrors('report_date');
        $this->assertSame($before, $this->workflowState());
        $this->postJson($this->collectionUrl(), $this->payload('2026-10-20'))->assertCreated();
    }

    public function test_update_date_conflicts_follow_scope_and_edit_authorization(): void
    {
        $this->report($this->projectA, $this->supervisorA);
        $edited = $this->report($this->projectA, $this->supervisorA, ['report_date' => '2026-10-20']);
        $deleted = $this->report($this->projectA, $this->supervisorA, ['report_date' => '2026-10-21']);
        $this->withinCompany($this->companyA, fn () => $deleted->delete());
        $otherProject = $this->project($this->companyA, $this->adminA, 'A-002');
        $this->attach($this->projectA, $this->otherSupervisorA, 'supervisor');
        $url = $this->reportUrl($edited);
        $before = $this->workflowState();
        $conflict = ['report_date' => '2026-10-19'];

        $this->withToken($this->token($this->otherSupervisorA))->patchJson($url, $conflict)
            ->assertForbidden()->assertJsonMissingPath('errors.report_date');
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->adminB))->patchJson($url, $conflict)
            ->assertNotFound()->assertJsonMissingPath('errors.report_date');
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->adminA));
        $this->patchJson("/api/v1/projects/{$otherProject->id}/daily-reports/{$edited->id}", $conflict)
            ->assertNotFound()->assertJsonMissingPath('errors.report_date');
        $this->patchJson($this->reportUrl($deleted), $conflict)->assertNotFound()->assertJsonMissingPath('errors.report_date');
        $this->patchJson($url, $conflict)->assertUnprocessable()->assertJsonValidationErrors('report_date');
        $this->assertSame($before, $this->workflowState());

        foreach (['submitted', 'approved'] as $status) {
            $this->setReportState($edited, ['status' => $status]);
            $before = $this->workflowState();
            $this->patchJson($url, $conflict)->assertForbidden()->assertJsonMissingPath('errors.report_date');
            $this->assertSame($before, $this->workflowState());
        }

        $this->setReportState($edited, ['status' => 'draft']);
        $this->patchJson($url, ['report_date' => '2026-10-20'])->assertOk();
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $this->patchJson($url, ['title' => 'Date omitted'])->assertOk()->assertJsonPath('data.report_date', '2026-10-20');
            $occupancyQueries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'select exists')
                && str_contains($query['query'], 'daily_site_reports'));
            $this->assertCount(0, $occupancyQueries);
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_submit_allows_no_workforce_or_optional_sections(): void
    {
        $id = $this->withToken($this->token($this->supervisorA))->postJson($this->collectionUrl(), [
            'report_date' => '2026-10-19', 'title' => 'Rain delay',
            'work_completed' => 'No construction activities took place due to heavy rainfall.', 'workers' => [],
        ])->assertCreated()->json('data.id');

        $this->postJson($this->collectionUrl()."/{$id}/submit")->assertOk()
            ->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.total_workers_present', 0)
            ->assertJsonCount(0, 'data.workers')->assertJsonCount(0, 'data.activities')->assertJsonCount(0, 'data.materials');
    }

    public function test_submit_reports_only_invalid_persisted_fields_without_writes(): void
    {
        $report = $this->report($this->projectA, $this->supervisorA, [
            'status' => 'changes_required', 'review_notes' => 'Original feedback', 'reviewed_by' => $this->reviewerA->id,
        ]);
        $this->addWorker($report, 'mason', 2);
        $url = $this->reportUrl($report).'/submit';
        $this->withToken($this->token($this->supervisorA));
        $valid = ['title' => 'Original', 'work_completed' => 'Original work', 'report_date' => '2026-10-19'];

        foreach ([
            [['title' => ''], ['title', 'report']],
            [['work_completed' => ''], ['work_completed', 'report']],
            [['title' => '', 'work_completed' => " \t "], ['title', 'work_completed', 'report']],
            [['title' => str_repeat('x', 256), 'work_completed' => str_repeat('x', 10001)], ['title', 'work_completed', 'report']],
            [['report_date' => 'invalid-date'], ['report_date']],
        ] as [$invalid, $keys]) {
            DB::table('daily_site_reports')->where('id', $report->id)->update($invalid + $valid);
            $before = $this->workflowState();
            $errors = $this->postJson($url, $valid)->assertUnprocessable()
                ->assertJsonPath('message', 'The report is incomplete.')->assertJsonValidationErrors($keys)->json('errors');
            $this->assertEqualsCanonicalizing($keys, array_keys($errors));
            if (in_array('report', $keys, true)) {
                $this->assertSame(['A title and completed-work summary are required before submission.'], $errors['report']);
            }
            $this->assertSame($before, $this->workflowState());
        }

        DB::table('daily_site_reports')->where('id', $report->id)->update(['status' => 'submitted', 'title' => '']);
        $this->postJson($url)->assertUnprocessable()->assertJsonValidationErrors('status')->assertJsonMissingPath('errors.title');
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->otherSupervisorA))->postJson($url)->assertNotFound()->assertJsonMissingPath('errors.title');
    }

    public function test_review_feedback_boundaries_and_publication_fields_are_preserved(): void
    {
        $report = $this->report($this->projectA, $this->supervisorA, ['status' => 'submitted']);
        $this->addWorker($report, 'mason', 2);
        $url = $this->reportUrl($report).'/review';
        $this->withToken($this->token($this->reviewerA));
        $before = $this->workflowState();
        foreach ([
            [[], 'review_notes'],
            [['review_notes' => null], 'review_notes'],
            [['review_notes' => ''], 'review_notes'],
            [['review_notes' => " \t "], 'review_notes'],
            [['review_notes' => str_repeat('x', 5001)], 'review_notes'],
            [['action' => 'invalid', 'review_notes' => 'Feedback', 'publish_to_clients' => true], 'action'],
            [['review_notes' => 'Feedback', 'publish_to_clients' => true], 'publish_to_clients'],
            [['review_notes' => 'Feedback', 'publish_to_clients' => false], 'publish_to_clients'],
        ] as [$payload, $error]) {
            $this->postJson($url, $payload + ['action' => 'request_changes'])
                ->assertUnprocessable()->assertJsonValidationErrors($error);
            $this->assertSame($before, $this->workflowState());
        }

        $notes = str_repeat('x', 5000);
        $this->postJson($url, ['action' => 'request_changes', 'review_notes' => $notes])
            ->assertOk()->assertJsonPath('data.review_notes', $notes)->assertJsonPath('data.is_client_visible', false);

        $approval = $this->report($this->projectA, $this->supervisorA, ['report_date' => '2026-10-20', 'status' => 'submitted']);
        $this->postJson($this->reportUrl($approval).'/review', ['action' => 'approve', 'review_notes' => '  Optional feedback  '])
            ->assertOk()->assertJsonPath('data.review_notes', 'Optional feedback');
    }

    public function test_visibility_false_is_allowed_before_approval_and_same_value_is_audited(): void
    {
        $report = $this->report($this->projectA, $this->supervisorA, ['status' => 'submitted']);
        $this->withToken($this->token($this->adminA))->patchJson($this->reportUrl($report).'/visibility', ['is_client_visible' => false])
            ->assertOk()->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.is_client_visible', false);
        $this->assertSame(['before' => false, 'after' => false], Activity::query()->where('event', 'site_report.visibility_changed')->sole()->properties['changes']);
    }

    private function workflowState(): array
    {
        return array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->toJson(), [
            'daily_site_reports', 'daily_site_report_workers', 'daily_site_report_activities',
            'daily_site_report_materials', 'site_photos', 'activity_log',
        ]);
    }

    private function user(Company $company, string $role): User
    {
        $user = User::factory()->for($company)->create(['status' => 'Active']);
        $this->grantRole($user, $role);

        return $user;
    }

    private function project(Company $company, User $creator, string $code): Project
    {
        return $this->withinCompany($company, fn () => Project::factory()->for($company)->create([
            'created_by' => $creator->id, 'currency' => $company->currency, 'code' => $code,
        ]));
    }

    private function attach(Project $project, User $user, string $type): void
    {
        $project->members()->attach($user->id, ['company_id' => $project->company_id,
            'assignment_type' => $type, 'assigned_by' => $project->created_by, 'assigned_at' => now()]);
    }

    private function report(Project $project, User $creator, array $attributes = []): DailySiteReport
    {
        return $this->withinCompany($creator->company, fn () => DailySiteReport::factory()->create(array_merge([
            'company_id' => $project->company_id, 'project_id' => $project->id,
            'created_by' => $creator->id, 'report_date' => '2026-10-19', 'title' => 'Daily Report',
        ], $attributes)));
    }

    private function payload(string $date = '2026-10-19'): array
    {
        return ['report_date' => $date, 'title' => 'Foundation Work', 'work_completed' => 'Reinforcement completed.',
            'progress_percentage' => 35, 'workers' => [
                ['worker_type' => 'mason', 'workers_present' => 8],
                ['worker_type' => 'helper', 'workers_present' => 12],
                ['worker_type' => 'electrician', 'workers_present' => 3],
            ]];
    }

    private function setReportState(DailySiteReport $report, array $attributes): void
    {
        $this->withinCompany($report->company, fn () => $report->forceFill($attributes)->save());
    }

    private function addWorker(DailySiteReport $report, string $type, int $count): void
    {
        $worker = $report->workers()->make(['worker_type' => $type, 'workers_present' => $count]);
        $worker->company_id = $report->company_id;
        $this->withinCompany($report->company, fn () => $worker->save());
    }

    private function collectionUrl(): string
    {
        return "/api/v1/projects/{$this->projectA->id}/daily-reports";
    }

    private function reportUrl(DailySiteReport $report): string
    {
        return $this->collectionUrl()."/{$report->id}";
    }

    private function token(User $user): string
    {
        return $user->createToken('daily-report-test')->plainTextToken;
    }
}
