<?php

use App\Models\DailySiteReport;

require __DIR__.'/StructuredFixtures.php';
function worker($count, $hours = null, $send = true)
{
    $row = ['worker_type' => 'mason', 'workers_present' => $count];

    return $send ? $row + ['hours' => $hours] : $row;
}
function edit($url, $count, $hours = null, $send = true)
{
    return job('PATCH', $url, ['workers' => [worker($count, $hours, $send)]]);
}
function persistedWorker($id)
{
    return (array) DB::table('daily_site_report_workers')->where('daily_site_report_id', $id)->sole(['worker_type', 'workers_present', 'hours']);
}
function responseHours($name, $response, $count, $hours, $total)
{
    $data = $response['body']['data'];
    check($data['total_workers_present'] === $count, $name.' response count');
    check($data['workers'][0]['hours'] === $hours, $name.' response hours');
    check($data['workers'][0]['man_hours'] === $total && $data['total_man_hours'] === $total, $name.' response total');
}
function finish($name, $id, $result, $statuses, $expectedEvents, $expectedCount, $expectedHours, $expectedTotal)
{
    expect($result, $statuses);
    $workers = persistedWorker($id);
    check($workers === worker($expectedCount, $expectedHours), $name.' final workforce differs');
    $report = (array) DB::table('daily_site_reports')->where('id', $id)->sole(['status', 'total_workers_present', 'temperature', 'visitor_notes', 'safety_notes']);
    check($report['total_workers_present'] === $expectedCount, $name.' final headcount');
    $audit = DB::table('activity_log')->where('subject_type', DailySiteReport::class)->where('subject_id', $id)->orderBy('id')->get(['event', 'properties']);
    check($audit->pluck('event')->all() === $expectedEvents, $name.' events');
    $last = end($result);
    if ($last['status'] === 403) {
        $last = $result[0];
    }
    responseHours($name, $last, $expectedCount, $expectedHours, $expectedTotal);
    emit($name, $result, $audit->pluck('event')->all());
}
function setupReport($hours = '5.00', $count = 2)
{
    [$id,$url] = seedReport();
    global $company;
    DB::table('daily_site_report_workers')->insert(['company_id' => $company->id, 'daily_site_report_id' => $id] + worker($count, $hours));
    DB::table('daily_site_reports')->where('id', $id)->update(['total_workers_present' => $count]);

    return [$id, $url];
}
$material = seedMaterial('Cement');
$inventoryBefore = hashes($inventoryTables);
foreach ([true, false] as $hoursFirst) {
    [$id,$url] = setupReport();
    $name = $hoursFirst ? 'hours-before-submit' : 'submit-before-hours';
    $hours = edit($url, 3, '7.25');
    $submit = job('POST', $url.'/submit');
    $result = $hoursFirst ? runPair($name, $hours, $submit) : runPair($name, $submit, $hours);
    finish($name, $id, $result, $hoursFirst ? [200, 200] : [200, 403], $hoursFirst ? ['site_report.updated', 'site_report.submitted'] : ['site_report.submitted'], $hoursFirst ? 3 : 2, $hoursFirst ? '7.25' : '5.00', $hoursFirst ? '21.75' : '10.00');
    check(DB::table('daily_site_reports')->where('id', $id)->value('status') === 'submitted', $name.' submitted');
}
foreach ([true, false] as $hoursFirst) {
    [$id,$url] = setupReport();
    $name = $hoursFirst ? 'hours-before-legacy-count' : 'legacy-count-before-hours';
    $hours = edit($url, 3, '7.25');
    $legacy = edit($url, 4, null, false);
    $result = $hoursFirst ? runPair($name, $hours, $legacy) : runPair($name, $legacy, $hours);
    responseHours($name, $result[0], $hoursFirst ? 3 : 4, $hoursFirst ? '7.25' : '5.00', $hoursFirst ? '21.75' : '20.00');
    finish($name, $id, $result, [200, 200], ['site_report.updated', 'site_report.updated'], $hoursFirst ? 4 : 3, '7.25', $hoursFirst ? '29.00' : '21.75');
    $props = DB::table('activity_log')->where('subject_type', DailySiteReport::class)->where('subject_id', $id)->orderBy('id')->pluck('properties');
    check($props->map(fn ($p) => json_decode($p, true)['changes']['workforce_hours_changed'])->all() === [$hoursFirst, ! $hoursFirst], $name.' audit flags');
}
foreach (['activity', 'material', 'scalar'] as $kind) {
    [$id,$url] = setupReport();
    $name = 'workforce-overlaps-'.$kind;
    $other = match ($kind) {
        'activity' => job('PATCH', $url, ['activities' => [['description' => 'Preserve activity']]]),
        'material' => job('PATCH', $url, ['materials' => [['material_id' => $material, 'quantity' => '3.125']]]),
        'scalar' => job('PATCH', $url, ['temperature' => '-13.5', 'safety_notes' => 'Safety item', 'visitor_notes' => 'Visitor item']),
    };
    $result = runPair($name, $other, edit($url, 3, '7.25'));
    responseHours($name, $result[0], 2, '5.00', '10.00');
    finish($name, $id, $result, [200, 200], ['site_report.updated', 'site_report.updated'], 3, '7.25', '21.75');
    $data = $result[1]['body']['data'];
    if ($kind === 'activity') {
        check($data['activities'][0]['description'] === 'Preserve activity' && DB::table('daily_site_report_activities')->where('daily_site_report_id', $id)->value('description') === 'Preserve activity', $name.' preserved activity');
    }
    if ($kind === 'material') {
        check($data['materials'][0]['quantity'] === '3.125' && DB::table('daily_site_report_materials')->where('daily_site_report_id', $id)->value('quantity') === '3.125', $name.' preserved material');
    }
    if ($kind === 'scalar') {
        check($data['temperature'] === '-13.5' && $data['safety_notes'] === 'Safety item' && $data['visitor_notes'] === 'Visitor item', $name.' preserved scalars');
        $last = DB::table('daily_site_reports')->where('id', $id)->sole(['temperature', 'safety_notes', 'visitor_notes']);
        check($last->temperature === '-13.5' && $last->safety_notes === 'Safety item' && $last->visitor_notes === 'Visitor item', $name.' stored scalars');
        $audit = DB::table('activity_log')->where('subject_type', DailySiteReport::class)->where('subject_id', $id)->orderBy('id')->first();
        check(! str_contains($audit->properties, 'Safety item') && ! str_contains($audit->properties, 'Visitor item'), $name.' safe audit');
    }
}
[$id,$url] = setupReport('0.20', 7);
$name = 'submit-reads-latest-hours';
$result = runPair($name, edit($url, 7, '0.29'), job('POST', $url.'/submit'));
finish($name, $id, $result, [200, 200], ['site_report.updated', 'site_report.submitted'], 7, '0.29', '2.03');
check($result[1]['body']['data']['status'] === 'submitted', $name.' submitted response');
check(hashes($inventoryTables) === $inventoryBefore, 'inventory or progress changed');
check(hashes($preservedTables, $company->id) === $before, 'retained fixture hashes changed');
$token->accessToken->delete();
$workerToken->accessToken->delete();
echo "PASS 8 genuine contention pairs; inventory and progress hashes unchanged; retained fixture hashes unchanged; disposable tenant $run",PHP_EOL;
