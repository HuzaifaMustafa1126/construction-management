<?php

use App\Jobs\GenerateSitePhotoDerivatives;
use App\Models\Company;
use App\Models\DailySiteReport;
use App\Models\Project;
use App\Models\SitePhoto;
use App\Models\SitePhotoDerivative;
use App\Models\User;
use App\Services\SitePhotoDerivativeFiles;
use App\Support\Authorization\PermissionCatalog;
use App\Support\Tenancy\TenantContext;
use Spatie\Permission\Models\Role;

check(extension_loaded('gd') && function_exists('imagewebp'), 'Run derivative verification with GD enabled.');
check(DB::table('jobs')->where('queue', GenerateSitePhotoDerivatives::QUEUE)->count() === 0, 'Dedicated queue must be empty before disposable tests.');
$tables = ['site_photos', 'daily_site_reports', 'daily_site_report_workers', 'daily_site_report_activities', 'daily_site_report_materials', 'activity_log', 'projects'];
$before = hashes($tables);
$stockTables = ['project_inventories', 'inventory_transactions', 'material_consumptions', 'material_consumption_items', 'material_requests', 'inventory_transfers'];
$stockBefore = hashes($stockTables);
$derivativesBefore = hashes(['site_photo_derivatives']);
$jobsBefore = hashes(['jobs']);
$tenant = $app->make(TenantContext::class);
$company = Company::factory()->create(['name' => 'S5774-'.bin2hex(random_bytes(5))]);
$foreign = Company::factory()->create();
$admin = User::factory()->for($company)->create(['status' => 'Active']);
$owner = User::factory()->for($company)->create(['status' => 'Active']);
$client = User::factory()->for($company)->create(['status' => 'Active']);
setPermissionsTeamId($company->id);
foreach ([[$admin, 'company_admin'], [$owner, 'site_supervisor'], [$client, 'client']] as [$user, $roleName]) {
    $role = Role::create(['company_id' => $company->id, 'name' => $roleName, 'guard_name' => 'web']);
    $role->syncPermissions(PermissionCatalog::forRole($roleName));
    $user->assignRole($role);
    $tokens[$user->id] = $user->createToken('s5774-disposable')->plainTextToken;
}
setPermissionsTeamId(null);
$project = $tenant->run($company, fn () => Project::factory()->for($company)->create(['created_by' => $admin->id]));
foreach ([[$owner, 'supervisor'], [$client, 'client']] as [$user, $type]) {
    $project->members()->attach($user->id, ['company_id' => $company->id, 'assignment_type' => $type, 'assigned_by' => $admin->id, 'assigned_at' => now()]);
}
$report = $tenant->run($company, fn () => DailySiteReport::factory()->for($company)->for($project)->create(['created_by' => $owner->id]));
$reportBefore = DB::table('daily_site_reports')->find($report->id);
$disk = Storage::disk('local');
$image = imagecreatetruecolor(800, 600);
imagefill($image, 0, 0, imagecolorallocate($image, 40, 110, 190));
ob_start();
imagepng($image);
$bytes = ob_get_clean();
$photos = [];
function derivativePhoto(array $attributes = []): SitePhoto
{
    global $tenant, $company, $project, $owner, $report, $disk, $bytes, $photos;
    $name = bin2hex(random_bytes(8)).'.png';
    $path = "companies/{$company->id}/projects/{$project->id}/site-photos/$name";
    $disk->put($path, $bytes);
    $photo = $tenant->run($company, function () use ($attributes, $name, $path, $bytes, $company, $project, $owner, $report) {
        $photo = SitePhoto::forceCreate(array_replace(['company_id' => $company->id, 'project_id' => $project->id,
            'daily_site_report_id' => $report->id, 'uploaded_by' => $owner->id, 'photo_date' => '2026-01-01',
            'time_category' => 'morning', 'original_filename' => $name, 'stored_filename' => $name,
            'storage_disk' => 'local', 'storage_path' => $path, 'mime_type' => 'image/png', 'file_size' => strlen($bytes),
            'caption' => 'Initial', 'approval_status' => 'pending', 'is_client_visible' => false], $attributes));
        foreach (['thumbnail', 'preview'] as $variant) {
            $photo->derivatives()->save((new SitePhotoDerivative)->forceFill(['variant' => $variant]));
        }

        return $photo;
    });
    $photos[] = $photo->id;

    return $photo;
}
function generation(SitePhoto $photo, array $options = [], ?array $variants = null): array
{
    return array_replace(['derivative_operation' => 'generate', 'needle' => 'site_photos', 'verb' => 'for update',
        'arguments' => [$photo->company_id, $photo->project_id, $photo->id, 1, GenerateSitePhotoDerivatives::identity($photo), $variants]], $options);
}
function backfill(SitePhoto $photo): array
{
    return ['derivative_operation' => 'backfill', 'needle' => 'site_photos', 'verb' => 'for update',
        'options' => ['--company' => $photo->company_id, '--project' => $photo->project_id, '--limit' => 1, '--after-id' => $photo->id - 1]];
}
function photoRequest(SitePhoto $photo, $user, string $method, string $suffix = '', array $payload = []): array
{
    global $tokens;

    return ['token' => $tokens[$user->id], 'method' => $method, 'url' => "/api/v1/projects/{$photo->project_id}/photos/{$photo->id}".$suffix,
        'payload' => $payload, 'needle' => 'site_photos', 'verb' => 'for update'];
}
function derivativeRows(SitePhoto $photo): array
{
    return DB::table('site_photo_derivatives')->where('site_photo_id', $photo->id)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
}
function verifyFiles(SitePhoto $photo, int $ready): array
{
    global $disk, $bytes;
    $rows = derivativeRows($photo);
    check(count($rows) === 2 && count(array_unique(array_column($rows, 'variant'))) === 2, 'Unique metadata per variant.');
    $paths = [];
    foreach ($rows as $row) {
        if ($row['status'] !== 'ready') {
            check($row['path'] === null, 'Non-ready row has no file reference.');

            continue;
        }
        check(SitePhotoDerivativeFiles::ready($photo, (new SitePhotoDerivative)->forceFill($row)), 'Persisted metadata matches file.');
        $paths[realpath($disk->path($row['path']))] = hash('sha256', $disk->get($row['path']));
    }
    check(count($paths) === $ready, 'Expected ready variants.');
    check(hash('sha256', $bytes) === hash('sha256', $disk->get($photo->storage_path)), 'Original hash retained.');
    check(count($disk->allFiles(SitePhotoDerivativeFiles::directory($photo, 1))) === $ready, 'Only referenced attempt output remains.');

    return $paths;
}
function derivativeEvidence(string $name, array $response, SitePhoto $photo, int $ready, bool $contention = true): void
{
    global $verifiedCases;
    $paths = verifyFiles($photo, $ready);
    foreach ($response as $result) {
        if (isset($result['tenant_cleared'])) {
            check($result['tenant_cleared'], 'Tenant context cleared.');
        }
    }
    $verifiedCases[] = $name;
    echo json_encode(['scenario' => $name, 'connection_ids' => array_column($response, 'cid'), 'outcomes' => array_column($response, 'status'),
        'lock_wait_verified' => $contention, 'ready' => $ready, 'hashes' => $paths, 'original_preserved' => true], JSON_THROW_ON_ERROR).PHP_EOL;
}

