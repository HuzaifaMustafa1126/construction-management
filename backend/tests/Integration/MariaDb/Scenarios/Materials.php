<?php

use App\Models\DailySiteReport;

require __DIR__.'/StructuredFixtures.php';
function binding($url, $id, $quantity = '3.125', $lock = 'daily_site_reports')
{
    return job('PATCH', $url, ['materials' => [['material_id' => $id, 'quantity' => $quantity]]], $lock);
}
function finish($name, $id, $result, $status, $audit, $expectedRows, $error = null)
{
    expect($result, $status, $error);
    $actual = DB::table('daily_site_report_materials')->where('daily_site_report_id', $id)->orderBy('id')
        ->get(['material_id', 'quantity', 'unit_snapshot', 'material_name_snapshot'])->map(fn ($row) => (array) $row)->all();
    check($actual === $expectedRows, $name.' final rows differ');
    $events = DB::table('activity_log')->where('subject_type', DailySiteReport::class)->where('subject_id', $id)->orderBy('id')->get(['event', 'properties']);
    check($events->pluck('event')->all() === $audit, $name.' audit');
    foreach ($events as $event) {
        $materialAudit = json_decode($event->properties, true)['changes']['materials'] ?? null;
        if ($materialAudit !== null) {
            check(array_keys($materialAudit) === ['changed', 'previous_count', 'new_count', 'created', 'updated', 'removed'], $name.' safe counts');
            check($materialAudit['new_count'] === $materialAudit['previous_count'] + $materialAudit['created'] - $materialAudit['removed'], $name.' count consistency');
        }
    }
    emit($name, $result, $events->pluck('event')->all());
}
function row($id, $quantity, $symbol = 'bag')
{
    $name = DB::table('materials')->where('id', $id)->value('name');

    return ['material_id' => $id, 'quantity' => $quantity, 'unit_snapshot' => $symbol, 'material_name_snapshot' => $name];
}
$first = seedMaterial('Cement');
$next = seedMaterial('Grout');
$inventory = DB::table('project_inventories')->insertGetId(['company_id' => $company->id, 'project_id' => $project->id, 'material_id' => $first, 'created_by' => $admin->id]);
DB::table('inventory_transactions')->insert(['company_id' => $company->id, 'project_id' => $project->id, 'project_inventory_id' => $inventory, 'material_id' => $first, 'created_by' => $admin->id, 'transaction_type' => 'opening_stock', 'quantity' => '1.0000', 'direction' => 'in', 'transaction_date' => '2026-12-10']);
$inventoryBefore = hashes($inventoryTables);
foreach ([true, false] as $editFirst) {
    [$id,$url] = seedReport();
    $name = $editFirst ? 'edit-before-submit' : 'submit-before-edit';
    $edit = binding($url, $first);
    $submit = job('POST', $url.'/submit');
    $res = $editFirst ? runPair($name, $edit, $submit) : runPair($name, $submit, $edit);
    finish($name, $id, $res, $editFirst ? [200, 200] : [200, 403], $editFirst ? ['site_report.updated', 'site_report.submitted'] : ['site_report.submitted'], $editFirst ? [row($first, '3.125')] : []);
    check(DB::table('daily_site_reports')->where('id', $id)->value('status') === 'submitted', $name.' submitted status');
    check(($res[$editFirst ? 1 : 0]['body']['data']['materials'][0]['quantity'] ?? null) === ($editFirst ? '3.125' : null), $name.' submit response');
}
[$id,$url] = seedReport();
$name = 'two-replacements';
$res = runPair($name, binding($url, $first), binding($url, $next, '6.250'));
finish($name, $id, $res, [200, 200], ['site_report.updated', 'site_report.updated'], [row($next, '6.250')]);
check($res[1]['body']['data']['materials'][0]['material_id'] === $next && count($res[1]['body']['data']['materials']) === 1, 'replacement response');
[$id,$url] = seedReport();
$name = 'activity-and-material-overlap';
$res = runPair($name, job('PATCH', $url, ['activities' => [['description' => 'Independent activity']]]), binding($url, $first));
finish($name, $id, $res, [200, 200], ['site_report.updated', 'site_report.updated'], [row($first, '3.125')]);
check(DB::table('daily_site_report_activities')->where('daily_site_report_id', $id)->value('description') === 'Independent activity', 'activity persisted');
check($res[1]['body']['data']['activities'][0]['description'] === 'Independent activity', 'activity current read');
foreach (['deactivation', 'soft-delete', 'reassignment', 'unit-retirement'] as $kind) {
    foreach ([true, false] as $bindingFirst) {
        [$id,$url] = seedReport();
        $name = ($bindingFirst ? 'binding-before-' : 'before-binding-').$kind;
        $symbol = $kind === 'unit-retirement' ? 'retire-'.(int) $bindingFirst : 'bag';
        $unit = $kind === 'unit-retirement' ? seedUnit($symbol) : $bag;
        $material = seedMaterial($kind.(int) $bindingFirst, $unit);
        $catalog = '/api/v1/materials/'.$material;
        $table = $kind === 'unit-retirement' ? 'measurement_units' : 'materials';
        $edit = match ($kind) {
            'deactivation' => job('PATCH', $catalog.'/status', ['is_active' => false], $table, 'sql-update'),
            'soft-delete' => job('DELETE', $catalog, [], $table, 'sql-update'),
            'reassignment' => job('PATCH', $catalog, ['measurement_unit_id' => $ton], $table, 'sql-update'),
            'unit-retirement' => job('PATCH', '/api/v1/measurement-units/'.$unit, ['is_active' => false], $table, 'sql-update'),
        };
        $bind = binding($url, $material, '3.125', chr(96).$table.chr(96));
        $res = $bindingFirst ? runPair($name, $bind, $edit) : runPair($name, $edit, $bind);
        $success = $bindingFirst || $kind === 'reassignment';
        $expected = $success ? [row($material, '3.125', $bindingFirst ? $symbol : 'ton')] : [];
        finish($name, $id, $res, $bindingFirst ? [200, 200] : [200, $success ? 200 : 422], $success ? ['site_report.updated'] : [], $expected, $success ? null : 'materials.0.material_id');
        if ($success) {
            check($res[$bindingFirst ? 0 : 1]['body']['data']['materials'][0]['unit_snapshot'] === $expected[0]['unit_snapshot'], $name.' response snapshot');
        }
    }
}
[$id,$url] = seedReport();
expect(runPair('seed-current-response', binding($url, $first, '1.000')), [200]);
$name = 'current-material-response-after-competing-edit';
$res = runPair($name, binding($url, $first, '9.875'), job('POST', $url.'/submit'));
finish($name, $id, $res, [200, 200], ['site_report.updated', 'site_report.updated', 'site_report.submitted'], [row($first, '9.875')]);
check($res[1]['body']['data']['materials'][0]['quantity'] === '9.875', $name.' stale value');
check(hashes($inventoryTables) === $inventoryBefore, 'inventory or progress changed');
check(hashes($preservedTables, $company->id) === $before, 'retained fixture hashes changed');
$token->accessToken->delete();
$workerToken->accessToken->delete();
echo "PASS 13 genuine contention pairs; inventory and progress hashes unchanged; retained fixture hashes unchanged; disposable tenant $run",PHP_EOL;
