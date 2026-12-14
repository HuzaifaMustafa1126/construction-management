<?php

use App\Models\DailySiteReport;
use App\Models\SitePhoto;
use App\Models\User;
use App\Support\Authorization\PermissionCatalog;
use Spatie\Permission\Models\Role;

require __DIR__.'/StructuredFixtures.php';

function aggregatePayload(string $label, int $material, int $headcount = 2): array
{
    return [
        'title' => $label, 'temperature' => '31.5', 'safety_notes' => 'Internal safety', 'visitor_notes' => 'Internal visitors',
        'workers' => [['worker_type' => 'mason', 'workers_present' => $headcount, 'hours' => '7.25']],
        'activities' => [['description' => $label]],
        'materials' => [['material_id' => $material, 'quantity' => '3.125']],
    ];
}

function aggregateState(int $id): array
{
    $report = (array) DB::table('daily_site_reports')->where('id', $id)->sole();
    foreach (['workers', 'activities', 'materials'] as $section) {
        $report[$section] = DB::table('daily_site_report_'.$section)->where('daily_site_report_id', $id)->orderBy('id')->get()->toArray();
    }

    return $report;
}

function assertAggregate(array $data, string $title, string $description, int $material, string $total): void
{
    check($data['title'] === $title && $data['activities'][0]['description'] === $description, 'Aggregate title or activities differ.');
    check($data['temperature'] === '31.5' && $data['safety_notes'] === 'Internal safety' && $data['visitor_notes'] === 'Internal visitors', 'Aggregate scalar fields differ.');
    check($data['total_man_hours'] === $total && $data['workers'][0]['hours'] === '7.25', 'Aggregate workforce totals differ.');
    check($data['materials'][0]['material_id'] === $material && $data['materials'][0]['quantity'] === '3.125'
        && $data['materials'][0]['unit_snapshot'] === 'bag', 'Aggregate material collection differs.');
}

function finishAggregate(string $name, int $id, array $result, array $statuses, array $events, ?string $error = null): void
{
    expect($result, $statuses, $error);
    $actual = DB::table('activity_log')->where('subject_type', DailySiteReport::class)->where('subject_id', $id)->orderBy('id')->pluck('event')->all();
    check($actual === array_map(fn ($event) => 'site_report.'.$event, $events), $name.' audit events differ.');
    emit($name, $result, $actual);
}

function seedAggregate(int $material): array
{
    [$id, $url] = seedReport();
    $created = runPair('seed-aggregate', job('PATCH', $url, aggregatePayload('Baseline', $material)));
    expect($created, [200]);

    return [$id, $url, aggregateState($id)];
}

$first = seedMaterial('First material');
$second = seedMaterial('Second material');
$inventoryBefore = hashes($inventoryTables);
$stockTables = array_diff($inventoryTables, ['projects', 'project_phases', 'tasks']);
$stockBefore = hashes($stockTables);
foreach ([true, false] as $updateFirst) {
    [$id, $url, $initial] = seedAggregate($first);
    $submit = job('POST', $url.'/submit');
    $edit = job('PATCH', $url, aggregatePayload('Updated', $second, 4));
    $name = $updateFirst ? 'full-update-before-submit' : 'submit-before-full-update';
    $result = $updateFirst ? runPair($name, $edit, $submit) : runPair($name, $submit, $edit);
    finishAggregate($name, $id, $result, $updateFirst ? [200, 200] : [200, 403],
        $updateFirst ? ['updated', 'updated', 'submitted'] : ['updated', 'submitted']);
    $response = $result[$updateFirst ? 1 : 0]['body']['data'];
    $final = aggregateState($id);
    check($response['status'] === 'submitted' && $final['status'] === 'submitted', 'Submit state differs.');
    assertAggregate($response, $updateFirst ? 'Updated' : 'Baseline', $updateFirst ? 'Updated' : 'Baseline',
        $updateFirst ? $second : $first, $updateFirst ? '29.00' : '14.50');
    check($final['title'] === ($updateFirst ? 'Updated' : 'Baseline') && $final['materials'][0]->material_id === ($updateFirst ? $second : $first), 'Persisted submit aggregate differs.');
    if (! $updateFirst) {
        foreach (['temperature', 'title', 'total_workers_present', 'workers', 'activities', 'materials'] as $section) {
            check($final[$section] == $initial[$section], 'Rejected update changed '.$section);
        }
    }
}

[$id, $url] = seedAggregate($first);
$edit = aggregatePayload('Merged omitted sections', $second, 3);
$name = 'independent-multi-collection-patches';
$result = runPair($name,
    job('PATCH', $url, array_intersect_key($edit, array_flip(['workers', 'activities']))),
    job('PATCH', $url, array_diff_key($edit, array_flip(['workers', 'activities']))),
);
finishAggregate($name, $id, $result, [200, 200], ['updated', 'updated', 'updated']);
assertAggregate($result[1]['body']['data'], $edit['title'], $edit['title'], $second, '21.75');
$final = aggregateState($id);
check($final['activities'][0]->description === $edit['title'] && $final['materials'][0]->material_id === $second
    && $final['workers'][0]->workers_present === 3, 'Independent edits did not persist.');

