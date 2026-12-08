<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ListTaskActivityRequest;
use App\Http\Requests\Api\V1\ListTasksRequest;
use App\Http\Requests\Api\V1\StoreTaskRequest;
use App\Http\Requests\Api\V1\TaskRequest;
use App\Http\Requests\Api\V1\UpdateTaskRequest;
use App\Http\Requests\Api\V1\UpdateTaskStatusRequest;
use App\Http\Resources\Api\V1\TaskActivityResource;
use App\Http\Resources\Api\V1\TaskResource;
use App\Models\Task;
use App\Services\TaskActivityService;
use App\Services\TaskService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;

class TaskController extends Controller
{
    public function __construct(private readonly TaskService $tasks) {}

    public function index(ListTasksRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();
        $query = Task::query()->accessibleTo($request->user());

        if ($request->project !== null) {
            $query->where('project_id', $request->project->id);
        }

        foreach (Arr::only($filters, ['project_id', 'phase_id', 'milestone_id', 'assigned_to', 'status', 'priority']) as $field => $value) {
            $query->where($field, $value);
        }

        if (isset($filters['date_from'])) {
            $query->where('due_date', '>=', $filters['date_from']);
        }
        if (isset($filters['date_to'])) {
            $query->where('due_date', '<=', $filters['date_to']);
        }
        if (isset($filters['search'])) {
            $search = '%'.$filters['search'].'%';
            $query->where(fn (Builder $tasks) => $tasks->whereLike('title', $search)->orWhereLike('description', $search));
        }

        $page = $query->orderBy($filters['sort'] ?? 'position', $filters['direction'] ?? 'asc')
            ->orderBy('id')
            ->paginate($filters['per_page'] ?? 15)
            ->withQueryString();

        $this->loadDisplayRelationships($page->getCollection(), $request);

        return TaskResource::collection($page);
    }

    public function activity(ListTaskActivityRequest $request, TaskActivityService $activity): AnonymousResourceCollection
    {
        return TaskActivityResource::collection($activity->paginate($request->task, (int) $request->validated('per_page', 15)));
    }

    public function store(StoreTaskRequest $request): JsonResponse
    {
        $task = $this->tasks->create($request->project, $request->user(), $request->validated());

        return $this->resource($task, $request)->response()->setStatusCode(201);
    }

    public function show(TaskRequest $request): TaskResource
    {
        return $this->resource($request->task, $request);
    }

    public function update(UpdateTaskRequest $request): TaskResource
    {
        return $this->resource($this->tasks->update($request->project, $request->task, $request->validated(), $request->user()), $request);
    }

    public function status(UpdateTaskStatusRequest $request): TaskResource
    {
        return $this->resource($this->tasks->update($request->project, $request->task, $request->validated(), $request->user()), $request);
    }

    public function destroy(TaskRequest $request): Response
    {
        $this->tasks->delete($request->project, $request->task, $request->user());

        return response()->noContent();
    }

    private function resource(Task $task, TaskRequest $request): TaskResource
    {
        $this->loadDisplayRelationships(new Collection([$task]), $request);

        return new TaskResource($task);
    }

    private function loadDisplayRelationships(Collection $tasks, TaskRequest $request): void
    {
        $user = $request->user();
        $companyId = $user->company_id;
        if ($user->can('projects.view')) {
            $tasks->load(['project' => fn ($projects) => $projects
                ->select('projects.id', 'projects.name')
                ->where('projects.company_id', $companyId)
                ->accessibleTo($user)]);
        } else {
            // Task requests may already have loaded the project for policy checks.
            $tasks->each(fn (Task $task) => $task->unsetRelation('project'));
        }
        $projectIds = $tasks->pluck('project_id')->unique()->all();
        $loadMemberships = $user->can('projects.view') || $user->hasRole('client');
        $loadCompanyRoles = $user->can('projects.view') && ! $user->hasRole('client');

        $loadPerson = function ($person) use ($companyId, $projectIds, $loadMemberships, $loadCompanyRoles): void {
            $person->select('users.id', 'users.name', 'users.company_id')->where('users.company_id', $companyId);
            if ($loadMemberships) {
                $person->with(['projects' => fn ($projects) => $projects->select('projects.id')
                    ->where('projects.company_id', $companyId)
                    ->wherePivot('company_id', $companyId)
                    ->whereIn('projects.id', $projectIds)]);
            }
            if ($loadCompanyRoles) {
                $person->with(['roles' => fn ($roles) => $roles->select('roles.id', 'roles.name')
                    ->where('roles.company_id', $companyId)
                    ->whereIn('roles.name', ['company_admin', 'project_manager'])]);
            }
        };

        $tasks->load(['assignee' => $loadPerson, 'creator' => $loadPerson]);
    }
}
