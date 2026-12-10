<?php

namespace Tests\Feature\Api\V1;

use App\Models\Company;
use App\Models\DailySiteReportMaterial;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class DailySiteReportMaterialsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private Project $project;

    private string $base;

    private int $unit;

    private int $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::factory()->create();
        $this->admin = User::factory()->for($this->company)->create(['status' => 'Active']);
        $this->grantRole($this->admin, 'company_admin');
        $this->project = $this->withinCompany($this->company, fn () => Project::factory()->for($this->company)->create(['created_by' => $this->admin->id]));
        $this->base = "/api/v1/projects/{$this->project->id}/daily-reports";
        $this->unit = $this->unit('bag', $this->company->id);
        $this->category = DB::table('material_categories')->insertGetId([
            'company_id' => $this->company->id, 'name' => 'Supplies', 'created_by' => $this->admin->id,
        ]);
        $this->authenticate($this->admin);
    }

    public function test_legacy_create_and_catalog_snapshots_with_stable_identity_and_order(): void
    {
        $a = $this->material('Cement');
        $b = $this->material('Steel', ['measurement_unit_id' => $this->unit('global-kg', null)]);
        $id = $this->postJson($this->base, $this->payload())->assertCreated()
            ->assertJsonCount(0, 'data.materials')->assertJsonPath('data.activities.0.description', 'Work activity')
            ->assertJsonPath('data.total_workers_present', 2)->json('data.id');
        $url = $this->base.'/'.$id;

        $this->patchJson($url, ['materials' => [$this->row($b), $this->row($a, 1.125, '  Used onsite  ')]])->assertOk()
            ->assertJsonPath('data.materials.0.material_id', $b)
            ->assertJsonPath('data.materials.0.unit_snapshot', 'global-kg')
            ->assertJsonPath('data.materials.1.quantity', '1.125')
            ->assertJsonPath('data.materials.1.notes', 'Used onsite')
            ->assertJsonMissingPath('data.materials.1.id')->assertJsonMissingPath('data.materials.1.company_id');
        $key = DB::table('daily_site_report_materials')->where('material_id', $a)->value('id');
        DB::table('materials')->where('id', $a)->update(['name' => 'New name', 'measurement_unit_id' => $this->unit('ton', $this->company->id), 'is_active' => false]);
        $this->patchJson($url, ['materials' => [$this->row($a, '4.000')]])->assertOk()
            ->assertJsonPath('data.materials.0.quantity', '4.000')
            ->assertJsonPath('data.materials.0.material_name_snapshot', 'Cement')
            ->assertJsonPath('data.materials.0.unit_snapshot', 'bag')->assertJsonPath('data.materials.0.notes', null);
        DB::table('materials')->where('id', $a)->update(['deleted_at' => now()]);
        DB::table('measurement_units')->where('id', $this->unit)->update(['deleted_at' => now()]);
        $this->patchJson($url, ['title' => 'Unrelated edit'])->assertOk()->assertJsonCount(1, 'data.materials');
        $this->patchJson($url, ['materials' => [$this->row($a, 5, 'Historical note')]])->assertOk()
            ->assertJsonPath('data.materials.0.notes', 'Historical note');
        $this->assertDatabaseHas('daily_site_report_materials', ['id' => $key, 'material_id' => $a, 'unit_snapshot' => 'bag']);
        $this->assertDatabaseMissing('daily_site_report_materials', ['material_id' => $b]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.materials.0.material_name_snapshot', 'Cement');
        $this->getJson($this->base)->assertOk()->assertJsonMissingPath('data.0.materials');
        $this->getJson('/api/v1/daily-reports')->assertOk()->assertJsonMissingPath('data.0.materials');
        $this->patchJson($url, ['materials' => []])->assertOk()->assertJsonCount(0, 'data.materials');
        $this->patchJson($url, ['materials' => [$this->row($a)]])->assertUnprocessable()->assertJsonValidationErrors('materials.0.material_id');
        DB::table('materials')->where('id', $a)->update(['deleted_at' => null, 'is_active' => true]);
        $this->patchJson($url, ['materials' => [$this->row($a)]])->assertOk()
            ->assertJsonPath('data.materials.0.material_name_snapshot', 'New name')->assertJsonPath('data.materials.0.unit_snapshot', 'ton');
    }

    public function test_payload_validation_and_quantity_bounds(): void
    {
        $id = $this->material('Cement');
        $url = $this->base.'/'.$this->postJson($this->base, $this->payload())->assertCreated()->json('data.id');
        foreach ([null, ['row' => $this->row($id)], array_fill(0, 101, $this->row($id))] as $rows) {
            $this->patchJson($url, ['materials' => $rows])->assertUnprocessable()->assertJsonValidationErrors('materials');
        }
        $this->patchJson($url, ['materials' => [$this->row($id), $this->row((string) $id)]])
            ->assertUnprocessable()->assertJsonValidationErrors('materials.1.material_id');
        foreach ([null, 0, -1, true, 1.1, '1e0', '1.0', '01', 'abc', []] as $invalid) {
            $this->patchJson($url, ['materials' => [$this->row($invalid)]])
                ->assertUnprocessable()->assertJsonValidationErrors('materials.0.material_id');
        }
        foreach ([null, 0, -1, 0.0009, '0.0009', '1e2', '1.2345', 1.2345, 99999999999.9991, '100000000000.000', 'bad', true] as $invalid) {
            $this->patchJson($url, ['materials' => [$this->row($id, $invalid)]])
                ->assertUnprocessable()->assertJsonValidationErrors('materials.0.quantity');
        }
        $this->patchJson($url, ['materials' => [['notes' => 'Missing fields']]])->assertUnprocessable()
            ->assertJsonValidationErrors(['materials.0.material_id', 'materials.0.quantity']);
        foreach (['id', 'company_id', 'daily_site_report_id', 'unit_snapshot', 'material_name_snapshot', 'unit_id', 'stock_quantity', 'unit_price'] as $key) {
            $this->patchJson($url, ['materials' => [$this->row($id) + [$key => 1]]])
                ->assertUnprocessable()->assertJsonValidationErrors('materials.0');
        }
        $this->patchJson($url, ['materials' => [$this->row($id, 1, str_repeat('a', 256))]])
            ->assertUnprocessable()->assertJsonValidationErrors('materials.0.notes');
        $this->patchJson($url, ['materials' => [$this->row($id, 0.001, str_repeat('a', 255))]])
            ->assertOk()->assertJsonPath('data.materials.0.quantity', '0.001');
        $this->patchJson($url, ['materials' => [$this->row($id, '99999999999.999')]])
            ->assertOk()->assertJsonPath('data.materials.0.quantity', '99999999999.999');
        $this->patchJson($url, ['materials' => [$this->row($id, 99999999999.999)]])
            ->assertOk()->assertJsonPath('data.materials.0.quantity', '99999999999.999');
        $rows = [$this->row($id)];
        for ($i = 1; $i < 100; $i++) {
            $rows[] = $this->row($this->material('Bulk '.$i));
        }
        $this->getJson($url)->assertOk();
        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $this->getJson($url)->assertOk();
            $single = count(DB::getQueryLog());
            $this->patchJson($url, ['materials' => $rows])->assertOk()->assertJsonCount(100, 'data.materials');
            DB::flushQueryLog();
            $this->getJson($url)->assertOk()->assertJsonCount(100, 'data.materials');
            $this->assertSame($single, count(DB::getQueryLog()));
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_only_eligible_new_catalog_references_are_accepted(): void
    {
        $foreign = Company::factory()->create();
        $foreignUser = User::factory()->for($foreign)->create();
        $category = DB::table('material_categories')->insertGetId([
            'company_id' => $foreign->id, 'name' => 'Foreign', 'created_by' => $foreignUser->id,
        ]);
        $foreignUnit = $this->unit('foreign', $foreign->id);
        $inactiveUnit = $this->unit('inactive', $this->company->id, ['is_active' => false]);
        $deletedUnit = $this->unit('deleted', $this->company->id, ['deleted_at' => now()]);
        $invalid = [
            $this->material('Foreign', ['company_id' => $foreign->id, 'created_by' => $foreignUser->id, 'material_category_id' => $category, 'measurement_unit_id' => $foreignUnit]),
            $this->material('Inactive', ['is_active' => false]),
            $this->material('Deleted', ['deleted_at' => now()]),
            $this->material('Inactive unit', ['measurement_unit_id' => $inactiveUnit]),
            $this->material('Deleted unit', ['measurement_unit_id' => $deletedUnit]),
            $this->material('Foreign unit', ['measurement_unit_id' => $foreignUnit]),
            $this->material('Foreign category', ['material_category_id' => $category]),
            PHP_INT_MAX,
        ];
        foreach ($invalid as $id) {
            $errors = $this->postJson($this->base, $this->payload(['materials' => [$this->row($id)]]))
                ->assertUnprocessable()->assertJsonValidationErrors('materials.0.material_id')->json('errors');
            $this->assertSame(['The selected material is unavailable.'], $errors['materials.0.material_id']);
        }
        $this->assertDatabaseCount('daily_site_reports', 0);
        DB::table('material_categories')->where('id', $this->category)->update(['is_active' => false, 'deleted_at' => now()]);
        $this->postJson($this->base, $this->payload(['materials' => [$this->row($this->material('Eligible without inventory'), '100.000')]]))
            ->assertCreated()->assertJsonPath('data.materials.0.quantity', '100.000');
    }

    public function test_permissions_workflow_and_inventory_independence(): void
    {
        $material = $this->material('Cement');
        $inventory = DB::table('project_inventories')->insertGetId([
            'company_id' => $this->company->id, 'project_id' => $this->project->id,
            'material_id' => $material, 'created_by' => $this->admin->id,
        ]);
        DB::table('inventory_transactions')->insert([
            'company_id' => $this->company->id, 'project_id' => $this->project->id,
            'project_inventory_id' => $inventory, 'material_id' => $material, 'created_by' => $this->admin->id,
            'transaction_type' => 'opening_stock', 'quantity' => '1.0000', 'direction' => 'in', 'transaction_date' => '2026-12-10',
        ]);
        $editor = $this->member('material_report_editor', ['daily_reports.view', 'daily_reports.create', 'site_reports.update']);
        $client = $this->member('client');
        $this->authenticate($editor);
        $this->postJson($this->base, $this->payload(['materials' => [$this->row($material)]]))->assertForbidden();
        $this->postJson($this->base, $this->payload(['materials' => []]))->assertForbidden();
        $id = $this->postJson($this->base, $this->payload())->assertCreated()->assertJsonMissingPath('data.materials')->json('data.id');
        $url = $this->base.'/'.$id;
        $this->authenticate($this->admin);
        $before = $this->sideEffects();
        $this->patchJson($url, ['materials' => [$this->row($material, 5)]])->assertOk()->assertJsonCount(1, 'data.materials');

        $this->authenticate($editor);
        $this->getJson($url)->assertOk()->assertJsonMissingPath('data.materials');
        $this->patchJson($url, ['materials' => []])->assertForbidden();
        $this->patchJson($url, ['materials' => [$this->row($material, 8)]])->assertForbidden();
        $this->patchJson($url, ['title' => 'Unrelated edit'])->assertOk()->assertJsonMissingPath('data.materials');
        $this->postJson($url.'/submit')->assertOk()->assertJsonMissingPath('data.materials');

        $this->authenticate($this->admin);
        $this->patchJson($url, ['materials' => []])->assertForbidden();
        $this->postJson($url.'/review', ['action' => 'request_changes', 'review_notes' => 'Update usage.'])
            ->assertOk()->assertJsonCount(1, 'data.materials');
        $this->patchJson($url, ['materials' => [$this->row($material, 8)]])->assertOk();
        $this->postJson($url.'/submit')->assertOk()->assertJsonPath('data.materials.0.quantity', '8.000');
        $this->postJson($url.'/review', ['action' => 'approve'])->assertOk()->assertJsonCount(1, 'data.materials');
        $this->patchJson($url, ['materials' => []])->assertForbidden();
        $this->patchJson($url.'/visibility', ['is_client_visible' => true])->assertOk()->assertJsonCount(1, 'data.materials');
        $this->authenticate($client);
        $this->getJson($url)->assertOk()->assertJsonMissingPath('data.materials');
        $this->authenticate($this->admin);
        $this->patchJson($url.'/visibility', ['is_client_visible' => false])->assertOk()->assertJsonCount(1, 'data.materials');
        $this->deleteJson($url)->assertOk();
        $this->assertDatabaseHas('daily_site_report_materials', ['daily_site_report_id' => $id, 'material_id' => $material]);
        $this->assertSame($before, $this->sideEffects());
    }

    public function test_catalog_and_audit_failures_roll_back_report_aggregate(): void
    {
        $a = $this->material('Cement');
        $b = $this->material('Grout');
        $initial = $this->payload(['materials' => [$this->row($a)]]);
        $before = $this->sideEffects();
        $report = $this->postJson($this->base, $initial)->assertCreated()->json('data');
        $this->assertSame($before, $this->sideEffects());
        $url = $this->base.'/'.$report['id'];
        $this->postJson($this->base, $initial)->assertUnprocessable()->assertJsonValidationErrors('report_date');

        DailySiteReportMaterial::creating(function (DailySiteReportMaterial $entry) use ($b): void {
            if ($entry->material_id === $b) {
                throw new RuntimeException('Simulated child write failure.');
            }
        });
        $update = [
            'title' => 'Edited title',
            'workers' => [['worker_type' => 'helper', 'workers_present' => 8]],
            'activities' => [['id' => $report['activities'][0]['id'], 'description' => 'Edited activity']],
            'materials' => [$this->row($a, 6, 'Private usage note')],
        ];
        $this->patchJson($url, [...$update, 'materials' => [...$update['materials'], $this->row($b)]])->assertInternalServerError();
        $this->getJson($url)->assertOk()->assertJsonPath('data.title', 'Daily work')
            ->assertJsonPath('data.total_workers_present', 2)->assertJsonPath('data.activities.0.description', 'Work activity')
            ->assertJsonPath('data.materials.0.quantity', '1.000');
        $this->patchJson($url, $update)->assertOk();
        $log = DB::table('activity_log')->where('event', 'site_report.updated')->sole();
        $counts = json_decode($log->properties, true, flags: JSON_THROW_ON_ERROR)['changes']['materials'];
        $this->assertSame(['changed' => true, 'previous_count' => 1, 'new_count' => 1, 'created' => 0, 'updated' => 1, 'removed' => 0], $counts);
        $this->assertStringNotContainsString('Private usage note', $log->properties);
        Activity::created(function (Activity $activity): void {
            if ($activity->event === 'site_report.updated') {
                throw new RuntimeException('Simulated audit failure.');
            }
        });
        $this->patchJson($url, ['title' => 'Failed audit', 'workers' => [], 'activities' => [], 'materials' => []])->assertInternalServerError();
        $this->getJson($url)->assertOk()->assertJsonPath('data.title', 'Edited title')
            ->assertJsonPath('data.total_workers_present', 8)->assertJsonPath('data.activities.0.description', 'Edited activity')
            ->assertJsonPath('data.materials.0.quantity', '6.000');
        $this->assertSame(1, DB::table('activity_log')->where('event', 'site_report.updated')->count());
    }

    private function sideEffects(): array
    {
        $tables = ['project_inventories', 'inventory_transactions', 'material_consumptions', 'material_consumption_items', 'material_requests', 'inventory_transfers', 'tasks', 'project_phases', 'projects'];

        return array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->toJson(), $tables);
    }

    private function material(string $name, array $overrides = []): int
    {
        return DB::table('materials')->insertGetId($overrides + [
            'company_id' => $this->company->id, 'name' => $name, 'code' => $name,
            'created_by' => $this->admin->id, 'material_category_id' => $this->category, 'measurement_unit_id' => $this->unit,
        ]);
    }

    private function unit(string $symbol, ?int $companyId, array $overrides = []): int
    {
        return DB::table('measurement_units')->insertGetId($overrides + [
            'company_id' => $companyId, 'symbol' => $symbol, 'name' => $symbol, 'unit_type' => 'count', 'is_system' => $companyId === null,
        ]);
    }

    private function row(mixed $id, mixed $quantity = 1, ?string $notes = null): array
    {
        return ['material_id' => $id, 'quantity' => $quantity, 'notes' => $notes];
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'report_date' => '2026-12-10', 'title' => 'Daily work', 'work_completed' => 'Work completed.',
            'workers' => [['worker_type' => 'mason', 'workers_present' => 2]], 'activities' => [['description' => 'Work activity']],
        ];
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

    private function authenticate(User $actor): void
    {
        $this->app['auth']->forgetGuards();
        $this->withToken($actor->createToken('material-test')->plainTextToken);
    }
}