[$id, $url] = seedAggregate($first);
$name = 'competing-full-replacements';
$result = runPair($name, job('PATCH', $url, aggregatePayload('First', $first, 3)), job('PATCH', $url, aggregatePayload('Last', $second, 4)));
finishAggregate($name, $id, $result, [200, 200], ['updated', 'updated', 'updated']);
assertAggregate($result[1]['body']['data'], 'Last', 'Last', $second, '29.00');
$final = aggregateState($id);
check($final['title'] === 'Last' && $final['activities'][0]->description === 'Last' && $final['materials'][0]->material_id === $second
    && $final['workers'][0]->workers_present === 4, 'Last replacement did not persist.');

foreach ([true, false] as $deleteFirst) {
    [$id, $url, $initial] = seedAggregate($first);
    $photo = $tenant->run($company, fn () => SitePhoto::forceCreate([
        'company_id' => $company->id, 'project_id' => $project->id, 'daily_site_report_id' => $id,
        'uploaded_by' => $admin->id, 'photo_date' => '2026-12-14', 'time_category' => 'morning',
        'original_filename' => 'fixture.png', 'stored_filename' => $id.'-fixture.png', 'storage_disk' => 'local',
        'storage_path' => 'companies/'.$company->id.'/fixtures/'.$id.'.png', 'mime_type' => 'image/png', 'file_size' => 1, 'approval_status' => 'pending',
    ]));
    $delete = job('DELETE', $url);
    $update = job('PATCH', $url, aggregatePayload('Before deletion', $second, 4));
    $name = $deleteFirst ? 'delete-before-full-update' : 'full-update-before-delete';
    $result = $deleteFirst ? runPair($name, $delete, $update) : runPair($name, $update, $delete);
    finishAggregate($name, $id, $result, $deleteFirst ? [200, 404] : [200, 200],
        $deleteFirst ? ['updated', 'deleted'] : ['updated', 'updated', 'deleted']);
    $final = aggregateState($id);
    check($final['deleted_at'] !== null && $final['title'] === ($deleteFirst ? 'Baseline' : 'Before deletion'), 'Deleted report state differs.');
    check($final['materials'][0]->material_id === ($deleteFirst ? $first : $second)
        && $final['workers'][0]->workers_present === ($deleteFirst ? 2 : 4)
        && $final['activities'][0]->description === ($deleteFirst ? 'Baseline' : 'Before deletion'), 'Deleted report children differ.');
    check(DB::table('site_photos')->where('id', $photo->id)->value('daily_site_report_id') === $id, 'Photo association was lost.');
}

check(hashes($inventoryTables) === $inventoryBefore, 'A report-only operation modified inventory or progress.');

foreach (['task', 'material'] as $reference) {
    foreach ([true, false] as $retireFirst) {
        [$id, $url, $initial] = seedAggregate($first);
        [$phase, $task] = $tenant->run($company, function () use ($project, $admin) {
            $phase = $project->phases()->make(['name' => 'Bound phase']);
            $phase->sequence = $project->phases()->count() + 1;
            $phase->save();
            $task = $project->tasks()->forceCreate(['title' => 'Bound task', 'phase_id' => $phase->id, 'created_by' => $admin->id, 'position' => $project->tasks()->count() + 1]);

            return [$phase, $task];
        });
        $target = seedMaterial('Retirement '.$reference.(int) $retireFirst);
        $payload = aggregatePayload('New bindings', $target, 4);
        $payload['activities'][0] += ['task_id' => $task->id, 'phase_id' => $phase->id];
        $referenceJob = $reference === 'task'
            ? job('DELETE', '/api/v1/tasks/'.$task->id, [], 'projects')
            : job('PATCH', '/api/v1/materials/'.$target.'/status', ['is_active' => false], 'materials', 'sql-update');
        $needle = $reference === 'task' ? ($retireFirst ? 'projects' : 'tasks') : chr(96).'materials'.chr(96);
        $update = job('PATCH', $url, $payload, $needle);
        $name = ($retireFirst ? 'retire-first-' : 'update-first-').$reference;
        $result = $retireFirst ? runPair($name, $referenceJob, $update) : runPair($name, $update, $referenceJob);
        $retirementStatus = $reference === 'task' ? 204 : 200;
        finishAggregate($name, $id, $result, $retireFirst ? [$retirementStatus, 422] : [200, $retirementStatus],
            $retireFirst ? ['updated'] : ['updated', 'updated'],
            $retireFirst ? ($reference === 'task' ? 'activities.0.task_id' : 'materials.0.material_id') : null);
        $final = aggregateState($id);
        if ($retireFirst) {
            check($final == $initial, 'Rejected aggregate changed persisted values.');
        } else {
            check($final['materials'][0]->material_id === $target && $final['activities'][0]->task_title_snapshot === 'Bound task'
                && $final['materials'][0]->unit_snapshot === 'bag', 'Winning aggregate did not preserve snapshots.');
        }
    }
}