$photo = derivativePhoto();
$initial = DB::table('site_photos')->find($photo->id);
$res = runPair('derivative-duplicate', generation($photo), generation($photo));
expect($res, [200, 200]);
check(count($res[0]['outputs']) === 2 && count($res[1]['outputs']) === 2 && array_intersect($res[0]['outputs'], $res[1]['outputs']) === [], 'Independent attempt files.');
check(array_keys(verifyFiles($photo, 2)) === $res[0]['outputs'], 'Winner files retained.');
check(DB::table('site_photos')->find($photo->id) == $initial, 'Photo untouched.');
derivativeEvidence('derivative-duplicate', $res, $photo, 2);

foreach ([true, false] as $workerFirst) {
    $photo = derivativePhoto();
    DB::table('site_photo_derivatives')->where('site_photo_id', $photo->id)->update(['updated_at' => now()->subHour()]);
    $name = $workerFirst ? 'worker-before-backfill' : 'backfill-before-worker';
    $res = runPair($name, $workerFirst ? generation($photo) : backfill($photo), $workerFirst ? backfill($photo) : generation($photo));
    expect($res, [200, 200]);
    derivativeEvidence($name, $res, $photo, 2);
    echo $res[$workerFirst ? 1 : 0]['output'];
}
$photo = derivativePhoto();
DB::table('site_photo_derivatives')->where('site_photo_id', $photo->id)->update(['updated_at' => now()->subHour()]);
$res = runPair('overlapping-backfills', backfill($photo), backfill($photo));
expect($res, [200, 200]);
derivativeEvidence('overlapping-backfills', $res, $photo, 0);
echo $res[0]['output'].$res[1]['output'];

