<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\BatchStoreSitePhotoRequest;
use App\Http\Requests\Api\V1\ListSitePhotosRequest;
use App\Http\Requests\Api\V1\ReviewSitePhotoRequest;
use App\Http\Requests\Api\V1\StoreSitePhotoRequest;
use App\Http\Requests\Api\V1\UpdateSitePhotoRequest;
use App\Http\Requests\Api\V1\UpdateSitePhotoVisibilityRequest;
use App\Http\Resources\Api\V1\SitePhotoResource;
use App\Jobs\GenerateSitePhotoDerivatives;
use App\Models\DailySiteReport;
use App\Models\Project;
use App\Models\SitePhoto;
use App\Models\SitePhotoDerivative;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use League\Flysystem\FilesystemException;
use RuntimeException;
use stdClass;
use Throwable;

class SitePhotoController extends Controller
{
    private const DISK = 'local';

    private const DERIVATIVE_EDGES = [
        SitePhotoDerivative::VARIANT_THUMBNAIL => 400,
        SitePhotoDerivative::VARIANT_PREVIEW => 1600,
    ];

    public function index(ListSitePhotosRequest $request, TenantContext $tenant, int $id): JsonResponse
    {
        $project = $this->project($request, $tenant, $id);
        if (! $project) {
            return $this->notFound();
        }
        if (! $request->user()->can('photos.view')) {
            return $this->forbidden();
        }
        $v = $request->validated();
        $query = SitePhoto::query()->forCompany($tenant->companyId())->where('project_id', $project->id)->with('uploader:id,name');
        if ($request->user()->hasRole('client')) {
            $query->where('approval_status', 'approved')->where('is_client_visible', true);
        }
        if ($search = $v['search'] ?? null) {
            $query->where('caption', 'like', "%{$search}%");
        }
        if ($date = $v['date'] ?? null) {
            $query->whereDate('photo_date', $date);
        }
        if ($from = $v['date_from'] ?? null) {
            $query->whereDate('photo_date', '>=', $from);
        }
        if ($to = $v['date_to'] ?? null) {
            $query->whereDate('photo_date', '<=', $to);
        }
        if ($category = $v['time_category'] ?? null) {
            $query->where('time_category', $category);
        }
        if (! $request->user()->hasRole('client') && ($status = $v['approval_status'] ?? null)) {
            $query->where('approval_status', $status);
        }
        $page = $query->orderBy($v['sort'] ?? 'photo_date', $v['direction'] ?? 'desc')->paginate($v['per_page'] ?? 15)->withQueryString();

        return response()->json(['data' => SitePhotoResource::collection($page->items()), 'meta' => [
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    public function store(StoreSitePhotoRequest $request, TenantContext $tenant, int $id): JsonResponse
    {
        $project = $this->project($request, $tenant, $id);
        if (! $project) {
            return $this->notFound();
        }
        if (! $request->user()->can('photos.create') || ! $request->user()->can('create', [SitePhoto::class, $project])) {
            return $this->forbidden();
        }
        $stored = [];
        try {
            $photo = DB::transaction(function () use ($request, $tenant, $project, &$stored): SitePhoto {
                $photo = $this->persist($request->file('photo'), $request->safe()->except(['photo']), $tenant->companyId(), $project->id, $request->user()->id, $stored);
                $this->log($request, $photo, 'site_photo.uploaded', ['caption' => $photo->caption, 'photo_date' => $photo->photo_date?->format('Y-m-d'), 'time_category' => $photo->time_category]);
                GenerateSitePhotoDerivatives::scheduleUploads([$photo]);

                return $photo;
            });
        } catch (Throwable $e) {
            $this->cleanupFailedUpload($stored, $tenant->companyId(), $project->id);

            throw new RuntimeException('The site photo upload could not be completed.', previous: $e);
        }

        return response()->json(['data' => new SitePhotoResource($this->load($photo)), 'message' => 'Site photo uploaded successfully.'], 201);
    }

    public function batch(BatchStoreSitePhotoRequest $request, TenantContext $tenant, int $id): JsonResponse
    {
        $project = $this->project($request, $tenant, $id);
        if (! $project) {
            return $this->notFound();
        }
        if (! $request->user()->can('photos.create') || ! $request->user()->can('create', [SitePhoto::class, $project])) {
            return $this->forbidden();
        }
        $stored = [];
        try {
            $photos = DB::transaction(function () use ($request, $tenant, $project, &$stored) {
                $metadata = Arr::except($request->validated(), 'photos');
                $photos = collect();
                foreach ($request->file('photos') as $file) {
                    $photos->push($this->persist($file, $metadata, $tenant->companyId(), $project->id, $request->user()->id, $stored));
                }
                activity('site_photos')->causedBy($request->user())->event('site_photo.batch_uploaded')->withProperties([
                    'company_id' => $tenant->companyId(), 'project_id' => $project->id, 'photo_ids' => $photos->pluck('id')->all(), 'count' => $photos->count(),
                ])->log('site_photo.batch_uploaded');
                GenerateSitePhotoDerivatives::scheduleUploads($photos);

                return $photos;
            });
        } catch (Throwable $e) {
            $this->cleanupFailedUpload($stored, $tenant->companyId(), $project->id);

            throw new RuntimeException('The site photo upload could not be completed.', previous: $e);
        }
        $photos->each->load('uploader:id,name');

        return response()->json(['data' => SitePhotoResource::collection($photos), 'message' => 'Site photos uploaded successfully.'], 201);
    }

    public function show(Request $request, TenantContext $tenant, int $id, int $photoId): JsonResponse
    {
        if (! $request->user()->can('photos.view')) {
            return $this->forbidden();
        }
        $photo = $this->photo($request, $tenant, $id, $photoId);

        return $photo ? response()->json(['data' => new SitePhotoResource($this->load($photo))]) : $this->notFound();
    }

    public function file(Request $request, TenantContext $tenant, int $id, int $photoId)
    {
        $photo = $this->photoForFile($request, $tenant, $id, $photoId);

        return $photo ? $this->originalFile($photo) : $this->notFound();
    }

    public function variantFile(Request $request, TenantContext $tenant, int $id, int $photoId, string $variant)
    {
        if (! isset(self::DERIVATIVE_EDGES[$variant])) {
            return $this->notFound();
        }
        $photo = $this->photoForFile($request, $tenant, $id, $photoId);
        if (! $photo) {
            return $this->notFound();
        }

        $derivative = $this->findDerivative($photo, $variant);
        if ($derivative && $this->validDerivative($photo, $derivative)) {
            $stream = $this->openFile($photo, $derivative->path);
            if (is_resource($stream)) {
                $size = fstat($stream)['size'] ?? null;
                if ($size === $derivative->size_bytes) {
                    return $this->streamFile($stream, 'image/webp', $size, "site-photo-{$photo->id}-{$variant}.webp", $variant);
                }
                fclose($stream);
            }
        }

        return $this->originalFile($photo, fallback: true);
    }

    private function photoForFile(Request $request, TenantContext $tenant, int $id, int $photoId): ?SitePhoto
    {
        return $request->user()->can('photos.view') ? $this->photo($request, $tenant, $id, $photoId) : null;
    }

    private function findDerivative(SitePhoto $photo, string $variant): ?SitePhotoDerivative
    {
        try {
            return $photo->derivatives()->where('variant', $variant)
                ->where('status', SitePhotoDerivative::STATUS_READY)
                ->where('processing_version', SitePhotoDerivative::PROCESSING_VERSION)
                ->first();
        } catch (QueryException $exception) {
            $error = $exception->errorInfo ?? [];
            $message = $error[2] ?? '';
            $missingMariaDbTable = ($error[0] ?? null) === '42S02' && (int) ($error[1] ?? 0) === 1146
                && preg_match("/\\ATable '[^']+\\.site_photo_derivatives' doesn't exist\\z/i", $message);
            $missingSqliteTable = ($error[0] ?? null) === 'HY000' && (int) ($error[1] ?? 0) === 1
                && $message === 'no such table: site_photo_derivatives';
            if ($missingMariaDbTable || $missingSqliteTable) {
                return null;
            }

            throw $exception;
        }
    }

    private function validDerivative(SitePhoto $photo, SitePhotoDerivative $derivative): bool
    {
        $edge = self::DERIVATIVE_EDGES[$derivative->variant];
        $directory = "companies/{$photo->company_id}/projects/{$photo->project_id}/site-photos/derivatives/{$photo->id}/{$derivative->processing_version}/";
        if ($derivative->disk !== self::DISK || $derivative->mime_type !== 'image/webp'
            || $derivative->size_bytes < 1 || min($derivative->width, $derivative->height) < 1
            || max($derivative->width, $derivative->height) > $edge || ! is_string($derivative->path)
            || ! preg_match('~\A'.preg_quote($directory, '~').'[0-9a-f]{32}\.webp\z~', $derivative->path)) {
            return false;
        }

        $disk = Storage::disk(self::DISK);
        $root = realpath($disk->path(''));
        $file = realpath($disk->path($derivative->path));
        if ($root === false || $file !== rtrim($root, '/\\').DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $derivative->path)
            || ! is_file($file) || ! is_readable($file)) {
            return false;
        }
        $header = @getimagesize($file);

        return $header !== false && [$header[0], $header[1], $header[2]] === [$derivative->width, $derivative->height, IMAGETYPE_WEBP];
    }

    private function originalFile(SitePhoto $photo, bool $fallback = false)
    {
        if ($photo->storage_disk !== self::DISK || ! is_resource($stream = $this->openFile($photo, $photo->storage_path))) {
            return $this->notFound();
        }
        $extension = match ($photo->mime_type) {
            'image/jpeg' => 'jpg','image/png' => 'png','image/webp' => 'webp',default => 'img'
        };

        $size = $fallback ? (fstat($stream)['size'] ?? $photo->file_size) : $photo->file_size;

        return $this->streamFile($stream, $photo->mime_type, $size, "site-photo-{$photo->id}.{$extension}", $fallback ? 'original' : null);
    }

    /** @return resource|null */
    private function openFile(SitePhoto $photo, string $path)
    {
        try {
            $disk = Storage::disk(self::DISK);
            if (! $disk->fileExists($path)) {
                return null;
            }
            $stream = $disk->readStream($path);
            if (is_resource($stream)) {
                return $stream;
            }
        } catch (FilesystemException) {
            // The file may disappear between lookup and opening.
        }
        rescue(fn () => Log::warning('Site photo stream could not be opened.', ['photo_id' => $photo->id]), report: false);

        return null;
    }

    /** @param resource $stream */
    private function streamFile($stream, string $mime, int $size, string $filename, ?string $variant = null)
    {
        $headers = [
            'Content-Type' => $mime, 'Content-Length' => (string) $size,
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ];
        if ($variant !== null) {
            $headers['X-Site-Photo-Variant'] = $variant;
        }

        return response()->stream(function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, $headers);
    }

    public function update(UpdateSitePhotoRequest $request, TenantContext $tenant, int $id, int $photoId): JsonResponse
    {
        return $this->mutatePhoto($request, $tenant, $id, $photoId, function (SitePhoto $photo) use ($request): JsonResponse {
            if (! $request->user()->can('photos.update') || ! $request->user()->can('update', $photo)) {
                return $this->forbidden();
            }
            $before = $photo->only(array_keys($request->validated()));
            $photo->update($request->validated());
            $this->log($request, $photo, 'site_photo.updated', ['before' => $before, 'after' => $photo->only(array_keys($request->validated()))]);

            return response()->json(['data' => new SitePhotoResource($this->load($photo)), 'message' => 'Site photo updated successfully.']);
        });
    }

    public function review(ReviewSitePhotoRequest $request, TenantContext $tenant, int $id, int $photoId): JsonResponse
    {
        return $this->mutatePhoto($request, $tenant, $id, $photoId, function (SitePhoto $photo) use ($request): JsonResponse {
            if (! $request->user()->can('photos.approve') || ! $request->user()->can('review', $photo)) {
                return $this->forbidden();
            }
            if ($photo->approval_status !== 'pending') {
                return $this->transitionError();
            }
            $v = $request->validated();
            $photo->approval_status = $v['action'] === 'approve' ? 'approved' : 'rejected';
            $photo->review_notes = $v['review_notes'] ?? null;
            $photo->reviewed_by = $request->user()->id;
            $photo->reviewed_at = now();
            $photo->is_client_visible = false;
            $photo->save();
            $event = $v['action'] === 'approve' ? 'site_photo.approved' : 'site_photo.rejected';
            $this->log($request, $photo, $event, ['action' => $v['action'], 'review_notes' => $photo->review_notes]);

            return response()->json(['data' => new SitePhotoResource($this->load($photo)), 'message' => 'Site photo reviewed successfully.']);
        });
    }

    public function resubmit(Request $request, TenantContext $tenant, int $id, int $photoId): JsonResponse
    {
        return $this->mutatePhoto($request, $tenant, $id, $photoId, function (SitePhoto $photo) use ($request): JsonResponse {
            if (! $request->user()->can('photos.update') || ! $request->user()->can('resubmit', $photo)) {
                return $this->forbidden();
            }

            $hasBodyFields = $request->request->count() > 0;
            if ($request->isJson()) {
                // Laravel normalizes JSON into an input bag, which loses the distinction between {} and [].
                $body = json_decode($request->getContent());
                $hasBodyFields = json_last_error() === JSON_ERROR_NONE && (! $body instanceof stdClass || get_object_vars($body) !== []);
            }
            if ($hasBodyFields || $request->allFiles() !== []) {
                throw ValidationException::withMessages(['payload' => 'Photo resubmission does not accept fields or files.']);
            }
            if ($photo->approval_status !== 'rejected') {
                throw ValidationException::withMessages(['approval_status' => 'Only rejected photos can be resubmitted.']);
            }

            $auditFields = ['approval_status', 'is_client_visible'];
            $before = $photo->only($auditFields);
            $photo->forceFill([
                'approval_status' => 'pending',
                'reviewed_by' => null,
                'reviewed_at' => null,
                'review_notes' => null,
                'is_client_visible' => false,
            ])->save();
            $this->log($request, $photo, 'site_photo.resubmitted', ['before' => $before, 'after' => $photo->only($auditFields)]);

            return response()->json(['data' => new SitePhotoResource($this->load($photo)), 'message' => 'Photo resubmitted successfully.']);
        });
    }

    public function visibility(UpdateSitePhotoVisibilityRequest $request, TenantContext $tenant, int $id, int $photoId): JsonResponse
    {
        return $this->mutatePhoto($request, $tenant, $id, $photoId, function (SitePhoto $photo) use ($request): JsonResponse {
            if (! $request->user()->can('photos.approve') || ! $request->user()->can('visibility', $photo)) {
                return $this->forbidden();
            }
            $visible = $request->validated('is_client_visible');
            if ($visible && $photo->approval_status !== 'approved') {
                return response()->json(['message' => 'Only approved photos can be made client-visible.', 'errors' => ['is_client_visible' => ['Only approved photos can be made client-visible.']]], 422);
            }
            $before = $photo->is_client_visible;
            $photo->is_client_visible = $visible;
            $photo->save();
            $this->log($request, $photo, 'site_photo.visibility_changed', ['before' => $before, 'after' => $visible]);

            return response()->json(['data' => new SitePhotoResource($this->load($photo)), 'message' => 'Client visibility updated successfully.']);
        });
    }

    public function destroy(Request $request, TenantContext $tenant, int $id, int $photoId): JsonResponse
    {
        return $this->mutatePhoto($request, $tenant, $id, $photoId, function (SitePhoto $photo) use ($request): JsonResponse {
            if (! $request->user()->can('photos.delete') || ! $request->user()->can('delete', $photo)) {
                return $this->forbidden();
            }
            $this->log($request, $photo, 'site_photo.deleted', ['file_retained' => true]);
            $photo->delete();

            return response()->json(['message' => 'Site photo deleted successfully.']);
        });
    }

    public function reportPhotos(Request $request, TenantContext $tenant, int $id, int $reportId): JsonResponse
    {
        $project = $this->project($request, $tenant, $id);
        if (! $project) {
            return $this->notFound();
        }
        $report = DailySiteReport::query()->forCompany($tenant->companyId())->where('project_id', $project->id)->find($reportId);
        if (! $report || ! $request->user()->can('daily_reports.view') || ! $request->user()->can('view', $report)) {
            return response()->json(['message' => 'Daily site report not found.'], 404);
        }
        if (! $request->user()->can('photos.view')) {
            return $this->forbidden();
        }
        $query = $report->sitePhotos()->with('uploader:id,name');
        if ($request->user()->hasRole('client')) {
            $query->where('approval_status', 'approved')->where('is_client_visible', true);
        }

        return response()->json(['data' => SitePhotoResource::collection($query->orderByDesc('photo_date')->get())]);
    }

    private function persist(UploadedFile $file, array $metadata, int $companyId, int $projectId, int $userId, array &$stored): SitePhoto
    {
        $mime = $file->getMimeType();
        $extension = match ($mime) {
            'image/jpeg' => 'jpg','image/png' => 'png','image/webp' => 'webp',default => throw new \InvalidArgumentException('Unsupported image type.')
        };
        $name = Str::uuid().'.'.$extension;
        $path = "companies/{$companyId}/projects/{$projectId}/site-photos/{$name}";
        $disk = Storage::disk(self::DISK);
        if ($disk->exists($path)) {
            throw new RuntimeException('The photo could not be stored.');
        }

        // Register the new path before the write so cleanup also covers partial writes.
        $stored[] = ['disk' => self::DISK, 'path' => $path];
        if ($disk->putFileAs(dirname($path), $file, $name) === false) {
            throw new RuntimeException('The photo could not be stored.');
        }
        $photo = new SitePhoto($metadata);
        $photo->forceFill(['company_id' => $companyId, 'project_id' => $projectId, 'uploaded_by' => $userId,
            'original_filename' => basename($file->getClientOriginalName()), 'stored_filename' => $name, 'storage_disk' => self::DISK, 'storage_path' => $path,
            'mime_type' => $mime, 'file_size' => $file->getSize(), 'approval_status' => 'pending', 'is_client_visible' => false]);
        if (! $photo->save()) {
            throw new RuntimeException('The photo metadata could not be saved.');
        }

        return $photo;
    }

    private function project(Request $request, TenantContext $tenant, int $id): ?Project
    {
        $project = Project::query()->forCompany($tenant->companyId())->find($id);

        return $project && $request->user()->can('view', $project) ? $project : null;
    }

    private function photo(Request $request, TenantContext $tenant, int $projectId, int $photoId, bool $enforceView = true, bool $lock = false): ?SitePhoto
    {
        $project = $this->project($request, $tenant, $projectId);
        if (! $project) {
            return null;
        }
        $photo = SitePhoto::query()->forCompany($tenant->companyId())->where('project_id', $project->id)->when($lock, fn ($query) => $query->lockForUpdate())->find($photoId);
        $photo?->setRelation('project', $project);

        return $photo && (! $enforceView || $request->user()->can('view', $photo)) ? $photo : null;
    }

    private function mutatePhoto(Request $request, TenantContext $tenant, int $projectId, int $photoId, Closure $action): JsonResponse
    {
        return DB::transaction(function () use ($request, $tenant, $projectId, $photoId, $action): JsonResponse {
            $photo = $this->photo($request, $tenant, $projectId, $photoId, enforceView: false, lock: true);

            return $photo ? $action($photo) : $this->notFound();
        }, attempts: 3);
    }

    private function cleanupFailedUpload(array $stored, int $companyId, int $projectId): void
    {
        foreach ($stored as $file) {
            try {
                $disk = Storage::disk($file['disk']);
                if (! $disk->exists($file['path']) || $disk->delete($file['path'])) {
                    continue;
                }
                $failure = 'delete_returned_false';
            } catch (Throwable $exception) {
                $failure = $exception::class;
            }

            rescue(fn () => Log::warning('Failed to clean up a site photo upload.', [
                'company_id' => $companyId,
                'project_id' => $projectId,
                'disk' => $file['disk'],
                'failure' => $failure,
            ]), report: false);
        }
    }

    private function load(SitePhoto $photo): SitePhoto
    {
        return $photo->load('uploader:id,name');
    }

    private function log(Request $request, SitePhoto $photo, string $event, array $changes): void
    {
        activity('site_photos')->causedBy($request->user())->performedOn($photo)->event($event)->withProperties([
            'company_id' => $photo->company_id, 'project_id' => $photo->project_id, 'photo_id' => $photo->id, 'changes' => $changes,
        ])->log($event);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => 'Site photo not found.'], 404);
    }

    private function forbidden(): JsonResponse
    {
        return response()->json(['message' => 'You do not have permission to perform this action.'], 403);
    }

    private function transitionError(): JsonResponse
    {
        return response()->json(['message' => 'The requested photo workflow transition is not allowed.', 'errors' => ['approval_status' => ['Only pending photos can be reviewed.']]], 422);
    }
}
