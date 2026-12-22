<?php

namespace App\Support\Authorization;

use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class SiteReportingProjectAccess
{
    public static function scope(Builder $projects, User $user, int $companyId): Builder
    {
        $projects->forCompany($companyId);

        return $user->hasRole('client')
            ? $projects->whereHas('members', fn (Builder $members) => $members
                ->whereKey($user->id)->where('project_user.company_id', $companyId))
            : $projects->accessibleTo($user);
    }

    public static function isAssigned(User $user, Project $project): bool
    {
        return $project->members()->useWritePdo()->where('users.id', $user->id)
            ->wherePivot('company_id', $project->company_id)->exists();
    }
}
