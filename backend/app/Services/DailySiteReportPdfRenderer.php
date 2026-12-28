<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class DailySiteReportPdfRenderer
{
    public function __construct(
        private readonly DailySiteReportPdfAuthorization $authorization,
        private readonly DailySiteReportPdfData $data,
        private readonly DailySiteReportPdfImageResolver $images,
        private readonly DailySiteReportPdfProcess $process,
        private readonly CompanyDocumentSettingsService $settings,
    ) {}

    public function render(User $actor, int $projectId, int $reportId): array
    {
        $started = hrtime(true);
        $limits = config('daily_site_report_pdf.limits');
        $deadline = $started + (int) ($limits['deadline_seconds'] * 1e9);
        $snapshot = $this->snapshot($actor, $projectId, $reportId);
        abort_unless(DailySiteReportPdfProcess::available(), 503, 'PDF export is unavailable.');
        $text = $this->textBytes($snapshot['data']);
        foreach ($snapshot['images'] as $entry) {
            $text += $this->textBytes([$entry['photo']['caption'], $entry['photo']['photo_date']]);
        }
        abort_if($text > $limits['text_bytes'], 422, 'The report exceeds the PDF text limit.');
        $fingerprint = $this->fingerprint($snapshot);
        $workspace = new DailySiteReportPdfWorkspace;
        $lock = null;
        try {
            // One export at a time for processes sharing this private filesystem.
            $lockPath = dirname($workspace->path).DIRECTORY_SEPARATOR.'.renderer.lock';
            abort_if(is_link($lockPath), 503, 'PDF renderer is unavailable.');
            $lock = @fopen($lockPath, 'c+b');
            abort_unless(is_resource($lock) && SitePhotoDerivativeFiles::privatePath('daily-report-pdf/.renderer.lock') === $lockPath, 503, 'PDF renderer is unavailable.');
            abort_unless(flock($lock, LOCK_EX | LOCK_NB), 429, 'Another PDF export is in progress.', ['Retry-After' => '5']);

            $manifest = json_encode(['data' => $snapshot['data'], 'images' => $snapshot['images'], 'presentation' => $snapshot['presentation'], 'limits' => $limits,
                'local_root' => Storage::disk('local')->path('')], JSON_THROW_ON_ERROR);
            abort_if(strlen($manifest) > $limits['workspace_bytes'], 422, 'The report exceeds the PDF workspace limit.');
            DailySiteReportPdfWorkspace::writeNewFile($workspace->path.DIRECTORY_SEPARATOR.'input.json', $manifest);
            $manifestDigest = hash('sha256', $manifest);
            unset($manifest);
            $dataMs = (hrtime(true) - $started) / 1e6;
            abort_if(hrtime(true) >= $deadline, 503, 'PDF rendering deadline exceeded.');
            $metrics = $this->process->run($workspace->path, $deadline, $manifestDigest);
            abort_if(DailySiteReportPdfWorkspace::bytes($workspace->path) > $limits['workspace_bytes'], 422, 'The report exceeds the PDF workspace limit.');
            $path = $workspace->path.DIRECTORY_SEPARATOR.'report.pdf';
            abort_unless(realpath($path) === $path && is_file($path), 503, 'PDF output is unavailable.');
            $size = @filesize($path);
            abort_unless(is_int($size) && $size > 0, 503, 'PDF output is unavailable.');
            abort_if($size > $limits['pdf_bytes'] || memory_get_usage(true) + $size > $limits['memory_bytes'], 422, 'The report exceeds the PDF output limit.');
            $bytes = @file_get_contents($path, length: $limits['pdf_bytes'] + 1);
            abort_unless(is_string($bytes) && strlen($bytes) === $size
                && hash_equals($metrics['pdf_digest'] ?? '', hash('sha256', $bytes)) && str_starts_with($bytes, '%PDF-')
                && preg_match('/startxref\s+(\d+)\s+%%EOF\s*\z/', $bytes, $xref)
                && substr($bytes, (int) $xref[1], 4) === 'xref' && str_contains($bytes, '/Type /Catalog'), 503, 'PDF output is invalid.');

            $date = $snapshot['data']['report']['report_date'];
            abort_unless(is_string($date) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date), 503, 'PDF report date is invalid.');
        } finally {
            try {
                $workspace->cleanup();
            } finally {
                if (is_resource($lock)) {
                    fclose($lock);
                }
            }
        }

        // Keep the final writer read as close to response creation as possible,
        // after the child and all temporary files have been cleaned up.
        try {
            $current = $this->snapshot($actor, $projectId, $reportId);
        } catch (HttpExceptionInterface $exception) {
            abort_if($exception->getStatusCode() === 422, 409, 'The report changed. Refresh the report.');
            throw $exception;
        }
        abort_unless(hash_equals($fingerprint, $this->fingerprint($current)), 409, 'The report changed. Refresh the report.');
        abort_if(hrtime(true) >= $deadline, 503, 'PDF rendering deadline exceeded.');

        return ['bytes' => $bytes, 'filename' => "daily-site-report-{$reportId}-{$date}.pdf", 'metrics' => $metrics + ['data_ms' => $dataMs, 'total_ms' => (hrtime(true) - $started) / 1e6]];
    }

    private function snapshot(User $actor, int $projectId, int $reportId): array
    {
        return DB::transaction(function () use ($actor, $projectId, $reportId): array {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $current = User::query()->useWritePdo()->find($actor->id);
            abort_unless($current, 403, 'Account access is unavailable.');
            $report = $this->authorization->authorize($current, $projectId, $reportId);
            $data = $this->data->build($current, $projectId, $reportId, includePhotoIds: false);
            $client = $current->hasRole('client');
            $presentation = $this->settings->forAuthorizedReport((int) $report->company_id, $client);

            $sections = array_column($presentation['settings']['sections'], 'visible', 'id');
            $presentation['section_layout'] = array_keys($sections) === config('document_templates.daily_site_report.section_order')
                && ! in_array(false, $sections, true)
                ? DailySiteReportPdfData::DEFAULT_SECTION_LAYOUT
                : ['work_summary', ...array_keys(array_filter($sections))];

            foreach ([
                'site_conditions' => ['weather_conditions', 'temperature'],
                'reported_progress' => ['progress_percentage'],
                'workforce' => ['total_workers_present', 'total_man_hours'],
                'issues_and_delays' => ['issues', 'delays', 'delay_reason'],
                'general_notes' => ['general_notes'],
                'safety_notes' => ['safety_notes'],
                'visitor_notes' => ['visitor_notes'],
                'review_information' => ['creator_name', 'submitter_name', 'submitted_at', 'reviewer_name', 'reviewed_at', 'review_notes'],
            ] as $section => $fields) {
                if (! $sections[$section]) {
                    $data['report'] = array_diff_key($data['report'], array_flip($fields));
                }
            }
            foreach (['workforce' => 'workers', 'work_activities' => 'activities', 'materials' => 'materials'] as $section => $field) {
                if (! $sections[$section]) {
                    unset($data[$field]);
                }
            }

            $images = [];
            if ($sections['site_photographs'] && $current->can('photos.view')) {
                $photoIds = $this->data->authorizedPhotos($current, $report)->pluck('id')->all();
                $images = $this->images->snapshot($current, $projectId, $reportId, $photoIds);
            }

            return ['data' => $data, 'client' => $client, 'published' => $report->is_client_visible,
                'presentation' => $presentation, 'images' => $images];
        });
    }

    private function fingerprint(array $snapshot): string
    {
        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    private function textBytes(array $data): int
    {
        $bytes = 0;
        array_walk_recursive($data, static function ($value) use (&$bytes): void {
            if (is_string($value)) {
                abort_unless(mb_check_encoding($value, 'UTF-8'), 422, 'The report contains invalid text.');
                $bytes += strlen($value);
            }
        });

        return $bytes;
    }
}
