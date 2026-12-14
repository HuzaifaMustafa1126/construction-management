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
function preserved($company = null)
{
    $out = [];
    foreach (['daily_site_reports', 'daily_site_report_workers', 'site_photos', 'daily_site_report_activities', 'daily_site_report_materials', 'projects', 'project_phases', 'tasks', 'inventory_transactions', 'project_inventories', 'material_consumptions', 'activity_log'] as $table) {
        $query = DB::table($table)->orderBy('id');
        if ($company !== null) {
            if ($table === 'activity_log') {
                $query->whereRaw("COALESCE(JSON_UNQUOTE(JSON_EXTRACT(properties, '$.company_id')), '') <> ?", [(string) $company])
                    ->whereNotIn('causer_id', DB::table('users')->where('company_id', $company)->select('id'));
            } else {
                $query->where('company_id', '<>', $company);
            }
        }
        $out[$table] = hash('sha256', $query->get()->toJson());
    }

    return $out;
}
$baseline = preserved();
$company = Company::factory()->create(['name' => $run]);
setPermissionsTeamId($company->id);
$role = Role::create(['company_id' => $company->id, 'name' => 'company_admin', 'guard_name' => 'web']);
$role->syncPermissions(PermissionCatalog::forRole('company_admin'));
$admin = User::factory()->for($company)->create(['status' => 'Active']);
$admin->assignRole($role);
setPermissionsTeamId(null);
$token = $admin->createToken($run)->plainTextToken;
$project = $tenant->run($company, fn () => Project::factory()->for($company)->create(['created_by' => $admin->id, 'code' => $run]));
$root = '/api/v1/projects/'.$project->id;
function seedReport()
{
    global $tenant,$company,$project,$admin;
    static $day = 0;
    $date = (new DateTimeImmutable('2026-12-01'))->modify('+'.(++$day).' days')->format('Y-m-d');

    return $tenant->run($company, fn () => DailySiteReport::factory()->for($company)->for($project)->create(['created_by' => $admin->id, 'report_date' => $date, 'status' => 'draft', 'title' => 'Initial report', 'work_completed' => 'Initial work']));
}
function seedPhase($name)
{
    global $tenant,$company,$project;

    return $tenant->run($company, function () use ($project, $name) {
        $phase = $project->phases()->make(['name' => $name]);
        $phase->sequence = $project->phases()->count() + 1;
        $phase->save();

        return $phase;
    });
}
function seedTask($phase)
{
    global $tenant,$company,$project,$admin;

    return $tenant->run($company, fn () => $project->tasks()->forceCreate(['phase_id' => $phase->id, 'title' => 'Reference task', 'created_by' => $admin->id, 'position' => $project->tasks()->count() + 1]));
}
function job($method, $url, $payload = [], $needle = 'daily_site_reports')
{
    global $token;

    return ['token' => $token, 'method' => $method, 'url' => $url, 'payload' => $payload, 'needle' => $needle, 'verb' => 'for update'];
}
function describe($id, $url, $bindings = [], $description = 'Activity after edit', $needle = 'daily_site_reports')
{
    return job('PATCH', $url, ['activities' => [['description' => $description, 'quantity' => '1.250', 'unit' => 'kg', 'progress_percentage' => '37.50'] + $bindings]], $needle);
}
function finishCase($name, $id, $result, $states, $events, $assert, $error = null)
{
    expect($result, $states, $error);
    $report = (array) DB::table('daily_site_reports')->where('id', $id)->first();
    $activities = DB::table('daily_site_report_activities')->where('daily_site_report_id', $id)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    $audit = DB::table('activity_log')->where('subject_type', DailySiteReport::class)->where('subject_id', $id)->orderBy('id')->pluck('event')->all();
    check($audit === $events, $name.' audit mismatch');
    $assert($report, $activities, $result);
    emit($name, $result, $audit);
}
$jsonCheck = runPair('create-decimal-activities', job('POST', $root.'/daily-reports', [
    'report_date' => '2026-11-30', 'title' => 'Activity setup', 'work_completed' => 'Completed work', 'workers' => [],
    'activities' => [['description' => 'Accepted decimals', 'quantity' => 1.125, 'unit' => 'kg', 'progress_percentage' => 75.25]],
]));
expect($jsonCheck, [201]);
check($jsonCheck[0]['body']['data']['activities'][0]['quantity'] === '1.125', 'Create lost valid fixed-scale quantity');
$invalidCheck = runPair('reject-excess-json-precision', job('POST', $root.'/daily-reports', [
    'report_date' => '2026-11-29', 'title' => 'Invalid activity', 'work_completed' => 'Completed work', 'workers' => [],
    'activities' => [['description' => 'Over-precise', 'quantity' => 999999999.9990001, 'unit' => 'kg']],
]));
expect($invalidCheck, [422], 'activities.0.quantity');
echo "PASS structured create and decoded-number precision\n";
foreach ([true, false] as $editFirst) {
    $r = seedReport();
    $url = $root.'/daily-reports/'.$r->id;
    $edit = describe($r->id, $url);
    $submit = job('POST', $url.'/submit');
    $name = $editFirst ? 'activity-edit-before-submit' : 'submit-before-activity-edit';
    $res = runPair($name, ...($editFirst ? [$edit, $submit] : [$submit, $edit]));
    finishCase($name, $r->id, $res, $editFirst ? [200, 200] : [200, 403], $editFirst ? ['site_report.updated', 'site_report.submitted'] : ['site_report.submitted'], function ($report, $rows, $r) use ($editFirst) {
        check($report['status'] === 'submitted', 'Report not submitted');
        check(count($rows) === ($editFirst ? 1 : 0), 'Unexpected row count after submit');
        if ($editFirst) {
            check($r[1]['body']['data']['activities'][0]['id'] === $rows[0]['id'] && $r[1]['body']['data']['activities'][0]['quantity'] === '1.250', 'Submit stale response');
        }
    });
}
$r = seedReport();
$url = $root.'/daily-reports/'.$r->id;
$name = 'serialized-activity-replacements';
$res = runPair($name, describe($r->id, $url, [], 'First replacement'), describe($r->id, $url, [], 'Second replacement'));
finishCase($name, $r->id, $res, [200, 200], ['site_report.updated', 'site_report.updated'], function ($report, $rows, $r) {
    check(count($rows) === 1 && $rows[0]['description'] === 'Second replacement', 'Replacement results mixed');
    check($r[0]['body']['data']['activities'][0]['description'] === 'First replacement' && $r[1]['body']['data']['activities'][0]['id'] === $rows[0]['id'], 'Mutation response is stale');
});
foreach (['phase-delete', 'task-delete', 'task-reassign'] as $kind) {
    foreach ([true, false] as $activityFirst) {
        $r = seedReport();
        $url = $root.'/daily-reports/'.$r->id;
        $phase = seedPhase('Original phase');
        $task = null;
        $replacement = null;
        if ($kind === 'phase-delete') {
            $external = job('DELETE', $root.'/phases/'.$phase->id, [], 'projects');
            $bindings = ['phase_id' => $phase->id];
            $status = 204;
            $error = 'phase_id';
        } else {
            $task = seedTask($phase);
            $bindings = ['phase_id' => $phase->id, 'task_id' => $task->id];
            if ($kind === 'task-delete') {
                $external = job('DELETE', '/api/v1/tasks/'.$task->id, [], 'projects');
                $status = 204;
                $error = 'task_id';
            } else {
                $replacement = seedPhase('New task phase');
                $external = job('PATCH', '/api/v1/tasks/'.$task->id, ['phase_id' => $replacement->id], 'projects');
                $status = 200;
                $error = 'phase_id';
            }
        }
        $edit = describe($r->id, $url, $bindings, 'Historical binding', 'projects');
        $name = $activityFirst ? 'activity-before-'.$kind : $kind.'-before-activity';
        $res = runPair($name, ...($activityFirst ? [$edit, $external] : [$external, $edit]));
        finishCase($name, $r->id, $res, $activityFirst ? [200, $status] : [$status, 422], $activityFirst ? ['site_report.updated'] : [], function ($report, $rows, $result) use ($activityFirst, $kind, $phase, $task) {
            check(count($rows) === ($activityFirst ? 1 : 0), 'Unexpected historical row count');
            if ($activityFirst) {
                check($result[0]['body']['data']['activities'][0]['phase_id'] === $phase->id, 'Edit response lost committed phase');
                check($rows[0]['phase_id'] === ($kind === 'phase-delete' ? null : $phase->id), 'Unexpected final phase reference');
                check($rows[0]['phase_name_snapshot'] === 'Original phase', 'Historical snapshot was changed');
                if ($task) {
                    check($rows[0]['task_id'] === $task->id, 'Historical task reference was changed');
                }
            }
        }, $activityFirst ? null : 'activities.0.'.$error);
    }
}
check(preserved($company->id) === $baseline, 'Retained fixture hashes changed');
$admin->tokens()->delete();
echo 'PASS all nine real lock-wait pairs; retained fixture hashes unchanged; disposable tenant '.$run.PHP_EOL;
