<?php

namespace Tests\Feature\Api\V1;

use App\Models\Company;
use App\Models\DailySiteReport;
use App\Models\Project;
use App\Models\SitePhoto;
use App\Models\User;
use App\Services\DailySiteReportPdfProcess;
use App\Services\DailySiteReportPdfWorkspace;
use App\Services\DocumentTemplateRegistry;
use App\Services\SitePhotoDerivativeFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class DailySiteReportPdfEndpointTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Project $project;

    private DailySiteReport $report;

    private User $admin;

    private DailySiteReportPdfProcess $process;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
        config(['daily_site_report_pdf.enabled' => true, 'daily_site_report_pdf.runtime_verified' => true,
            'daily_site_report_pdf.php_binary' => PHP_BINARY, 'daily_site_report_pdf.load_gd' => true,
            'daily_site_report_pdf.rate_per_minute' => 100]);
        $this->assertFalse(config('site_photos.derivatives_enabled'));
        $this->company = Company::factory()->create(['name' => 'Synthetic Construction', 'address' => 'PRIVATE CONTACT']);
        $this->admin = $this->actor('company_admin');
        $this->project = $this->withinCompany($this->company, fn () => Project::factory()->for($this->company)->create(['created_by' => $this->admin->id, 'name' => 'Synthetic project']));
        $this->report = $this->withinCompany($this->company, fn () => DailySiteReport::factory()->for($this->company)->for($this->project)->create([
            'created_by' => $this->admin->id, 'status' => 'approved', 'is_client_visible' => true,
            'report_date' => '2026-12-21', 'title' => 'Synthetic report', 'work_completed' => 'Completed synthetic work', 'issues' => 'PRIVATE ISSUE',
        ]));
        $this->process = new class extends DailySiteReportPdfProcess
        {
            public array $metrics = [];

            public array $input = [];

            public $after = null;

            public int $requestStarted = 0;

            public function run(string $workspace, int $deadline, string $manifestDigest): array
            {
                $preparation = $this->requestStarted ? (hrtime(true) - $this->requestStarted) / 1e6 : 0;
                $this->input = json_decode(file_get_contents($workspace.DIRECTORY_SEPARATOR.'input.json'), true, flags: JSON_THROW_ON_ERROR);
                $this->metrics = parent::run($workspace, $deadline, $manifestDigest);
                $this->metrics['request_to_child_ms'] = $preparation;
                if ($this->after !== null) {
                    ($this->after)();
                }

                return $this->metrics;
            }
        };
        $this->app->instance(DailySiteReportPdfProcess::class, $this->process);
    }

    public function test_actual_internal_client_mixed_and_large_pdf_downloads(): void
    {
        DB::table('daily_site_reports')->where('id', $this->report->id)->update(['is_client_visible' => false]);
        $this->sample('internal', $this->admin, ['PRIVATE ISSUE']);
        $client = $this->actor('client', true);
        $this->request($client)->assertNotFound();
        DB::table('daily_site_reports')->where('id', $this->report->id)->update(['is_client_visible' => true]);
        $this->sample('client', $client, ['Completed synthetic work'], ['PRIVATE ISSUE', 'PRIVATE CONTACT']);
        $mixed = $this->actor('client', true);
        $this->grantRole($mixed, 'company_admin');
        $this->sample('mixed', $mixed, ['Completed synthetic work'], ['PRIVATE ISSUE', 'PRIVATE CONTACT']);
        DB::table('daily_site_reports')->where('id', $this->report->id)->update(['work_completed' => str_repeat("Long synthetic work narrative.\n", 240).'NARRATIVEEND']);
        $this->sample('multipage', $this->admin, ['NARRATIVEEND']);
        $this->assertGreaterThan(2, $this->process->metrics['pages']);
    }

    public function test_company_settings_filter_the_existing_render_snapshot_without_expanding_client_access(): void
    {
        $type = 'daily_site_report';
        $definition = app(DocumentTemplateRegistry::class)->definition($type);
        $settings = $definition['defaults'];
        $settings['header']['heading'] = 'Internal heading';
        $settings['footer']['text'] = 'Internal footer';
        $settings['footer']['show_company_contacts'] = true;
        $settings['sections'] = array_reverse($settings['sections']);
        foreach ($settings['sections'] as &$section) {
            if (in_array($section['id'], ['issues_and_delays', 'site_photographs'], true)) {
                $section['visible'] = false;
            }
        }
        unset($section);
        $this->photo('SUPPRESSED PHOTO', true);
        $url = "/api/v1/company/document-settings/{$type}";
        $other = Company::factory()->create();
        DB::table('company_document_settings')->insert([
            'company_id' => $other->id, 'document_type' => $type, 'template_id' => $definition['template_id'],
            'schema_version' => 1, 'revision' => 9,
            'overrides' => json_encode(['header' => ['heading' => 'Other company heading']], JSON_THROW_ON_ERROR),
        ]);
        $this->request($this->admin)->assertOk();
        $this->assertSame(0, $this->process->input['presentation']['revision']);
        $this->assertSame($definition['defaults'], $this->process->input['presentation']['settings']);

        $this->putJson($url, ['template_id' => $definition['template_id'], 'schema_version' => 1, 'settings' => $settings],
            ['If-Match' => '"0"'])->assertOk();

        $this->sample('customized', $this->admin, ['Synthetic project', 'Synthetic report', 'Completed synthetic work'],
            ['PRIVATE ISSUE', 'SUPPRESSED PHOTO']);
        $this->assertSame(1, $this->process->input['presentation']['revision']);
        $this->assertSame($settings, $this->process->input['presentation']['settings']);
        $this->assertSame([
            'work_summary', 'review_information', 'general_notes', 'visitor_notes', 'safety_notes',
            'materials', 'work_activities', 'workforce', 'reported_progress', 'site_conditions',
        ], $this->process->input['presentation']['section_layout']);
        $this->assertSame([], $this->process->input['images']);

        $this->sample('customized-client', $this->actor('client', true), ['Daily Site Report', 'Completed synthetic work'],
            ['Internal heading', 'Internal footer', 'PRIVATE ISSUE', 'PRIVATE CONTACT', 'SUPPRESSED PHOTO']);
        $input = $this->process->input;
        $this->assertSame('Daily Site Report', $input['presentation']['settings']['header']['heading']);
        $this->assertNull($input['presentation']['settings']['footer']['text']);
        $this->assertArrayNotHasKey('address', $input['data']['company']);
        $this->assertArrayNotHasKey('activities', $input['data']);
        $this->assertArrayNotHasKey('materials', $input['data']);
        $this->assertArrayNotHasKey('total_man_hours', $input['data']['report']);

        $this->process->after = fn () => DB::table('company_document_settings')->where('company_id', $this->company->id)->update(['revision' => 2]);
        $this->request($this->admin)->assertConflict();
        $this->assertClean();
    }

    public function test_pdf_uses_previous_defaults_before_settings_migration(): void
    {
        Schema::drop('company_document_settings');
        Sanctum::actingAs($this->admin);
        $url = '/api/v1/company/document-settings/daily_site_report';
        $this->getJson($url)->assertServiceUnavailable();
        $this->deleteJson($url, [], ['If-Match' => '"0"'])->assertServiceUnavailable();
        $this->sample('before-settings-migration', $this->admin, ['PRIVATE ISSUE', 'Completed synthetic work']);
        $this->assertSame(0, $this->process->input['presentation']['revision']);
        $this->assertFalse(Schema::hasTable('company_document_settings'));
    }

    public function test_report_resources_advertise_pdf_only_when_scoped_eligible_and_enabled(): void
    {
        $detail = substr($this->url(), 0, -4);
        $collection = '/api/v1/daily-reports';
        $client = $this->actor('client', true);
        Sanctum::actingAs($client);
        $this->getJson($detail)->assertOk()->assertJsonPath('data.pdf_download_available', true)
            ->assertJsonMissingPath('data.issues');
        $this->getJson($collection)->assertOk()->assertJsonPath('data.0.pdf_download_available', true);

        config(['daily_site_report_pdf.runtime_verified' => false]);
        $this->getJson($detail)->assertOk()->assertJsonPath('data.pdf_download_available', false);
        $this->getJson($collection)->assertOk()->assertJsonPath('data.0.pdf_download_available', false);
        config(['daily_site_report_pdf.runtime_verified' => true, 'daily_site_report_pdf.enabled' => false]);
        $this->getJson($detail)->assertOk()->assertJsonPath('data.pdf_download_available', false);

        config(['daily_site_report_pdf.enabled' => true]);
        $mixed = $this->actor('client');
        $this->grantRole($mixed, 'company_admin');
        Sanctum::actingAs($mixed);
        $this->getJson($detail)->assertNotFound();
        $this->getJson($collection)->assertOk()->assertJsonCount(0, 'data');

        DB::table('daily_site_reports')->where('id', $this->report->id)->update(['is_client_visible' => false]);
        Sanctum::actingAs($client);
        $this->getJson($detail)->assertNotFound();
        Sanctum::actingAs($this->admin);
        $this->getJson($detail)->assertOk()->assertJsonPath('data.pdf_download_available', true);
        DB::table('daily_site_reports')->where('id', $this->report->id)->update(['status' => 'draft']);
        $this->getJson($detail)->assertOk()->assertJsonPath('data.pdf_download_available', false);
        $this->getJson($collection)->assertOk()->assertJsonPath('data.0.pdf_download_available', false);
    }

    public function test_pdf_workspace_rejects_unverified_input_and_preserves_an_existing_file(): void
    {
        $workspace = new DailySiteReportPdfWorkspace;
        try {
            $path = $workspace->path.DIRECTORY_SEPARATOR.'input.json';
            DailySiteReportPdfWorkspace::writeNewFile($path, '{}');
            try {
                DailySiteReportPdfWorkspace::writeNewFile($path, '{"second":true}');
                $this->fail('Exclusive creation should reject an existing file.');
            } catch (HttpExceptionInterface $exception) {
                $this->assertSame(503, $exception->getStatusCode());
                $this->assertSame('{}', file_get_contents($path));
            }
        } finally {
            $workspace->cleanup();
        }

        $this->app->instance(DailySiteReportPdfProcess::class, new class extends DailySiteReportPdfProcess
        {
            public function run(string $workspace, int $deadline, string $manifestDigest): array
            {
                return parent::run($workspace, $deadline, str_repeat('0', 64));
            }
        });
        $this->request($this->admin)->assertServiceUnavailable();
        $this->assertClean();
    }

    public function test_real_photo_downloads_preserve_hashes_and_records(): void
    {
        $visible = $this->photo('VISIBLE CAPTION', true, 1200, 800);
        $this->preview($visible);
        $this->photo('HIDDEN CAPTION', false, 800, 1200);
        $client = $this->actor('client', true);
        $this->sample('client-photos', $client, ['VISIBLE CAPTION'], ['HIDDEN CAPTION', 'PRIVATE ISSUE']);
        $this->sample('internal-photos', $this->admin, ['VISIBLE CAPTION', 'HIDDEN CAPTION']);
        for ($i = 3; $i <= 20; $i++) {
            $this->photo('Photo '.$i, true, 1000, 900);
        }
        $this->sample('maximum-photos', $this->admin, ['Photo 20']);
        $this->assertGreaterThan(5, $this->process->metrics['pages']);
        $this->assertLessThanOrEqual(20000000, $this->process->metrics['normalized_pixels']);
        $interrupt = new class extends DailySiteReportPdfProcess
        {
            public int $partialImages = 0;

            public function run(string $workspace, int $deadline, string $manifestDigest): array
            {
                try {
                    return parent::run($workspace, hrtime(true) + 1_000_000_000, $manifestDigest);
                } finally {
                    // The process handle has been terminated and reaped before this returns.
                    $this->partialImages = count(glob($workspace.'/*.jpg')) + count(glob($workspace.'/*.png'));
                }
            }
        };
        $this->app->instance(DailySiteReportPdfProcess::class, $interrupt);
        $this->request($this->admin)->assertServiceUnavailable();
        $this->assertClean();
        fwrite(STDOUT, "\nInterrupted real photo-rendering child; normalized files before cleanup: {$interrupt->partialImages}\n");
        $this->app->instance(DailySiteReportPdfProcess::class, $this->process);
        $this->photo('Excess photo', true);
        $this->request($this->admin)->assertUnprocessable();
        $this->assertClean();
    }

    public function test_scope_authentication_approval_and_activation_denials(): void
    {
        $this->getJson($this->url())->assertUnauthorized();
        $worker = $this->actor('worker', true);
        $this->request($worker)->assertForbidden();
        $this->request($this->actor('site_supervisor'))->assertNotFound();
        $mixed = $this->actor('client');
        $this->grantRole($mixed, 'company_admin');
        $this->request($mixed)->assertNotFound();
        $foreign = Company::factory()->create();
        $foreignActor = User::factory()->for($foreign)->create(['status' => User::STATUS_ACTIVE]);
        $this->grantRole($foreignActor, 'company_admin');
        $this->request($foreignActor)->assertNotFound();
        Sanctum::actingAs($this->admin);
        $other = $this->withinCompany($this->company, fn () => Project::factory()->for($this->company)->create(['created_by' => $this->admin->id]));
        $this->getJson('/api/v1/projects/'.$other->id.'/daily-reports/'.$this->report->id.'/pdf')->assertNotFound();
        $this->getJson('/api/v1/projects/999999/daily-reports/'.$this->report->id.'/pdf')->assertNotFound();
        foreach (['draft', 'submitted', 'changes_required'] as $status) {
            DB::table('daily_site_reports')->where('id', $this->report->id)->update(['status' => $status]);
            $this->request($this->admin)->assertConflict();
        }
        DB::table('daily_site_reports')->where('id', $this->report->id)->update(['status' => 'approved']);
        config(['daily_site_report_pdf.runtime_verified' => false]);
        $this->request($this->admin)->assertServiceUnavailable();
        config(['daily_site_report_pdf.runtime_verified' => true, 'daily_site_report_pdf.enabled' => false]);
        $this->request($this->admin)->assertServiceUnavailable();
        $this->withinCompany($this->company, fn () => $this->report->delete());
        $this->request($this->admin)->assertNotFound();
        $this->assertClean();
    }

    public function test_final_authorization_and_snapshot_changes_discard_completed_pdf(): void
    {
        $client = $this->actor('client', true);
        $photo = $this->photo('VISIBLE CAPTION', true);
        $this->process->after = fn () => DB::table('daily_site_reports')->where('id', $this->report->id)->update(['is_client_visible' => false]);
        $this->request($client)->assertNotFound();
        $this->assertClean();
        DB::table('daily_site_reports')->where('id', $this->report->id)->update(['is_client_visible' => true]);
        $this->process->after = fn () => DB::table('site_photos')->where('id', $photo->id)->update(['is_client_visible' => false]);
        $this->request($client)->assertConflict();
        $this->assertClean();
        $this->process->after = fn () => $this->project->members()->detach($client->id);
        $this->request($client)->assertNotFound();
        $this->process->after = fn () => DB::table('daily_site_reports')->where('id', $this->report->id)->update(['work_completed' => 'CHANGED']);
        $this->request($this->admin)->assertConflict();
        $this->assertClean();
        $this->process->after = fn () => DB::table('site_photos')->where('id', $photo->id)->update(['caption' => 'CHANGED CAPTION']);
        $this->request($this->admin)->assertConflict();
        $staff = $this->actor('site_supervisor', true);
        $this->process->after = fn () => $staff->removeRole('site_supervisor');
        $this->request($staff)->assertForbidden();
        $this->assertClean();
    }

    public function test_limits_real_child_failure_deadline_and_rate_limit(): void
    {
        foreach (['text_bytes' => 1, 'pdf_bytes' => 100, 'workspace_bytes' => 100000, 'memory_bytes' => 8 * 1024 * 1024] as $limit => $value) {
            $key = 'daily_site_report_pdf.limits.'.$limit;
            $original = config($key);
            config([$key => $value]);
            $this->request($this->admin)->assertUnprocessable();
            config([$key => $original]);
            $this->assertClean();
        }
        config(['daily_site_report_pdf.php_binary' => 'nonexistent']);
        $this->request($this->admin)->assertServiceUnavailable();
        config(['daily_site_report_pdf.php_binary' => PHP_BINARY]);
        // This is a real child-process interruption, after authorization and manifest creation.
        $this->app->instance(DailySiteReportPdfProcess::class, new class extends DailySiteReportPdfProcess
        {
            public function run(string $workspace, int $deadline, string $manifestDigest): array
            {
                return parent::run($workspace, hrtime(true) + 10_000_000, $manifestDigest);
            }
        });
        $this->request($this->admin)->assertServiceUnavailable();
        $this->assertClean();
        $this->app->instance(DailySiteReportPdfProcess::class, $this->process);
        $lock = fopen(Storage::disk('local')->path('daily-report-pdf/.renderer.lock'), 'c+b');
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            $this->request($this->admin)->assertTooManyRequests();
            $this->assertClean();
        } finally {
            fclose($lock);
        }
        config(['daily_site_report_pdf.rate_per_minute' => 1]);
        $fresh = $this->actor('company_admin');
        $this->request($fresh)->assertOk();
        $this->request($fresh)->assertTooManyRequests();
        $this->assertClean();
    }

    public function test_authorized_text_budget_and_missing_derivative_table_with_bearer_token(): void
    {
        $this->photo('LEGACY CAPTION', true);
        Schema::drop('site_photo_derivatives');
        DB::table('daily_site_reports')->where('id', $this->report->id)->update(['issues' => str_repeat('PRIVATE ', 1000)]);
        config(['daily_site_report_pdf.limits.text_bytes' => 1024]);
        $client = $this->actor('client', true);
        $token = $client->createToken('synthetic-pdf')->plainTextToken;
        $response = $this->withToken($token)->getJson($this->url())->assertOk();
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertStringContainsString('/Subtype /Image', $response->getContent());
        $this->request($this->admin)->assertUnprocessable();
        $this->assertClean();
    }

    private function actor(string $role, bool $assigned = false): User
    {
        $actor = User::factory()->for($this->company)->create(['status' => User::STATUS_ACTIVE]);
        $this->grantRole($actor, $role);
        if ($assigned) {
            $this->project->members()->attach($actor->id, ['company_id' => $this->company->id,
                'assignment_type' => $role === 'client' ? 'client' : 'member', 'assigned_by' => $this->admin->id, 'assigned_at' => now()]);
        }

        return $actor;
    }

    private function url(): string
    {
        return "/api/v1/projects/{$this->project->id}/daily-reports/{$this->report->id}/pdf";
    }

    private function request(User $actor): TestResponse
    {
        Sanctum::actingAs($actor);

        return $this->getJson($this->url());
    }

    private function photo(string $caption, bool $visible, int $width = 120, int $height = 80): SitePhoto
    {
        $name = bin2hex(random_bytes(12)).'.jpg';
        $relative = "companies/{$this->company->id}/projects/{$this->project->id}/site-photos/{$name}";
        $path = Storage::disk('local')->path($relative);
        File::ensureDirectoryExists(dirname($path));
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 40, 85, 115));
        imagefilledrectangle($image, intdiv($width, 2), 0, $width - 1, intdiv($height, 2), imagecolorallocate($image, 210, 135, 45));
        imagefilledrectangle($image, 0, intdiv($height, 2), intdiv($width, 2), $height - 1, imagecolorallocate($image, 80, 145, 105));
        imagejpeg($image, $path);

        return $this->withinCompany($this->company, fn () => SitePhoto::forceCreate([
            'project_id' => $this->project->id, 'daily_site_report_id' => $this->report->id, 'uploaded_by' => $this->admin->id,
            'photo_date' => '2026-12-21', 'time_category' => 'morning', 'caption' => $caption,
            'original_filename' => $name, 'stored_filename' => $name, 'storage_disk' => 'local', 'storage_path' => $relative,
            'mime_type' => 'image/jpeg', 'file_size' => filesize($path), 'approval_status' => 'approved', 'is_client_visible' => $visible,
        ]));
    }

    private function preview(SitePhoto $photo): void
    {
        $relative = SitePhotoDerivativeFiles::directory($photo, 1).'/'.bin2hex(random_bytes(16)).'.webp';
        $path = Storage::disk('local')->path($relative);
        File::ensureDirectoryExists(dirname($path));
        $image = imagecreatetruecolor(800, 600);
        imagefill($image, 0, 0, imagecolorallocate($image, 80, 125, 170));
        imagewebp($image, $path, 84);
        DB::table('site_photo_derivatives')->insert(['site_photo_id' => $photo->id, 'variant' => 'preview', 'processing_version' => 1,
            'status' => 'ready', 'disk' => 'local', 'path' => $relative, 'mime_type' => 'image/webp', 'size_bytes' => filesize($path), 'width' => 800, 'height' => 600]);
    }

    private function assertClean(): void
    {
        $this->assertSame([], Storage::disk('local')->directories('daily-report-pdf'));
        Queue::assertNothingPushed();
    }

    private function sample(string $name, User $actor, array $expected, array $excluded = []): void
    {
        $files = fn () => collect(Storage::disk('local')->allFiles('companies'))->mapWithKeys(fn ($path) => [$path => hash_file('sha256', Storage::disk('local')->path($path))])->all();
        $records = fn () => array_map(fn ($table) => DB::table($table)->get()->toJson(), ['site_photos', 'site_photo_derivatives', 'daily_site_reports', 'projects', 'activity_log', 'jobs', 'project_inventories', 'inventory_transactions']);
        $hashes = $files();
        $before = $records();
        $start = hrtime(true);
        $this->process->requestStarted = $start;
        $response = $this->request($actor)->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename="daily-site-report-'.$this->report->id.'-2026-12-21.pdf"')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $bytes = $response->getContent();
        $response->assertHeader('Content-Length', (string) strlen($bytes));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringStartsWith('%PDF-', $bytes);
        $this->assertMatchesRegularExpression('/startxref\s+\d+\s+%%EOF\s*\z/', $bytes);
        $text = $bytes;
        // Use the declared lengths so large image/font streams cannot exhaust the regex backtracking limit.
        $offset = 0;
        while (preg_match('/\/Length (\d+)\s*>>\Rstream\R/', $bytes, $stream, PREG_OFFSET_CAPTURE, $offset)) {
            $streamStart = $stream[0][1] + strlen($stream[0][0]);
            $length = (int) $stream[1][0];
            $text .= @gzuncompress(substr($bytes, $streamStart, $length)) ?: '';
            $offset = $streamStart + $length;
        }
        foreach ($expected as $value) {
            $this->assertTrue(str_contains($text, mb_convert_encoding($value, 'UTF-16BE', 'UTF-8')), "PDF text missing: {$value}");
        }
        foreach ($excluded as $value) {
            $this->assertFalse(str_contains($text, mb_convert_encoding($value, 'UTF-16BE', 'UTF-8')), "Unexpected PDF text: {$value}");
        }
        if (str_contains($name, 'photos')) {
            $this->assertStringContainsString('/Subtype /Image', $bytes);
        }
        $this->assertSame($hashes, $files());
        $this->assertSame($before, $records());
        $this->assertClean();
        fwrite(STDOUT, "\n".json_encode(['sample' => $name, 'request_ms' => (hrtime(true) - $start) / 1e6, 'parent_peak_bytes' => memory_get_peak_usage(true)] + $this->process->metrics).PHP_EOL);
        if (getenv('S585_KEEP_PDF_SAMPLES') === '1') {
            $dir = storage_path('app/private/pdf-endpoint-samples');
            File::ensureDirectoryExists($dir);
            File::put($dir.'/'.$name.'.pdf', $bytes);
        }
    }
}