foreach ([true, false] as $workerFirst) {
    $photo = derivativePhoto();
    $name = $workerFirst ? 'worker-before-delete' : 'delete-before-worker';
    $delete = photoRequest($photo, $admin, 'DELETE');
    $res = runPair($name, $workerFirst ? generation($photo) : $delete, $workerFirst ? $delete : generation($photo));
    expect($res, [200, 200]);
    check(DB::table('site_photos')->find($photo->id)->deleted_at !== null, 'Photo deleted.');
    foreach (['/file', '/file/thumbnail'] as $suffix) {
        expect(runPair($name.'-denied-'.basename($suffix), photoRequest($photo, $admin, 'GET', $suffix)), [404]);
    }
    derivativeEvidence($name, $res, $photo, $workerFirst ? 2 : 0);
}

foreach ([
    ['worker-edit', [], 'PATCH', '', ['caption' => 'Edited'], 'pending', false],
    ['worker-approve', [], 'POST', '/review', ['action' => 'approve', 'review_notes' => 'Approved'], 'approved', false],
    ['worker-reject', [], 'POST', '/review', ['action' => 'reject', 'review_notes' => 'Rejected'], 'rejected', false],
    ['worker-publish', ['approval_status' => 'approved'], 'PATCH', '/visibility', ['is_client_visible' => true], 'approved', true],
    ['worker-unpublish', ['approval_status' => 'approved', 'is_client_visible' => true], 'PATCH', '/visibility', ['is_client_visible' => false], 'approved', false],
] as [$name, $attributes, $method, $suffix, $payload, $state, $visible]) {
    $photo = derivativePhoto($attributes);
    $initial = DB::table('site_photos')->find($photo->id);
    $res = runPair($name, generation($photo), photoRequest($photo, $admin, $method, $suffix, $payload));
    expect($res, [200, 200]);
    $final = DB::table('site_photos')->find($photo->id);
    check($final->approval_status === $state && (bool) $final->is_client_visible === $visible, 'Workflow outcome.');
    foreach (['uploaded_by', 'daily_site_report_id', 'storage_path', 'file_size', 'mime_type', 'stored_filename', 'original_filename'] as $field) {
        check($final->$field === $initial->$field, "Preserved $field.");
    }
    if (isset($payload['review_notes'])) {
        check($final->review_notes === $payload['review_notes'] && (int) $final->reviewed_by === $admin->id && $final->reviewed_at !== null, 'Review attribution.');
    }
    if (! $visible) {
        expect(runPair($name.'-client-denied', photoRequest($photo, $client, 'GET', '/file/thumbnail')), [404]);
    }
    derivativeEvidence($name, $res, $photo, 2);
}

$photo = derivativePhoto();
expect(runPair('thumbnail-first', generation($photo, [], ['thumbnail'])), [200]);
$sibling = verifyFiles($photo, 1);
$siblingRow = derivativeRows($photo)[0];
$res = runPair('publication-rollback', generation($photo, ['publication_fault' => true]), generation($photo));
expect($res, [500, 200]);
check(derivativeRows($photo)[0] === $siblingRow && array_intersect_assoc(verifyFiles($photo, 2), $sibling) === $sibling, 'Sibling retained after rollback.');
derivativeEvidence('publication-rollback', $res, $photo, 2);

