<?php

namespace Tests\Feature\Api\V1;

use App\Models\Company;
use App\Models\DailySiteReport;
use App\Models\DailySiteReportActivity;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class DailySiteReportActivitiesTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private Project $project;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::factory()->create();
        $this->admin = User::factory()->for($this->company)->create(['status' => 'Active']);
        $this->grantRole($this->admin, 'company_admin');
        $this->project = $this->withinCompany($this->company, fn () => Project::factory()->for($this->company)->create(['created_by' => $this->admin->id]));
        $this->base = "/api/v1/projects/{$this->project->id}/daily-reports";
        $this->authenticate($this->admin);
    }

    public function test_create_detail_and_update_preserve_identity_and_report_list_shape(): void
    {
        $report = $this->postJson($this->base, $this->payload([
            ['description' => '  Masonry  ', 'quantity' => '0', 'unit' => ' m² ', 'progress_percentage' => '75.5'],
            ['description' => 'Cleanup'],
            ['description' => 'Marked the area', 'progress_percentage' => 100],
        ]))->assertCreated()->assertJsonPath('data.progress_percentage', 35)
            ->assertJsonPath('data.activities.0.description', 'Masonry')->assertJsonPath('data.activities.0.unit', 'm²')
            ->assertJsonPath('data.activities.0.quantity', '0.000')->assertJsonPath('data.activities.0.progress_percentage', '75.50')
            ->assertJsonPath('data.activities.1.quantity', null)->assertJsonPath('data.activities.1.progress_percentage', null)
            ->assertJsonPath('data.activities.2.progress_percentage', '100.00')->json('data');
        $url = $this->base.'/'.$report['id'];
        $keep = $report['activities'][0]['id'];
        $drop = $report['activities'][1]['id'];
        $this->patchJson($url, ['title' => 'Legacy edit'])->assertOk()->assertJsonCount(3, 'data.activities');
        $this->patchJson($url, ['activities' => [
            ['description' => 'New activity'],
            ['id' => $keep, 'description' => 'Revised masonry', 'quantity' => 1.125, 'unit' => 'm²'],
        ]])->assertOk()->assertJsonCount(2, 'data.activities')->assertJsonPath('data.activities.0.id', $keep)
            ->assertJsonPath('data.activities.0.quantity', '1.125');
        $this->assertDatabaseMissing('daily_site_report_activities', ['id' => $drop]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.activities.0.description', 'Revised masonry');
        $this->getJson($this->base)->assertOk()->assertJsonMissingPath('data.0.activities');
        $this->getJson('/api/v1/daily-reports')->assertOk()->assertJsonMissingPath('data.0.activities');
        $this->patchJson($url, ['activities' => []])->assertOk()->assertJsonCount(0, 'data.activities');
        $this->assertDatabaseCount('daily_site_report_activities', 0);
        $this->postJson($this->base, [...$this->payload(), 'report_date' => '2026-12-11'])->assertCreated()->assertJsonCount(0, 'data.activities');
    }

    public function test_activity_validation_rejects_invalid_shape_values_and_protected_keys(): void
    {
        foreach ([
            [null, 'activities'], [['row' => ['description' => 'Work']], 'activities'],
            [[null], 'activities.0'], [[['description' => '  ']], 'activities.0.description'],
            [[['description' => str_repeat('x', 2001)]], 'activities.0.description'],
            [[['description' => 'Work', 'quantity' => 0]], 'activities.0.unit'],
            [[['description' => 'Work', 'unit' => 'kg']], 'activities.0.quantity'],
            [[['description' => 'Work', 'quantity' => 1, 'unit' => ' ']], 'activities.0.unit'],
            [[['description' => 'Work', 'quantity' => '-1', 'unit' => 'kg']], 'activities.0.quantity'],
            [[['description' => 'Work', 'quantity' => '1.0001', 'unit' => 'kg']], 'activities.0.quantity'],
            [[['description' => 'Work', 'quantity' => 999999999.9990001, 'unit' => 'kg']], 'activities.0.quantity'],
            [[['description' => 'Work', 'quantity' => '1000000000', 'unit' => 'kg']], 'activities.0.quantity'],
            [[['description' => 'Work', 'quantity' => '1e2', 'unit' => 'kg']], 'activities.0.quantity'],
            [[['description' => 'Work', 'progress_percentage' => 'NaN']], 'activities.0.progress_percentage'],
            [[['description' => 'Work', 'progress_percentage' => '50.001']], 'activities.0.progress_percentage'],
            [[['description' => 'Work', 'progress_percentage' => 75.25000000000001]], 'activities.0.progress_percentage'],
            [[['description' => 'Work', 'progress_percentage' => 100.01]], 'activities.0.progress_percentage'],
            [[['description' => 'Work', 'progress_percentage' => -1]], 'activities.0.progress_percentage'],
            [[['id' => 1, 'description' => 'Work']], 'activities.0.id'],
            [array_fill(0, 101, ['description' => 'Work']), 'activities'],
        ] as [$activities, $error]) {
            $this->postJson($this->base, $this->payload($activities))->assertUnprocessable()->assertJsonValidationErrors($error);
        }
        foreach (['company_id', 'daily_site_report_id', 'phase_name_snapshot', 'task_title_snapshot', 'created_at', 'updated_at', 'unexpected'] as $key) {
            $this->postJson($this->base, $this->payload([['description' => 'Work', $key => 'forged']]))
                ->assertUnprocessable()->assertJsonValidationErrors('activities.0');
        }
        $this->assertDatabaseCount('daily_site_reports', 0);
        $this->postJson($this->base, $this->payload(array_fill(0, 100, [
            'description' => 'Work', 'quantity' => '999999999.999', 'unit' => 'kg', 'progress_percentage' => 0,
        ])))->assertCreated()->assertJsonCount(100, 'data.activities')
            ->assertJsonPath('data.activities.0.quantity', '999999999.999')->assertJsonPath('data.activities.0.progress_percentage', '0.00');
    }

    public function test_current_phase_and_task_resolution_rejects_unavailable_references(): void
    {
        [$phase, $task] = $this->references($this->project);
        [$secondPhase] = $this->references($this->project, 'Other phase');
        $standalone = $this->withinCompany($this->company, fn () => $this->project->tasks()->forceCreate([
            'title' => 'Standalone', 'created_by' => $this->admin->id, 'position' => 5,
        ]));
        $otherProject = $this->withinCompany($this->company, fn () => Project::factory()->for($this->company)->create(['created_by' => $this->admin->id]));
        [$otherPhase, $otherTask] = $this->references($otherProject);
        $foreign = Company::factory()->create();
        $foreignProject = $this->withinCompany($foreign, fn () => Project::factory()->for($foreign)->create());
        [$foreignPhase, $foreignTask] = $this->references($foreignProject);

        foreach ([
            [['task_id' => $task->id, 'phase_id' => $secondPhase->id], 'phase_id'],
            [['task_id' => $standalone->id, 'phase_id' => $phase->id], 'phase_id'],
            [['task_id' => $otherTask->id], 'task_id'], [['phase_id' => $otherPhase->id], 'phase_id'],
            [['task_id' => $foreignTask->id], 'task_id'], [['phase_id' => $foreignPhase->id], 'phase_id'],
            [['task_id' => 100000], 'task_id'], [['phase_id' => 100000], 'phase_id'],
        ] as [$row, $error]) {
            $response = $this->postJson($this->base, $this->payload([$row + ['description' => 'Work']]))
                ->assertUnprocessable()->assertJsonValidationErrors("activities.0.{$error}");
            $this->assertSame('The selected activity or reference is unavailable.', $response->json('errors')["activities.0.{$error}"][0]);
        }
        $this->assertDatabaseCount('daily_site_reports', 0);
        $this->postJson($this->base, $this->payload([
            ['description' => 'Phase', 'phase_id' => $phase->id],
            ['description' => 'Task derives phase', 'task_id' => $task->id],
            ['description' => 'Standalone', 'task_id' => $standalone->id],
            ['description' => 'Explicit pair', 'task_id' => $task->id, 'phase_id' => $phase->id],
        ]))->assertCreated()->assertJsonPath('data.activities.0.phase_id', $phase->id)
            ->assertJsonPath('data.activities.1.phase_id', $phase->id)->assertJsonPath('data.activities.1.task_title_snapshot', 'Completed task')
            ->assertJsonPath('data.activities.2.phase_id', null)->assertJsonPath('data.activities.3.task_id', $task->id);
        $this->withinCompany($this->company, fn () => $task->delete());
        $this->postJson($this->base, [...$this->payload([['description' => 'Deleted', 'task_id' => $task->id]]), 'report_date' => '2026-12-11'])
            ->assertUnprocessable()->assertJsonValidationErrors('activities.0.task_id');
    }

    public function test_retained_snapshots_survive_reassignment_rename_and_deletion_and_can_be_rebound(): void
    {
        [$phase, $task] = $this->references($this->project);
        [$secondPhase, $secondTask] = $this->references($this->project, 'New phase');
        $report = $this->postJson($this->base, $this->payload([
            ['description' => 'Linked', 'task_id' => $task->id],
            ['description' => 'Phase only', 'phase_id' => $phase->id],
        ]))->assertCreated()->assertJsonPath('data.activities.0.phase_name_snapshot', 'Original phase')->json('data');
        $url = $this->base.'/'.$report['id'];
        [$first, $second] = array_column($report['activities'], 'id');
        $this->withinCompany($this->company, fn () => $task->update(['title' => 'Renamed task', 'phase_id' => $secondPhase->id]));
        $this->patchJson($url, ['activities' => [
            ['id' => $first, 'description' => 'Reassigned task', 'phase_id' => $phase->id, 'task_id' => $task->id],
            ['id' => $second, 'description' => 'Phase only'],
        ]])->assertOk()->assertJsonPath('data.activities.0.phase_id', $phase->id)
            ->assertJsonPath('data.activities.0.task_title_snapshot', 'Completed task');
        $this->withinCompany($this->company, function () use ($phase, $task): void {
            $task->delete();
            $phase->delete();
        });
        $this->patchJson($url, ['activities' => [
            ['id' => $first, 'description' => 'Corrected task text'],
            ['id' => $second, 'description' => 'Corrected phase text'],
        ]])->assertOk()->assertJsonPath('data.activities.0.phase_id', null)
            ->assertJsonPath('data.activities.0.phase_name_snapshot', 'Original phase')
            ->assertJsonPath('data.activities.0.task_id', $task->id)
            ->assertJsonPath('data.activities.0.task_title_snapshot', 'Completed task')
            ->assertJsonPath('data.activities.1.phase_name_snapshot', 'Original phase');
        $this->patchJson($url, ['activities' => [
            ['id' => $first, 'description' => 'New binding', 'task_id' => $secondTask->id],
            ['id' => $second, 'description' => 'Clear historical link', 'phase_id' => null],
        ]])->assertOk()->assertJsonPath('data.activities.0.id', $first)
            ->assertJsonPath('data.activities.0.phase_id', $secondPhase->id)
            ->assertJsonPath('data.activities.0.phase_name_snapshot', 'New phase')
            ->assertJsonPath('data.activities.1.phase_name_snapshot', null);
    }

    public function test_update_rejects_duplicate_and_out_of_scope_activity_ids(): void
    {
        $report = $this->postJson($this->base, $this->payload([['description' => 'Own row']]))->assertCreated()->json('data');
        $id = $report['activities'][0]['id'];
        $url = $this->base.'/'.$report['id'];
        $other = $this->postJson($this->base, [...$this->payload([['description' => 'Different report']]), 'report_date' => '2026-12-11'])
            ->assertCreated()->json('data.activities.0.id');
        $foreign = Company::factory()->create();
        $foreignId = $this->withinCompany($foreign, function () use ($foreign): int {
            $project = Project::factory()->for($foreign)->create();
            $report = DailySiteReport::factory()->for($foreign)->for($project)->create(['created_by' => $project->created_by]);

            return $report->activities()->create(['description' => 'Foreign activity'])->id;
        });
        $row = ['id' => $id, 'description' => 'Duplicate'];
        $this->patchJson($url, ['activities' => [$row, $row]])->assertUnprocessable()->assertJsonValidationErrors('activities.1.id');
        foreach ([$other, $foreignId] as $invalid) {
            $this->patchJson($url, ['activities' => [['id' => $invalid, 'description' => 'Reparent attempt']]])
                ->assertUnprocessable()->assertJsonValidationErrors('activities.0.id');
        }
        $this->assertDatabaseHas('daily_site_report_activities', ['id' => $id, 'description' => 'Own row']);
    }

    public function test_restricted_editor_can_update_content_but_cannot_replace_or_clear_hidden_task_bindings(): void
    {
        [$phase, $task] = $this->references($this->project);
        $editor = $this->member('report_editor', ['projects.view', 'daily_reports.view', 'daily_reports.create', 'site_reports.update']);
        $this->authenticate($editor);
        $report = $this->postJson($this->base, $this->payload([['description' => 'Unlinked allowed']]))->assertCreated()->json('data');
        $url = $this->base.'/'.$report['id'];
        $this->patchJson($url, ['activities' => [['description' => 'Binding denied', 'task_id' => $task->id]]])
            ->assertUnprocessable()->assertJsonValidationErrors('activities.0.task_id');
        $this->authenticate($this->admin);
        $id = $this->patchJson($url, ['activities' => [['description' => 'Admin bound task', 'task_id' => $task->id]]])
            ->assertOk()->json('data.activities.0.id');
        $this->authenticate($editor);
        $this->getJson($url)->assertOk()->assertJsonPath('data.activities.0.phase_id', $phase->id)
            ->assertJsonMissingPath('data.activities.0.task_id')->assertJsonMissingPath('data.activities.0.task_title_snapshot');
        $this->patchJson($url, ['activities' => [['id' => $id, 'description' => 'Edited only content']]])
            ->assertOk()->assertJsonMissingPath('data.activities.0.task_id');
        $this->patchJson($url, ['activities' => []])->assertUnprocessable()->assertJsonValidationErrors('activities');
        $this->patchJson($url, ['activities' => [['id' => $id, 'description' => 'Clear attempt', 'task_id' => null]]])
            ->assertUnprocessable()->assertJsonValidationErrors('activities.0.task_id');
        $this->patchJson($url, ['activities' => [['id' => $id, 'description' => 'Guessed link', 'task_id' => $task->id]]])
            ->assertUnprocessable()->assertJsonValidationErrors('activities.0.task_id');
        $this->assertDatabaseHas('daily_site_report_activities', ['id' => $id, 'task_id' => $task->id, 'description' => 'Edited only content']);
    }

    public function test_phase_visibility_uses_the_existing_project_permission(): void
    {
        [$phase] = $this->references($this->project);
        $editor = $this->member('activity_editor', ['daily_reports.view', 'daily_reports.create', 'site_reports.update']);
        $this->authenticate($editor);
        $this->postJson($this->base, $this->payload([['description' => 'Denied', 'phase_id' => $phase->id]]))
            ->assertUnprocessable()->assertJsonValidationErrors('activities.0.phase_id');
        $report = $this->postJson($this->base, $this->payload())->assertCreated()->json('data');
        $url = $this->base.'/'.$report['id'];
        $this->authenticate($this->admin);
        $id = $this->patchJson($url, ['activities' => [['description' => 'Bound phase', 'phase_id' => $phase->id]]])
            ->assertOk()->json('data.activities.0.id');
        $this->authenticate($editor);
        $this->getJson($url)->assertOk()->assertJsonMissingPath('data.activities.0.phase_id')
            ->assertJsonMissingPath('data.activities.0.phase_name_snapshot');
        $this->patchJson($url, ['activities' => [['id' => $id, 'description' => 'Clear attempt', 'phase_id' => null]]])
            ->assertUnprocessable()->assertJsonValidationErrors('activities.0.phase_id');
        $this->assertDatabaseHas('daily_site_report_activities', ['id' => $id, 'phase_id' => $phase->id]);
    }

    public function test_workflow_responses_include_activities_for_internal_users_only(): void
    {
        $editor = $this->member('site_supervisor');
        $client = $this->member('client');
        $this->authenticate($editor);
        $report = $this->postJson($this->base, $this->payload([['description' => 'Internal work']]))->assertCreated()->json('data');
        $url = $this->base.'/'.$report['id'];
        $this->postJson($url.'/submit')->assertOk()->assertJsonPath('data.activities.0.description', 'Internal work');
        $this->patchJson($url, ['activities' => []])->assertForbidden();
        $this->authenticate($client);
        $this->getJson($url)->assertNotFound();
        $this->authenticate($this->admin);
        $this->postJson($url.'/review', ['action' => 'request_changes', 'review_notes' => 'Update wording.'])
            ->assertOk()->assertJsonCount(1, 'data.activities');
        $this->authenticate($editor);
        $this->patchJson($url, ['activities' => [['id' => $report['activities'][0]['id'], 'description' => 'Revised internal work']]])
            ->assertOk();
        $this->postJson($url.'/submit')->assertOk()->assertJsonPath('data.activities.0.description', 'Revised internal work');
        $this->authenticate($this->admin);
        $this->postJson($url.'/review', ['action' => 'approve'])->assertOk()->assertJsonCount(1, 'data.activities');
        $this->patchJson($url, ['activities' => []])->assertForbidden();
        $this->patchJson($url.'/visibility', ['is_client_visible' => true])->assertOk()->assertJsonCount(1, 'data.activities');
        $this->authenticate($client);
        $this->getJson($url)->assertOk()->assertJsonMissingPath('data.activities');
        $this->authenticate($this->admin);
        $this->deleteJson($url)->assertOk();
        $this->assertDatabaseHas('daily_site_report_activities', ['id' => $report['activities'][0]['id']]);
    }

    public function test_child_and_audit_failures_roll_back_and_success_logs_only_counts(): void
    {
        $report = $this->postJson($this->base, $this->payload([['description' => 'Original activity']]))->assertCreated()->json('data');
        $url = $this->base.'/'.$report['id'];
        $id = $report['activities'][0]['id'];
        DailySiteReportActivity::creating(function (DailySiteReportActivity $activity): void {
            if ($activity->description === 'Fail child') {
                throw new RuntimeException('Simulated activity write failure.');
            }
        });
        $this->patchJson($url, [
            'title' => 'Failed title', 'activities' => [
                ['id' => $id, 'description' => 'Earlier write'], ['description' => 'Fail child'],
            ],
        ])->assertInternalServerError();
        $this->assertDatabaseHas('daily_site_report_activities', ['id' => $id, 'description' => 'Original activity']);
        $this->assertDatabaseHas('daily_site_reports', ['id' => $report['id'], 'title' => 'Daily work']);
        $this->patchJson($url, ['activities' => [['id' => $id, 'description' => 'Sensitive operational content']]])->assertOk();
        $log = DB::table('activity_log')->where('event', 'site_report.updated')->sole();
        $this->assertStringNotContainsString('Sensitive operational content', $log->properties);
        $this->assertSame(['changed' => true, 'previous_count' => 1, 'new_count' => 1, 'created' => 0, 'updated' => 1, 'removed' => 0],
            json_decode($log->properties, true, flags: JSON_THROW_ON_ERROR)['changes']['activities']);

        Activity::created(function (Activity $activity): void {
            if ($activity->event === 'site_report.updated') {
                throw new RuntimeException('Simulated audit failure.');
            }
        });
        $this->patchJson($url, [
            'title' => 'Failed audit title', 'activities' => [],
            'workers' => [['worker_type' => 'helper', 'workers_present' => 7]],
        ])->assertInternalServerError();
        $this->assertDatabaseHas('daily_site_report_activities', ['id' => $id, 'description' => 'Sensitive operational content']);
        $this->assertDatabaseHas('daily_site_reports', ['id' => $report['id'], 'title' => 'Daily work', 'total_workers_present' => 2]);
        $this->assertDatabaseHas('daily_site_report_workers', ['daily_site_report_id' => $report['id'], 'worker_type' => 'mason', 'workers_present' => 2]);
        $this->assertSame(1, DB::table('activity_log')->where('event', 'site_report.updated')->count());
    }

    public function test_detail_query_count_does_not_grow_with_activity_rows(): void
    {
        [$phase, $task] = $this->references($this->project);
        $row = ['description' => 'Activity', 'task_id' => $task->id];
        $id = $this->postJson($this->base, $this->payload([$row]))->assertCreated()->json('data.id');
        $url = $this->base.'/'.$id;
        $this->getJson($url)->assertOk();
        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $this->getJson($url)->assertOk();
            $single = count(DB::getQueryLog());
            $this->patchJson($url, ['activities' => array_fill(0, 20, $row)])->assertOk();
            DB::flushQueryLog();
            $this->getJson($url)->assertOk()->assertJsonCount(20, 'data.activities');
            $this->assertSame($single, count(DB::getQueryLog()));
        } finally {
            DB::disableQueryLog();
        }
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'progress_percentage' => 100]);
        $this->assertDatabaseHas('project_phases', ['id' => $phase->id, 'progress_percentage' => 0]);
        $this->assertDatabaseHas('projects', ['id' => $this->project->id, 'progress_percentage' => 0]);
    }

    private function payload(mixed $activities = []): array
    {
        return [
            'report_date' => '2026-12-10', 'title' => 'Daily work', 'work_completed' => 'Work completed.',
            'workers' => [['worker_type' => 'mason', 'workers_present' => 2]],
            'progress_percentage' => 35, 'activities' => $activities,
        ];
    }

    private function references(Project $project, string $name = 'Original phase'): array
    {
        return $this->withinCompany($project->company, function () use ($project, $name): array {
            $phase = $project->phases()->make(['name' => $name]);
            $phase->sequence = $project->phases()->count() + 1;
            $phase->save();
            $task = $project->tasks()->forceCreate([
                'phase_id' => $phase->id, 'title' => 'Completed task', 'created_by' => $project->created_by,
                'position' => $project->tasks()->count() + 1, 'status' => 'completed', 'progress_percentage' => 100,
            ]);

            return [$phase, $task];
        });
    }

    private function member(string $role, array $permissions = []): User
    {
        $user = User::factory()->for($this->company)->create(['status' => 'Active']);
        $assigned = $this->grantRole($user, $role);
        if ($permissions !== []) {
            $assigned->givePermissionTo($permissions);
        }
        $this->project->members()->attach($user->id, [
            'company_id' => $this->company->id, 'assignment_type' => $role === 'client' ? 'client' : 'supervisor',
            'assigned_by' => $this->admin->id, 'assigned_at' => now(),
        ]);

        return $user;
    }

    private function authenticate(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->withToken($user->createToken('activity-test')->plainTextToken);
    }
}
