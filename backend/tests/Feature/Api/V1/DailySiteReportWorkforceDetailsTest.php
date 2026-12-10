<?php

namespace Tests\Feature\Api\V1;

use App\Models\Company;
use App\Models\DailySiteReportWorker;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class DailySiteReportWorkforceDetailsTest extends TestCase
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

    public function test_hours_are_exact_and_survive_legacy_replacements(): void
    {
        $report = $this->postJson($this->base, $this->payload([
            ['worker_type' => 'mason', 'workers_present' => 8, 'hours' => '7.50'],
            ['worker_type' => 'helper', 'workers_present' => 12, 'hours' => 8],
        ]))->assertCreated()->assertJsonPath('data.workers.0.hours', '7.50')
            ->assertJsonPath('data.workers.0.man_hours', '60.00')->assertJsonPath('data.workers.1.man_hours', '96.00')
            ->assertJsonPath('data.total_workers_present', 20)->assertJsonPath('data.total_man_hours', '156.00')->json('data');
        $url = $this->base.'/'.$report['id'];

        $this->patchJson($url, ['title' => 'No workforce sent'])->assertOk()->assertJsonPath('data.total_man_hours', '156.00');
        $this->patchJson($url, ['workers' => [
            ['worker_type' => 'mason', 'workers_present' => 9],
            ['worker_type' => 'operator', 'workers_present' => 0],
        ]])->assertOk()->assertJsonCount(2, 'data.workers')->assertJsonPath('data.workers.0.hours', '7.50')
            ->assertJsonPath('data.workers.1.hours', null)->assertJsonPath('data.workers.1.man_hours', null)
            ->assertJsonPath('data.total_workers_present', 9)->assertJsonPath('data.total_man_hours', '67.50');
        $this->assertDatabaseMissing('daily_site_report_workers', ['daily_site_report_id' => $report['id'], 'worker_type' => 'helper']);

        $this->patchJson($url, ['workers' => [
            ['worker_type' => 'mason', 'workers_present' => 9, 'hours' => null],
            ['worker_type' => 'helper', 'workers_present' => 1, 'hours' => 0],
        ]])->assertOk()->assertJsonPath('data.workers.0.hours', null)
            ->assertJsonPath('data.workers.1.man_hours', '0.00')->assertJsonPath('data.total_man_hours', null);
        $this->patchJson($url, ['workers' => [
            ['worker_type' => 'mason', 'workers_present' => 0],
            ['worker_type' => 'helper', 'workers_present' => 2],
        ]])->assertOk()->assertJsonPath('data.workers.1.hours', '0.00')->assertJsonPath('data.total_man_hours', '0.00');
        $this->patchJson($url, ['workers' => [
            ['worker_type' => 'mason', 'workers_present' => 4294967295, 'hours' => 24],
        ]])->assertOk()->assertJsonPath('data.total_workers_present', 4294967295)
            ->assertJsonPath('data.workers.0.man_hours', '103079215080.00')->assertJsonPath('data.total_man_hours', '103079215080.00');
        $this->patchJson($url, ['workers' => [
            ['worker_type' => 'mason', 'workers_present' => 3, 'hours' => 0.29],
            ['worker_type' => 'helper', 'workers_present' => 7, 'hours' => '0.13'],
        ]])->assertOk()->assertJsonPath('data.total_man_hours', '1.78');
        $this->patchJson($url, ['workers' => []])->assertOk()->assertJsonPath('data.total_man_hours', null);
    }

    public function test_decimal_boundaries_validation_and_protected_values(): void
    {
        $worker = ['worker_type' => 'mason', 'workers_present' => 1];
        $id = $this->postJson($this->base, $this->payload([$worker]))->assertCreated()
            ->assertJsonPath('data.workers.0.hours', null)->assertJsonPath('data.total_man_hours', null)
            ->assertJsonPath('data.temperature', null)->assertJsonPath('data.safety_notes', null)
            ->assertJsonPath('data.visitor_notes', null)->json('data.id');
        $url = $this->base.'/'.$id;

        foreach ([-0.01, '24.01', '1.001', 12.0100000000001, '1e0', 'bad', true, []] as $bad) {
            $this->patchJson($url, ['workers' => [$worker + ['hours' => $bad]]])->assertUnprocessable()
                ->assertJsonValidationErrors('workers.0.hours');
        }
        foreach ([-80.1, 65.1, '0.01', 24.1000000000001, '1e0', 'bad', false] as $bad) {
            $this->patchJson($url, ['temperature' => $bad])->assertUnprocessable()->assertJsonValidationErrors('temperature');
        }
        $this->patchJson($url, ['temperature' => -80, 'workers' => [$worker + ['hours' => '0.00']]])
            ->assertOk()->assertJsonPath('data.temperature', '-80.0')->assertJsonPath('data.workers.0.hours', '0.00');
        $this->patchJson($url, ['temperature' => '65.0', 'workers' => [$worker + ['hours' => 24]]])
            ->assertOk()->assertJsonPath('data.temperature', '65.0')->assertJsonPath('data.workers.0.hours', '24.00');
        $this->patchJson($url, ['workers' => [$worker, $worker]])->assertUnprocessable()->assertJsonValidationErrors('workers.1.worker_type');
        $this->patchJson($url, ['workers' => [['worker_type' => 'invalid', 'workers_present' => -1]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['workers.0.worker_type', 'workers.0.workers_present']);
        $this->patchJson($url, ['workers' => [$worker + ['man_hours' => 100]], 'total_man_hours' => 999, 'man_hours' => 200, 'total_workers_present' => 10])
            ->assertUnprocessable()->assertJsonValidationErrors(['workers.0.man_hours', 'total_man_hours', 'man_hours', 'total_workers_present']);
        $this->call('PATCH', $url, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => $this->defaultHeaders['Authorization'],
        ], '{"workers":[{"worker_type":"mason","workers_present":1,"hours":1e400}],"temperature":1e400}')
            ->assertUnprocessable()->assertJsonValidationErrors(['workers.0.hours', 'temperature']);
    }

    public function test_detail_fields_preserve_legacy_notes_and_only_safe_flags_are_audited(): void
    {
        $long = str_repeat('a', 5000);
        $id = $this->postJson($this->base, $this->payload() + [
            'temperature' => '-12.5', 'safety_notes' => '  Private safety note  ', 'visitor_notes' => $long,
            'delays' => 'Delay', 'delay_reason' => 'Reason', 'issues' => 'Issue', 'general_notes' => 'General',
            'weather_conditions' => 'Cloudy', 'progress_percentage' => 17,
        ])->assertCreated()->assertJsonPath('data.temperature', '-12.5')->assertJsonPath('data.safety_notes', 'Private safety note')
            ->assertJsonPath('data.visitor_notes', $long)->assertJsonPath('data.progress_percentage', 17)->json('data.id');
        $url = $this->base.'/'.$id;
        $this->patchJson($url, ['safety_notes' => str_repeat('x', 5001), 'visitor_notes' => str_repeat('x', 5001)])
            ->assertUnprocessable()->assertJsonValidationErrors(['safety_notes', 'visitor_notes']);
        $this->patchJson($url, ['title' => 'Update title', 'visitor_notes' => 'Private visitor note'])->assertOk()
            ->assertJsonPath('data.temperature', '-12.5')->assertJsonPath('data.safety_notes', 'Private safety note')
            ->assertJsonPath('data.delays', 'Delay')->assertJsonPath('data.delay_reason', 'Reason')->assertJsonPath('data.issues', 'Issue')
            ->assertJsonPath('data.general_notes', 'General')->assertJsonPath('data.weather_conditions', 'Cloudy');
        $this->getJson($url)->assertOk()->assertJsonPath('data.visitor_notes', 'Private visitor note');
        $this->patchJson($url, ['temperature' => null, 'safety_notes' => '   ', 'visitor_notes' => null])->assertOk()
            ->assertJsonPath('data.temperature', null)->assertJsonPath('data.safety_notes', null)->assertJsonPath('data.visitor_notes', null);
        $logs = DB::table('activity_log')->whereIn('event', ['site_report.created', 'site_report.updated'])->orderBy('id')->pluck('properties');
        $this->assertCount(3, $logs);
        foreach ($logs as $log) {
            $this->assertStringNotContainsString('Private', $log);
            $this->assertStringNotContainsString($long, $log);
        }
        $changes = json_decode($logs[1], true, flags: JSON_THROW_ON_ERROR)['changes'];
        $this->assertTrue($changes['visitor_notes_changed']);
        $this->assertFalse($changes['temperature_changed']);
        $this->assertFalse($changes['safety_notes_changed']);
        $this->assertFalse($changes['workforce_hours_changed']);
    }

    public function test_workflow_visibility_and_collection_contract(): void
    {
        $supervisor = $this->member('site_supervisor');
        $client = $this->member('client');
        $this->authenticate($supervisor);
        $id = $this->postJson($this->base, $this->payload([['worker_type' => 'mason', 'workers_present' => 2, 'hours' => '7.50']]) + [
            'temperature' => 32.5, 'safety_notes' => 'Internal PPE', 'visitor_notes' => 'Internal visitor',
            'activities' => [['description' => 'Internal activity']],
        ])->assertCreated()->json('data.id');
        $url = $this->base.'/'.$id;
        $this->getJson($this->base)->assertOk()->assertJsonPath('data.0.workers.0.workers_present', 2)
            ->assertJsonMissingPath('data.0.workers.0.hours')->assertJsonMissingPath('data.0.workers.0.man_hours')
            ->assertJsonMissingPath('data.0.temperature')->assertJsonMissingPath('data.0.total_man_hours')
            ->assertJsonMissingPath('data.0.safety_notes')->assertJsonMissingPath('data.0.visitor_notes');
        $this->getJson('/api/v1/daily-reports')->assertOk()->assertJsonMissingPath('data.0.temperature')
            ->assertJsonMissingPath('data.0.workers')->assertJsonMissingPath('data.0.total_man_hours');
        $this->postJson($url.'/submit')->assertOk()->assertJsonPath('data.total_man_hours', '15.00');
        $this->patchJson($url, ['temperature' => 12])->assertForbidden();
        $this->authenticate($client);
        $this->getJson($url)->assertNotFound();
        $this->authenticate($this->admin);
        $this->postJson($url.'/review', ['action' => 'request_changes', 'review_notes' => 'Update hours.'])
            ->assertOk()->assertJsonPath('data.total_man_hours', '15.00');
        $this->authenticate($supervisor);
        $this->patchJson($url, ['workers' => [['worker_type' => 'mason', 'workers_present' => 2, 'hours' => 9]], 'temperature' => 33])
            ->assertOk()->assertJsonPath('data.total_man_hours', '18.00');
        $this->postJson($url.'/submit')->assertOk()->assertJsonPath('data.total_man_hours', '18.00');
        $this->authenticate($this->admin);
        $this->postJson($url.'/review', ['action' => 'approve'])->assertOk()->assertJsonPath('data.workers.0.hours', '9.00');
        $this->patchJson($url, ['workers' => []])->assertForbidden();
        $this->patchJson($url.'/visibility', ['is_client_visible' => true])->assertOk()->assertJsonPath('data.temperature', '33.0');
        $this->authenticate($client);
        $this->getJson($url)->assertOk()->assertJsonPath('data.temperature', '33.0')->assertJsonPath('data.workers.0.workers_present', 2)
            ->assertJsonMissingPath('data.workers.0.hours')->assertJsonMissingPath('data.workers.0.man_hours')
            ->assertJsonMissingPath('data.total_man_hours')->assertJsonMissingPath('data.safety_notes')->assertJsonMissingPath('data.visitor_notes')
            ->assertJsonMissingPath('data.activities')->assertJsonMissingPath('data.materials')->assertJsonMissingPath('data.review_notes');
        $this->authenticate($this->admin);
        $this->deleteJson($url)->assertOk();
        $this->assertDatabaseHas('daily_site_report_workers', ['daily_site_report_id' => $id, 'hours' => '9.00']);
    }

    public function test_workforce_material_and_audit_failures_are_atomic(): void
    {
        $unit = DB::table('measurement_units')->insertGetId([
            'company_id' => $this->company->id, 'name' => 'Bag', 'symbol' => 'bag', 'unit_type' => 'count',
        ]);
        $category = DB::table('material_categories')->insertGetId([
            'company_id' => $this->company->id, 'created_by' => $this->admin->id, 'name' => 'Supplies',
        ]);
        $material = DB::table('materials')->insertGetId([
            'company_id' => $this->company->id, 'created_by' => $this->admin->id, 'name' => 'Cement', 'code' => 'CM',
            'material_category_id' => $category, 'measurement_unit_id' => $unit,
        ]);
        $before = $this->sideEffects();
        $payload = $this->payload([['worker_type' => 'mason', 'workers_present' => 2, 'hours' => 7]]) + [
            'temperature' => 10, 'safety_notes' => 'Original safety', 'visitor_notes' => 'Original visitor',
            'activities' => [['description' => 'Original activity']],
            'materials' => [['material_id' => $material, 'quantity' => 1]],
        ];
        $report = $this->postJson($this->base, $payload)->assertCreated()->json('data');
        $url = $this->base.'/'.$report['id'];
        $this->postJson($this->base, $payload)->assertUnprocessable()->assertJsonValidationErrors('report_date');
        $update = [
            'temperature' => 20, 'safety_notes' => 'Updated safety', 'visitor_notes' => 'Updated visitor',
            'activities' => [['id' => $report['activities'][0]['id'], 'description' => 'Updated activity']],
            'workers' => [['worker_type' => 'mason', 'workers_present' => 3, 'hours' => '8.50']],
        ];
        DailySiteReportWorker::creating(function (DailySiteReportWorker $worker): void {
            if ($worker->worker_type === 'electrician') {
                throw new RuntimeException('Simulated workforce write failure.');
            }
        });
        $this->patchJson($url, [...$update, 'workers' => [...$update['workers'], ['worker_type' => 'electrician', 'workers_present' => 1]]])
            ->assertInternalServerError();
        $this->patchJson($url, $update + ['materials' => [['material_id' => PHP_INT_MAX, 'quantity' => 1]]])
            ->assertUnprocessable()->assertJsonValidationErrors('materials.0.material_id');
        Activity::created(function (Activity $activity): void {
            if ($activity->event === 'site_report.updated') {
                throw new RuntimeException('Simulated audit failure.');
            }
        });
        $this->patchJson($url, $update + ['materials' => [['material_id' => $material, 'quantity' => 2]]])->assertInternalServerError();
        $this->getJson($url)->assertOk()->assertJsonPath('data.temperature', '10.0')->assertJsonPath('data.total_man_hours', '14.00')
            ->assertJsonPath('data.safety_notes', 'Original safety')->assertJsonPath('data.visitor_notes', 'Original visitor')
            ->assertJsonPath('data.activities.0.description', 'Original activity')->assertJsonPath('data.materials.0.quantity', '1.000');
        $this->assertSame(0, DB::table('activity_log')->where('event', 'site_report.updated')->count());
        $this->assertSame($before, $this->sideEffects());
    }

    public function test_detail_query_count_is_constant_across_trades(): void
    {
        $row = ['worker_type' => 'mason', 'workers_present' => 2, 'hours' => 8];
        $url = $this->base.'/'.$this->postJson($this->base, $this->payload([$row]))->assertCreated()->json('data.id');
        $this->getJson($url)->assertOk();
        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $this->getJson($url)->assertOk();
            $queries = count(DB::getQueryLog());
            $this->patchJson($url, ['workers' => array_map(
                fn ($trade) => ['worker_type' => $trade] + $row,
                DailySiteReportWorker::TYPES,
            )])->assertOk();
            DB::flushQueryLog();
            $this->getJson($url)->assertOk()->assertJsonCount(9, 'data.workers')->assertJsonPath('data.total_man_hours', '144.00');
            $this->assertSame($queries, count(DB::getQueryLog()));
        } finally {
            DB::disableQueryLog();
        }
    }

    private function payload(array $workers = []): array
    {
        return ['report_date' => '2026-12-10', 'title' => 'Daily work', 'work_completed' => 'Completed work', 'workers' => $workers];
    }

    private function sideEffects(): array
    {
        $tables = ['project_inventories', 'inventory_transactions', 'material_consumptions', 'projects', 'project_phases', 'tasks'];

        return array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->toJson(), $tables);
    }

    private function member(string $role): User
    {
        $user = User::factory()->for($this->company)->create(['status' => 'Active']);
        $this->grantRole($user, $role);
        $this->project->members()->attach($user->id, [
            'company_id' => $this->company->id, 'assignment_type' => $role === 'client' ? 'client' : 'supervisor',
            'assigned_by' => $this->admin->id, 'assigned_at' => now(),
        ]);

        return $user;
    }

    private function authenticate(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->withToken($user->createToken('workforce-details')->plainTextToken);
    }
}
