<?php

namespace App\Policies;

use App\Models\User;
use App\Support\Tenancy\TenantContext;

class CompanyDocumentSettingPolicy
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function viewAny(User $actor): bool
    {
        return $this->tenant->hasCompany()
            && $this->tenant->company()->isOperational()
            && $actor->exists && ! $actor->trashed() && $actor->isActive()
            && (int) $actor->company_id === $this->tenant->companyId()
            && (int) getPermissionsTeamId() === $this->tenant->companyId()
            && ! $actor->hasRole('client')
            && $actor->hasRole('company_admin')
            && $actor->can('company.view');
    }

    public function manage(User $actor): bool
    {
        return $this->viewAny($actor) && $actor->can('company.update');
    }
}
