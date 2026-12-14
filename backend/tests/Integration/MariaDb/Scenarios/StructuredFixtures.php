<?php

use App\Models\Company;
use App\Models\DailySiteReport;
use App\Models\Project;
use App\Models\User;
use App\Support\Authorization\PermissionCatalog;
use App\Support\Tenancy\TenantContext;
use Spatie\Permission\Models\Role;

$run = 'S546-'.bin2hex(random_bytes(4));
$tenant = $app->make(TenantContext::class);
$inventoryTables = ['project_inventories', 'inventory_transactions', 'material_consumptions', 'material_consumption_items', 'material_requests', 'inventory_transfers', 'projects', 'project_phases', 'tasks'];
$preservedTables = array_values(array_diff(array_merge($inventoryTables, ['daily_site_reports', 'daily_site_report_workers', 'site_photos', 'daily_site_report_activities', 'daily_site_report_materials', 'materials', 'material_categories', 'measurement_units', 'activity_log']), ['material_consumption_items']));
$before = hashes($preservedTables);
$company = Company::factory()->create(['name' => $run]);
setPermissionsTeamId($company->id);
$role = Role::create(['company_id' => $company->id, 'name' => 'company_admin', 'guard_name' => 'web']);
$role->syncPermissions(PermissionCatalog::forRole('company_admin'));
$admin = User::factory()->for($company)->create(['status' => 'Active']);
$admin->assignRole($role);
setPermissionsTeamId(null);
$token = $admin->createToken($run);
$workerToken = $admin->createToken($run.'-B');
$project = $tenant->run($company, fn () => Project::factory()->for($company)->create(['created_by' => $admin->id, 'code' => $run]));
$root = '/api/v1/projects/'.$project->id.'/daily-reports';
$category = DB::table('material_categories')->insertGetId(['name' => 'Catalog', 'company_id' => $company->id, 'created_by' => $admin->id]);
function seedUnit($symbol)
{
    global $company;

    return DB::table('measurement_units')->insertGetId(['company_id' => $company->id, 'name' => $symbol, 'symbol' => $symbol, 'unit_type' => 'count']);
}
$bag = seedUnit('bag');
$ton = seedUnit('ton');
function seedMaterial($code, $unit = null)
{
    global $category,$bag,$company,$admin;

    return DB::table('materials')->insertGetId(['company_id' => $company->id, 'name' => $code, 'code' => $code, 'material_category_id' => $category, 'measurement_unit_id' => $unit ?? $bag, 'created_by' => $admin->id]);
}
function seedReport()
{
    global $tenant,$company,$project,$admin,$root;
    static $offset = 0;
    $date = (new DateTimeImmutable('2026-12-01'))->modify('+'.(++$offset).' days')->format('Y-m-d');
    $report = $tenant->run($company, fn () => DailySiteReport::factory()->for($company)->for($project)->create(['created_by' => $admin->id, 'report_date' => $date, 'status' => 'draft', 'title' => 'Original', 'work_completed' => 'Work done']));

    return [$report->id, $root.'/'.$report->id];
}
function job($method, $url, $payload = [], $needle = 'daily_site_reports', $verb = 'for update')
{
    global $token,$workerToken;

    return ['token' => $token->plainTextToken, 'alternate_token' => $workerToken->plainTextToken, 'method' => $method, 'url' => $url, 'payload' => $payload, 'needle' => $needle, 'verb' => $verb];
}
