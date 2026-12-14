<?php

namespace Tests\Feature\Api\V1;

use App\Models\Company;
use App\Models\DailySiteReport;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DailySiteReportHistoryTest extends TestCase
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
        $this->admin = $this->actor('company_admin');
        $this->project = $this->project($this->company, $this->admin);
        $this->base = "/api/v1/projects/{$this->project->id}/daily-reports";
    }

    public function test_internal_viewer_reads_the_complete_projected_workflow_without_mutations(): void
    {
        $creator = $this->actor('site_supervisor', true);
        $this->authenticate($creator);
        $data = $this->postJson($this->base, [
            'report_date' => '2026-12-14', 'title' => 'Rain delay', 'work_completed' => 'No work due to rain.',
            'workers' => [['worker_type' => 'mason', 'workers_present' => 1, 'hours' => 5]],
            'activities' => [['description' => 'Private activity']], 'safety_notes' => 'Private safety', 'visitor_notes' => 'Private visitors',
        ])->assertCreated()->json('data');
        $url = $this->base.'/'.$data['id'];
        $this->postJson($url.'/submit')->assertOk();
        $this->authenticate($this->admin);
        $this->postJson($url.'/review', ['action' => 'request_changes', 'review_notes' => 'Correct the work summary.'])->assertOk();
        $this->authenticate($creator);
        $this->patchJson($url, ['title' => 'Corrected'])->assertOk()->assertJsonPath('data.review_notes', 'Correct the work summary.');
        $this->postJson($url.'/submit')->assertOk()->assertJsonPath('data.review_notes', null);
        $this->authenticate($this->admin);
        $this->postJson($url.'/review', ['action' => 'approve', 'publish_to_clients' => true])->assertOk();
        foreach ([true, '0', 1] as $visible) {
            $this->patchJson($url.'/visibility', ['is_client_visible' => $visible])->assertOk();
        }

        $viewer = $this->actor('project_manager', true);
        $this->authenticate($viewer);
        $tables = ['daily_site_reports', 'daily_site_report_workers', 'daily_site_report_activities', 'daily_site_report_materials',
            'site_photos', 'activity_log', 'project_inventories', 'inventory_transactions', 'material_consumptions', 'projects', 'tasks', 'project_phases'];
        $snapshot = fn () => array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->toJson(), $tables);
        $before = $snapshot();
        $history = $this->getJson($url.'/history')->assertOk()->assertJsonPath('meta.total', 9)->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('data.0.label', 'Published')->assertJsonPath('data.0.previous_visibility', false)->assertJsonPath('data.0.new_visibility', true)
            ->assertJsonPath('data.1.label', 'Unpublished')->assertJsonPath('data.2.label', 'Visibility updated')
            ->assertJsonPath('data.3.label', 'Approved')->assertJsonPath('data.3.new_visibility', true)
            ->assertJsonMissingPath('data.3.previous_visibility')
            ->assertJsonPath('data.4.label', 'Resubmitted')->assertJsonPath('data.4.previous_status', 'changes_required')
            ->assertJsonPath('data.5.label', 'Updated')->assertJsonPath('data.6.label', 'Changes requested')
            ->assertJsonPath('data.6.actor', ['id' => $this->admin->id, 'name' => $this->admin->name])
            ->assertJsonPath('data.6.previous_status', 'submitted')->assertJsonPath('data.6.new_status', 'changes_required')
            ->assertJsonPath('data.6.review_notes', 'Correct the work summary.')
            ->assertJsonPath('data.7.label', 'Submitted')->assertJsonPath('data.7.previous_status', 'draft')
            ->assertJsonPath('data.8.label', 'Created')->assertJsonPath('data.8.new_status', 'draft')->json('data');
        $safe = ['id', 'event', 'label', 'actor', 'created_at', 'previous_status', 'new_status', 'review_notes', 'previous_visibility', 'new_visibility'];
        foreach ($history as $row) {
            $this->assertSame([], array_diff(array_keys($row), $safe));
            $this->assertSame(['id', 'name'], array_keys($row['actor']));
            $this->assertNotNull($row['created_at']);
        }
        $this->assertSame($before, $snapshot());
        $this->getJson($url)->assertOk()->assertJsonMissingPath('data.history');
        $this->getJson($this->base)->assertOk()->assertJsonMissingPath('data.0.history');
        $this->getJson('/api/v1/daily-reports')->assertOk()->assertJsonMissingPath('data.0.history');
    }

    public function test_history_enforces_the_existing_scope_and_excludes_all_clients(): void
    {
        $report = $this->report(['status' => 'approved', 'is_client_visible' => true]);
        $url = $this->base.'/'.$report->id.'/history';
        $this->getJson($url)->assertUnauthorized();
        $suspended = $this->actor('site_supervisor', true);
        $suspended->update(['status' => 'Suspended']);
        $worker = $this->actor('worker', true);
        $unassigned = $this->actor('project_manager');
        $foreign = Company::factory()->create();
        $outsider = $this->actor('company_admin', company: $foreign);
        $client = $this->actor('client', true);
        $mixed = $this->actor('company_admin');
        $this->grantRole($mixed, 'client');
        foreach ([[$suspended, 403], [$worker, 403], [$unassigned, 404], [$outsider, 404], [$client, 403], [$mixed, 403]] as [$actor, $status]) {
            $this->authenticate($actor);
            DB::enableQueryLog();
            DB::flushQueryLog();
            try {
                $this->getJson($url)->assertStatus($status);
                $this->assertFalse(collect(DB::getQueryLog())->contains(fn ($query) => str_contains($query['query'], 'activity_log')));
            } finally {
                DB::disableQueryLog();
            }
        }

        $this->authenticate($client);
        $this->getJson($this->base.'/'.$report->id)->assertOk()->assertJsonMissingPath('data.history');
        $this->authenticate($this->admin);
        $other = $this->project($this->company, $this->admin);
        $this->getJson("/api/v1/projects/{$other->id}/daily-reports/{$report->id}/history")->assertNotFound();
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0);
        $this->withinCompany($this->company, fn () => $report->delete());
        $this->getJson($url)->assertNotFound();
    }

    public function test_history_requires_all_subject_and_metadata_keys_and_batches_safe_actor_names(): void
    {
        $report = $this->report();
        $otherReport = $this->report(['report_date' => '2026-12-15']);
        $otherProject = $this->project($this->company, $this->admin);
        $foreign = Company::factory()->create();
        $foreignActor = $this->actor('company_admin', company: $foreign);
        $formerActor = $this->actor('site_supervisor');
        $deletedActor = $this->actor('site_supervisor');
        $change = ['changes' => ['review_notes' => "Historical feedback\nsecond line", 'is_client_visible' => false,
            'before' => ['safety_notes' => 'Private safety', 'visitor_notes' => 'Private visitors'],
            'materials' => [['quantity' => 99, 'notes' => 'Private material']], 'workers' => [['hours' => 12]]]];
        $historical = $this->event($report, ['event' => 'site_report.changes_requested', 'causer_id' => $formerActor->id], $change);
        $missing = $this->event($report, ['causer_id' => 999999]);
        $deleted = $this->event($report, ['causer_id' => $deletedActor->id]);
        $crossTenant = $this->event($report, ['causer_id' => $foreignActor->id]);
        $wrongActorType = $this->event($report, ['causer_type' => Project::class, 'causer_id' => $this->admin->id]);
        $neutral = $this->event($report, ['event' => 'site_report.submitted']);
        $deletedActor->delete();
        $this->grantRole($formerActor, 'project_manager');

        $this->event($otherReport);
        $this->event($report, metadata: ['project_id' => $otherProject->id]);
        $this->event($report, metadata: ['company_id' => $foreign->id]);
        $this->event($report, metadata: ['report_id' => $otherReport->id]);
        $this->event($report, metadata: ['report_id' => null]);
        $this->event($report, metadata: ['report_id' => (string) $report->id]);
        $this->event($report, metadata: ['report_id' => [$report->id]]);
        $this->event($report, metadata: ['report_id' => true]);
        $this->event($report, ['properties' => '{}']);
        $this->event($report, ['properties' => '{malformed']);
        $this->event($report, ['subject_type' => Project::class]);
        $this->event($report, ['log_name' => 'tasks']);
        $this->event($report, ['event' => 'site_report.deleted']);

        $this->authenticate($this->admin);
        $rows = $this->getJson($this->base.'/'.$report->id.'/history')->assertOk()->assertJsonPath('meta.total', 6)->json('data');
        $this->assertSame([$neutral, $wrongActorType, $crossTenant, $deleted, $missing, $historical], array_column($rows, 'id'));
        $this->assertSame('Submitted', $rows[0]['label']);
        $this->assertNull($rows[0]['previous_status']);
        foreach (array_slice($rows, 1, 4) as $row) {
            $this->assertNull($row['actor']);
        }
        $this->assertSame(['id' => $formerActor->id, 'name' => $formerActor->name], $rows[5]['actor']);
        $this->assertSame("Historical feedback\nsecond line", $rows[5]['review_notes']);
        $this->assertSame(['id', 'event', 'label', 'actor', 'created_at', 'previous_status', 'new_status', 'review_notes', 'new_visibility'], array_keys($rows[5]));
    }

    public function test_history_paginates_deterministically_with_constant_actor_queries(): void
    {
        $report = $this->report();
        $this->authenticate($this->admin);
        $url = $this->base.'/'.$report->id.'/history';
        $first = $this->event($report);
        $this->getJson($url)->assertOk();
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $this->getJson($url)->assertOk()->assertJsonPath('data.0.id', $first);
            $small = count(DB::getQueryLog());
            $ids = [$first];
            for ($i = 0; $i < 24; $i++) {
                $actor = User::factory()->for($this->company)->create();
                $ids[] = $this->event($report, ['causer_id' => $actor->id]);
            }
            DB::flushQueryLog();
            $data = $this->getJson($url)->assertOk()->assertJsonCount(20, 'data')->assertJsonPath('meta.total', 25)
                ->assertJsonPath('meta.last_page', 2)->assertJsonPath('meta.current_page', 1)->assertJsonStructure(['data', 'links', 'meta'])->json('data');
            $large = count(DB::getQueryLog());
            $this->assertSame($small, $large);
            fwrite(STDOUT, "\nReport history SQL queries (1/20 events): $small/$large\n");
            $this->assertSame(array_slice(array_reverse($ids), 0, 20), array_column($data, 'id'));
        } finally {
            DB::disableQueryLog();
        }
        $this->getJson($url.'?page=2&per_page=20')->assertOk()->assertJsonCount(5, 'data')->assertJsonPath('data.4.id', $first);
        $this->getJson($url.'?per_page=100')->assertOk()->assertJsonCount(25, 'data');
        $this->getJson($url.'?page=0&per_page=101')->assertUnprocessable()->assertJsonValidationErrors(['page', 'per_page']);
    }

    private function event(DailySiteReport $report, array $attributes = [], array $metadata = []): int
    {
        return DB::table('activity_log')->insertGetId($attributes + [
            'log_name' => 'site_reports', 'subject_type' => $report->getMorphClass(), 'subject_id' => $report->id,
            'event' => 'site_report.updated', 'description' => 'Private raw description',
            'causer_type' => $this->admin->getMorphClass(), 'causer_id' => $this->admin->id,
            'properties' => json_encode($metadata + ['company_id' => $report->company_id, 'project_id' => $report->project_id, 'report_id' => $report->id], JSON_THROW_ON_ERROR),
            'created_at' => '2026-12-14 10:30:00', 'updated_at' => '2026-12-14 10:30:00',
        ]);
    }

    private function actor(string $role, bool $assign = false, ?Company $company = null): User
    {
        $user = User::factory()->for($company ?? $this->company)->create(['status' => 'Active']);
        $this->grantRole($user, $role);
        if ($assign) {
            $this->project->members()->attach($user->id, [
                'company_id' => $this->company->id, 'assignment_type' => $role === 'client' ? 'client' : 'member',
                'assigned_by' => $this->admin->id, 'assigned_at' => now(),
            ]);
        }

        return $user;
    }

    private function project(Company $company, User $creator): Project
    {
        return $this->withinCompany($company, fn () => Project::factory()->for($company)->create(['created_by' => $creator->id]));
    }

    private function report(array $attributes = []): DailySiteReport
    {
        return $this->withinCompany($this->company, fn () => DailySiteReport::factory()->for($this->company)->for($this->project)->create($attributes + [
            'created_by' => $this->admin->id, 'report_date' => '2026-12-14',
        ]));
    }

    private function authenticate(User $actor): void
    {
        $this->app['auth']->forgetGuards();
        $this->withToken($actor->createToken('report-history')->plainTextToken);
    }
}