$photo = derivativePhoto();
$res = runPair('partial-transient', generation($photo, ['processor_failure' => 'storage_write_failed']));
expect($res, [500]);
$sibling = verifyFiles($photo, 1);
$siblingRow = derivativeRows($photo)[0];
$retry = runPair('partial-retry', generation($photo));
expect($retry, [200]);
check(derivativeRows($photo)[0] === $siblingRow && $retry[0]['variants'] === ['preview'] && array_intersect_assoc(verifyFiles($photo, 2), $sibling) === $sibling, 'Only failed variant retried.');
derivativeEvidence('partial-retry', [...$res, ...$retry], $photo, 2, false);

$photo = derivativePhoto();
$res = runPair('permanent-failure', generation($photo, ['processor_failure' => 'decode_failed']));
expect($res, [200]);
$retry = runPair('permanent-skip', generation($photo));
expect($retry, [200]);
check($retry[0]['variants'] === [] && derivativeRows($photo)[1]['status'] === 'failed', 'Permanent failure not regenerated.');
derivativeEvidence('permanent-failure', [...$res, ...$retry], $photo, 1, false);

$photo = derivativePhoto();
expect(runPair('resubmit-rejection', photoRequest($photo, $admin, 'POST', '/review', ['action' => 'reject', 'review_notes' => 'Historical feedback'])), [200]);
$rejection = DB::table('activity_log')->where('subject_type', SitePhoto::class)->where('subject_id', $photo->id)->where('event', 'site_photo.rejected')->sole();
$res = runPair('worker-resubmit', generation($photo), photoRequest($photo, $owner, 'POST', '/resubmit'));
expect($res, [200, 200]);
check(DB::table('site_photos')->find($photo->id)->approval_status === 'pending' && DB::table('activity_log')->find($rejection->id) == $rejection, 'Historical rejection survives resubmission.');
derivativeEvidence('worker-resubmit', $res, $photo, 2);

$photo = derivativePhoto();
$res = runPair('delete-after-generation', generation($photo, ['pause_generated' => true]), photoRequest($photo, $admin, 'DELETE'));
expect($res, [200, 200]);
check(count($res[0]['outputs']) === 2 && DB::table('site_photos')->find($photo->id)->deleted_at !== null, 'Independent deletion after generated files.');
foreach (['/file', '/file/thumbnail'] as $suffix) {
    expect(runPair('delete-after-generation-denied-'.basename($suffix), photoRequest($photo, $admin, 'GET', $suffix)), [404]);
}
derivativeEvidence('delete-after-generation', $res, $photo, 0, false);

$photo = derivativePhoto();
expect(runPair('interruption-sibling', generation($photo, [], ['thumbnail'])), [200]);
$sibling = derivativeRows($photo)[0];
$reconcile = ['derivative_operation' => 'reconcile', 'needle' => 'site_photos', 'verb' => 'for update',
    'options' => ['--company' => $photo->company_id, '--project' => $photo->project_id, '--limit' => 1, '--directory-photo' => $photo->id]];
$res = runPair('interrupt-before-publication', generation($photo, ['pause_generated' => true, 'interrupt' => true]), $reconcile);
expect($res, [499, 200]);
check($res[0]['cid'] !== $res[1]['cid'] && count($res[0]['outputs']) === 1 && is_file($res[0]['outputs'][0]), 'Terminated owned worker left attempt output.');
check(str_contains($res[1]['output'], 'Referenced usable: 1') && str_contains($res[1]['output'], 'Recently unreferenced: 1') && str_contains($res[1]['output'], 'Files deleted: 0'), 'Reconciliation recognizes recent attempt and sibling.');
check(derivativeRows($photo)[0] === $sibling && derivativeRows($photo)[1]['status'] === 'pending', 'Interruption retained ready sibling and pending preview.');
$retry = runPair('interrupted-recovery', generation($photo));
expect($retry, [200]);
check(derivativeRows($photo)[0] === $sibling && derivativeRows($photo)[1]['status'] === 'ready', 'Pending preview recovered.');
check(! DB::table('site_photo_derivatives')->where('path', SitePhotoDerivativeFiles::directory($photo, 1).'/'.basename($res[0]['outputs'][0]))->exists(), 'Interrupted output unreferenced.');
// Only the exact file created by the terminated disposable worker is removed.
unlink($res[0]['outputs'][0]);
derivativeEvidence('interrupt-before-publication', [...$res, ...$retry], $photo, 2, false);

