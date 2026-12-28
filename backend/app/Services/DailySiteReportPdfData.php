<?php

namespace App\Services;

use App\Http\Resources\Api\V1\DailySiteReportWorkerResource;
use App\Models\DailySiteReport;
use App\Models\ProjectPhase;
use App\Models\SitePhoto;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DailySiteReportPdfData
{
    public const DEFAULT_SECTION_LAYOUT = [
        'site_conditions', 'reported_progress', 'work_summary', 'work_activities', 'workforce',
        'materials', 'observations', 'review_information', 'site_photographs',
    ];

    public function __construct(private readonly DailySiteReportPdfAuthorization $authorization) {}

    /**
     * Capture the authorized projection in a short read transaction on the writer.
     * A future delivery service must resolve images and render outside this transaction,
     * then reauthorize and verify visibility before sending the PDF.
     */
    public function build(?User $actor, int $projectId, int $reportId, bool $includePhotoIds = true): array
    {
        return DB::transaction(function () use ($actor, $projectId, $reportId, $includePhotoIds): array {
            $report = $this->authorization->authorize($actor, $projectId, $reportId);
            $client = $actor->hasRole('client');
            $companyFields = ['name'];
            if (! $client && $actor->can('company.view')) {
                $companyFields = [...$companyFields, 'address', 'city', 'state', 'country', 'postal_code', 'phone', 'email', 'website'];
            }
            $company = $report->company()->useWritePdo()->firstOrFail($companyFields);
            $data = [
                'company' => $company->only($companyFields),
                'project' => $report->project->only(['name', 'code']),
                'report' => $report->only([
                    'id', 'title', 'weather_conditions', 'temperature', 'work_completed', 'work_in_progress',
                    'total_workers_present', 'progress_percentage', 'status',
                ]) + ['report_date' => $report->report_date?->format('Y-m-d')],
            ];

            $workerFields = ['worker_type', 'workers_present'];
            if (! $client) {
                $workerFields[] = 'hours';
            }
            $workers = $report->workers()->useWritePdo()->orderBy('id')->get($workerFields);
            $data['workers'] = $workers->map(fn ($worker) => $worker->only($workerFields))->all();

            if (! $client) {
                $data = $this->internalDetail($actor, $report, $data, $workers);
            }
            if ($includePhotoIds && $actor->can('photos.view')) {
                $data['photo_ids'] = $this->authorizedPhotos($actor, $report)->pluck('id')->all();
            }

            return $data;
        });
    }

    /** Internal selection shared with the image resolver, after report authorization. */
    public function authorizedPhotos(User $actor, DailySiteReport $report): Collection
    {
        abort_unless($actor->can('photos.view'), 403, 'Photograph access is unavailable.');
        $query = $report->sitePhotos()->useWritePdo()->where('company_id', $report->company_id)
            ->where('project_id', $report->project_id);
        if ($actor->hasRole('client')) {
            $query->where('approval_status', 'approved')->where('is_client_visible', true);
        }
        $limit = config('daily_site_report_pdf.limits.photos');
        $photos = $query->orderBy('photo_date')->orderBy('id')->limit($limit + 1)->get()
            ->filter(fn (SitePhoto $photo) => $actor->can('view', $photo->setRelation('project', $report->project)));
        abort_if($photos->count() > $limit, 422, 'The report exceeds the PDF photo limit.');

        return $photos->values();
    }

    private function internalDetail(User $actor, DailySiteReport $report, array $data, Collection $workers): array
    {
        $data['report'] += $report->only([
            'issues', 'delays', 'delay_reason', 'general_notes', 'safety_notes', 'visitor_notes',
            'review_notes',
        ]);
        $data['report']['submitted_at'] = $report->submitted_at?->toISOString();
        $data['report']['reviewed_at'] = $report->reviewed_at?->toISOString();
        $actors = User::query()->useWritePdo()->where('company_id', $report->company_id)
            ->whereIn('id', array_filter([$report->created_by, $report->submitted_by, $report->reviewed_by]))
            ->get(['id', 'name'])->keyBy('id');
        $data['report']['creator_name'] = $actors->get($report->created_by)?->name;
        $data['report']['submitter_name'] = $actors->get($report->submitted_by)?->name;
        $data['report']['reviewer_name'] = $actors->get($report->reviewed_by)?->name;

        $total = null;
        $unknown = false;
        foreach ($workers as $index => $worker) {
            $hours = (new DailySiteReportWorkerResource($worker, showHours: true))->manHours();
            $data['workers'][$index]['man_hours'] = $hours?->__toString();
            if ($hours === null && $worker->workers_present > 0) {
                $unknown = true;
            } elseif ($hours !== null) {
                $total = $total === null ? $hours : $total->plus($hours);
            }
        }
        $data['report']['total_man_hours'] = $unknown ? null : $total?->__toString();

        $activityFields = ['description', 'quantity', 'unit', 'progress_percentage'];
        if ($actor->can('viewAny', [ProjectPhase::class, $report->project])) {
            $activityFields[] = 'phase_name_snapshot';
        }
        if ($actor->can('viewAny', [Task::class, $report->project])) {
            $activityFields[] = 'task_title_snapshot';
        }
        $data['activities'] = $report->activities()->useWritePdo()->orderBy('id')->get($activityFields)
            ->map(fn ($activity) => $activity->only($activityFields))->all();

        if (DailySiteReportMaterialService::canAccess($actor)) {
            $materialFields = ['material_name_snapshot', 'quantity', 'unit_snapshot', 'notes'];
            $data['materials'] = $report->materials()->useWritePdo()->orderBy('id')->get($materialFields)
                ->map(fn ($material) => $material->only($materialFields))->all();
        }

        return $data;
    }
}
