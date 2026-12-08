<?php

namespace App\Http\Resources\Api\V1;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TaskResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'project_id' => $this->project_id,
            'project' => $this->whenLoaded('project', fn ($project) => [
                'id' => $project->id,
                'name' => $project->name,
            ], null),
            'phase_id' => $this->phase_id,
            'milestone_id' => $this->milestone_id,
            'title' => $this->title,
            'description' => $this->description,
            'assigned_to' => $this->assigned_to,
            'created_by' => $this->created_by,
            'assignee' => $this->whenLoaded('assignee', fn () => $this->person($this->assignee, $request)),
            'creator' => $this->whenLoaded('creator', fn () => $this->person($this->creator, $request)),
            'start_date' => $this->start_date?->toDateString(),
            'due_date' => $this->due_date?->toDateString(),
            'completed_at' => $this->completed_at?->toISOString(),
            'priority' => $this->priority,
            'status' => $this->status,
            'position' => $this->position,
            'progress_percentage' => (float) $this->progress_percentage,
            'estimated_hours' => $this->estimated_hours === null ? null : (float) $this->estimated_hours,
            'actual_hours' => $this->actual_hours === null ? null : (float) $this->actual_hours,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }

    private function person(User $user, Request $request): ?array
    {
        $membership = $user->relationLoaded('projects')
            ? $user->projects->firstWhere('id', $this->project_id)
            : null;
        if ($request->user()->hasRole('client')) {
            return $membership === null ? null : ['name' => $user->name];
        }

        $person = ['name' => $user->name];
        $responsibility = match ($membership?->pivot->assignment_type) {
            'member' => 'Team member',
            'supervisor' => 'Supervisor',
            'client' => 'Client',
            default => null,
        };
        if ($responsibility !== null) {
            $person['responsibility'] = $responsibility;
        } elseif ($user->relationLoaded('roles')) {
            $roles = $user->roles->pluck('name');
            if ($roles->contains('company_admin')) {
                $person['company_role'] = 'Company Admin';
            } elseif ($roles->contains('project_manager')) {
                $person['company_role'] = 'Project Manager';
            }
        }

        return $person;
    }
}