$photo = derivativePhoto();
$wrongCompany = generation($photo);
$wrongCompany['arguments'][0] = $foreign->id;
$wrongProject = generation($photo);
$wrongProject['arguments'][1] = $project->id + 999999;
$oldVersion = generation($photo);
$oldVersion['arguments'][3] = 0;
foreach ([$wrongCompany, $wrongProject, $oldVersion] as $index => $operation) {
    $res = runPair('scope-version-'.$index, $operation);
    expect($res, [200]);
    check($res[0]['variants'] === [] && $res[0]['tenant_cleared'], 'Invalid scope or version skipped.');
}
check(verifyFiles($photo, 0) === [], 'Invalid identity made no output.');
$res = runPair('scope-valid', generation($photo));
expect($res, [200]);
derivativeEvidence('tenant-version-scope', $res, $photo, 2, false);
$photo = derivativePhoto();
$res = runPair('late-worker-after-winner', generation($photo, ['pause_generated' => true, 'publication_fault' => true]), generation($photo));
expect($res, [200, 200]);
check(array_keys(verifyFiles($photo, 2)) === $res[1]['outputs'], 'Late worker preserved competing winner.');
derivativeEvidence('late-worker-after-winner', $res, $photo, 2, false);

$photo = derivativePhoto();
DB::table('site_photo_derivatives')->where('site_photo_id', $photo->id)->where('variant', 'preview')->update(['processing_version' => 2]);
$newVersion = derivativeRows($photo)[1];
$res = runPair('newer-version-protected', generation($photo), backfill($photo));
expect($res, [200, 200]);
check(derivativeRows($photo)[1] === $newVersion, 'Newer processing version preserved.');
derivativeEvidence('newer-version-protected', $res, $photo, 1);

$photo = derivativePhoto();
$queue = GenerateSitePhotoDerivatives::databaseQueue();
$queueId = $queue->pushOn(GenerateSitePhotoDerivatives::QUEUE, GenerateSitePhotoDerivatives::forPhoto($photo));
$reconcile['options'] = ['--company' => $photo->company_id, '--project' => $photo->project_id, '--limit' => 1, '--directory-photo' => $photo->id];
$res = runPair('reconcile-outstanding', generation($photo, ['pause_generated' => true]), $reconcile, function ($prefix) {
    foreach (json_decode(file_get_contents($prefix.'A.generated'), true) as $path) {
        touch($path, time() - 7200);
    }
});
expect($res, [200, 200]);
check(str_contains($res[1]['output'], 'Potentially active: 2') && str_contains($res[1]['output'], 'Stale orphan candidates: 0'), 'Outstanding work protects old output.');
check(DB::table('jobs')->where('id', $queueId)->exists(), 'Reconciliation retained queued work.');
derivativeEvidence('reconcile-outstanding', $res, $photo, 2, false);

