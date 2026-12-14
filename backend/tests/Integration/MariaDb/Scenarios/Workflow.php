<?php

use App\Models\Company;
use App\Models\DailySiteReport;
use App\Models\Project;
use App\Models\SitePhoto;
use App\Models\User;
use App\Support\Authorization\PermissionCatalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Arr;
use Spatie\Permission\Models\Role;

$retainedTables = ['daily_site_reports', 'daily_site_report_workers', 'daily_site_report_activities', 'daily_site_report_materials', 'site_photos', 'projects', 'project_phases', 'tasks', 'activity_log'];
$stockTables = ['project_inventories', 'inventory_transactions', 'material_consumptions', 'material_consumption_items', 'material_requests', 'inventory_transfers'];
$retained = hashes($retainedTables);
$stock = hashes($stockTables);
$run = 'S546-'.bin2hex(random_bytes(5));
$company = Company::factory()->create(['name' => $run]);
$foreign = Company::factory()->create(['name' => $run.'-foreign']);
$tenant = $app->make(TenantContext::class);
function actor($company, $role, $extra = [])
{
    setPermissionsTeamId($company->id);
    $u = User::factory()->for($company)->create(['status' => 'Active']);
    $r = Role::firstOrCreate(['company_id' => $company->id, 'name' => $role, 'guard_name' => 'web']);
    $r->syncPermissions(array_merge(array_key_exists($role, PermissionCatalog::ROLE_PERMISSIONS) ? PermissionCatalog::forRole($role) : [], $extra));
    $u->assignRole($r);

    return $u;
}
$admin = actor($company, 'company_admin');
$reviewer = actor($company, 'company_admin');
$owner = actor($company, 'site_supervisor');
$custom = actor($company, 's531_reviewer', ['daily_reports.approve', 'daily_reports.view']);
$client = actor($company, 'client');
$outsider = actor($foreign, 'company_admin');
setPermissionsTeamId(null);
function project($company, $creator, $code)
{
    global $tenant;

    return $tenant->run($company, fn () => Project::factory()->for($company)->create(['created_by' => $creator->id, 'currency' => $company->currency, 'code' => $code]));
}
$project = project($company, $admin, 'S531-A');
$other = project($company, $admin, 'S531-B');
foreach ([[$owner, 'supervisor'], [$custom, 'supervisor'], [$client, 'client']] as [$u,$type]) {
    $project->members()->attach($u->id, ['company_id' => $company->id, 'assignment_type' => $type, 'assigned_by' => $admin->id, 'assigned_at' => now()]);
}
$tokens = [];
foreach ([$admin, $reviewer, $owner, $custom, $client, $outsider] as $u) {
    $tokens[$u->id] = $u->createToken('s531-disposable')->plainTextToken;
}
$root = '/api/v1/projects/'.$project->id;
function job($actor, $method, $url, $payload = [], $table = 'daily_site_reports', $verb = 'for update')
{
    global $tokens;

    return ['token' => $tokens[$actor->id], 'method' => $method, 'url' => $url, 'payload' => $payload, 'needle' => $table, 'verb' => $verb];
}
function fixtureReport($status = 'draft', $creator = null)
{
    global $tenant,$company,$project,$owner;
    static $day = 0;
    $date = (new DateTimeImmutable('2026-01-01'))->modify('+'.(++$day).' days')->format('Y-m-d');
    $r = $tenant->run($company, fn () => DailySiteReport::factory()->for($company)->create(['project_id' => $project->id, 'created_by' => ($creator ?? $owner)->id, 'report_date' => $date, 'status' => $status, 'title' => 'Initial', 'work_completed' => 'Initial work', 'total_workers_present' => 2]));
    DB::table('daily_site_report_workers')->insert(['company_id' => $company->id, 'daily_site_report_id' => $r->id, 'worker_type' => 'mason', 'workers_present' => 2]);

    return $r->id;
}
function photo()
{
    global $tenant,$company,$project,$owner;
    $name = bin2hex(random_bytes(8)).'.png';
    $path = "companies/{$company->id}/projects/{$project->id}/site-photos/$name";
    Storage::disk('local')->put($path, 'disposable original');
    $p = $tenant->run($company, fn () => SitePhoto::forceCreate(['company_id' => $company->id, 'project_id' => $project->id, 'uploaded_by' => $owner->id, 'photo_date' => '2026-01-01', 'time_category' => 'morning', 'original_filename' => $name, 'stored_filename' => $name, 'storage_disk' => 'local', 'storage_path' => $path, 'mime_type' => 'image/png', 'file_size' => 19, 'caption' => 'Initial', 'approval_status' => 'pending', 'is_client_visible' => false]));

    return $p->id;
}
function row($table, $id)
{
    return (array) DB::table($table)->where('id', $id)->first();
}
function reportEvents($type, $id)
{
    return DB::table('activity_log')->where('subject_type', $type)->where('subject_id', $id)->orderBy('id')->pluck('event')->all();
}
function work($id)
{
    return DB::table('daily_site_report_workers')->where('daily_site_report_id', $id)->orderBy('id')->get(['worker_type', 'workers_present'])->all();
}
$reportBase = $root.'/daily-reports';
$photoBase = $root.'/photos';
$data = ['report_date' => '2026-06-23', 'title' => 'Created', 'work_completed' => 'Complete', 'workers' => [['worker_type' => 'mason', 'workers_present' => 4]]];
$a = job($owner, 'POST', $reportBase, $data, 'daily_site_reports', 'insert into');
$b = $a;
$res = runPair('same-date-create', $a, $b);
expect($res, [201, 422], 'report_date');
$id = $res[0]['body']['data']['id'];
check(DB::table('daily_site_reports')->where('project_id', $project->id)->whereDate('report_date', $data['report_date'])->whereNull('deleted_at')->count() === 1, 'one active report');
check(DB::table('daily_site_report_workers')->where('company_id', $company->id)->count() === 1 && count(work($id)) === 1, 'no extra workers');
check(reportEvents(DailySiteReport::class, $id) === ['site_report.created'], 'one creation event');
emit('same-date-create', $res, reportEvents(DailySiteReport::class, $id));
expect(runPair('delete-create-winner', job($admin, 'DELETE', "$reportBase/$id")), [200]);
expect(runPair('reuse-date', $a), [201]);
$fault = job($owner, 'POST', $reportBase, [...$data, 'report_date' => '2026-06-24']);
$fault['fault'] = true;
expect(runPair('unrelated-fk', $fault), [500]);
echo "PASS date reuse and unrelated foreign key\n";
$x = fixtureReport();
$y = fixtureReport();
$initial = [row('daily_site_reports', $x), row('daily_site_reports', $y)];
$upd = ['report_date' => '2026-06-25', 'title' => 'Moved', 'workers' => [['worker_type' => 'helper', 'workers_present' => 5]]];
$res = runPair('same-date-updates', job($owner, 'PATCH', "$reportBase/$x", $upd, 'daily_site_reports', 'update'), job($owner, 'PATCH', "$reportBase/$y", $upd, 'daily_site_reports', 'update'));
expect($res, [200, 422], 'report_date');
check(DB::table('daily_site_reports')->where('project_id', $project->id)->whereDate('report_date', $upd['report_date'])->whereNull('deleted_at')->count() === 1, 'one active updated date');
check(row('daily_site_reports', $y) === $initial[1] && count(work($y)) === 1 && (int) work($y)[0]->workers_present === 2 && reportEvents(DailySiteReport::class, $y) === [], 'loser unchanged');
check(reportEvents(DailySiteReport::class, $x) === ['site_report.updated'] && (int) work($x)[0]->workers_present === 5, 'winner updated once');
emit('same-date-updates', $res, [reportEvents(DailySiteReport::class, $x), reportEvents(DailySiteReport::class, $y)]);

