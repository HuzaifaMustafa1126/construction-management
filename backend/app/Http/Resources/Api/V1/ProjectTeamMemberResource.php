<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProjectTeamMemberResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        if ($request->user()->hasRole('client')) {
            return [
                'name' => $this->name,
                'responsibility' => match ($this->pivot->assignment_type) {
                    'supervisor' => 'Supervisor',
                    'client' => 'Client',
                    default => 'Team member',
                },
            ];
        }

        return [
            'id' => $this->id, 'name' => $this->name, 'email' => $this->email,
            'phone' => $this->phone, 'status' => $this->status,
            'roles' => $this->whenLoaded('roles', fn () => $this->roles->pluck('name')->sort()->values()->all()),
            'assignment_type' => $this->pivot->assignment_type,
            'assigned_at' => $this->pivot->assigned_at,
        ];
    }
}
