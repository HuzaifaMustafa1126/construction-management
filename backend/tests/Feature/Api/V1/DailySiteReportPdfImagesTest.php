<?php

namespace Tests\Feature\Api\V1;

use App\Models\Company;
use App\Models\DailySiteReport;
use App\Models\Project;
use App\Models\SitePhoto;
use App\Models\User;
use App\Services\DailySiteReportPdfData;
use App\Services\DailySiteReportPdfImageResolver;
use App\Services\DailySiteReportPdfPageNumbers;
use App\Services\SitePhotoDerivativeFiles;
use App\Services\SitePhotoImageProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class DailySiteReportPdfImagesTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Project $project;

    private User $admin;

    private DailySiteReport $report;

    private int $imageNumber = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
        $this->assertFalse(config('site_photos.derivatives_enabled'));
        $this->company = Company::factory()->create(['name' => 'Synthetic Construction']);
        $this->admin = User::factory()->for($this->company)->create(['status' => User::STATUS_ACTIVE]);
        $this->grantRole($this->admin, 'company_admin');
        $this->project = $this->withinCompany($this->company, fn () => Project::factory()->for($this->company)
            ->create(['created_by' => $this->admin->id, 'name' => 'Synthetic site']));
        $this->report = $this->withinCompany($this->company, fn () => DailySiteReport::factory()->for($this->company)
            ->for($this->project)->create(['created_by' => $this->admin->id, 'status' => 'approved', 'is_client_visible' => true,
                'title' => 'Photographic verification', 'work_completed' => 'Synthetic construction inspection.']));
    }

    public function test_preview_selection_fallbacks_and_read_only_hash_preservation(): void
    {
        $photos = [];
        foreach (['ready', 'missing', 'pending', 'failed', 'invalid', 'old', 'thumbnail', 'historical'] as $case) {
            $photo = $this->photo(caption: $case);
            $photos[] = $photo;
            if ($case !== 'historical') {
                $this->preview($photo, $case);
            }
        }
        $before = $this->snapshot();
        $hashes = $this->hashes();
        $result = $this->prepare($this->admin);
        try {
            $this->assertCount(8, $result['photos']);
            foreach ($result['photos'] as $index => $image) {
                $this->assertTrue($image['available']);
                $this->assertSame($photos[$index]->id, $image['photo_id']);
                $this->assertSame($index === 0 ? [80, 120] : [120, 80], [$image['width'], $image['height']]);
                $this->assertSame('image/png', $image['mime_type']);
                $this->assertSame($image['size_bytes'], filesize($image['path']));
                $this->assertStringStartsWith($result['workspace']->path.DIRECTORY_SEPARATOR, $image['path']);
            }
            $this->assertSame($before, $this->snapshot());
        } finally {
            $result['workspace']->cleanup();
        }
        $this->assertDirectoryDoesNotExist($result['workspace']->path);
        $this->assertSame($hashes, $this->hashes());
        Queue::assertNothingPushed();
    }

    public function test_original_only_when_derivative_table_is_absent(): void
    {
        $this->photo();
        Schema::drop('site_photo_derivatives');
        $result = $this->prepare($this->admin);
        try {
            $this->assertTrue($result['photos'][0]['available']);
            $this->assertFalse(Schema::hasTable('site_photo_derivatives'));
        } finally {
            $result['workspace']->cleanup();
        }
    }

    public function test_codecs_orientation_transparency_and_individual_unavailable_cases(): void
    {
        $jpeg = $this->photo('jpg', 2400, 1200, caption: 'Rotated JPEG');
        $this->orientJpegFixture($jpeg);
        $this->photo('png', 600, 400, alpha: true);
        $this->photo('webp', 90, 50);
        $png = $this->photo();
        $pngBytes = Storage::disk('local')->get($png->storage_path);
        $chunk = static fn (string $tag, string $bytes): string => pack('N', strlen($bytes)).$tag.$bytes.pack('N', crc32($tag.$bytes));
        Storage::disk('local')->put($png->storage_path, substr($pngBytes, 0, 33).$chunk('acTL', pack('NN', 2, 0)).substr($pngBytes, 33));
        foreach ([[8193, 1], [4001, 4000]] as [$width, $height]) {
            $oversized = $this->photo();
            Storage::disk('local')->put($oversized->storage_path, substr($pngBytes, 0, 8).$chunk('IHDR', pack('NN', $width, $height).substr($pngBytes, 24, 5)).substr($pngBytes, 33));
        }
        $large = $this->photo();
        Storage::disk('local')->put($large->storage_path, str_repeat('x', 10 * 1024 * 1024 + 1));
        $missing = $this->photo();
        Storage::disk('local')->delete($missing->storage_path);
        $invalid = $this->photo();
        Storage::disk('local')->put($invalid->storage_path, 'not an image');
        $gif = $this->photo();
        Storage::disk('local')->put($gif->storage_path, base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'));
        $hashes = $this->hashes();
        $result = $this->prepare($this->admin);
        try {
            $images = $result['photos'];
            $this->assertSame([800, 1600], [$images[0]['width'], $images[0]['height']]);
            $this->assertStringNotContainsString('EXIF', file_get_contents($images[0]['path']));
            $alpha = imagecreatefrompng($images[1]['path']);
            $this->assertGreaterThanOrEqual(120, imagecolorsforindex($alpha, imagecolorat($alpha, 20, 20))['alpha']);
            $this->assertSame([90, 50], [$images[2]['width'], $images[2]['height']]);
            foreach (array_slice($images, 3) as $image) {
                $this->assertFalse($image['available']);
                $this->assertSame(['photo_id', 'available', 'caption', 'photo_date'], array_keys($image));
            }
            $this->assertSame($hashes, $this->hashes());
        } finally {
            $result['workspace']->cleanup();
        }
    }

    public function test_forged_paths_never_resolve_and_missing_sources_have_safe_placeholders(): void
    {
        $valid = $this->photo();
        $bytes = Storage::disk('local')->get($valid->storage_path);
        foreach (['traversal', 'remote', 'absolute', 'company', 'project'] as $case) {
            $photo = $this->photo();
            $path = match ($case) {
                'traversal' => '../'.$photo->stored_filename,
                'remote' => 'https://invalid.example/'.$photo->stored_filename,
                'absolute' => Storage::disk('local')->path($photo->storage_path),
                'company' => str_replace('companies/'.$this->company->id, 'companies/999999', $photo->storage_path),
                'project' => str_replace('projects/'.$this->project->id, 'projects/999999', $photo->storage_path),
            };
            if (in_array($case, ['company', 'project'], true)) {
                // Matching filenames and valid bytes in the wrong ownership directory.
                Storage::disk('local')->put($path, $bytes);
            }
            DB::table('site_photos')->where('id', $photo->id)->update(['storage_path' => $path]);
        }
        $wrongDisk = $this->photo();
        DB::table('site_photos')->where('id', $wrongDisk->id)->update(['storage_disk' => 'public']);
        $result = $this->prepare($this->admin);
        try {
            $this->assertTrue($result['photos'][0]['available']);
            foreach (array_slice($result['photos'], 1) as $image) {
                $this->assertFalse($image['available']);
                $this->assertArrayNotHasKey('path', $image);
            }
        } finally {
            $result['workspace']->cleanup();
        }
    }

    public function test_client_and_mixed_role_scope_and_visibility_changes_are_rechecked(): void
    {
        $client = $this->client();
        $mixed = $this->client(true);
        $visible = $this->photo(caption: 'PUBLISHED');
        $this->photo(caption: 'HIDDEN', visible: false);
        $this->photo(caption: 'PENDING', status: 'pending');
        $this->photo(caption: 'REJECTED', status: 'rejected');
        $deleted = $this->photo(caption: 'DELETED');
        $this->withinCompany($this->company, fn () => $deleted->delete());
        $unlinked = $this->photo(caption: 'UNLINKED');
        DB::table('site_photos')->where('id', $unlinked->id)->update(['daily_site_report_id' => null]);
        $other = $this->withinCompany($this->company, fn () => Project::factory()->for($this->company)->create(['created_by' => $this->admin->id]));
        $crossProject = $this->photo(caption: 'CROSSPROJECT');
        DB::table('site_photos')->where('id', $crossProject->id)->update(['project_id' => $other->id]);
        $foreign = Company::factory()->create();
        $crossCompany = $this->photo(caption: 'CROSSCOMPANY');
        DB::table('site_photos')->where('id', $crossCompany->id)->update(['company_id' => $foreign->id]);
        config(['daily_site_report_pdf.limits.photos' => 1]);
        foreach ([$client, $mixed] as $actor) {
            $result = $this->prepare($actor);
            try {
                $this->assertSame([$visible->id], array_column($result['photos'], 'photo_id'));
                $this->assertSame(['PUBLISHED'], array_column($result['photos'], 'caption'));
            } finally {
                $result['workspace']->cleanup();
            }
        }
        $this->denied(fn () => $this->prepare($this->admin), 422);
        $snapshot = $this->projection($client);
        DB::table('site_photos')->where('id', $visible->id)->update(['is_client_visible' => false]);
        $this->denied(fn () => $this->resolve($client, $snapshot['photo_ids']), 409);
        DB::table('daily_site_reports')->where('id', $this->report->id)->update(['is_client_visible' => false]);
        $this->denied(fn () => $this->resolve($mixed, [$visible->id]), 404);
        $this->assertSame([], $this->workspaces());
    }

    public function test_aggregate_limits_and_systemic_failure_cleanup_preserve_other_attempts(): void
    {
        $this->photo();
        $this->photo();
        $hashes = $this->hashes();
        $existing = $this->prepare($this->admin);
        try {
            foreach (['normalized_pixels' => 10000, 'normalized_bytes' => $existing['photos'][0]['size_bytes'], 'workspace_bytes' => $existing['photos'][0]['size_bytes']] as $limit => $value) {
                $key = 'daily_site_report_pdf.limits.'.$limit;
                $original = config($key);
                config([$key => $value]);
                $this->denied(fn () => $this->prepare($this->admin), 422);
                config([$key => $original]);
                $this->assertCount(1, $this->workspaces());
            }
            $this->app->instance(SitePhotoImageProcessor::class, new class extends SitePhotoImageProcessor
            {
                public function preparePdf(string $originalPath, string $directory): array
                {
                    return ['failure_code' => 'codec_unavailable'];
                }
            });
            $this->denied(fn () => $this->prepare($this->admin), 503);
            $this->assertCount(1, $this->workspaces());
            $this->assertFileExists($existing['photos'][0]['path']);
        } finally {
            $existing['workspace']->cleanup();
        }
        $this->assertSame([], $this->workspaces());
        $this->assertSame($hashes, $this->hashes());
    }

    public function test_storage_failure_after_successful_image_and_render_exception_cleanup(): void
    {
        $this->photo();
        $this->photo();
        $hashes = $this->hashes();
        $result = $this->prepare($this->admin);
        try {
            try {
                throw new \RuntimeException('Synthetic renderer failure');
            } finally {
                $result['workspace']->cleanup();
            }
        } catch (\RuntimeException $exception) {
            $this->assertSame('Synthetic renderer failure', $exception->getMessage());
        }
        $this->assertDirectoryDoesNotExist($result['workspace']->path);

        $this->app->instance(SitePhotoImageProcessor::class, new class extends SitePhotoImageProcessor
        {
            private int $calls = 0;

            public function preparePdf(string $originalPath, string $directory): array
            {
                return ++$this->calls === 2 ? ['failure_code' => 'storage_write_failed'] : parent::preparePdf($originalPath, $directory);
            }
        });
        $this->denied(fn () => $this->prepare($this->admin), 503);
        $this->assertSame([], $this->workspaces());
        $this->assertSame($hashes, $this->hashes());
    }

    public function test_revoked_photo_permission_and_mid_preparation_visibility_change_clean_attempt(): void
    {
        $client = $this->client();
        $photo = $this->photo();
        $snapshot = $this->projection($client);

        $viewer = User::factory()->for($this->company)->create(['status' => User::STATUS_ACTIVE]);
        $role = $this->grantRole($viewer, 'pdf_report_only');
        $role->syncPermissions(['daily_reports.view']);
        $this->project->members()->attach($viewer->id, ['company_id' => $this->company->id, 'assignment_type' => 'member', 'assigned_by' => $this->admin->id, 'assigned_at' => now()]);
        $this->assertArrayNotHasKey('photo_ids', $this->projection($viewer));
        $result = $this->prepare($viewer);
        try {
            $this->assertSame([], $result['photos']);
        } finally {
            $result['workspace']->cleanup();
        }
        $this->denied(fn () => $this->resolve($viewer, [$photo->id]), 409);

        $this->app->instance(SitePhotoImageProcessor::class, new class($photo->id) extends SitePhotoImageProcessor
        {
            public function __construct(private readonly int $photoId) {}

            public function preparePdf(string $originalPath, string $directory): array
            {
                $result = parent::preparePdf($originalPath, $directory);
                DB::table('site_photos')->where('id', $this->photoId)->update(['is_client_visible' => false]);

                return $result;
            }
        });
        $this->denied(fn () => $this->resolve($client, $snapshot['photo_ids']), 409);
        $this->assertSame([], $this->workspaces());
        Queue::assertNothingPushed();
    }

    public function test_actual_photo_pdfs_include_only_authorized_images_and_paginate_maximum_collection(): void
    {
        $client = $this->client();
        $this->photo('jpg', 1200, 800, caption: 'LANDSCAPE <script>literal</script>');
        $portrait = $this->photo('jpg', 1200, 800, caption: 'PORTRAIT '.str_repeat('Long construction caption ', 8));
        $this->orientJpegFixture($portrait);
        $this->photo('png', 1000, 900, alpha: true, caption: 'TRANSPARENT');
        $missing = $this->photo(caption: 'MISSING CAPTION');
        Storage::disk('local')->delete($missing->storage_path);
        $this->photo('webp', 1000, 900, visible: false, caption: 'PRIVATE CAPTION');
        $this->renderSample('photo-client', $client, 4, 3);
        $this->renderSample('photo-internal', $this->admin, 5, 4);
        $this->renderSample('photo-single-column', $this->admin, 5, 4, 1, false);
        $this->image(Storage::disk('local')->path($missing->storage_path), 'png', 1000, 900);
        for ($i = 6; $i <= 20; $i++) {
            $this->photo('jpg', 1000, 900, caption: 'APPENDIX '.$i.' '.($i === 10 ? str_repeat("Caption line\n", 12).'CAPTIONEND' : str_repeat('Detailed photograph caption ', 6)));
        }
        $this->renderSample('photo-maximum', $this->admin, 20, 20);
        $this->photo();
        $this->denied(fn () => $this->prepare($this->admin), 422);
    }

    private function photo(string $format = 'png', int $width = 120, int $height = 80, bool $alpha = false, string $caption = 'Synthetic caption', bool $visible = true, string $status = 'approved'): SitePhoto
    {
        $filename = bin2hex(random_bytes(12)).'.'.$format;
        $relative = "companies/{$this->company->id}/projects/{$this->project->id}/site-photos/{$filename}";
        $path = Storage::disk('local')->path($relative);
        File::ensureDirectoryExists(dirname($path));
        $this->image($path, $format, $width, $height, $alpha);

        return $this->withinCompany($this->company, fn () => SitePhoto::forceCreate([
            'project_id' => $this->project->id, 'daily_site_report_id' => $this->report->id, 'uploaded_by' => $this->admin->id,
            'photo_date' => '2026-12-21', 'time_category' => 'morning', 'caption' => $caption,
            'original_filename' => $filename, 'stored_filename' => $filename, 'storage_disk' => 'local', 'storage_path' => $relative,
            'mime_type' => 'image/'.($format === 'jpg' ? 'jpeg' : $format), 'file_size' => filesize($path),
            'approval_status' => $status, 'is_client_visible' => $visible,
        ]));
    }

    private function image(string $path, string $format, int $width, int $height, bool $alpha = false): void
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $colors = [[40, 85, 115, $alpha ? 127 : 0], [210, 135, 45, 0], [80, 145, 105, 0], [175, 180, 195, 0]];
        $colors[3][0] = 100 + ++$this->imageNumber;
        foreach ([[0, 0], [intdiv($width, 2), 0], [0, intdiv($height, 2)], [intdiv($width, 2), intdiv($height, 2)]] as $index => [$x, $y]) {
            imagefilledrectangle($image, $x, $y, min($width - 1, $x + intdiv($width, 2)), min($height - 1, $y + intdiv($height, 2)), imagecolorallocatealpha($image, ...$colors[$index]));
        }
        ('image'.($format === 'jpg' ? 'jpeg' : $format))($image, $path);
    }

    private function orientJpegFixture(SitePhoto $photo): void
    {
        $path = Storage::disk('local')->path($photo->storage_path);
        $bytes = file_get_contents($path);
        $exif = "Exif\0\0II".pack('vVvvvVv', 42, 8, 1, 274, 3, 1, 6)."\0\0\0\0\0\0";
        file_put_contents($path, substr($bytes, 0, 2)."\xff\xe1".pack('n', strlen($exif) + 2).$exif.substr($bytes, 2));
    }

    private function preview(SitePhoto $photo, string $case): void
    {
        $version = $case === 'old' ? 2 : 1;
        $relative = SitePhotoDerivativeFiles::directory($photo, $version).'/'.bin2hex(random_bytes(16)).'.webp';
        $path = Storage::disk('local')->path($relative);
        File::ensureDirectoryExists(dirname($path));
        $this->image($path, 'webp', 80, 120);
        DB::table('site_photo_derivatives')->insert([
            'site_photo_id' => $photo->id, 'variant' => $case === 'thumbnail' ? 'thumbnail' : 'preview',
            'processing_version' => $version, 'status' => in_array($case, ['pending', 'failed']) ? $case : 'ready',
            'disk' => 'local', 'path' => $relative, 'mime_type' => 'image/webp', 'size_bytes' => filesize($path),
            'width' => $case === 'invalid' ? 81 : 80, 'height' => 120,
        ]);
        if ($case === 'missing') {
            Storage::disk('local')->delete($relative);
        }
    }

    private function client(bool $mixed = false): User
    {
        $user = User::factory()->for($this->company)->create(['status' => User::STATUS_ACTIVE]);
        $this->grantRole($user, 'client');
        if ($mixed) {
            $this->grantRole($user, 'company_admin');
        }
        $this->project->members()->attach($user->id, ['company_id' => $this->company->id, 'assignment_type' => 'client', 'assigned_by' => $this->admin->id, 'assigned_at' => now()]);

        return $user;
    }

    private function context(callable $callback): mixed
    {
        setPermissionsTeamId($this->company->id);
        try {
            return $this->withinCompany($this->company, $callback(...));
        } finally {
            setPermissionsTeamId(null);
        }
    }

    private function projection(User $actor): array
    {
        $actor->unsetRelation('roles')->unsetRelation('permissions');

        return $this->context(fn () => app(DailySiteReportPdfData::class)->build($actor, $this->project->id, $this->report->id));
    }

    private function resolve(User $actor, ?array $ids): array
    {
        return $this->context(fn () => app(DailySiteReportPdfImageResolver::class)->prepare($actor, $this->project->id, $this->report->id, $ids));
    }

    private function prepare(User $actor): array
    {
        return $this->resolve($actor, $this->projection($actor)['photo_ids'] ?? null);
    }

    private function denied(callable $callback, int $status): void
    {
        try {
            $callback();
            $this->fail('Expected controlled PDF failure.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }

    private function workspaces(): array
    {
        return Storage::disk('local')->directories('daily-report-pdf');
    }

    private function hashes(): array
    {
        $hashes = [];
        foreach (Storage::disk('local')->allFiles('companies') as $path) {
            $hashes[$path] = hash_file('sha256', Storage::disk('local')->path($path));
        }

        return $hashes;
    }

    private function snapshot(): array
    {
        return array_map(fn ($table) => DB::table($table)->get()->toJson(), ['site_photos', 'site_photo_derivatives', 'daily_site_reports', 'projects', 'activity_log', 'jobs', 'project_inventories', 'inventory_transactions']);
    }

    private function renderSample(string $name, User $actor, int $count, int $available, int $columns = 2, bool $captions = true): void
    {
        $data = $this->projection($actor);
        $originalHashes = $this->hashes();
        $businessRecords = $this->snapshot();
        memory_reset_peak_usage();
        $start = hrtime(true);
        $result = $this->resolve($actor, $data['photo_ids']);
        $prepareMs = (hrtime(true) - $start) / 1e6;
        $workspace = $result['workspace'];
        try {
            $this->assertCount($count, $result['photos']);
            $this->assertCount($available, array_filter($result['photos'], fn ($photo) => $photo['available']));
            config(['dompdf.public_path' => $workspace->path, 'dompdf.options.chroot' => [$workspace->path, base_path('vendor/dompdf/dompdf/lib/fonts')],
                'dompdf.options.temp_dir' => $workspace->path, 'dompdf.options.font_dir' => $workspace->path, 'dompdf.options.font_cache' => $workspace->path]);
            $peakWorkspace = $result['bytes'];
            $measure = function () use ($workspace, &$peakWorkspace): void {
                $peakWorkspace = max($peakWorkspace, array_sum(array_map(fn ($file) => $file->getSize(), File::allFiles($workspace->path))));
            };
            $start = hrtime(true);
            $settings = config('document_templates.daily_site_report.defaults');
            $settings['photographs'] = ['columns' => $columns, 'show_captions' => $captions];
            $pdf = app('dompdf.wrapper')->loadView('pdf.daily-site-report', $data + [
                'photos' => $result['photos'], 'presentation' => ['settings' => $settings],
            ]);
            $dompdf = $pdf->getDomPDF();
            $this->assertSame($available, $dompdf->getDom()->getElementsByTagName('img')->length);
            $this->assertSame(0, $dompdf->getDom()->getElementsByTagName('script')->length);
            $markup = $dompdf->getDom()->saveHTML();
            $photoText = $dompdf->getDom()->textContent;
            $dompdf->setCallbacks([['event' => 'end_page_render', 'f' => $measure]]);
            $pdf->render();
            DailySiteReportPdfPageNumbers::apply($dompdf);
            $bytes = $pdf->output(['compress' => 0]);
            $measure();
            $pages = $dompdf->getCanvas()->get_page_count();
            $this->assertStringStartsWith('%PDF-', $bytes);
            $this->assertEqualsWithDelta(595.28, $dompdf->getCanvas()->get_width(), 0.02);
            $this->assertEqualsWithDelta(841.89, $dompdf->getCanvas()->get_height(), 0.02);
            $this->assertGreaterThanOrEqual($available, preg_match_all('/\/Subtype\s*\/Image\b/', $bytes));
            $expectedText = ['Site Photographs', 'Photograph 1'];
            $this->assertSame((int) ceil($count / $columns), substr_count($markup, 'class="photo-grid"'));
            foreach (['MISSING CAPTION', 'TRANSPARENT', 'LANDSCAPE'] as $caption) {
                $this->assertSame($captions, str_contains($photoText, $caption));
                if ($captions) {
                    $expectedText[] = $caption;
                }
            }
            if ($available < $count) {
                $expectedText[] = 'Photograph unavailable';
            }
            if ($count === 20) {
                $expectedText[] = 'CAPTIONEND';
            }
            foreach ($expectedText as $text) {
                $this->assertStringContainsString(mb_convert_encoding($text, 'UTF-16BE', 'UTF-8'), $bytes);
            }
            if ($actor->hasRole('client')) {
                $this->assertStringNotContainsString('PRIVATE CAPTION', $photoText);
                $this->assertStringNotContainsString(mb_convert_encoding('PRIVATE CAPTION', 'UTF-16BE', 'UTF-8'), $bytes);
            }
            for ($page = 1; $page <= $pages; $page++) {
                $this->assertStringContainsString(mb_convert_encoding("Page {$page} of {$pages}", 'UTF-16BE', 'UTF-8'), $bytes);
            }
            $this->assertLessThanOrEqual(config('daily_site_report_pdf.limits.workspace_bytes'), $peakWorkspace);
            $this->assertLessThanOrEqual(config('daily_site_report_pdf.limits.pdf_bytes'), strlen($bytes));
            fwrite(STDOUT, "\n".json_encode(['sample' => $name, 'photos' => $count, 'available' => $available, 'pages' => $pages,
                'pdf_bytes' => strlen($bytes), 'prepare_ms' => round($prepareMs), 'render_ms' => round((hrtime(true) - $start) / 1e6),
                'peak_php_bytes' => memory_get_peak_usage(true), 'normalized_bytes' => $result['bytes'], 'normalized_pixels' => $result['pixels'], 'workspace_sampled_peak_bytes' => $peakWorkspace], JSON_THROW_ON_ERROR).PHP_EOL);
            if (getenv('S584_KEEP_PDF_SAMPLES') === '1') {
                $dir = storage_path('app/private/pdf-photo-samples');
                File::ensureDirectoryExists($dir);
                File::put($dir.'/'.$name.'.pdf', $bytes);
            }
        } finally {
            unset($pdf, $dompdf);
            $workspace->cleanup();
        }
        $this->assertDirectoryDoesNotExist($workspace->path);
        $this->assertSame($originalHashes, $this->hashes());
        $this->assertSame($businessRecords, $this->snapshot());
        Queue::assertNothingPushed();
    }
}
