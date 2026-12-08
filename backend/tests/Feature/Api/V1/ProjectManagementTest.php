<?php

namespace Tests\Feature\Api\V1;

use App\Models\Company;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProjectManagementTest extends TestCase
{
    use RefreshDatabase;

    private Company $companyA;

    private Company $companyB;

    private User $adminA;

    private User $adminB;

    private User $supervisorA;

    private User $clientA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->companyA = Company::factory()->create(['currency' => 'PKR']);
        $this->companyB = Company::factory()->create(['currency' => 'USD']);
        $this->adminA = User::factory()->for($this->companyA)->create(['status' => 'Active']);
        $this->adminB = User::factory()->for($this->companyB)->create(['status' => 'Active']);
        $this->supervisorA = User::factory()->for($this->companyA)->create(['status' => 'Active']);
        $this->clientA = User::factory()->for($this->companyA)->create(['status' => 'Active']);
        $this->grantRole($this->adminA, 'company_admin');
        $this->grantRole($this->adminB, 'company_admin');
        $this->grantRole($this->supervisorA, 'site_supervisor');
        $this->grantRole($this->clientA, 'client');
    }

    public function test_admin_creates_tenant_project_with_company_currency_and_protected_defaults(): void
    {
        $response = $this->withToken($this->token($this->adminA))->postJson('/api/v1/projects', $this->payload())
            ->assertCreated()->assertJsonPath('data.code', 'PRJ-001')->assertJsonPath('data.currency', 'PKR')
            ->assertJsonPath('data.status', 'planning')->assertJsonPath('data.progress_percentage', 0);
        $this->assertDatabaseHas('projects', [
            'id' => $response->json('data.id'), 'company_id' => $this->companyA->id,
            'created_by' => $this->adminA->id, 'currency' => 'PKR',
        ]);

        $this->withToken($this->token($this->adminA))->postJson('/api/v1/projects', array_merge($this->payload(), [
            'code' => 'INJECT', 'company_id' => $this->companyB->id, 'currency' => 'USD',
            'status' => 'completed', 'progress_percentage' => 100, 'members' => [['user_id' => $this->adminA->id]],
        ]))->assertUnprocessable()->assertJsonValidationErrors([
            'company_id', 'currency', 'status', 'progress_percentage', 'members',
        ]);
    }

    public function test_project_validation_enforces_case_insensitive_tenant_code_budget_and_dates(): void
    {
        $this->project($this->companyA, $this->adminA, ['code' => 'SITE-01']);
        $this->project($this->companyB, $this->adminB, ['code' => 'SITE-01']);
        $token = $this->token($this->adminA);

        $this->withToken($token)->postJson('/api/v1/projects', array_merge($this->payload(), ['code' => 'site-01']))
            ->assertUnprocessable()->assertJsonValidationErrors(['code']);
        $this->withToken($token)->postJson('/api/v1/projects', array_merge($this->payload(), [
            'code' => 'DATES', 'budget' => -1, 'start_date' => '2026-12-01', 'expected_end_date' => '2026-11-01',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['budget', 'expected_end_date']);
    }

    public function test_admin_list_search_filter_and_tenant_isolation_work(): void
    {
        $match = $this->project($this->companyA, $this->adminA, ['name' => 'Alpha Tower', 'code' => 'ALPHA', 'status' => 'active']);
        $this->project($this->companyA, $this->adminA, ['name' => 'Beta', 'code' => 'BETA']);
        $foreign = $this->project($this->companyB, $this->adminB, ['name' => 'Alpha Foreign', 'code' => 'FOREIGN', 'status' => 'active']);

        $this->withToken($this->token($this->adminA))->getJson('/api/v1/projects?search=Alpha&status=active&sort=name')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $match->id)
            ->assertJsonMissing(['id' => $foreign->id]);
        $this->withToken($this->token($this->adminA))->getJson('/api/v1/projects?per_page=101')
            ->assertUnprocessable()->assertJsonValidationErrors(['per_page']);
    }

    public function test_supervisor_and_client_see_only_assigned_projects(): void
    {
        $assigned = $this->project($this->companyA, $this->adminA, ['code' => 'ASSIGNED']);
        $unassigned = $this->project($this->companyA, $this->adminA, ['code' => 'HIDDEN']);
        $this->attach($assigned, $this->supervisorA, 'supervisor');
        $this->attach($assigned, $this->clientA, 'client');

        foreach ([$this->supervisorA, $this->clientA] as $user) {
            $token = $this->token($user);
            $this->withToken($token)->getJson('/api/v1/projects')->assertOk()
                ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $assigned->id);
            $this->withToken($token)->getJson("/api/v1/projects/{$assigned->id}")->assertOk();
            $this->withToken($token)->getJson("/api/v1/projects/{$unassigned->id}")->assertNotFound();
            $this->app['auth']->forgetGuards();
        }
    }

    public function test_client_cannot_create_update_delete_status_or_progress(): void
    {
        $project = $this->project($this->companyA, $this->adminA);
        $this->attach($project, $this->clientA, 'client');
        $token = $this->token($this->clientA);
        $this->withToken($token)->postJson('/api/v1/projects', $this->payload())->assertForbidden();
        $this->withToken($token)->patchJson("/api/v1/projects/{$project->id}", ['name' => 'No'])->assertForbidden();
        $this->withToken($token)->deleteJson("/api/v1/projects/{$project->id}")->assertForbidden();
        $this->withToken($token)->patchJson("/api/v1/projects/{$project->id}/status", ['status' => 'active'])->assertForbidden();
        $this->withToken($token)->patchJson("/api/v1/projects/{$project->id}/progress", ['progress_percentage' => 20])->assertForbidden();
    }

    public function test_admin_updates_own_project_and_cross_company_mutations_are_not_found(): void
    {
        $project = $this->project($this->companyA, $this->adminA);
        $foreign = $this->project($this->companyB, $this->adminB);
        $token = $this->token($this->adminA);
        $this->withToken($token)->patchJson("/api/v1/projects/{$project->id}", ['name' => 'Updated', 'budget' => 2000])
            ->assertOk()->assertJsonPath('data.name', 'Updated');
        $this->withToken($token)->getJson("/api/v1/projects/{$foreign->id}")->assertNotFound();
        $this->withToken($token)->patchJson("/api/v1/projects/{$foreign->id}", ['name' => 'No'])->assertNotFound();
        $this->assertSame('Project', $foreign->fresh()->name);
    }

    public function test_status_transition_policy_and_status_validation_work(): void
    {
        $project = $this->project($this->companyA, $this->adminA);
        $token = $this->token($this->adminA);
        $this->withToken($token)->patchJson("/api/v1/projects/{$project->id}/status", ['status' => 'unknown'])
            ->assertUnprocessable()->assertJsonValidationErrors(['status']);
        $this->withToken($token)->patchJson("/api/v1/projects/{$project->id}/status", ['status' => 'completed'])
            ->assertUnprocessable()->assertJsonValidationErrors(['status']);
        $this->withToken($token)->patchJson("/api/v1/projects/{$project->id}/status", ['status' => 'active'])
            ->assertOk()->assertJsonPath('data.status', 'active');
        $this->withToken($token)->patchJson("/api/v1/projects/{$project->id}/status", ['status' => 'completed'])
            ->assertOk()->assertJsonPath('data.status', 'completed');
        $this->withToken($token)->patchJson("/api/v1/projects/{$project->id}/status", ['status' => 'active'])
            ->assertUnprocessable();
        $this->assertSame(0, $project->fresh()->progress_percentage);
        $this->assertNull($project->actual_end_date);
    }

    public function test_progress_is_validated_and_requires_permission_plus_assignment(): void
    {
        $project = $this->project($this->companyA, $this->adminA);
        $token = $this->token($this->adminA);
        $this->withToken($token)->patchJson("/api/v1/projects/{$project->id}/progress", ['progress_percentage' => -1])
            ->assertUnprocessable();
        $this->withToken($token)->patchJson("/api/v1/projects/{$project->id}/progress", ['progress_percentage' => 101])
            ->assertUnprocessable();
        $this->withToken($token)->patchJson("/api/v1/projects/{$project->id}/progress", ['progress_percentage' => 45])
            ->assertOk()->assertJsonPath('data.progress_percentage', 45);

        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->supervisorA))->patchJson(
            "/api/v1/projects/{$project->id}/progress", ['progress_percentage' => 50],
        )->assertNotFound();
        $this->attach($project, $this->supervisorA, 'supervisor');
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->supervisorA))->patchJson(
            "/api/v1/projects/{$project->id}/progress", ['progress_percentage' => 50],
        )->assertForbidden();
    }

    public function test_admin_atomically_assigns_eligible_supervisor_client_and_member_without_role_changes(): void
    {
        $project = $this->project($this->companyA, $this->adminA);
        $beforeRoles = DB::table('model_has_roles')->count();
        $response = $this->withToken($this->token($this->adminA))->putJson("/api/v1/projects/{$project->id}/team", [
            'members' => [
                ['user_id' => $this->supervisorA->id, 'assignment_type' => 'supervisor'],
                ['user_id' => $this->clientA->id, 'assignment_type' => 'client'],
                ['user_id' => $this->adminA->id, 'assignment_type' => 'member'],
            ],
        ])->assertOk()->assertJsonCount(3, 'data');
        $this->assertSame($beforeRoles, DB::table('model_has_roles')->count());
        $this->assertDatabaseHas('project_user', ['project_id' => $project->id, 'user_id' => $this->supervisorA->id, 'company_id' => $this->companyA->id]);
        $this->withToken($this->token($this->adminA))->getJson("/api/v1/projects/{$project->id}/team")
            ->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.can_manage_team', true)
            ->assertJsonFragment([
                'id' => $this->supervisorA->id,
                'email' => $this->supervisorA->email,
                'status' => 'Active',
                'roles' => ['site_supervisor'],
                'assignment_type' => 'supervisor',
            ]);
    }

    public function test_invalid_team_payload_preserves_existing_assignments(): void
    {
        $project = $this->project($this->companyA, $this->adminA);
        $this->attach($project, $this->supervisorA, 'supervisor');
        $foreign = User::factory()->for($this->companyB)->create(['status' => 'Active']);
        $this->grantRole($foreign, 'site_supervisor');
        $token = $this->token($this->adminA);

        $this->withToken($token)->putJson("/api/v1/projects/{$project->id}/team", ['members' => [
            ['user_id' => $foreign->id, 'assignment_type' => 'supervisor'],
        ]])->assertUnprocessable();
        $this->assertDatabaseHas('project_user', ['project_id' => $project->id, 'user_id' => $this->supervisorA->id]);

        $this->withToken($token)->putJson("/api/v1/projects/{$project->id}/team", ['members' => [
            ['user_id' => $this->supervisorA->id, 'assignment_type' => 'supervisor'],
            ['user_id' => $this->supervisorA->id, 'assignment_type' => 'member'],
        ]])->assertUnprocessable()->assertJsonValidationErrors(['members.1.user_id']);
        $this->assertSame(1, DB::table('project_user')->where('project_id', $project->id)->count());
    }

    public function test_inactive_suspended_soft_deleted_and_role_ineligible_users_are_rejected(): void
    {
        $project = $this->project($this->companyA, $this->adminA);
        $inactive = User::factory()->for($this->companyA)->create(['status' => 'Inactive']);
        $suspended = User::factory()->for($this->companyA)->create(['status' => 'Suspended']);
        $deleted = User::factory()->for($this->companyA)->create(['status' => 'Active']);
        foreach ([$inactive, $suspended, $deleted] as $user) {
            $this->grantRole($user, 'site_supervisor');
        }
        $deleted->delete();
        $token = $this->token($this->adminA);

        foreach ([$inactive, $suspended, $deleted] as $user) {
            $this->withToken($token)->putJson("/api/v1/projects/{$project->id}/team", ['members' => [
                ['user_id' => $user->id, 'assignment_type' => 'supervisor'],
            ]])->assertUnprocessable();
        }
        $this->withToken($token)->putJson("/api/v1/projects/{$project->id}/team", ['members' => [
            ['user_id' => $this->clientA->id, 'assignment_type' => 'supervisor'],
        ]])->assertUnprocessable();
    }

    public function test_assigned_client_sees_limited_team_but_cannot_manage_it_or_see_budget(): void
    {
        $project = $this->project($this->companyA, $this->adminA, ['budget' => 98765.43]);
        $this->attach($project, $this->clientA, 'client');
        $clientToken = $this->token($this->clientA);
        $this->withToken($clientToken)->getJson("/api/v1/projects/{$project->id}/team")
            ->assertOk()->assertExactJson(['data' => [
                ['name' => $this->clientA->name, 'responsibility' => 'Client'],
            ]]);
        $this->withToken($clientToken)->putJson("/api/v1/projects/{$project->id}/team", ['members' => []])->assertForbidden();
        $unassigned = $this->project($this->companyA, $this->adminA);
        $foreign = $this->project($this->companyB, $this->adminB);
        $this->withToken($clientToken)->getJson("/api/v1/projects/{$unassigned->id}/team")->assertNotFound();
        $this->withToken($clientToken)->getJson("/api/v1/projects/{$foreign->id}/team")->assertNotFound();
        $this->withToken($clientToken)->putJson("/api/v1/projects/{$foreign->id}/team", ['members' => []])->assertNotFound();
        $this->withToken($clientToken)->getJson("/api/v1/projects/{$project->id}/overview")
            ->assertOk()->assertJsonMissingPath('data.budget')->assertJsonMissingPath('data.currency');
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->adminA))->getJson("/api/v1/projects/{$project->id}/overview")
            ->assertOk()->assertJsonPath('data.budget', '98765.43')->assertJsonPath('data.currency', 'PKR');

        $manager = User::factory()->for($this->companyA)->create(['status' => 'Active']);
        $this->grantRole($manager, 'project_manager');
        $this->attach($project, $manager, 'member');
        $this->app['auth']->forgetGuards();
        $managerToken = $this->token($manager);
        $this->withToken($managerToken)->getJson("/api/v1/projects/{$project->id}/team")
            ->assertOk()->assertJsonPath('meta.can_manage_team', false)
            ->assertJsonFragment(['id' => $manager->id, 'email' => $manager->email]);
        $this->withToken($managerToken)->putJson("/api/v1/projects/{$project->id}/team", ['members' => []])->assertForbidden();
    }

    public function test_project_deletion_is_soft_and_assignments_and_history_are_preserved(): void
    {
        $project = $this->project($this->companyA, $this->adminA);
        $this->attach($project, $this->supervisorA, 'supervisor');
        $token = $this->token($this->adminA);
        $this->withToken($token)->deleteJson("/api/v1/projects/{$project->id}")->assertOk();
        $this->assertSoftDeleted('projects', ['id' => $project->id]);
        $this->assertDatabaseHas('project_user', ['project_id' => $project->id, 'user_id' => $this->supervisorA->id]);
        $this->withToken($token)->getJson("/api/v1/projects/{$project->id}")->assertNotFound();
    }

    public function test_activity_logs_are_tenant_scoped_and_secret_free(): void
    {
        $project = $this->project($this->companyA, $this->adminA);
        $this->withToken($this->token($this->adminA))->patchJson(
            "/api/v1/projects/{$project->id}/progress", ['progress_percentage' => 25],
        )->assertOk();
        $log = DB::table('activity_log')->latest('id')->first();
        $this->assertSame('project.progress_changed', $log->event);
        $this->assertStringContainsString('company_id', $log->properties);
        $this->assertStringNotContainsString('password', strtolower($log->properties));
        $this->assertStringNotContainsString('token', strtolower($log->properties));
    }

    public function test_tenant_context_does_not_leak_between_project_requests(): void
    {
        $projectA = $this->project($this->companyA, $this->adminA);
        $projectB = $this->project($this->companyB, $this->adminB);
        $this->withToken($this->token($this->adminA))->getJson('/api/v1/projects')
            ->assertOk()->assertJsonPath('data.0.id', $projectA->id);
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($this->adminB))->getJson('/api/v1/projects')
            ->assertOk()->assertJsonPath('data.0.id', $projectB->id)->assertJsonMissing(['id' => $projectA->id]);
    }

    public function test_s4_phases_apply_defaults_reorder_and_enforce_access(): void
    {
        $project = $this->project($this->companyA, $this->adminA);
        $foreign = $this->project($this->companyB, $this->adminB);
        $this->attach($project, $this->clientA, 'client');
        $phases = "/api/v1/projects/{$project->id}/phases";
        $foreignPhases = "/api/v1/projects/{$foreign->id}/phases";
        $this->useS4Actor($this->adminB);
        $foreignId = $this->postJson($foreignPhases, ['name' => 'Foreign'])->assertCreated()->json('data.id');

        $this->useS4Actor($this->adminA);
        $defaults = $this->postJson("$phases/apply-defaults")->assertCreated()->assertJsonCount(10, 'data')->json('data');
        $this->assertSame(range(1, 10), array_column($defaults, 'sequence'));
        $this->assertSame('Planning & Design', $defaults[0]['name']);
        $this->assertSame('Testing, Inspection & Handover', $defaults[9]['name']);
        $this->postJson("$phases/apply-defaults")->assertConflict();
        $this->getJson($phases)->assertOk()->assertJsonCount(10, 'data');
        $id = $this->postJson($phases, ['name' => 'Finishing'])->assertCreated()
            ->assertJsonPath('data.project_id', $project->id)->json('data.id');
        $this->patchJson("$phases/$id", ['name' => 'Final finishes'])->assertOk()
            ->assertJsonPath('data.name', 'Final finishes');
        $this->assertDatabaseHas('project_phases', ['id' => $id, 'name' => 'Final finishes']);
        $this->deleteJson("$phases/$id")->assertNoContent();
        $this->assertDatabaseMissing('project_phases', ['id' => $id]);

        $order = array_reverse(array_column($defaults, 'id'));
        foreach ([array_slice($order, 1), [$order[1], ...array_slice($order, 1)], [$foreignId, ...array_slice($order, 1)]] as $invalid) {
            $this->patchJson("$phases/reorder", ['phase_ids' => $invalid])->assertUnprocessable();
        }
        $this->patchJson("$phases/reorder", ['phase_ids' => $order])->assertOk();
        $this->assertSame($order, DB::table('project_phases')->where('project_id', $project->id)->orderBy('sequence')->pluck('id')->all());
        $this->postJson("/api/v1/projects/{$project->id}/tasks", ['title' => 'Dependent work', 'phase_id' => $order[0]])->assertCreated();
        $this->deleteJson("$phases/{$order[0]}")->assertConflict();
        $this->getJson($foreignPhases)->assertNotFound();
        $this->patchJson("$phases/$foreignId", ['name' => 'Denied'])->assertNotFound();

        $this->useS4Actor($this->clientA);
        $this->getJson($phases)->assertOk()->assertJsonCount(10, 'data');
        $this->patchJson("$phases/{$order[0]}", ['name' => 'Denied'])->assertForbidden();
    }

    public function test_s4_milestone_lifecycle_relationships_and_access(): void
    {
        $project = $this->project($this->companyA, $this->adminA);
        $foreign = $this->project($this->companyB, $this->adminB);
        $this->attach($project, $this->clientA, 'client');
        $milestones = "/api/v1/projects/{$project->id}/milestones";
        $foreignBase = "/api/v1/projects/{$foreign->id}";
        $this->useS4Actor($this->adminB);
        $foreignPhase = $this->postJson("$foreignBase/phases", ['name' => 'Foreign'])->assertCreated()->json('data.id');
        $foreignMilestone = $this->postJson("$foreignBase/milestones", ['name' => 'Foreign', 'due_date' => '2027-01-01'])
            ->assertCreated()->json('data.id');

        $this->useS4Actor($this->adminA);
        $phase = $this->postJson("/api/v1/projects/{$project->id}/phases", ['name' => 'Design'])->assertCreated()->json('data.id');
        $this->postJson($milestones, ['due_date' => '2027-02-30'])->assertUnprocessable()->assertJsonValidationErrors(['name', 'due_date']);
        $payload = ['name' => 'Inspection', 'due_date' => '2027-01-01', 'phase_id' => $phase];
        $id = $this->postJson($milestones, $payload)->assertCreated()->assertJsonPath('data.phase_id', $phase)->json('data.id');
        $url = "$milestones/$id";
        $this->patchJson($url, ['phase_id' => $foreignPhase])->assertUnprocessable()->assertJsonValidationErrors(['phase_id']);
        $this->patchJson($url, ['phase_id' => null, 'name' => 'Final inspection'])->assertOk()
            ->assertJsonPath('data.name', 'Final inspection')->assertJsonPath('data.phase_id', null);
        $this->patchJson($url, ['status' => 'completed'])->assertOk()->assertJsonPath('data.completed_date', today()->toDateString());
        $this->patchJson($url, ['status' => 'in_progress'])->assertOk()->assertJsonPath('data.completed_date', null);
        $this->assertDatabaseHas('milestones', ['id' => $id, 'phase_id' => null, 'completed_date' => null, 'status' => 'in_progress']);
        $this->postJson("/api/v1/projects/{$project->id}/tasks", ['title' => 'Inspection prep', 'milestone_id' => $id])->assertCreated();
        $this->deleteJson($url)->assertConflict();
        $unused = $this->postJson($milestones, $payload)->assertCreated()->json('data.id');
        $this->deleteJson("$milestones/$unused")->assertNoContent();
        $this->assertDatabaseMissing('milestones', ['id' => $unused]);
        $this->getJson("$foreignBase/milestones")->assertNotFound();
        $this->getJson("$milestones/$foreignMilestone")->assertNotFound();

        $this->useS4Actor($this->clientA);
        $this->getJson($url)->assertOk();
        $this->patchJson($url, ['status' => 'completed'])->assertForbidden();
    }

    public function test_s4_task_lifecycle_status_and_progress_roll_up(): void
    {
        $project = $this->project($this->companyA, $this->adminA);
        $foreign = $this->project($this->companyB, $this->adminB);
        $this->attach($project, $this->clientA, 'client');
        $root = "/api/v1/projects/{$project->id}";
        $this->useS4Actor($this->adminA);
        $phase = $this->postJson("$root/phases", ['name' => 'Work'])->assertCreated()->json('data.id');
        $empty = $this->postJson("$root/phases", ['name' => 'Empty'])->assertCreated()->json('data.id');
        $this->postJson("$root/tasks", ['title' => 'Bad phase', 'phase_id' => 9999])->assertUnprocessable()->assertJsonValidationErrors(['phase_id']);
        $this->postJson("$root/tasks", ['title' => 'Bad milestone', 'milestone_id' => 9999])->assertUnprocessable()->assertJsonValidationErrors(['milestone_id']);
        $task = $this->postJson("$root/tasks", ['title' => 'Build', 'phase_id' => $phase])->assertCreated()
            ->assertJsonPath('data.project_id', $project->id)->assertJsonPath('data.status', 'todo')->json('data.id');
        $url = "/api/v1/tasks/$task";
        $this->getJson($url)->assertOk()->assertJsonPath('data.phase_id', $phase);
        $this->patchJson($url, ['title' => 'Build wall'])->assertOk()->assertJsonPath('data.title', 'Build wall');
        $this->patchJson("$url/status", ['status' => 'unknown'])->assertUnprocessable()->assertJsonValidationErrors(['status']);
        $completed = $this->patchJson("$url/status", ['status' => 'completed'])->assertOk()
            ->assertJsonPath('data.progress_percentage', 100)->json('data.completed_at');
        $this->assertNotNull($completed);
        $this->getJson("$root/phases")->assertOk()->assertJsonPath('data.0.progress_percentage', 100)
            ->assertJsonPath('data.1.progress_percentage', 0);
        $this->assertDatabaseHas('project_phases', ['id' => $phase, 'progress_percentage' => 100]);
        $this->assertDatabaseHas('project_phases', ['id' => $empty, 'progress_percentage' => 0]);
        $this->getJson($root)->assertOk()->assertJsonPath('data.progress_percentage', 100);
        $this->patchJson("$root/progress", ['progress_percentage' => 10])->assertConflict();
        $standalone = $this->postJson("$root/tasks", ['title' => 'Standalone', 'progress_percentage' => 50])->assertCreated()
            ->assertJsonPath('data.phase_id', null)->json('data.id');
        $this->assertDatabaseHas('projects', ['id' => $project->id, 'progress_percentage' => 75]);
        $this->patchJson("$url/status", ['status' => 'todo'])->assertOk()
            ->assertJsonPath('data.completed_at', null)->assertJsonPath('data.progress_percentage', 0);
        $this->assertDatabaseHas('projects', ['id' => $project->id, 'progress_percentage' => 25]);
        $this->assertDatabaseHas('project_phases', ['id' => $phase, 'progress_percentage' => 0]);
        $activity = $this->getJson("$url/activity")->assertOk()->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.actor_id', $this->adminA->id)
            ->assertJsonPath('data.0.old_values.status', 'completed')
            ->assertJsonPath('data.0.new_values.status', 'todo')
            ->assertJsonPath('data.1.old_values.status', 'todo')
            ->assertJsonPath('data.1.new_values.status', 'completed');
        $this->assertSame(['task.status_changed', 'task.status_changed', 'task.updated', 'task.created'], array_column($activity->json('data'), 'event'));

        $this->useS4Actor($this->clientA);
        $this->postJson("$root/tasks", ['title' => 'Denied'])->assertForbidden();
        $this->patchJson($url, ['title' => 'Denied'])->assertForbidden();
        $this->deleteJson($url)->assertForbidden();
        $this->patchJson("$url/status", ['status' => 'completed'])->assertForbidden();
        $this->getJson("$url/activity")->assertForbidden();
        $this->useS4Actor($this->adminB);
        $this->getJson($url)->assertNotFound();
        $this->patchJson("$url/status", ['status' => 'completed'])->assertNotFound();
        $this->getJson("$url/activity")->assertNotFound();
        $this->postJson("$root/tasks", ['title' => 'Foreign project'])->assertNotFound();
        $this->useS4Actor($this->adminA);
        $this->postJson("/api/v1/projects/{$foreign->id}/tasks", ['title' => 'Foreign project'])->assertNotFound();
        $this->deleteJson($url)->assertNoContent();
        $this->assertSoftDeleted('tasks', ['id' => $task]);
        $this->getJson($url)->assertNotFound();
        $this->deleteJson("/api/v1/tasks/$standalone")->assertNoContent();
        $this->assertDatabaseHas('projects', ['id' => $project->id, 'progress_percentage' => 50]);
    }

    public function test_s4_assignment_lifecycle_eligibility_and_activity(): void
    {
        $project = $this->project($this->companyA, $this->adminA);
        $second = User::factory()->for($this->companyA)->create(['status' => User::STATUS_ACTIVE]);
        $inactive = User::factory()->for($this->companyA)->create(['status' => 'Inactive']);
        foreach ([$second, $inactive] as $supervisor) {
            $this->grantRole($supervisor, 'site_supervisor');
            $this->attach($project, $supervisor, 'supervisor');
        }
        $this->attach($project, $this->supervisorA, 'supervisor');
        $this->attach($project, $this->clientA, 'client');
        $this->useS4Actor($this->adminA);
        $first = $this->supervisorA->id;
        $tasks = "/api/v1/projects/{$project->id}/tasks";
        $projectSummary = ['id' => $project->id, 'name' => $project->name];
        $created = $this->postJson($tasks, ['title' => 'Assigned at creation', 'assigned_to' => $first])
            ->assertCreated()->assertJsonPath('data.assigned_to', $first)
            ->assertJsonPath('data.project', $projectSummary)
            ->assertJsonPath('data.assignee', ['name' => $this->supervisorA->name, 'responsibility' => 'Supervisor'])
            ->assertJsonPath('data.creator', ['name' => $this->adminA->name, 'company_role' => 'Company Admin'])
            ->json('data.id');
        $this->assertDatabaseHas('tasks', ['id' => $created, 'assigned_to' => $first]);
        $this->getJson("/api/v1/tasks/$created/activity")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.event', 'task.created')->assertJsonPath('data.0.new_values.assigned_to', $first);
        $task = $this->postJson($tasks, ['title' => 'Initially unassigned'])->assertCreated()->json('data.id');
        $url = "/api/v1/tasks/$task";
        $this->patchJson($url, ['assigned_to' => $first])->assertOk()->assertJsonPath('data.assigned_to', $first);
        $this->patchJson($url, ['assigned_to' => $first])->assertOk()->assertJsonPath('data.assigned_to', $first);
        $this->patchJson($url, ['description' => 'Keep assignee'])->assertOk()->assertJsonPath('data.assigned_to', $first);
        $this->patchJson($url, ['assigned_to' => $second->id])->assertOk()->assertJsonPath('data.assigned_to', $second->id);
        $this->assertDatabaseHas('tasks', ['id' => $task, 'assigned_to' => $second->id]);
        $this->patchJson($url, ['assigned_to' => null])->assertOk()->assertJsonPath('data.assigned_to', null);
        $this->assertDatabaseHas('tasks', ['id' => $task, 'assigned_to' => null]);
        foreach ([$inactive->id, $this->clientA->id, $this->adminA->id, $this->adminB->id] as $ineligible) {
            $this->patchJson($url, ['assigned_to' => $ineligible])->assertUnprocessable()->assertJsonValidationErrors(['assigned_to']);
        }

        $this->useS4Actor($this->supervisorA);
        $this->patchJson($url, ['assigned_to' => $first])->assertForbidden();
        $this->useS4Actor($this->adminB);
        $this->patchJson($url, ['assigned_to' => null])->assertNotFound();
        $this->useS4Actor($this->adminA);
        $activity = $this->getJson("$url/activity")->assertOk()->assertJsonCount(5, 'data');
        foreach ([
            0 => ['task.unassigned', $second->id, null],
            1 => ['task.reassigned', $first, $second->id],
            3 => ['task.assigned', null, $first],
        ] as $index => [$event, $before, $after]) {
            $activity->assertJsonPath("data.$index.event", $event)
                ->assertJsonPath("data.$index.actor_id", $this->adminA->id)
                ->assertJsonPath("data.$index.old_values.assigned_to", $before)
                ->assertJsonPath("data.$index.new_values.assigned_to", $after);
            $this->assertNotNull($activity->json("data.$index.created_at"));
        }
        $activity->assertJsonPath('data.2.event', 'task.updated');
        $this->assertDatabaseHas('tasks', ['id' => $task, 'assigned_to' => null]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.assignee', null);
        $this->getJson('/api/v1/tasks')->assertOk()
            ->assertJsonFragment(['assignee' => ['name' => $this->supervisorA->name, 'responsibility' => 'Supervisor']]);
        $otherProject = $this->project($this->companyA, $this->adminA, ['name' => 'Second project']);
        $this->postJson("/api/v1/projects/{$otherProject->id}/tasks", ['title' => 'Other project task'])->assertCreated();
        $this->getJson('/api/v1/tasks')->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonFragment(['project' => $projectSummary])
            ->assertJsonFragment(['project' => ['id' => $otherProject->id, 'name' => $otherProject->name]]);
        $this->getJson($tasks)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.project', $projectSummary)
            ->assertJsonPath('data.1.project', $projectSummary);

        $this->grantRole($second, 'project_manager');
        $this->useS4Actor($second);
        $this->getJson("/api/v1/tasks/$created")->assertOk()
            ->assertJsonPath('data.creator', ['name' => $this->adminA->name, 'company_role' => 'Company Admin']);

        setPermissionsTeamId($this->companyA->id);
        try {
            $this->clientA->givePermissionTo('tasks.view');
        } finally {
            setPermissionsTeamId(null);
        }
        $this->useS4Actor($this->clientA);
        $this->getJson("/api/v1/tasks/$created")->assertOk()
            ->assertJsonPath('data.project', $projectSummary)
            ->assertJsonPath('data.assignee', ['name' => $this->supervisorA->name])
            ->assertJsonPath('data.creator', null);
        $this->getJson('/api/v1/tasks')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.project', $projectSummary)
            ->assertJsonPath('data.1.project', $projectSummary);
        $this->useS4Actor($this->adminB);
        $this->getJson("/api/v1/tasks/$created")->assertNotFound();

        $project->members()->detach($first);
        $this->supervisorA->update(['status' => 'Inactive']);
        $this->useS4Actor($this->adminA);
        $this->getJson("/api/v1/tasks/$created")->assertOk()
            ->assertJsonPath('data.assignee', ['name' => $this->supervisorA->name]);
        $this->supervisorA->delete();
        $this->getJson("/api/v1/tasks/$created")->assertOk()
            ->assertJsonPath('data.assigned_to', $first)
            ->assertJsonPath('data.assignee', null);
        $this->adminA->delete();
        $this->useS4Actor($second);
        $this->getJson("/api/v1/tasks/$created")->assertOk()->assertJsonPath('data.creator', null);
    }

    public function test_s4_checklist_crud_order_validation_and_access(): void
    {
        $task = $this->s4TaskWithMembers();
        $url = "/api/v1/tasks/$task/checklist";
        $this->postJson($url, ['title' => ''])->assertUnprocessable()->assertJsonValidationErrors(['title']);
        $first = $this->postJson($url, ['title' => 'Inspect'])->assertCreated()->assertJsonPath('data.is_done', false)->json('data.id');
        $second = $this->postJson($url, ['title' => 'Record'])->assertCreated()->json('data.id');
        $this->patchJson("$url/$first", ['title' => 'Inspect site', 'is_done' => true])->assertOk()
            ->assertJsonPath('data.title', 'Inspect site')->assertJsonPath('data.is_done', true);
        $this->patchJson("$url/$first", ['is_done' => false])->assertOk()->assertJsonPath('data.is_done', false);
        $this->patchJson("$url/reorder", ['item_ids' => [$first, $first]])->assertUnprocessable();
        $this->patchJson("$url/reorder", ['item_ids' => [$second, $first]])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.id', $second);
        $this->assertDatabaseHas('task_checklist_items', ['id' => $first, 'title' => 'Inspect site', 'is_done' => false, 'position' => 2]);

        $this->useS4Actor($this->clientA);
        $this->patchJson("$url/$first", ['is_done' => true])->assertForbidden();
        $this->useS4Actor($this->adminB);
        $this->getJson($url)->assertNotFound();
        $this->deleteJson("$url/$first")->assertNotFound();
        $this->useS4Actor($this->adminA);
        $this->deleteJson("$url/$first")->assertNoContent();
        $this->assertDatabaseMissing('task_checklist_items', ['id' => $first]);
        $this->assertDatabaseHas('tasks', ['id' => $task, 'progress_percentage' => 0]);
    }

    public function test_s4_comments_pagination_and_ownership(): void
    {
        $task = $this->s4TaskWithMembers();
        $url = "/api/v1/tasks/$task/comments";
        $this->postJson($url, ['comment' => ''])->assertUnprocessable()->assertJsonValidationErrors(['comment']);
        $adminComment = $this->postJson($url, ['comment' => 'Admin note'])->assertCreated()->json('data.id');
        $this->useS4Actor($this->supervisorA);
        $own = $this->postJson($url, ['comment' => 'Site note'])->assertCreated()->json('data.id');
        $this->patchJson("$url/$own", ['comment' => 'Updated site note'])->assertOk()->assertJsonPath('data.comment', 'Updated site note');
        $this->assertDatabaseHas('task_comments', ['id' => $own, 'comment' => 'Updated site note']);
        $this->getJson("$url?per_page=1")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $adminComment);
        $this->getJson("$url?per_page=1&page=2")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('data.0.id', $own);
        $this->patchJson("$url/$adminComment", ['comment' => 'Denied'])->assertForbidden();
        $this->deleteJson("$url/$adminComment")->assertForbidden();
        $this->useS4Actor($this->clientA);
        $this->postJson($url, ['comment' => 'Denied'])->assertForbidden();
        $this->useS4Actor($this->adminB);
        $this->getJson($url)->assertNotFound();
        $this->deleteJson("$url/$own")->assertNotFound();
        $this->useS4Actor($this->supervisorA);
        $this->deleteJson("$url/$own")->assertNoContent();
        $this->assertDatabaseMissing('task_comments', ['id' => $own]);
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_s4_private_attachment_streams_validation_and_access(): void
    {
        $disk = Storage::fake('local');
        $task = $this->s4TaskWithMembers();
        $url = "/api/v1/tasks/$task/attachments";
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jqfkAAAAASUVORK5CYII=');
        $png = fn () => UploadedFile::fake()->createWithContent('inspection.png', $bytes);
        $this->postJson($url, ['file' => UploadedFile::fake()->createWithContent('inspection.txt', $bytes)])
            ->assertUnprocessable()->assertJsonValidationErrors(['file']);
        $this->postJson($url, ['file' => UploadedFile::fake()->create('inspection.png', 10241, 'image/png')])
            ->assertUnprocessable()->assertJsonValidationErrors(['file']);
        $id = $this->postJson($url, ['file' => $png(), 'category' => 'inspection'])->assertCreated()
            ->assertJsonPath('data.file_name', 'inspection.png')->assertJsonPath('data.mime_type', 'image/png')
            ->assertJsonPath('data.uploaded_by', $this->adminA->id)
            ->assertJsonMissingPath('data.url')->assertJsonMissingPath('data.file_path')->assertJsonMissingPath('data.disk')->json('data.id');
        $this->assertDatabaseHas('attachments', ['id' => $id, 'company_id' => $this->companyA->id, 'disk' => 'local', 'file_size' => strlen($bytes)]);
        $path = DB::table('attachments')->where('id', $id)->value('file_path');
        $disk->assertExists($path);
        $this->get("$url/$id/preview")->assertOk()->assertHeader('Content-Type', 'image/png')->assertStreamedContent($bytes);
        $this->useS4Actor($this->supervisorA);
        $this->get("$url/$id/download")->assertOk()->assertDownload('inspection.png')->assertStreamedContent($bytes);
        $this->deleteJson("$url/$id")->assertForbidden();
        $disk->assertExists($path);
        $this->useS4Actor($this->clientA);
        $this->postJson($url, ['file' => $png()])->assertForbidden();
        $this->deleteJson("$url/$id")->assertForbidden();
        $this->useS4Actor($this->adminB);
        $this->getJson("$url/$id/preview")->assertNotFound();
        $this->getJson("$url/$id/download")->assertNotFound();
        $this->useS4Actor($this->adminA);
        $this->deleteJson("$url/$id")->assertNoContent();
        $disk->assertMissing($path);
        $this->assertDatabaseMissing('attachments', ['id' => $id]);
        $this->getJson("$url/$id")->assertNotFound();
    }

    private function useS4Actor(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token($user));
    }

    private function s4TaskWithMembers(): int
    {
        $project = $this->project($this->companyA, $this->adminA);
        $this->attach($project, $this->supervisorA, 'supervisor');
        $this->attach($project, $this->clientA, 'client');
        $this->useS4Actor($this->adminA);

        return $this->postJson("/api/v1/projects/{$project->id}/tasks", ['title' => 'Project work'])
            ->assertCreated()->json('data.id');
    }

    private function payload(): array
    {
        return [
            'name' => 'Project', 'code' => 'PRJ-001', 'description' => 'Test project',
            'start_date' => '2026-10-18', 'expected_end_date' => '2027-01-18', 'budget' => 1000,
        ];
    }

    private function project(Company $company, User $creator, array $attributes = []): Project
    {
        return $this->withinCompany($company, fn () => Project::factory()->for($company)->create(array_merge([
            'name' => 'Project', 'created_by' => $creator->id, 'currency' => $company->currency,
        ], $attributes)));
    }

    private function attach(Project $project, User $user, string $type): void
    {
        $project->members()->attach($user->id, [
            'company_id' => $project->company_id, 'assignment_type' => $type,
            'assigned_by' => $project->created_by, 'assigned_at' => now(),
        ]);
    }

    private function token(User $user): string
    {
        return $user->createToken('project-management-test')->plainTextToken;
    }
}
