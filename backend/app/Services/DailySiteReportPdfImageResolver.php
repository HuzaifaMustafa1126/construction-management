<?php

namespace App\Services;

use App\Models\SitePhoto;
use App\Models\SitePhotoDerivative;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Throwable;

class DailySiteReportPdfImageResolver
{
    private const UNAVAILABLE = [
        'source_missing', 'source_unreadable', 'source_size_exceeded', 'invalid_image',
        'unsupported_format', 'dimension_limit_exceeded', 'pixel_limit_exceeded',
        'unsupported_animation', 'decode_failed',
    ];

    public function __construct(
        private readonly DailySiteReportPdfAuthorization $authorization,
        private readonly DailySiteReportPdfData $data,
        private readonly SitePhotoImageProcessor $processor,
    ) {}

    /**
     * Only call with the server-created projection's photo_ids (null when omitted).
     * On success the caller owns the workspace, including renderer files, and must
     * clean it in finally. Reauthorize the entire export again before delivery.
     * Conflicts are 409, resource limits 422, capability/storage failures 503.
     * Unexpected database and infrastructure exceptions propagate.
     *
     * @return array{workspace: DailySiteReportPdfWorkspace, photos: array, bytes: int, pixels: int}
     */
    public function prepare(User $actor, int $projectId, int $reportId, ?array $photoIds): array
    {
        $snapshot = $this->snapshot($actor, $projectId, $reportId, $photoIds);
        $workspace = new DailySiteReportPdfWorkspace;
        try {
            $result = $this->prepareSnapshot($snapshot, $workspace->path);
            abort_unless($snapshot === $this->snapshot($actor, $projectId, $reportId, $photoIds), 409, 'Photograph selection changed. Refresh the report.');

            return ['workspace' => $workspace] + $result;
        } catch (Throwable $exception) {
            $workspace->cleanup();
            throw $exception;
        }
    }

    /** Capture only authorized source identity and rendering metadata on the writer. */
    public function snapshot(User $actor, int $projectId, int $reportId, ?array $photoIds): array
    {
        $photos = $this->selection($actor, $projectId, $reportId, $photoIds);
        $hasDerivatives = $photos->isNotEmpty() && Schema::hasTable('site_photo_derivatives');
        $previews = $hasDerivatives ? SitePhotoDerivative::query()->useWritePdo()
            ->whereIn('site_photo_id', $photos->pluck('id'))
            ->where('variant', SitePhotoDerivative::VARIANT_PREVIEW)
            ->where('processing_version', SitePhotoDerivative::PROCESSING_VERSION)
            ->get()->keyBy('site_photo_id') : collect();

        return $photos->map(fn (SitePhoto $photo) => [
            'photo' => array_intersect_key($photo->getAttributes(), array_flip([
                'id', 'company_id', 'project_id', 'daily_site_report_id', 'caption', 'photo_date',
                'stored_filename', 'storage_disk', 'storage_path', 'mime_type', 'file_size',
                'approval_status', 'is_client_visible', 'updated_at',
            ])),
            'preview' => $previews->get($photo->id)?->getAttributes(),
        ])->all();
    }

    /** Trusted snapshot only. No database or authorization work in the child. */
    public function prepareSnapshot(array $snapshot, string $workspace): array
    {
        if ($snapshot !== []) {
            $this->requireCodecs();
        }
        abort_if(count($snapshot) > config('daily_site_report_pdf.limits.photos'), 422, 'The report exceeds the PDF photo limit.');
        $descriptors = [];
        $bytes = 0;
        $pixels = 0;
        foreach ($snapshot as $entry) {
            if (isset($entry['sample'])) {
                $file = DailySiteReportSample::path($entry['sample']);
                abort_unless(is_file($file) && ! is_link($file) && hash_equals($entry['digest'], hash_file('sha256', $file)), 503);
                $image = $this->prepareSource($file, 'image/jpeg', $workspace);
                abort_unless($image, 503, 'Sample photograph unavailable.');
                $descriptors[] = ['photo_id' => $entry['sample'], 'available' => true] + $entry['photo'] + $image;
            } else {
                $photo = (new SitePhoto)->newFromBuilder($entry['photo']);
                $preview = $entry['preview'] === null ? null : (new SitePhotoDerivative)->newFromBuilder($entry['preview']);
                $image = $this->normalize($photo, $preview, $workspace);
                $descriptors[] = [
                    'photo_id' => $photo->id, 'available' => $image !== null,
                    'caption' => $photo->caption, 'photo_date' => $photo->photo_date?->format('Y-m-d'),
                ] + ($image ?? []);
            }
            if ($image !== null) {
                $bytes += $image['size_bytes'];
                $pixels += $image['width'] * $image['height'];
                abort_if($pixels > config('daily_site_report_pdf.limits.normalized_pixels')
                    || $bytes > config('daily_site_report_pdf.limits.normalized_bytes')
                    || $bytes > config('daily_site_report_pdf.limits.workspace_bytes'), 422, 'The report exceeds the PDF image budget.');
            }
        }

        return ['photos' => $descriptors, 'bytes' => $bytes, 'pixels' => $pixels];
    }