$inventoryBefore = hashes($inventoryTables);
[$id, $url, $initial] = seedAggregate($first);
$name = 'failed-full-write-before-valid-patch';
$failed = job('PATCH', $url, aggregatePayload('Rolled back', $second, 4)) + ['fault' => 'audit'];
$result = runPair($name, $failed, job('PATCH', $url, ['title' => 'Valid scalar edit']));
finishAggregate($name, $id, $result, [500, 200], ['updated', 'updated']);
assertAggregate($result[1]['body']['data'], 'Valid scalar edit', 'Baseline', $first, '14.50');
$final = aggregateState($id);
foreach (['workers', 'activities', 'materials'] as $section) {
    check($final[$section] == $initial[$section], 'Failed competitor changed '.$section);
}

setPermissionsTeamId($company->id);
$reviewer = User::factory()->for($company)->create(['status' => 'Active']);
$reviewer->assignRole($role);
$client = User::factory()->for($company)->create(['status' => 'Active']);
$clientRole = Role::create(['company_id' => $company->id, 'name' => 'client', 'guard_name' => 'web']);
$clientRole->syncPermissions(PermissionCatalog::forRole('client'));
$client->assignRole($clientRole);
setPermissionsTeamId(null);
$project->members()->attach($client->id, ['company_id' => $company->id, 'assignment_type' => 'client', 'assigned_by' => $admin->id, 'assigned_at' => now()]);
$reviewToken = $reviewer->createToken($run);
$clientToken = $client->createToken($run);
foreach ([true, false] as $approveFirst) {
    [$id, $url] = seedAggregate($first);
    expect(runPair('submit-for-publication', job('POST', $url.'/submit')), [200]);
    $approve = array_replace(job('POST', $url.'/review', ['action' => 'approve']), ['token' => $reviewToken->plainTextToken, 'alternate_token' => $reviewToken->plainTextToken]);
    $publish = job('PATCH', $url.'/visibility', ['is_client_visible' => true]);
    $name = $approveFirst ? 'approve-before-publish' : 'publish-before-approve';
    $result = $approveFirst ? runPair($name, $approve, $publish) : runPair($name, $publish, $approve);
    finishAggregate($name, $id, $result, $approveFirst ? [200, 200] : [422, 200],
        $approveFirst ? ['updated', 'submitted', 'approved', 'visibility_changed'] : ['updated', 'submitted', 'approved']);
    $clientJob = array_replace(job('GET', $url), ['token' => $clientToken->plainTextToken]);
    $clientResult = runPair('client-after-publication', $clientJob);
    expect($clientResult, [$approveFirst ? 200 : 404]);
    if ($approveFirst) {
        $view = $clientResult[0]['body']['data'];
        check($view['temperature'] === '31.5' && $view['workers'][0]['workers_present'] === 2, 'Client fields differ.');
        check(array_intersect(array_keys($view), ['activities', 'materials', 'safety_notes', 'visitor_notes', 'total_man_hours', 'review_notes']) === []
            && array_intersect(array_keys($view['workers'][0]), ['hours', 'man_hours']) === [], 'Client received private fields.');
    }
    $final = aggregateState($id);
    check($final['materials'][0]->unit_snapshot === 'bag' && $final['activities'][0]->description === 'Baseline', 'Review refreshed historical data.');
}

check(hashes($inventoryTables) === $inventoryBefore, 'Inventory or progress changed during aggregate report operations.');
check(hashes($stockTables) === $stockBefore, 'Inventory changed during reference invalidation.');
check(hashes($preservedTables, $company->id) === $before, 'Retained fixtures changed.');
foreach (['workers', 'activities', 'materials'] as $section) {
    $query = DB::table('daily_site_report_'.$section)->where('company_id', $company->id)->where('daily_site_report_id', $id);
    if ($section !== 'workers') {
        $query->orderBy('id');
    }
    $plan = $db->selectOne('EXPLAIN '.$query->toSql(), $query->getBindings());
    echo json_encode(['collection' => $section, 'possible_indexes' => $plan->possible_keys, 'selected_index' => $plan->key], JSON_THROW_ON_ERROR).PHP_EOL;
}
foreach ([$token, $workerToken, $reviewToken, $clientToken] as $access) {
    $access->accessToken->delete();
}