// A derivative row may contain a forged cross-company path, but neither delivery nor processing can use it.
$first = derivativePhoto();
expect(runPair('tenant-first-ready', generation($first)), [200]);
$firstPaths = verifyFiles($first, 2);
$foreignUser = User::factory()->for($foreign)->create(['status' => 'Active']);
$foreignProject = $tenant->run($foreign, fn () => Project::factory()->for($foreign)->create(['created_by' => $foreignUser->id]));
$foreignName = bin2hex(random_bytes(8)).'.png';
$foreignPath = "companies/{$foreign->id}/projects/{$foreignProject->id}/site-photos/$foreignName";
$disk->put($foreignPath, $bytes);
$second = $tenant->run($foreign, function () use ($foreign, $foreignProject, $foreignUser, $foreignName, $foreignPath, $bytes) {
    $photo = SitePhoto::forceCreate(['company_id' => $foreign->id, 'project_id' => $foreignProject->id,
        'uploaded_by' => $foreignUser->id, 'photo_date' => '2026-01-01', 'time_category' => 'morning',
        'original_filename' => $foreignName, 'stored_filename' => $foreignName, 'storage_disk' => 'local',
        'storage_path' => $foreignPath, 'mime_type' => 'image/png', 'file_size' => strlen($bytes), 'approval_status' => 'pending', 'is_client_visible' => false]);
    foreach (['thumbnail', 'preview'] as $variant) {
        $photo->derivatives()->save((new SitePhotoDerivative)->forceFill(['variant' => $variant]));
    }

    return $photo;
});
$photos[] = $second->id;
$forged = array_replace(derivativeRows($first)[0], ['site_photo_id' => $second->id]);
check(! SitePhotoDerivativeFiles::ready($second, (new SitePhotoDerivative)->forceFill($forged)), 'Cross-company derivative reference rejected.');
$secondJob = generation($second);
$fresh = derivativePhoto();
$res = runPair('sequential-tenants', generation($fresh, ['next_arguments' => $secondJob['arguments']]));
verifyFiles($fresh, 2);
expect($res, [200]);
check(verifyFiles($first, 2) === $firstPaths, 'First tenant outputs untouched.');
derivativeEvidence('sequential-tenants', $res, $second, 2, false);
$photo = derivativePhoto();
$res = runPair('cleanup-reference-unavailable', generation($photo, ['publication_fault' => true, 'cleanup_read_fault' => true]));
expect($res, [500]);
check(count($res[0]['outputs']) === 2 && count(array_filter($res[0]['outputs'], 'is_file')) === 2, 'Unconfirmed output preserved.');
check(array_column(derivativeRows($photo), 'status') === ['pending', 'pending'], 'Publication rollback retained pending rows.');
$retry = runPair('cleanup-reference-recovery', generation($photo));
expect($retry, [200]);
foreach ($res[0]['outputs'] as $path) {
    check(! DB::table('site_photo_derivatives')->useWritePdo()->where('disk', 'local')->where('path', SitePhotoDerivativeFiles::directory($photo, 1).'/'.basename($path))->exists(), 'Writer confirms disposable path unreferenced.');
    unlink($path);
}
derivativeEvidence('cleanup-reference-unavailable', [...$res, ...$retry], $photo, 2, false);
// Remove only jobs explicitly dispatched by our disposable company.
$ownedJobs = [];
foreach (DB::table('jobs')->where('queue', GenerateSitePhotoDerivatives::QUEUE)->get() as $row) {
    $name = json_decode($row->payload, true)['displayName'] ?? '';
    check(str_starts_with($name, GenerateSitePhotoDerivatives::class.':'.$company->id.':'.$project->id.':'), 'Unexpected job on dedicated queue.');
    $ownedJobs[] = $row->id;
}
DB::table('jobs')->whereIn('id', $ownedJobs)->delete();
$photo = derivativePhoto();
$generation = GenerateSitePhotoDerivatives::forPhoto($photo);
$jobId = GenerateSitePhotoDerivatives::databaseQueue()->pushOn(GenerateSitePhotoDerivatives::QUEUE, $generation);
$payload = json_decode(DB::table('jobs')->find($jobId)->payload, true);
check($payload['maxTries'] === 3 && $payload['timeout'] === 30 && $payload['backoff'] === '30,120', 'Persisted queue retry configuration.');
$res = runPair('actual-database-worker', ['derivative_operation' => 'queue', 'needle' => 'site_photos', 'verb' => 'for update', 'job_id' => $jobId, 'display_name' => $generation->displayName()]);
expect($res, [200]);
check(! DB::table('jobs')->where('id', $jobId)->exists(), 'Queue reservation completed.');
derivativeEvidence('actual-database-worker', $res, $photo, 2, false);
echo json_encode($res[0]['runtime'], JSON_THROW_ON_ERROR).PHP_EOL;

check(DB::table('daily_site_reports')->find($report->id) == $reportBefore, 'Parent report unchanged.');
DB::table('personal_access_tokens')->whereIn('tokenable_id', array_keys($tokens))->where('name', 's5774-disposable')->delete();
check(hashes($tables, [$company->id, $foreign->id]) === $before && hashes($stockTables) === $stockBefore, 'Retained fixtures unchanged.');
DB::table('site_photo_derivatives')->whereIn('site_photo_id', $photos)->delete();
check(hashes(['site_photo_derivatives']) === $derivativesBefore && hashes(['jobs']) === $jobsBefore, 'Retained derivatives and queues unchanged.');