    private function selection(User $actor, int $projectId, int $reportId, ?array $photoIds): Collection
    {
        $current = User::query()->useWritePdo()->find($actor->id);
        abort_unless($current, 403, 'Account access is unavailable.');
        $report = $this->authorization->authorize($current, $projectId, $reportId);
        $allowed = $current->can('photos.view');
        $photos = $allowed ? $this->data->authorizedPhotos($current, $report) : collect();
        abort_unless(($allowed ? $photos->pluck('id')->all() : null) === $photoIds, 409, 'Photograph selection changed. Refresh the report.');

        return $photos;
    }

    private function requireCodecs(): void
    {
        abort_unless(extension_loaded('gd') && extension_loaded('fileinfo') && extension_loaded('exif'), 503, 'PDF image processing is unavailable.');
        $codecs = gd_info();
        abort_unless(($codecs['JPEG Support'] ?? false) && ($codecs['PNG Support'] ?? false) && ($codecs['WebP Support'] ?? false), 503, 'PDF image processing is unavailable.');
    }

    private function normalize(SitePhoto $photo, ?SitePhotoDerivative $preview, string $workspace): ?array
    {
        if ($preview && $preview->size_bytes <= config('daily_site_report_pdf.limits.original_bytes')
            && SitePhotoDerivativeFiles::ready($photo, $preview)) {
            $image = $this->prepareSource(SitePhotoDerivativeFiles::privatePath($preview->path), 'image/webp', $workspace);
            if ($image !== null) {
                return $image;
            }
        }

        $relative = SitePhotoDerivativeFiles::originalPath($photo);

        return $this->prepareSource($relative === null ? null : SitePhotoDerivativeFiles::privatePath($relative), $photo->mime_type, $workspace);
    }

    private function prepareSource(?string $path, string $mime, string $workspace): ?array
    {
        if ($path === null || ! is_file($path) || ! is_readable($path)) {
            return null;
        }
        clearstatcache(true, $path);
        $size = @filesize($path);
        if ($size === false || $size < 1 || $size > config('daily_site_report_pdf.limits.original_bytes')) {
            return null;
        }
        $header = @getimagesize($path);
        if ($header === false || $header['mime'] !== $mime || ! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)
            || min($header[0], $header[1]) < 1 || max($header[0], $header[1]) > config('daily_site_report_pdf.limits.original_edge')
            || config('daily_site_report_pdf.limits.original_pixels') < $header[0] * $header[1]) {
            return null;
        }

        // Reuse the established bounded decoder, EXIF correction, alpha-preserving
        // resample and output validation. JPEG/PNG avoids renderer WebP conversion.
        $image = $this->processor->preparePdf($path, $workspace);
        if (isset($image['failure_code'])) {
            abort_unless(in_array($image['failure_code'], self::UNAVAILABLE, true), 503, 'PDF image processing is unavailable.');

            return null;
        }
        abort_if(max($image['width'], $image['height']) > config('daily_site_report_pdf.limits.embedded_image_edge'), 422, 'The report exceeds the PDF image budget.');

        return array_intersect_key($image, array_flip(['path', 'mime_type', 'width', 'height', 'size_bytes']));
    }
}
