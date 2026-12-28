<?php

namespace App\Http\Resources\Api\V1;

use App\Models\ProjectPhase;
use App\Models\Task;
use App\Services\DailySiteReportMaterialService;
use App\Services\DailySiteReportPdfAuthorization;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

class DailySiteReportResource extends JsonResource
{
    public function __construct($resource, private readonly bool $detail = false)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        $client = $request->user()?->hasRole('client') ?? false;
        $internalDetail = $this->detail && ! $client;
        $workers = $this->whenLoaded('workers', fn () => $this->workers->map(
            fn ($worker) => new DailySiteReportWorkerResource($worker, showHours: $internalDetail)
        ));

        return [
            'id' => $this->id,
            'project' => $this->whenLoaded('project', fn () => [
                'id' => $this->project->id, 'name' => $this->project->name, 'code' => $this->project->code,
            ]),
            'report_date' => $this->report_date?->format('Y-m-d'),
            'title' => $this->title,
            'work_completed' => $this->work_completed,
            'work_in_progress' => $this->work_in_progress,
            'issues' => $this->when(! $client, $this->issues),
            'delays' => $this->when(! $client, $this->delays),
            'delay_reason' => $this->when(! $client, $this->delay_reason),
            'weather_conditions' => $this->weather_conditions,
            'temperature' => $this->when($this->detail || $client, $this->temperature),
            'safety_notes' => $this->when($internalDetail, $this->safety_notes),
            'visitor_notes' => $this->when($internalDetail, $this->visitor_notes),
            'general_notes' => $this->when(! $client, $this->general_notes),
            'workers' => $workers,
            'activities' => $this->when(! $client && $this->relationLoaded('activities'), function () use ($request) {
                $actor = $request->user();
                $canReadPhase = $actor->can('viewAny', [ProjectPhase::class, $this->project]);
                $canReadTask = $actor->can('viewAny', [Task::class, $this->project]);

                return $this->activities->map(fn ($activity) => new DailySiteReportActivityResource($activity, $canReadPhase, $canReadTask));
            }),
            'materials' => $this->when(
                $this->relationLoaded('materials') && DailySiteReportMaterialService::canAccess($request->user()),
                fn () => DailySiteReportMaterialResource::collection($this->materials),
            ),
            'total_workers_present' => $this->total_workers_present,
            'total_man_hours' => $this->when($internalDetail && $this->relationLoaded('workers'), fn () => $this->totalManHours($workers)),
            'progress_percentage' => $this->progress_percentage,
            'status' => $this->status,
            'pdf_download_available' => DailySiteReportPdfAuthorization::availableForScopedReport($request->user(), $this->resource),
            'is_client_visible' => $this->is_client_visible,
            'creator' => $this->when(! $client, fn () => $this->whenLoaded('creator', fn () => [
                'id' => $this->creator->id, 'name' => $this->creator->name,
            ])),
            'submitted_by' => $this->when(! $client, $this->submitted_by),
            'submitted_at' => $this->when(! $client, $this->submitted_at),
            'reviewed_by' => $this->when(! $client, $this->reviewed_by),
            'reviewed_at' => $this->when(! $client, $this->reviewed_at),
            'review_notes' => $this->when(! $client, $this->review_notes),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    private function totalManHours(Collection $workers): ?string
    {
        $total = null;
        foreach ($workers as $worker) {
            $hours = $worker->manHours();
            if ($hours === null && $worker->workers_present > 0) {
                return null;
            }
            if ($hours !== null) {
                $total = $total === null ? $hours : $total->plus($hours);
            }
        }

        return $total === null ? null : (string) $total;
    }
}