$approve = ['action' => 'approve', 'review_notes' => 'Approved A'];
$rejectR = ['action' => 'request_changes', 'review_notes' => 'Revise B'];
$rejectP = ['action' => 'reject', 'review_notes' => 'Reject B'];
$editR = ['title' => 'Edited', 'workers' => [['worker_type' => 'helper', 'workers_present' => 7]]];
$editP = ['caption' => 'Edited photo'];
$pub = ['is_client_visible' => true];
$reportCases = [
    ['duplicate-submit', 'draft', [$owner, 'POST', '/submit', []], [$owner, 'POST', '/submit', []], [200, 422], 'status', 'submitted', false, ['submitted']],
    ['approve-approve', 'submitted', [$admin, 'POST', '/review', $approve], [$reviewer, 'POST', '/review', $approve], [200, 422], 'status', 'approved', false, ['approved'], [$admin, 'Approved A']],
    ['approve-change', 'submitted', [$admin, 'POST', '/review', $approve], [$reviewer, 'POST', '/review', $rejectR], [200, 422], 'status', 'approved', false, ['approved'], [$admin, 'Approved A']],
    ['change-approve', 'submitted', [$reviewer, 'POST', '/review', $rejectR], [$admin, 'POST', '/review', $approve], [200, 422], 'status', 'changes_required', false, ['changes_requested'], [$reviewer, 'Revise B']],
    ['edit-submit', 'draft', [$owner, 'PATCH', '', $editR], [$owner, 'POST', '/submit', []], [200, 200], null, 'submitted', false, ['updated', 'submitted'], null, true],
    ['submit-edit', 'draft', [$owner, 'POST', '/submit', []], [$owner, 'PATCH', '', $editR], [200, 403], null, 'submitted', false, ['submitted']],
    ['review-publish', 'submitted', [$admin, 'POST', '/review', $approve], [$reviewer, 'PATCH', '/visibility', $pub], [200, 200], null, 'approved', true, ['approved', 'visibility_changed'], [$admin, 'Approved A']],
    ['publish-review', 'submitted', [$reviewer, 'PATCH', '/visibility', $pub], [$admin, 'POST', '/review', $approve], [422, 200], null, 'approved', false, ['approved'], [$admin, 'Approved A']],
    ['changes-publish', 'submitted', [$admin, 'POST', '/review', $rejectR], [$reviewer, 'PATCH', '/visibility', $pub], [200, 422], 'is_client_visible', 'changes_required', false, ['changes_requested'], [$admin, 'Revise B']],
    ['review-unauthorized-publish', 'submitted', [$admin, 'POST', '/review', $approve], [$custom, 'PATCH', '/visibility', $pub], [200, 403], null, 'approved', false, ['approved'], [$admin, 'Approved A']],
    ['delete-edit', 'draft', [$admin, 'DELETE', '', []], [$owner, 'PATCH', '', $editR], [200, 404], null, 'draft', false, ['deleted']],
    ['edit-delete', 'draft', [$owner, 'PATCH', '', $editR], [$admin, 'DELETE', '', []], [200, 200], null, 'draft', false, ['updated', 'deleted'], null, true],
    ['delete-submit', 'draft', [$admin, 'DELETE', '', []], [$owner, 'POST', '/submit', []], [200, 404], null, 'draft', false, ['deleted']],
    ['delete-review', 'submitted', [$admin, 'DELETE', '', []], [$reviewer, 'POST', '/review', $approve], [200, 404], null, 'submitted', false, ['deleted']],
];
foreach ($reportCases as $case) {
    [$name,$state,$a,$b,$status,$error,$finalState,$visible,$events] = $case;
    $id = fixtureReport();
    if ($state !== 'draft') {
        DB::table('daily_site_reports')->where('id', $id)->update(['status' => $state]);
    }
    $url = "$reportBase/$id";
    $initial = row('daily_site_reports', $id);
    $req = fn ($args) => job($args[0], $args[1], $url.$args[2], $args[3]);
    $res = runPair($name, $req($a), $req($b));
    expect($res, $status, $error);
    $final = row('daily_site_reports', $id);
    $actual = reportEvents(DailySiteReport::class, $id);
    $workers = work($id);
    $edited = $case[10] ?? false;
    check($final['status'] === $finalState && (bool) $final['is_client_visible'] === $visible, "$name final state");
    check($actual === array_map(fn ($e) => "site_report.$e", $events), "$name events");
    check(($final['deleted_at'] !== null) === in_array('deleted', $events, true), "$name deletion");
    check(count($workers) === 1 && (int) $workers[0]->workers_present === ($edited ? 7 : 2) && (int) $final['total_workers_present'] === ($edited ? 7 : 2) && $final['title'] === ($edited ? 'Edited' : 'Initial'), "$name workforce/content");
    if ($case[9] ?? null) {
        check((int) $final['reviewed_by'] === $case[9][0]->id && $final['review_notes'] === $case[9][1] && $final['reviewed_at'] !== null, "$name review metadata");
    }
    foreach ($res as $response) {
        if (! isset($response['body']['data']['workers'])) {
            continue;
        }
        $returned = $response['body']['data'];
        check(array_sum(array_column($returned['workers'], 'workers_present')) === $returned['total_workers_present'], "$name inconsistent response workforce");
        if ($name === 'edit-submit' && $returned['status'] === 'submitted') {
            check(array_map(fn ($row) => Arr::only($row, ['worker_type', 'workers_present']), $returned['workers']) === [['worker_type' => 'helper', 'workers_present' => 7]], "$name stale worker rows in response");
        }
    }
    emit($name, $res, $actual);
    if ($name === 'delete-edit') {
        expect(runPair('reuse-deleted-race-date', job($owner, 'POST', $reportBase, [...$data, 'report_date' => $initial['report_date']])), [201]);
    }
}
$photoCases = [
    ['photo-approve-approve', [$admin, 'POST', '/review', $approve], [$reviewer, 'POST', '/review', $approve], [200, 422], 'approval_status', 'approved', false, ['approved']],
    ['photo-approve-reject', [$admin, 'POST', '/review', $approve], [$reviewer, 'POST', '/review', $rejectP], [200, 422], 'approval_status', 'approved', false, ['approved']],
    ['photo-reject-approve', [$reviewer, 'POST', '/review', $rejectP], [$admin, 'POST', '/review', $approve], [200, 422], 'approval_status', 'rejected', false, ['rejected']],
    ['photo-edit-approve', [$owner, 'PATCH', '', $editP], [$admin, 'POST', '/review', $approve], [200, 200], null, 'approved', false, ['updated', 'approved']],
    ['photo-approve-edit', [$admin, 'POST', '/review', $approve], [$owner, 'PATCH', '', $editP], [200, 403], null, 'approved', false, ['approved']],
    ['photo-approve-admin-edit', [$admin, 'POST', '/review', $approve], [$reviewer, 'PATCH', '', $editP], [200, 200], null, 'approved', false, ['approved', 'updated']],
    ['photo-approve-publish', [$admin, 'POST', '/review', $approve], [$reviewer, 'PATCH', '/visibility', $pub], [200, 200], null, 'approved', true, ['approved', 'visibility_changed']],
    ['photo-reject-publish', [$admin, 'POST', '/review', $rejectP], [$reviewer, 'PATCH', '/visibility', $pub], [200, 422], 'is_client_visible', 'rejected', false, ['rejected']],
    ['photo-publish-approve', [$reviewer, 'PATCH', '/visibility', $pub], [$admin, 'POST', '/review', $approve], [422, 200], null, 'approved', false, ['approved']],
    ['photo-delete-edit', [$admin, 'DELETE', '', []], [$owner, 'PATCH', '', $editP], [200, 404], null, 'pending', false, ['deleted']],
    ['photo-edit-delete', [$owner, 'PATCH', '', $editP], [$admin, 'DELETE', '', []], [200, 200], null, 'pending', false, ['updated', 'deleted']],
];
foreach ($photoCases as [$name,$a,$b,$status,$error,$state,$visible,$events]) {
    $id = photo();
    $url = "$photoBase/$id";
    $initial = row('site_photos', $id);
    $req = fn ($args) => job($args[0], $args[1], $url.$args[2], $args[3], 'site_photos');
    $res = runPair($name, $req($a), $req($b));
    expect($res, $status, $error);
    $final = row('site_photos', $id);
    $actual = reportEvents(SitePhoto::class, $id);
    check($final['approval_status'] === $state && (bool) $final['is_client_visible'] === $visible, "$name final state");
    check($actual === array_map(fn ($e) => "site_photo.$e", $events), "$name events");
    check(($final['deleted_at'] !== null) === in_array('deleted', $events, true), "$name deletion");
    check($final['caption'] === (in_array('updated', $events, true) ? 'Edited photo' : 'Initial'), "$name caption");
    $file = Storage::disk('local')->get($initial['storage_path']);
    check($file === 'disposable original', "$name original retained");
    if ($state !== 'pending') {
        $winner = ($a[2] === '/review' && $status[0] === 200) ? $a : $b;
        check((int) $final['reviewed_by'] === $winner[0]->id && $final['review_notes'] === $winner[3]['review_notes'] && $final['reviewed_at'] !== null, "$name review metadata");
    }
    emit($name, $res, $actual);
}
$id = fixtureReport('submitted');
$url = "$reportBase/$id";
$initial = row('daily_site_reports', $id);
$res = runPair('publication-denied', job($custom, 'POST', "$url/review", [...$approve, 'publish_to_clients' => true]));
expect($res, [403]);
check(row('daily_site_reports', $id) === $initial && reportEvents(DailySiteReport::class, $id) === [], 'publication no partial effects');
$res = runPair('custom-approve', job($custom, 'POST', "$url/review", $approve));
expect($res, [200]);
check(! (bool) row('daily_site_reports', $id)['is_client_visible'] && reportEvents(DailySiteReport::class, $id) === ['site_report.approved'], 'custom approved only');
expect(runPair('hidden-client', job($client, 'GET', $url)), [404]);
$id = fixtureReport('submitted', $admin);
$url = "$reportBase/$id";
expect(runPair('creator-review', job($admin, 'POST', "$url/review", $approve)), [403]);
check(reportEvents(DailySiteReport::class, $id) === [], 'creator no event');
$res = runPair('admin-combined', job($reviewer, 'POST', "$url/review", [...$approve, 'publish_to_clients' => true]));
expect($res, [200]);
check((bool) row('daily_site_reports', $id)['is_client_visible'] && reportEvents(DailySiteReport::class, $id) === ['site_report.approved'], 'admin combined event');
expect(runPair('visible-client', job($client, 'GET', $url)), [200]);
$id = photo();
expect(runPair('wrong-project-photo', job($admin, 'POST', "/api/v1/projects/$other->id/photos/$id/review", $approve)), [404]);
expect(runPair('wrong-tenant-photo', job($outsider, 'POST', "$photoBase/$id/review", $approve)), [404]);
check(reportEvents(SitePhoto::class, $id) === [] && row('site_photos', $id)['approval_status'] === 'pending', 'scope no effects');
echo "PASS publication and scope controls\n";

DB::table('personal_access_tokens')->where('name', 's531-disposable')->whereIn('tokenable_id', array_keys($tokens))->delete();
check(hashes($retainedTables, [$company->id, $foreign->id]) === $retained, 'Retained workflow fixtures changed.');
check(hashes($stockTables) === $stock, 'Workflow modified inventory.');
