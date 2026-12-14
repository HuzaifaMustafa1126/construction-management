<?php

namespace Tests\Feature\Api\V1;

use App\Models\Company;
use App\Models\DailySiteReport;
use App\Models\DailySiteReportActivity;
use App\Models\DailySiteReportMaterial;
use App\Models\DailySiteReportWorker;
use App\Models\Project;
use App\Models\SitePhoto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class DailySiteReportAggregateTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Project $project;

    private User $admin;

    private string $base;

    private array $payload;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::factory()->create();
        $this->admin = $this->actor('company_admin', false);
        $this->project = $this->withinCompany($this->company, fn () => Project::factory()->for($this->company)->create(['created_by' => $this->admin->id]));
        $this->base = "/api/v1/projects/{$this->project->id}/daily-reports";
        $this->authenticate($this->admin);
        [$phase, $task] = $this->withinCompany($this->company, function () {
            $phase = $this->project->phases()->make(['name' => 'Original phase']);
            $phase->sequence = 1;
            $phase->save();
            $task = $this->project->tasks()->forceCreate(['title' => 'Original task', 'phase_id' => $phase->id, 'created_by' => $this->admin->id, 'position' => 1]);

            return [$phase, $task];
        });
        $unit = DB::table('measurement_units')->insertGetId(['company_id' => $this->company->id, 'name' => 'Bag', 'symbol' => 'bag', 'unit_type' => 'count']);
        $category = DB::table('material_categories')->insertGetId(['company_id' => $this->company->id, 'name' => 'Supplies', 'created_by' => $this->admin->id]);
        $materials = [];
        foreach (['Cement', 'Grout'] as $name) {
            $materials[] = ['material_id' => DB::table('materials')->insertGetId([
                'company_id' => $this->company->id, 'created_by' => $this->admin->id, 'name' => $name, 'code' => $name,
                'material_category_id' => $category, 'measurement_unit_id' => $unit,
            ]), 'quantity' => '2.125'];
        }
        $this->payload = [
            'report_date' => '2026-12-14', 'title' => 'Original report', 'work_completed' => 'Completed work',
            'temperature' => '-5.5', 'safety_notes' => 'Internal safety', 'visitor_notes' => 'Internal visitors', 'progress_percentage' => 25,
            'workers' => [
                ['worker_type' => 'mason', 'workers_present' => 8, 'hours' => '7.50'],
                ['worker_type' => 'helper', 'workers_present' => 12, 'hours' => '8.00'],
            ],
            'activities' => [
                ['description' => 'Bound activity', 'task_id' => $task->id, 'quantity' => '1.125', 'unit' => 'm', 'progress_percentage' => '25.50'],
                ['description' => 'General activity'],
            ],
            'materials' => $materials,
        ];
    }

    public function test_complete_create_and_every_partial_section_combination(): void
    {
        $unchanged = $this->independentState();
        $response = $this->postJson($this->base, $this->payload)->assertCreated()->assertJsonStructure(['data', 'message'])
            ->assertJsonPath('data.temperature', '-5.5')->assertJsonPath('data.progress_percentage', 25)
            ->assertJsonPath('data.total_workers_present', 20)->assertJsonPath('data.total_man_hours', '156.00')
            ->assertJsonPath('data.workers.0.man_hours', '60.00')->assertJsonPath('data.workers.1.man_hours', '96.00')
            ->assertJsonPath('data.activities.0.phase_name_snapshot', 'Original phase')->assertJsonPath('data.activities.0.task_title_snapshot', 'Original task')
            ->assertJsonPath('data.activities.0.quantity', '1.125')->assertJsonPath('data.activities.0.progress_percentage', '25.50')
            ->assertJsonPath('data.materials.0.unit_snapshot', 'bag')->assertJsonPath('data.materials.0.material_name_snapshot', 'Cement')
            ->assertJsonPath('data.materials.1.quantity', '2.125');
        $id = $response->json('data.id');
        $this->assertDatabaseHas('daily_site_reports', ['id' => $id, 'company_id' => $this->company->id, 'project_id' => $this->project->id, 'temperature' => '-5.5']);
        foreach (['workers', 'activities', 'materials'] as $name) {
            $this->assertSame([$this->company->id], DB::table('daily_site_report_'.$name)->where('daily_site_report_id', $id)->distinct()->pluck('company_id')->all());
        }
        $initial = $response->json('data');
        $url = $this->base.'/'.$id;
        $changes = [
            'temperature' => '-2.0',
            'workers' => [['worker_type' => 'mason', 'workers_present' => 3]],
            'activities' => [['id' => $initial['activities'][0]['id'], 'description' => 'Updated']],
            'materials' => [array_replace($this->payload['materials'][0], ['quantity' => '3.250'])],
        ];
        $sections = array_keys($changes);
        for ($mask = 1; $mask < 16; $mask++) {
            $requested = array_filter($sections, fn ($key) => $mask & (1 << $key), ARRAY_FILTER_USE_KEY);
            $before = $this->getJson($url)->assertOk()->json('data');
            $patch = array_intersect_key($changes, array_flip($requested));
            if (isset($patch['temperature'])) {
                $patch['temperature'] = (string) $mask;
            }
            if (isset($patch['workers'])) {
                $patch['workers'][0]['workers_present'] = $mask;
            }
            if (isset($patch['activities'])) {
                $patch['activities'][0]['description'] .= ' '.$mask;
            }
            if (isset($patch['materials'])) {
                $patch['materials'][0]['quantity'] = "$mask.250";
            }
            $after = $this->patchJson($url, $patch)->assertOk()->json('data');
            foreach (array_diff($sections, $requested) as $section) {
                $this->assertSame($before[$section], $after[$section], $section);
            }
            foreach ($requested as $section) {
                $this->assertNotSame($before[$section], $after[$section], $section);
            }
        }

        $this->patchJson($url, ['temperature' => null, 'safety_notes' => null, 'visitor_notes' => null, 'workers' => [], 'activities' => [], 'materials' => []])
            ->assertOk()->assertJsonPath('data.temperature', null)->assertJsonPath('data.safety_notes', null)->assertJsonPath('data.visitor_notes', null)
            ->assertJsonPath('data.total_man_hours', null)->assertJsonCount(0, 'data.workers')->assertJsonCount(0, 'data.activities')->assertJsonCount(0, 'data.materials');
        $changes = $this->events($id)[0]['changes'];
        $this->assertTrue($changes['workforce_hours_changed']);
        $this->assertTrue($changes['safety_notes_changed']);
        $this->assertSame(2, $changes['activities']['created']);
        $this->assertSame(2, $changes['materials']['created']);
        $this->assertSame($unchanged, $this->independentState());
    }

    public function test_failures_roll_back_persisted_aggregate_on_create_and_patch(): void
    {
        $report = $this->postJson($this->base, $this->payload)->assertCreated()->json('data');
        $url = $this->base.'/'.$report['id'];
        $otherDate = '2026-12-15';
        $this->postJson($this->base, ['report_date' => $otherDate] + $this->payload)->assertCreated();
        $fault = null;
        DailySiteReportWorker::creating(function () use (&$fault) {
            if ($fault === 'workers') {
                throw new RuntimeException('Worker failure');
            }
        });
        DailySiteReportActivity::saving(function () use (&$fault) {
            if ($fault === 'activities') {
                throw new RuntimeException('Activity failure');
            }
        });
        DailySiteReportMaterial::saving(function () use (&$fault) {
            if ($fault === 'materials') {
                throw new RuntimeException('Material failure');
            }
        });
        Activity::created(function (Activity $event) use (&$fault) {
            if ($fault === 'audit' && in_array($event->event, ['site_report.created', 'site_report.updated'], true)) {
                throw new RuntimeException('Audit failure');
            }
        });

        $update = $this->payload;
        unset($update['report_date']);
        $update['title'] = 'Attempted change';
        $update['workers'][0]['hours'] = '3.25';
        $update['activities'][0]['id'] = $report['activities'][0]['id'];
        $update['activities'][0]['description'] = 'Attempted activity change';
        $update['materials'][0]['quantity'] = '6.000';
        $create = $update + ['report_date' => '2026-12-16'];
        unset($create['activities'][0]['id']);
        $tables = ['daily_site_reports', 'daily_site_report_workers', 'daily_site_report_activities', 'daily_site_report_materials', 'activity_log'];
        $before = $this->tableState($tables);
        $independent = $this->independentState();
        foreach (['workers', 'activities', 'materials', 'audit'] as $failure) {
            $fault = $failure;
            $this->patchJson($url, $update)->assertInternalServerError();
            $this->assertSame($before, $this->tableState($tables), $failure);
            $this->postJson($this->base, $create)->assertInternalServerError();
            $this->assertSame($before, $this->tableState($tables), $failure);
            $this->assertSame($independent, $this->independentState());
        }
        $fault = null;
        $broken = $update;
        $broken['materials'][] = ['material_id' => PHP_INT_MAX, 'quantity' => 1];
        $this->patchJson($url, $broken)->assertUnprocessable()->assertJsonValidationErrors('materials.2.material_id');
        $this->assertSame($before, $this->tableState($tables));

        // Change the model date after Form Request validation so the database constraint rejects the write.
        DailySiteReport::updating(function ($model) use ($otherDate) {
            $model->report_date = $otherDate;
        });
        $this->patchJson($url, $update)->assertUnprocessable()->assertJsonValidationErrors('report_date');
        $this->assertSame($before, $this->tableState($tables));
        $this->assertSame($independent, $this->independentState());
    }

    public function test_structured_workflow_retains_history_and_redacts_client_detail(): void
    {
        $creator = $this->actor('site_supervisor');
        $client = $this->actor('client');
        $unassigned = $this->actor('site_supervisor', false);
        $this->authenticate($this->admin);
        $data = $this->postJson($this->base, $this->payload)->assertCreated()->json('data');
        DB::table('daily_site_reports')->where('id', $data['id'])->update(['created_by' => $creator->id]);
        $photo = $this->withinCompany($this->company, fn () => SitePhoto::forceCreate([
            'company_id' => $this->company->id, 'project_id' => $this->project->id, 'daily_site_report_id' => $data['id'],
            'uploaded_by' => $creator->id, 'photo_date' => '2026-12-14', 'time_category' => 'morning',
            'original_filename' => 'fixture.png', 'stored_filename' => 'fixture.png', 'storage_disk' => 'local',
            'storage_path' => 'fixture.png', 'mime_type' => 'image/png', 'file_size' => 1, 'approval_status' => 'pending',
        ]));
        $children = ['daily_site_report_workers', 'daily_site_report_activities', 'daily_site_report_materials', 'site_photos'];
        $initialChildren = $this->tableState($children);
        $url = $this->base.'/'.$data['id'];
        $this->authenticate($unassigned);
        $this->getJson($url)->assertNotFound();
        $this->patchJson($url, ['title' => 'Unauthorized'])->assertNotFound();
        $this->authenticate($creator);
        $this->patchJson($url, ['temperature' => 25.5])->assertOk();
        DB::table('daily_site_reports')->where('id', $data['id'])->update(['work_completed' => ' ']);
        $before = $this->tableState([...$children, 'daily_site_reports', 'activity_log']);
        $this->postJson($url.'/submit')->assertUnprocessable()->assertJsonValidationErrors(['work_completed', 'report']);
        $this->assertSame($before, $this->tableState([...$children, 'daily_site_reports', 'activity_log']));
        DB::table('daily_site_reports')->where('id', $data['id'])->update(['work_completed' => $data['work_completed']]);
        $firstSubmission = $this->postJson($url.'/submit')->assertOk()->assertJsonPath('data.total_man_hours', '156.00')
            ->assertJsonPath('data.submitted_by', $creator->id)->json('data');
        $this->patchJson($url, ['title' => 'Late edit'])->assertForbidden();
        $this->postJson($url.'/review', ['action' => 'approve'])->assertForbidden();
        $this->authenticate($this->admin);
        $review = $this->postJson($url.'/review', ['action' => 'request_changes', 'review_notes' => 'Revise'])->assertOk()
            ->assertJsonPath('data.reviewed_by', $this->admin->id)->json('data');
        $feedback = DB::table('activity_log')->where('event', 'site_report.changes_requested')->where('subject_id', $data['id'])->sole();
        $this->authenticate($creator);
        $this->patchJson($url, ['title' => 'Corrected report'])->assertOk()->assertJsonPath('data.id', $data['id'])
            ->assertJsonPath('data.status', 'changes_required')->assertJsonPath('data.review_notes', 'Revise')
            ->assertJsonPath('data.reviewed_by', $this->admin->id)->assertJsonPath('data.reviewed_at', $review['reviewed_at'])
            ->assertJsonPath('data.submitted_by', $creator->id)->assertJsonPath('data.submitted_at', $firstSubmission['submitted_at']);
        $this->assertSame($initialChildren, $this->tableState($children));
        $this->authenticate($this->admin);
        DB::table('project_phases')->where('id', $data['activities'][0]['phase_id'])->update(['name' => 'New phase']);
        DB::table('tasks')->where('id', $data['activities'][0]['task_id'])->update(['title' => 'New task']);
        DB::table('materials')->where('id', $data['materials'][0]['material_id'])->update(['name' => 'New cement', 'is_active' => false, 'deleted_at' => now()]);
        $this->patchJson($url, [
            'activities' => [['id' => $data['activities'][0]['id'], 'description' => 'Retained']],
            'materials' => [['material_id' => $data['materials'][0]['material_id'], 'quantity' => 4]],
        ])->assertOk()->assertJsonPath('data.activities.0.task_title_snapshot', 'Original task')
            ->assertJsonPath('data.activities.0.phase_name_snapshot', 'Original phase')->assertJsonPath('data.materials.0.material_name_snapshot', 'Cement');
        $this->travel(5)->minutes();
        $correctedChildren = $this->tableState($children);
        $resubmission = $this->postJson($url.'/submit')->assertOk()->assertJsonPath('data.id', $data['id'])
            ->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.submitted_by', $this->admin->id)
            ->assertJsonPath('data.reviewed_by', null)->assertJsonPath('data.reviewed_at', null)
            ->assertJsonPath('data.review_notes', null)->assertJsonPath('data.is_client_visible', false)
            ->assertJsonPath('data.activities.0.id', $data['activities'][0]['id'])
            ->assertJsonPath('data.workers.0.hours', '7.50')->json('data');
        $this->assertNotSame($firstSubmission['submitted_at'], $resubmission['submitted_at']);
        $this->assertSame(now()->format('Y-m-d H:i:s'), DB::table('daily_site_reports')->where('id', $data['id'])->value('submitted_at'));
        $this->assertSame($correctedChildren, $this->tableState($children));
        $this->assertDatabaseCount('daily_site_reports', 1);
        $this->postJson($url.'/submit')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame(2, DB::table('activity_log')->where('event', 'site_report.submitted')->where('subject_id', $data['id'])->count());
        $this->postJson($url.'/review', ['action' => 'approve', 'publish_to_clients' => true])->assertOk()
            ->assertJsonPath('data.activities.0.phase_name_snapshot', 'Original phase')->assertJsonPath('data.materials.0.unit_snapshot', 'bag');
        $this->assertSame((array) $feedback, (array) DB::table('activity_log')->where('id', $feedback->id)->sole());
        $this->assertSame('Revise', json_decode($feedback->properties, true, flags: JSON_THROW_ON_ERROR)['changes']['review_notes']);
        $this->assertSame($this->admin->id, $feedback->causer_id);
        $this->assertSame($data['id'], $feedback->subject_id);
        $this->assertSame(DailySiteReport::class, $feedback->subject_type);
        $this->patchJson($url, ['title' => 'Approved edit'])->assertForbidden();
        $this->authenticate($client);
        $this->getJson($url)->assertOk()->assertJsonPath('data.temperature', '25.5')->assertJsonPath('data.workers.0.workers_present', 8)
            ->assertJsonMissingPath('data.activities')->assertJsonMissingPath('data.materials')->assertJsonMissingPath('data.workers.0.hours')
            ->assertJsonMissingPath('data.workers.0.man_hours')->assertJsonMissingPath('data.total_man_hours')
            ->assertJsonMissingPath('data.safety_notes')->assertJsonMissingPath('data.visitor_notes')->assertJsonMissingPath('data.review_notes');
        $this->authenticate($this->admin);
        $this->patchJson($url.'/visibility', ['is_client_visible' => false])->assertOk();
        $this->authenticate($client);
        $this->getJson($url)->assertNotFound();
        $this->authenticate($this->admin);
        $this->deleteJson($url)->assertOk();
        $this->assertDatabaseHas('daily_site_report_workers', ['daily_site_report_id' => $data['id'], 'hours' => '7.50']);
        $this->assertDatabaseHas('daily_site_report_activities', ['daily_site_report_id' => $data['id'], 'task_title_snapshot' => 'Original task']);
        $this->assertDatabaseHas('daily_site_report_materials', ['daily_site_report_id' => $data['id'], 'unit_snapshot' => 'bag', 'quantity' => 4]);
        $this->assertDatabaseHas('site_photos', ['id' => $photo->id, 'daily_site_report_id' => $data['id']]);
        $this->postJson($this->base, ['activities' => [], 'materials' => []] + $this->payload)->assertCreated();
    }

    public function test_combined_detail_query_count_is_constant_and_list_shape_is_preserved(): void
    {
        $id = $this->postJson($this->base, $this->payload)->assertCreated()->json('data.id');
        $url = $this->base.'/'.$id;
        $smallId = $this->postJson($this->base, ['report_date' => '2026-12-17'] + $this->payload)->assertCreated()->json('data.id');
        $this->getJson($url)->assertOk();
        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $this->getJson($url)->assertOk();
            $small = count(DB::getQueryLog());
            $payload = $this->payload;
            $payload['activities'] = array_fill(0, 80, ['description' => 'Repeated site activity']);
            $payload['workers'] = array_map(fn ($trade) => ['worker_type' => $trade, 'workers_present' => 1, 'hours' => '2.00'], DailySiteReportWorker::TYPES);
            $source = (array) DB::table('materials')->where('id', $payload['materials'][0]['material_id'])->first();
            for ($i = 0; $i < 18; $i++) {
                $id = DB::table('materials')->insertGetId(array_replace(
                    array_intersect_key($source, array_flip(['company_id', 'created_by', 'material_category_id', 'measurement_unit_id'])),
                    ['name' => 'Extra '.$i, 'code' => 'Extra '.$i],
                ));
                $payload['materials'][] = ['material_id' => $id, 'quantity' => 1];
            }
            $this->patchJson($url, $payload)->assertOk();
            DB::flushQueryLog();
            $this->getJson($url)->assertOk()->assertJsonCount(80, 'data.activities')->assertJsonCount(20, 'data.materials')->assertJsonCount(9, 'data.workers');
            $large = count(DB::getQueryLog());
            $this->assertSame($small, $large);
            fwrite(STDOUT, "\nAggregate detail SQL queries (small/large): $small/$large\n");
        } finally {
            DB::disableQueryLog();
        }
        $this->getJson($this->base)->assertOk()->assertJsonMissingPath('data.0.activities')->assertJsonMissingPath('data.0.materials')
            ->assertJsonMissingPath('data.0.workers.0.hours')->assertJsonMissingPath('data.0.temperature');
        $this->getJson('/api/v1/daily-reports')->assertOk()->assertJsonMissingPath('data.0.activities')->assertJsonMissingPath('data.0.materials')
            ->assertJsonMissingPath('data.0.workers')->assertJsonMissingPath('data.0.temperature');

        DB::table('daily_site_reports')->whereIn('id', [$smallId, (int) basename($url)])
            ->update(['status' => 'approved', 'is_client_visible' => true]);
        $this->authenticate($this->actor('client'));
        $this->getJson($url)->assertOk();
        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $this->getJson($this->base.'/'.$smallId)->assertOk()->assertJsonMissingPath('data.activities')->assertJsonMissingPath('data.materials');
            $clientSmall = count(DB::getQueryLog());
            DB::flushQueryLog();
            $this->getJson($url)->assertOk()->assertJsonCount(9, 'data.workers')->assertJsonMissingPath('data.workers.0.hours')
                ->assertJsonMissingPath('data.activities')->assertJsonMissingPath('data.materials');
            $clientLarge = count(DB::getQueryLog());
            $this->assertSame($clientSmall, $clientLarge);
            fwrite(STDOUT, "\nClient detail SQL queries (small/large): $clientSmall/$clientLarge\n");
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_combined_access_matrix_for_restricted_internal_and_ineligible_actors(): void
    {
        $data = $this->postJson($this->base, $this->payload)->assertCreated()->json('data');
        $url = $this->base.'/'.$data['id'];

        $viewer = $this->actor('aggregate_viewer');
        $this->grantRole($viewer, 'aggregate_viewer')->givePermissionTo(['daily_reports.view']);
        $this->authenticate($viewer);
        $this->getJson($url)->assertOk()->assertJsonPath('data.total_man_hours', '156.00')
            ->assertJsonPath('data.safety_notes', 'Internal safety')
            ->assertJsonMissingPath('data.activities.0.task_id')->assertJsonMissingPath('data.activities.0.phase_id')
            ->assertJsonMissingPath('data.materials');
        $this->patchJson($url, ['temperature' => 1])->assertForbidden();

        $editor = $this->actor('aggregate_editor');
        $this->grantRole($editor, 'aggregate_editor')->givePermissionTo(['daily_reports.view', 'site_reports.update']);
        DB::table('daily_site_reports')->where('id', $data['id'])->update(['created_by' => $editor->id]);
        $this->authenticate($editor);
        $row = ['id' => $data['activities'][0]['id'], 'description' => 'Permitted descriptive edit'];
        $this->patchJson($url, ['activities' => [$row]])->assertOk()
            ->assertJsonPath('data.activities.0.description', $row['description'])->assertJsonMissingPath('data.activities.0.task_id')
            ->assertJsonMissingPath('data.materials');
        $this->patchJson($url, ['activities' => [$row + ['task_id' => $data['activities'][0]['task_id']]]])
            ->assertUnprocessable()->assertJsonValidationErrors('activities.0.task_id');
        $this->patchJson($url, ['activities' => []])->assertUnprocessable()->assertJsonValidationErrors('activities');
        $this->patchJson($url, ['materials' => []])->assertForbidden();
        $this->assertDatabaseHas('daily_site_report_activities', ['id' => $row['id'], 'task_id' => $data['activities'][0]['task_id']]);
        $this->assertDatabaseHas('daily_site_report_materials', ['daily_site_report_id' => $data['id'], 'material_id' => $data['materials'][0]['material_id']]);

        $viewer->update(['status' => 'Suspended']);
        $this->authenticate($viewer);
        $this->getJson($url)->assertForbidden();
        $this->patchJson($url, ['temperature' => 1])->assertForbidden();
        $foreign = User::factory()->for(Company::factory()->create())->create(['status' => 'Active']);
        $this->grantRole($foreign, 'company_admin');
        $this->authenticate($foreign);
        $this->getJson($url)->assertNotFound();
        $this->patchJson($url, ['temperature' => 1])->assertNotFound();
    }

    private function actor(string $role, bool $assign = true): User
    {
        $user = User::factory()->for($this->company)->create(['status' => 'Active']);
        $this->grantRole($user, $role);
        if ($assign) {
            $this->project->members()->attach($user->id, [
                'company_id' => $this->company->id, 'assignment_type' => $role === 'client' ? 'client' : 'supervisor',
                'assigned_by' => $this->admin->id, 'assigned_at' => now(),
            ]);
        }

        return $user;
    }

    private function authenticate(User $actor): void
    {
        $this->app['auth']->forgetGuards();
        $this->withToken($actor->createToken('aggregate')->plainTextToken);
    }

    private function events(int $id): array
    {
        return DB::table('activity_log')->where('subject_id', $id)->where('log_name', 'site_reports')->orderBy('id')
            ->pluck('properties')->map(fn ($properties) => json_decode($properties, true, flags: JSON_THROW_ON_ERROR))->all();
    }

    private function tableState(array $tables): array
    {
        return array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->toJson(), $tables);
    }

    private function independentState(): array
    {
        return $this->tableState(['project_inventories', 'inventory_transactions', 'material_consumptions', 'material_consumption_items',
            'material_requests', 'inventory_transfers', 'projects', 'project_phases', 'tasks']);
    }
}
