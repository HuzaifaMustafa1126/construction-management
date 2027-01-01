<?php

namespace Tests\Feature\Api\V1;

use App\Services\DailySiteReportPdfIcons;
use App\Services\DailySiteReportPdfPageNumbers;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class DailySiteReportPdfRenderingTest extends TestCase
{
    public function test_restricted_renderer_produces_a_synthetic_a4_pdf_with_local_images(): void
    {
        $this->assertTrue(extension_loaded('gd'));
        $this->assertTrue(extension_loaded('exif'));
        $this->assertTrue(extension_loaded('fileinfo'));
        foreach (['JPEG Support', 'PNG Support', 'WebP Support'] as $codec) {
            $this->assertTrue(gd_info()[$codec], $codec);
        }
        $this->assertFalse(config('site_photos.derivatives_enabled'));
        $root = storage_path('app/private/daily-report-pdf');
        $workspace = $root.'/'.bin2hex(random_bytes(12));
        $outside = storage_path('app/private/outside-'.bin2hex(random_bytes(12)).'.txt');
        File::ensureDirectoryExists($workspace);
        File::put($outside, 'Isolated synthetic file outside the renderer workspace.');

        try {
            $base = app('dompdf')->getOptions();
            $this->assertFalse($base->getIsRemoteEnabled());
            $this->assertFalse($base->getIsPhpEnabled());
            $this->assertFalse($base->getIsJavascriptEnabled());
            $this->assertSame(['file://'], array_keys($base->getAllowedProtocols()));
            $this->assertSame([base_path('vendor/dompdf/dompdf/lib/fonts')], $base->getChroot());
            $this->assertSame($root, $base->getTempDir());
            $this->assertSame($root, $base->getFontDir());
            $this->assertSame($root, $base->getFontCache());
            $this->assertFalse($base->validateRemoteUri('https://invalid.example/never-fetch')[0]);
            $this->assertFalse($base->validateLocalUri('file://'.$outside)[0]);

            foreach ([['jpeg', 8, 9], ['png', 10, 11], ['webp', 12, 13]] as [$codec, $width, $height]) {
                $image = imagecreatetruecolor($width, $height);
                imagefill($image, 0, 0, imagecolorallocate($image, 40, 110, 190));
                $encode = 'image'.$codec;
                $this->assertTrue($encode($image, $workspace.'/image.'.$codec), $codec);
            }

            // Reproduce the proposed per-export restriction without a production renderer.
            config([
                'dompdf.public_path' => $workspace,
                'dompdf.options.chroot' => [$workspace, base_path('vendor/dompdf/dompdf/lib/fonts')],
                'dompdf.options.temp_dir' => $workspace,
                'dompdf.options.font_dir' => $workspace,
                'dompdf.options.font_cache' => $workspace,
            ]);
            $text = '<b>Literal English café Ω</b>';
            $html = Blade::render(<<<'HTML'
                <html><head><meta charset="UTF-8"></head><body>
                <h1>Synthetic report</h1>
                <p>{{ $text }}</p>
                <table><thead><tr><th>Trade</th><th>Count</th></tr></thead>
                <tbody><tr><td>Mason</td><td>2</td></tr></tbody></table>
                <img src="image.jpeg" width="24">
                <img src="image.png" width="24">
                <img src="image.webp" width="24">
                <script type="text/php">echo 'PDF-PHP-SENTINEL';</script>
                <script type="text/javascript">var pdfSmokeSentinel = true;</script>
                </body></html>
                HTML, ['text' => $text], deleteCachedView: true);
            $this->assertStringContainsString('&lt;b&gt;Literal English café Ω&lt;/b&gt;', $html);
            $pdf = app('dompdf.wrapper')->loadHTML($html);
            $dompdf = $pdf->getDomPDF();
            $this->assertSame(0, $dompdf->getDom()->getElementsByTagName('b')->length);
            $this->assertStringContainsString($text, $dompdf->getDom()->textContent);
            $this->assertTrue($dompdf->getOptions()->validateLocalUri('file://'.$workspace.'/image.webp')[0]);
            $this->assertFalse($dompdf->getOptions()->validateLocalUri('file://'.$outside)[0]);

            ob_start();
            try {
                $bytes = $pdf->output(['compress' => 0]);
            } finally {
                $unexpectedOutput = ob_get_clean();
            }
            $this->assertStringNotContainsString('PDF-PHP-SENTINEL', $unexpectedOutput);
            $this->assertStringStartsWith('%PDF-', $bytes);
            $this->assertMatchesRegularExpression('/startxref\s+(\d+)\s+%%EOF\s*$/', $bytes);
            preg_match('/startxref\s+(\d+)\s+%%EOF\s*$/', $bytes, $xref);
            $this->assertSame('xref', substr($bytes, (int) $xref[1], 4));
            $this->assertStringContainsString('/Type /Catalog', $bytes);
            $this->assertStringContainsString('/Type /Page', $bytes);
            $this->assertMatchesRegularExpression('/\/MediaBox\s*\[\s*0(?:\.0+)?\s+0(?:\.0+)?\s+595\.28\d*\s+841\.89\d*\s*\]/', $bytes);
            $this->assertSame(1, $dompdf->getCanvas()->get_page_count());
            $this->assertEqualsWithDelta(595.28, $dompdf->getCanvas()->get_width(), 0.02);
            $this->assertEqualsWithDelta(841.89, $dompdf->getCanvas()->get_height(), 0.02);
            $this->assertStringContainsString('/ToUnicode', $bytes);
            $this->assertStringContainsString('/FontFile2', $bytes);
            $this->assertStringContainsString(mb_convert_encoding('café Ω', 'UTF-16BE', 'UTF-8'), $bytes);
            $this->assertStringNotContainsString('/JavaScript', $bytes);
            $this->assertStringNotContainsString('PDF-PHP-SENTINEL', $bytes);
            preg_match_all('/\d+\s+0\s+obj\s*(.*?)endobj/s', $bytes, $objects);
            $images = array_filter($objects[1], fn ($object) => str_contains($object, '/Subtype /Image'));
            foreach ([[8, 9], [10, 11], [12, 13]] as [$width, $height]) {
                $this->assertNotEmpty(array_filter($images, fn ($object) => preg_match('/\/Width\s+'.$width.'\b/', $object)
                    && preg_match('/\/Height\s+'.$height.'\b/', $object)), "Missing embedded image {$width}x{$height}");
            }
            File::put($workspace.'/synthetic.pdf', $bytes);
            $this->assertSame(strlen($bytes), filesize($workspace.'/synthetic.pdf'));
        } finally {
            unset($pdf, $dompdf);
            File::deleteDirectory($workspace);
            File::delete($outside);
        }
        $this->assertDirectoryDoesNotExist($workspace);
        $this->assertFileDoesNotExist($outside);
    }

    public function test_printable_internal_and_client_documents_use_the_authorized_projection(): void
    {
        $internal = $this->internalProjection();
        $document = $this->renderReport('standard-internal', $internal);
        foreach ([
            'Daily Site Report', 'Riverview Construction', 'Historical foundation',
            'Historical cement', '1.125', '2.125', '7.50', '15.00', '22.50',
            'Site observations', 'Internal review note', 'Material usage', 'Submission and approval',
        ] as $expected) {
            $this->assertRendered($expected, $document);
        }
        $this->assertStringNotContainsString('123456', $document['text']);

        $client = $this->publicProjection();
        $client['photo_ids'] = [123456];
        $document = $this->renderReport('restricted-client', $client);
        foreach (['Riverview Construction', 'Daily Site Report', 'Work summary', 'Workforce', '3'] as $expected) {
            $this->assertRendered($expected, $document);
        }
        foreach ([
            'Work activities', 'Material usage', 'Man-hours', 'Average hours per worker',
            'Observations', 'Safety notes', 'Visitor notes', 'Submission and approval',
            'Review notes', 'Historical cement', 'Historical foundation', 'Private contact',
            'Internal review note', '123456',
        ] as $restricted) {
            $this->assertStringNotContainsString($restricted, $document['text']);
            $this->assertStringNotContainsString(mb_convert_encoding($restricted, 'UTF-16BE', 'UTF-8'), $document['bytes']);
        }
    }

    public function test_premium_presentation_uses_validated_presets_and_mandatory_fields(): void
    {
        $data = $this->internalProjection();
        $settings = config('document_templates.daily_site_report.defaults');
        $settings['branding']['primary_color'] = '#154F46';
        $settings['branding']['accent_color'] = '#C8993D';
        $settings['header'] = array_replace($settings['header'], [
            'heading' => 'Construction field record', 'subtitle' => 'North bridge development',
            'report_number' => 'compact', 'report_date' => 'long', 'show_company_information' => false,
        ]);
        $settings['formatting'] = array_replace($settings['formatting'], [
            'header_style' => 'panel', 'section_heading' => 'plain', 'spacing' => 'compact', 'progress' => 'text',
        ]);
        $settings['footer'] = ['page_numbering' => 'none', 'text' => 'Engineering division', 'show_company_contacts' => true];
        $data['presentation'] = ['settings' => $settings, 'section_layout' => ['work_summary', 'workforce', 'reported_progress', 'site_conditions']];
        $custom = $this->renderReport('custom-brand', $data);
        foreach (['Construction field record', 'North bridge development', 'Engineering division', '21 December 2026', '#42', 'example@example.test'] as $value) {
            $this->assertRendered($value, $custom);
        }
        $this->assertStringNotContainsString('Private contact address', $custom['text']);
        $this->assertStringContainsString('#154F46', $custom['text']);
        $this->assertStringContainsString('#C8993D', $custom['text']);
        $this->assertStringNotContainsString('<div class="track">', $custom['html']);
        $this->assertLessThan(strpos($custom['text'], 'Weather'), strpos($custom['text'], 'Workforce'));

        $data['presentation']['section_layout'] = ['work_summary'];
        $data['presentation']['settings']['footer']['page_numbering'] = 'page_of_total';
        $data['presentation']['settings']['footer']['show_company_contacts'] = false;
        $minimal = $this->renderReport('mandatory-only', $data);
        $this->assertSame(1, $minimal['pages']);
        foreach (['North bridge works', 'Foundation and utility works', 'Work summary', 'PRJ-001'] as $value) {
            $this->assertRendered($value, $minimal);
        }
        foreach (['Workforce', 'Weather', 'Historical cement', 'example@example.test', 'Report progress'] as $value) {
            $this->assertStringNotContainsString($value, $minimal['text']);
        }
    }

    public function test_optional_sections_and_unknown_hours_remain_distinct_from_recorded_zero(): void
    {
        $empty = $this->internalProjection();
        $empty['company'] = ['name' => 'Riverview Construction'];
        $empty['report']['weather_conditions'] = null;
        $empty['report']['temperature'] = null;
        $empty['report']['progress_percentage'] = null;
        $empty['report']['work_in_progress'] = null;
        $empty['report']['total_workers_present'] = 0;
        $empty['report']['total_man_hours'] = null;
        $empty['workers'] = [];
        $empty['activities'] = [];
        $empty['materials'] = [];
        $document = $this->renderReport('optional-empty', $empty);
        foreach (['No activities recorded.', 'No workforce records.', 'No materials recorded.', 'Not recorded'] as $expected) {
            $this->assertRendered($expected, $document);
        }
        $this->assertStringNotContainsString('Report progress', $document['text']);
        $this->assertStringNotContainsString('°C', $document['text']);
        $this->assertStringNotContainsString('Private contact', $document['text']);

        $unknown = $this->internalProjection();
        $unknown['workers'] = [
            ['worker_type' => 'Unknown trade', 'workers_present' => 2, 'hours' => null, 'man_hours' => null],
            ['worker_type' => 'Recorded zero', 'workers_present' => 1, 'hours' => '0.00', 'man_hours' => '0.00'],
        ];
        $unknown['report']['total_man_hours'] = null;
        $document = $this->renderReport('unknown-hours', $unknown);
        foreach (['Unknown trade', 'Recorded zero', 'Not recorded', '0.00'] as $expected) {
            $this->assertRendered($expected, $document);
        }
        $this->assertStringContainsString('Total man-hours: Not recorded', preg_replace('/\s+/u', ' ', $document['text']));
    }

    public function test_large_report_preserves_rows_long_content_and_repeated_headers(): void
    {
        $data = $this->internalProjection();
        $data['company']['name'] = str_repeat('Riverview Regional Construction Partnership ', 5).'COMPANYEND';
        $data['project']['name'] = str_repeat('North regional infrastructure improvement and rehabilitation ', 4).'PROJECTEND';
        $data['report']['title'] = str_repeat('Comprehensive site progress and coordination report ', 4).'TITLEEND';
        $data['report']['work_completed'] = str_repeat("Concrete placement and inspection were completed. All applicable checks were recorded.\n", 95).'WORKEND';
        $data['report']['general_notes'] = str_repeat("Long narrative observations retained across page boundaries.\n", 90).'NOTESEND';
        $data['activities'] = [];
        $data['materials'] = [];
        $data['workers'] = [];
        for ($i = 1; $i <= 100; $i++) {
            $marker = sprintf('ACTROW-%03d', $i);
            $data['activities'][] = [
                'description' => $marker.' Site survey and inspection',
                'phase_name_snapshot' => 'Historical site preparation', 'task_title_snapshot' => 'Historical task',
                'quantity' => '1.125', 'unit' => 'm', 'progress_percentage' => '25.50',
            ];
            $data['materials'][] = [
                'material_name_snapshot' => sprintf('MATROW-%03d', $i).' '.str_repeat('Construction grade material ', $i === 100 ? 8 : 1),
                'quantity' => '2.125', 'unit_snapshot' => 'bag',
                'notes' => $i === 100 ? str_repeat('Long material notes ', 12).'MATERIALEND' : 'Recorded usage',
            ];
        }
        $data['materials'][98]['notes'] = str_repeat("N\n", 100).'MULTILINEEND';
        $data['activities'][49]['description'] = 'ACTROW-050 '.str_repeat("Detailed continuation of an activity with a long description.\n", 30).'ACTIVITYEND';
        $data['activities'][49]['phase_name_snapshot'] = str_repeat('Historical phase name ', 8).'PHASEEND';
        for ($i = 1; $i <= 50; $i++) {
            $data['workers'][] = [
                'worker_type' => sprintf('TRADE-%02d', $i).' '.str_repeat('Specialist construction team ', $i === 50 ? 5 : 1),
                'workers_present' => 1, 'hours' => '7.50', 'man_hours' => '7.50',
            ];
        }
        $data['report']['total_workers_present'] = 50;
        $data['report']['total_man_hours'] = '375.00';
        $document = $this->renderReport('large-multipage', $data);
        $this->assertGreaterThan(4, $document['pages']);
        for ($i = 1; $i <= 100; $i++) {
            $this->assertRendered(sprintf('ACTROW-%03d', $i), $document);
            $this->assertRendered(sprintf('MATROW-%03d', $i), $document);
        }
        for ($i = 1; $i <= 50; $i++) {
            $this->assertRendered(sprintf('TRADE-%02d', $i), $document);
        }
        foreach (['COMPANYEND', 'PROJECTEND', 'TITLEEND', 'WORKEND', 'NOTESEND', 'ACTIVITYEND', 'PHASEEND', 'MATERIALEND', 'MULTILINEEND', 'Material 99 details', '375.00'] as $marker) {
            $this->assertRendered($marker, $document);
        }
        $this->assertGreaterThan(1, substr_count($document['bytes'], mb_convert_encoding('Trade', 'UTF-16BE', 'UTF-8')));
        $this->assertGreaterThan(1, substr_count($document['bytes'], mb_convert_encoding('Historical material', 'UTF-16BE', 'UTF-8')));
        $this->assertGreaterThan(1, substr_count($document['bytes'], mb_convert_encoding('Activity description', 'UTF-16BE', 'UTF-8')));
    }

    public function test_template_escapes_user_text_and_embeds_representative_unicode(): void
    {
        $data = $this->publicProjection();
        $data['company']['name'] = '<b>Company EscapeMarker</b>';
        $data['report']['title'] = '<script>InjectedMarker</script>';
        $data['report']['work_completed'] = "Unicode café Ω 25.5 °C — 2.125 m³\n<script>LiteralMarker</script>\nاردو رپورٹ — العربية";
        $data['report']['work_in_progress'] = '<img src="https://invalid.example/do-not-fetch">';
        $document = $this->renderReport('unicode-and-escaping', $data);
        foreach (['EscapeMarker', 'InjectedMarker', 'LiteralMarker', 'café', 'Ω', '°C', 'm³'] as $expected) {
            $this->assertRendered($expected, $document);
        }
        $this->assertStringContainsString('<script>InjectedMarker</script>', $document['text']);
        $this->assertStringContainsString('<img src="https://invalid.example/do-not-fetch">', $document['text']);
        $this->assertStringNotContainsString('/JavaScript', $document['bytes']);
    }

    private function renderReport(string $name, array $data): array
    {
        $workspace = storage_path('app/private/daily-report-pdf/'.bin2hex(random_bytes(12)));
        File::ensureDirectoryExists($workspace);
        try {
            config([
                'dompdf.public_path' => $workspace,
                'dompdf.options.chroot' => [$workspace, base_path('vendor/dompdf/dompdf/lib/fonts')],
                'dompdf.options.temp_dir' => $workspace,
                'dompdf.options.font_dir' => $workspace,
                'dompdf.options.font_cache' => $workspace,
            ]);
            memory_reset_peak_usage();
            $start = hrtime(true);
            $pdf = app('dompdf.wrapper')->loadView('pdf.daily-site-report', $data)->setPaper('a4', 'portrait');
            $dompdf = $pdf->getDomPDF();
            $dom = $dompdf->getDom();
            $text = $dom->textContent;
            $this->assertSame(0, $dom->getElementsByTagName('script')->length);
            $this->assertSame(0, $dom->getElementsByTagName('img')->length);
            DailySiteReportPdfIcons::register($pdf->getDomPDF());
            $pdf->render();
            DailySiteReportPdfPageNumbers::apply($dompdf, $data['presentation'] ?? null);
            $bytes = $pdf->output(['compress' => 0]);
            $pages = $dompdf->getCanvas()->get_page_count();
            $metrics = [
                'sample' => $name, 'pages' => $pages, 'bytes' => strlen($bytes),
                'milliseconds' => round((hrtime(true) - $start) / 1e6), 'peak_php_bytes' => memory_get_peak_usage(true),
                'activities' => count($data['activities'] ?? []), 'materials' => count($data['materials'] ?? []),
                'workers' => count($data['workers']),
            ];
            $this->assertStringStartsWith('%PDF-', $bytes);
            $this->assertMatchesRegularExpression('/startxref\s+(\d+)\s+%%EOF\s*$/', $bytes);
            preg_match('/startxref\s+(\d+)\s+%%EOF\s*$/', $bytes, $xref);
            $this->assertSame('xref', substr($bytes, (int) $xref[1], 4));
            $this->assertMatchesRegularExpression('/\/MediaBox\s*\[\s*0(?:\.0+)?\s+0(?:\.0+)?\s+595\.28\d*\s+841\.89\d*\s*\]/', $bytes);
            $this->assertGreaterThan(0, $pages);
            $this->assertLessThanOrEqual(config('daily_site_report_pdf.limits.pdf_bytes'), strlen($bytes));
            for ($page = 1; $page <= $pages; $page++) {
                $label = mb_convert_encoding("Page {$page} of {$pages}", 'UTF-16BE', 'UTF-8');
                $this->assertSame(($data['presentation']['settings']['footer']['page_numbering'] ?? 'page_of_total') !== 'none',
                    str_contains($bytes, $label), "Page numbering mismatch on page {$page}");

            }
            fwrite(STDOUT, "\n".json_encode($metrics, JSON_THROW_ON_ERROR).PHP_EOL);
            if (getenv('S583_KEEP_PDF_SAMPLES') === '1') {
                $samples = storage_path('app/private/pdf-layout-samples');
                File::ensureDirectoryExists($samples);
                File::put($samples.'/'.$name.'.pdf', $bytes);
            }

            return compact('bytes', 'text', 'pages') + ['html' => $dom->saveHTML()];
        } finally {
            unset($pdf, $dompdf);
            File::deleteDirectory($workspace);
        }
    }

    private function assertRendered(string $value, array $document): void
    {
        $this->assertStringContainsString(mb_convert_encoding($value, 'UTF-16BE', 'UTF-8'), $document['bytes'], "PDF text missing: {$value}");
    }

    private function publicProjection(): array
    {
        return [
            'company' => ['name' => 'Riverview Construction'],
            'project' => ['name' => 'North bridge works', 'code' => 'PRJ-001'],
            'report' => [
                'id' => 42, 'title' => 'Foundation and utility works', 'report_date' => '2026-12-21',
                'weather_conditions' => 'Clear', 'temperature' => '25.5', 'status' => 'approved',
                'work_completed' => "Foundation inspection completed.\nConcrete placement recorded.",
                'work_in_progress' => 'Utility trench preparation', 'total_workers_present' => 3, 'progress_percentage' => 25,
            ],
            'workers' => [['worker_type' => 'mason', 'workers_present' => 2], ['worker_type' => 'helper', 'workers_present' => 1]],
        ];
    }

    private function internalProjection(): array
    {
        $data = $this->publicProjection();
        $data['company'] += ['address' => 'Private contact address', 'city' => 'Sample City', 'country' => 'Pakistan', 'phone' => '000-000-0000', 'email' => 'example@example.test'];
        $data['report'] += [
            'total_man_hours' => '22.50', 'issues' => 'Site observations', 'delays' => null, 'delay_reason' => null,
            'general_notes' => 'Site housekeeping checked', 'safety_notes' => 'PPE checked', 'visitor_notes' => 'Inspection visit',
            'creator_name' => 'Synthetic originator', 'submitter_name' => 'Synthetic submitter',
            'submitted_at' => '2026-12-21T09:00:00.000000Z', 'reviewer_name' => 'Synthetic reviewer',
            'reviewed_at' => '2026-12-21T10:00:00.000000Z', 'review_notes' => 'Internal review note',
        ];
        $data['workers'][0] += ['hours' => '7.50', 'man_hours' => '15.00'];
        $data['workers'][1] += ['hours' => '7.50', 'man_hours' => '7.50'];
        $data['activities'] = [[
            'description' => 'Historical foundation', 'phase_name_snapshot' => 'Foundation works',
            'task_title_snapshot' => 'Concrete placement', 'quantity' => '1.125', 'unit' => 'm³', 'progress_percentage' => '25.50',
        ]];
        $data['materials'] = [['material_name_snapshot' => 'Historical cement', 'quantity' => '2.125', 'unit_snapshot' => 'bag', 'notes' => 'Recorded usage']];
        $data['photo_ids'] = [123456];

        return $data;
    }
}
