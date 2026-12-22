<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ListDailySiteReportsRequest;
use App\Http\Requests\Api\V1\ReviewDailySiteReportRequest;
use App\Http\Requests\Api\V1\StoreDailySiteReportRequest;
use App\Http\Requests\Api\V1\SubmitDailySiteReportRequest;
use App\Http\Requests\Api\V1\UpdateDailySiteReportRequest;
use App\Http\Requests\Api\V1\UpdateDailySiteReportVisibilityRequest;
use App\Http\Resources\Api\V1\DailySiteReportHistoryResource;
use App\Http\Resources\Api\V1\DailySiteReportResource;
use App\Models\DailySiteReport;
use App\Models\Project;
use App\Services\DailySiteReportActivityService;
use App\Services\DailySiteReportHistoryService;
use App\Services\DailySiteReportMaterialService;
use App\Support\Authorization\SiteReportingProjectAccess;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class DailySiteReportController extends Controller
{
    private const DETAIL_FIELDS = ['temperature', 'safety_notes', 'visitor_notes'];

    public function __construct(
        private readonly DailySiteReportActivityService $activities,
        private readonly DailySiteReportMaterialService $materials,
    ) {}

    public function index(ListDailySiteReportsRequest $request, TenantContext $tenant, int $id): JsonResponse
    {
        $project = $this->project($request, $tenant, $id);
        if (! $project) {
            return $this->notFound();
        }
        if (! $request->user()->can('daily_reports.view')) {
            return $this->forbidden();
        }
        $validated = $request->validated();
        $query = DailySiteReport::query()->forCompany($tenant->companyId())->where('project_id', $project->id)
            ->with(['project:id,name,code', 'creator:id,name', 'workers']);
        if ($request->user()->hasRole('client')) {
            $query->where('status', 'approved')->where('is_client_visible', true);
        }
        if ($search = $validated['search'] ?? null) {
            $query->where('title', 'like', "%{$search}%");
        }
        if ($date = $validated['date'] ?? null) {
            $query->whereDate('report_date', $date);
        }
        if ($from = $validated['date_from'] ?? null) {
            $query->whereDate('report_date', '>=', $from);
        }
        if ($to = $validated['date_to'] ?? null) {
            $query->whereDate('report_date', '<=', $to);
        }
        if ($status = $validated['status'] ?? null) {
            $query->where('status', $status);
        }
        $page = $query->orderBy($validated['sort'] ?? 'report_date', $validated['direction'] ?? 'desc')
            ->paginate($validated['per_page'] ?? 15)->withQueryString();

        return response()->json(['data' => DailySiteReportResource::collection($page->items()), 'meta' => [
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(), 'total' => $page->total(),
        ]]);
    }

    public function store(StoreDailySiteReportRequest $request, TenantContext $tenant, int $id): JsonResponse
    {
        $project = $this->project($request, $tenant, $id);
        if (! $project) {
            return $this->notFound();
        }
        if (! $request->user()->can('daily_reports.create')
            || ! $request->user()->can('create', [DailySiteReport::class, $project])) {
            return $this->forbidden();
        }
        $validated = $request->validated();
        $workers = Arr::pull($validated, 'workers', []);
        $activities = Arr::pull($validated, 'activities');
        $materials = Arr::pull($validated, 'materials');

        return DB::transaction(function () use ($validated, $workers, $activities, $materials, $project, $tenant, $request): JsonResponse {
            if ($materials !== null && ! DailySiteReportMaterialService::canAccess($request->user())) {
                return $this->forbidden();
            }
            if ($activities !== null) {
                // Acquire the S4 project lock before the new report takes its project FK lock.
                $project = Project::query()->forCompany($tenant->companyId())->lockForUpdate()->find($project->id);
                if (! $project || ! $request->user()->can('view', $project)) {
                    return $this->notFound();
                }
                if (! $request->user()->can('create', [DailySiteReport::class, $project])) {
                    return $this->forbidden();
                }
            }

            $this->ensureAvailableDate($project->id, $tenant->companyId(), $validated['report_date']);
            $report = new DailySiteReport($validated);
            $report->company_id = $tenant->companyId();
            $report->project_id = $project->id;
            $report->created_by = $request->user()->id;
            $report->status = 'draft';
            $report->is_client_visible = false;
            $report->total_workers_present = collect($workers)->sum('workers_present');
            $detailChanges = $this->detailChanges($report);
            $this->saveWithDateValidation($report);
            $changes = ['after' => $this->safeFields($report)] + $detailChanges;
            if ($activities !== null) {
                $changes['activities'] = $this->activities->replace($report, $request->user(), $activities);
            }
            $changes['workforce_hours_changed'] = $this->replaceWorkers($report, $workers);
            if ($materials !== null) {
                $changes['materials'] = $this->materials->replace($report, $materials);
            }
            $this->log($request, $report, 'site_report.created', $changes);

            return response()->json(['data' => new DailySiteReportResource($this->load($request, $report, lockChildren: true), detail: true),
                'message' => 'Daily site report created successfully.'], 201);
        }, attempts: 3);
    }

    public function show(Request $request, TenantContext $tenant, int $id, int $reportId): JsonResponse
    {
        if (! $request->user()->can('daily_reports.view')) {
            return $this->forbidden();
        }
        $report = $this->report($request, $tenant, $id, $reportId);

        return $report ? response()->json(['data' => new DailySiteReportResource($this->load($request, $report), detail: true)]) : $this->notFound();
    }

    public function history(Request $request, TenantContext $tenant, int $id, int $reportId, DailySiteReportHistoryService $history): AnonymousResourceCollection|JsonResponse
    {
        $user = $request->user();
        if ($user->hasRole('client') || ! $user->can('daily_reports.view')) {
            return $this->forbidden();
        }

        $report = $this->report($request, $tenant, $id, $reportId);
        if (! $report) {
            return $this->notFound();
        }

        $validated = $request->validate([
            'page' => ['sometimes', 'required', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'required', 'integer', 'between:1,100'],
        ]);

        return DailySiteReportHistoryResource::collection($history->paginate($report, (int) ($validated['per_page'] ?? 20)));
    }

    public function update(UpdateDailySiteReportRequest $request, TenantContext $tenant, int $id, int $reportId): JsonResponse
    {
        return $this->mutateReport($request, $tenant, $id, $reportId, function (DailySiteReport $report) use ($request): JsonResponse {
            if (! $request->user()->can('site_reports.update') || ! $request->user()->can('update', $report)) {
                return $this->forbidden();
            }
            $validated = $request->validated();
            $hasWorkers = array_key_exists('workers', $validated);
            $workers = Arr::pull($validated, 'workers', []);
            $activities = Arr::pull($validated, 'activities');
            $materials = Arr::pull($validated, 'materials');
            if ($materials !== null && ! DailySiteReportMaterialService::canAccess($request->user())) {
                return $this->forbidden();
            }
            if (array_key_exists('report_date', $validated)) {
                $this->ensureAvailableDate($report->project_id, $report->company_id, $validated['report_date'], $report->id);
            }
            $auditFields = array_keys(Arr::except($validated, self::DETAIL_FIELDS));
            $before = $report->only($auditFields);
            $report->fill($validated);
            if ($hasWorkers) {
                $report->total_workers_present = collect($workers)->sum('workers_present');
            }
            $detailChanges = $this->detailChanges($report);
            $this->saveWithDateValidation($report);
            $changes = [
                'before' => $before, 'after' => $report->only($auditFields),
                'workforce_replaced' => $hasWorkers,
                'workforce_hours_changed' => false,
            ] + $detailChanges;
            if ($activities !== null) {
                $changes['activities'] = $this->activities->replace($report, $request->user(), $activities);
            }
            if ($hasWorkers) {
                $changes['workforce_hours_changed'] = $this->replaceWorkers($report, $workers);
            }
            if ($materials !== null) {
                $changes['materials'] = $this->materials->replace($report, $materials);
            }
            $this->log($request, $report, 'site_report.updated', $changes);

            return response()->json(['data' => new DailySiteReportResource($this->load($request, $report, lockChildren: true), detail: true),
                'message' => 'Daily site report updated successfully.']);
        });
    }

    public function submit(SubmitDailySiteReportRequest $request, TenantContext $tenant, int $id, int $reportId): JsonResponse
    {
        return $this->mutateReport($request, $tenant, $id, $reportId, function (DailySiteReport $report) use ($request): JsonResponse {
            if (! $request->user()->can('site_reports.update') || ! $request->user()->can('submit', $report)) {
                return $this->forbidden();
            }
            if (! in_array($report->status, ['draft', 'changes_required'], true)) {
                return $this->transitionError();
            }
            $errors = Validator::make($report->getRawOriginal(), [
                'report_date' => ['required', 'date'],
                'title' => ['required', 'string', 'max:255'],
                'work_completed' => ['required', 'string', 'max:10000'],
            ])->errors()->toArray();
            if ($errors !== []) {
                if (isset($errors['title']) || isset($errors['work_completed'])) {
                    $errors['report'] = ['A title and completed-work summary are required before submission.'];
                }

                return response()->json(['message' => 'The report is incomplete.', 'errors' => $errors], 422);
            }
            $before = $report->status;
            $report->status = 'submitted';
            $report->submitted_by = $request->user()->id;
            $report->submitted_at = now();
            $report->reviewed_by = null;
            $report->reviewed_at = null;
            $report->review_notes = null;
            $report->is_client_visible = false;
            $report->save();
            $this->log($request, $report, 'site_report.submitted', ['before' => $before, 'after' => 'submitted']);

            return response()->json(['data' => new DailySiteReportResource($this->load($request, $report, lockChildren: true), detail: true), 'message' => 'Daily site report submitted successfully.']);
        });
    }

    public function review(ReviewDailySiteReportRequest $request, TenantContext $tenant, int $id, int $reportId): JsonResponse
    {
        return $this->mutateReport($request, $tenant, $id, $reportId, function (DailySiteReport $report) use ($request): JsonResponse {
            if (! $request->user()->can('daily_reports.approve') || ! $request->user()->can('review', $report)) {
                return $this->forbidden();
            }
            $validated = $request->validated();
            if (($validated['publish_to_clients'] ?? false) && ! $request->user()->can('visibility', $report)) {
                return $this->forbidden();
            }
            if ($report->status !== 'submitted') {
                return $this->transitionError();
            }
            $approved = $validated['action'] === 'approve';
            $report->status = $approved ? 'approved' : 'changes_required';
            $report->reviewed_by = $request->user()->id;
            $report->reviewed_at = now();
            $report->review_notes = $validated['review_notes'] ?? null;
            $report->is_client_visible = $approved && ($validated['publish_to_clients'] ?? false);
            $report->save();
            $event = $approved ? 'site_report.approved' : 'site_report.changes_requested';
            $this->log($request, $report, $event, [
                'action' => $validated['action'],
                'review_notes' => $report->review_notes,
                'is_client_visible' => $report->is_client_visible,
            ]);

            return response()->json(['data' => new DailySiteReportResource($this->load($request, $report, lockChildren: true), detail: true), 'message' => 'Daily site report reviewed successfully.']);
        });
    }

    public function visibility(UpdateDailySiteReportVisibilityRequest $request, TenantContext $tenant, int $id, int $reportId): JsonResponse
    {
        return $this->mutateReport($request, $tenant, $id, $reportId, function (DailySiteReport $report) use ($request): JsonResponse {
            if (! $request->user()->can('daily_reports.approve') || ! $request->user()->can('visibility', $report)) {
                return $this->forbidden();
            }
            $visible = $request->validated('is_client_visible');
            if ($visible && $report->status !== 'approved') {
                return response()->json(['message' => 'Only approved reports can be made client-visible.', 'errors' => [
                    'is_client_visible' => ['Only approved reports can be made client-visible.'],
                ]], 422);
            }
            $before = $report->is_client_visible;
            $report->is_client_visible = $visible;
            $report->save();
            $this->log($request, $report, 'site_report.visibility_changed', ['before' => $before, 'after' => $visible]);

            return response()->json(['data' => new DailySiteReportResource($this->load($request, $report, lockChildren: true), detail: true), 'message' => 'Client visibility updated successfully.']);
        });
    }

    public function destroy(Request $request, TenantContext $tenant, int $id, int $reportId): JsonResponse
    {
        return $this->mutateReport($request, $tenant, $id, $reportId, function (DailySiteReport $report) use ($request): JsonResponse {
            if (! $request->user()->can('site_reports.delete') || ! $request->user()->can('delete', $report)) {
                return $this->forbidden();
            }
            $this->log($request, $report, 'site_report.deleted', ['workers_preserved' => $report->workers()->lockForUpdate()->get(['id'])->count()]);
            $report->delete();

            return response()->json(['message' => 'Daily site report deleted successfully.']);
        });
    }

    private function project(Request $request, TenantContext $tenant, int $id): ?Project
    {
        $project = Project::query()->forCompany($tenant->companyId())->find($id);

        $user = $request->user();

        return $project && $user->can('view', $project)
            && (! $user->hasRole('client') || SiteReportingProjectAccess::isAssigned($user, $project))
            ? $project : null;
    }

    private function report(Request $request, TenantContext $tenant, int $projectId, int $reportId, bool $lock = false): ?DailySiteReport
    {
        $project = $this->project($request, $tenant, $projectId);
        if (! $project) {
            return null;
        }
        $report = DailySiteReport::query()->forCompany($tenant->companyId())
            ->where('project_id', $project->id)->when($lock, fn ($query) => $query->lockForUpdate())->find($reportId);
        $report?->setRelation('project', $project);

        return $report && $request->user()->can('view', $report) ? $report : null;
    }

    private function mutateReport(Request $request, TenantContext $tenant, int $projectId, int $reportId, Closure $action): JsonResponse
    {
        return DB::transaction(function () use ($request, $tenant, $projectId, $reportId, $action): JsonResponse {
            $report = $this->report($request, $tenant, $projectId, $reportId, lock: true);

            return $report ? $action($report) : $this->notFound();
        }, attempts: 3);
    }

    private function ensureAvailableDate(int $projectId, int $companyId, string $date, ?int $except = null): void
    {
        $occupied = DailySiteReport::query()->forCompany($companyId)->where('project_id', $projectId)
            ->whereDate('report_date', Date::parse($date)->toDateString())
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->exists();

        if ($occupied) {
            $this->duplicateDate();
        }
    }

    private function saveWithDateValidation(DailySiteReport $report): void
    {
        try {
            $report->save();
        } catch (UniqueConstraintViolationException $exception) {
            [$sqlState, $code, $message] = ($exception->errorInfo ?? []) + [null, null, ''];
            $duplicateDate = match ($report->getConnection()->getDriverName()) {
                'mysql', 'mariadb' => $sqlState === '23000' && (int) $code === 1062
                    && preg_match("/for key '(?:daily_site_reports\.)?daily_site_reports_project_id_active_report_date_unique'$/i", $message),
                'sqlite' => $sqlState === '23000' && in_array((int) $code, [19, 2067], true)
                    && $message === 'UNIQUE constraint failed: daily_site_reports.project_id, daily_site_reports.active_report_date',
                default => false,
            };

            if (! $duplicateDate) {
                throw $exception;
            }

            $this->duplicateDate();
        }
    }

    private function duplicateDate(): never
    {
        throw ValidationException::withMessages([
            'report_date' => ['An active daily report already exists for this project and date.'],
        ]);
    }

    private function replaceWorkers(DailySiteReport $report, array $workers): bool
    {
        // Read after locking the report so a legacy replacement carries forward committed hours.
        $previous = $report->workers()->lockForUpdate()->get()->pluck('hours', 'worker_type')
            ->filter(fn ($hours) => $hours !== null)->sortKeys()->all();
        $next = [];
        $report->workers()->delete();
        foreach ($workers as $worker) {
            $trade = $worker['worker_type'];
            if (! array_key_exists('hours', $worker)) {
                $worker['hours'] = $previous[$trade] ?? null;
            }
            $record = $report->workers()->make($worker);
            $record->company_id = $report->company_id;
            $record->save();
            if ($record->hours !== null) {
                $next[$trade] = $record->hours;
            }
        }
        ksort($next);

        return $previous !== $next;
    }

    private function detailChanges(DailySiteReport $report): array
    {
        $changes = [];
        foreach (self::DETAIL_FIELDS as $field) {
            $changes[$field.'_changed'] = $report->getOriginal($field) !== $report->getAttribute($field);
        }

        return $changes;
    }

    private function load(Request $request, DailySiteReport $report, bool $lockChildren = false): DailySiteReport
    {
        $relations = [
            'project:id,company_id,name,code',
            'creator:id,name',
            // A locking read sees workers committed before the report lock was acquired.
            'workers' => fn ($query) => $query->when($lockChildren, fn ($query) => $query->lockForUpdate()),
            'activities' => fn ($query) => $query->when($lockChildren, fn ($query) => $query->lockForUpdate()),
        ];
        if (DailySiteReportMaterialService::canAccess($request->user())) {
            $relations['materials'] = fn ($query) => $query->when($lockChildren, fn ($query) => $query->lockForUpdate());
        }

        return $report->load($relations);
    }

    private function safeFields(DailySiteReport $report): array
    {
        return $report->only(['report_date', 'title', 'work_completed', 'work_in_progress', 'issues', 'delays',
            'delay_reason', 'weather_conditions', 'general_notes', 'total_workers_present', 'progress_percentage', 'status']);
    }

    private function log(Request $request, DailySiteReport $report, string $event, array $changes): void
    {
        activity('site_reports')->causedBy($request->user())->performedOn($report)->event($event)
            ->withProperties(['company_id' => $report->company_id, 'project_id' => $report->project_id,
                'report_id' => $report->id, 'changes' => $changes])->log($event);
    }

    private function transitionError(): JsonResponse
    {
        return response()->json(['message' => 'The requested report workflow transition is not allowed.', 'errors' => [
            'status' => ['The requested report workflow transition is not allowed.'],
        ]], 422);
    }

    private function forbidden(): JsonResponse
    {
        return response()->json(['message' => 'You do not have permission to perform this action.'], 403);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => 'Daily site report not found.'], 404);
    }
}
