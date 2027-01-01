<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use BelongsToCompany, HasFactory, SoftDeletes;

    public const STATUSES = ['planning', 'active', 'on_hold', 'completed', 'cancelled'];

    public const ASSIGNMENT_TYPES = ['member', 'supervisor', 'client'];

    protected $fillable = [
        'name', 'code', 'description', 'location', 'address', 'city', 'state', 'country',
        'postal_code', 'start_date', 'expected_end_date', 'actual_end_date', 'budget',
        'progress_percentage', 'status', 'client_id',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date:Y-m-d',
            'expected_end_date' => 'date:Y-m-d',
            'actual_end_date' => 'date:Y-m-d',
            'budget' => 'decimal:2',
            'progress_percentage' => 'integer',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public static function permitsAssignmentType(User $user, string $type): bool
    {
        return match ($type) {
            'supervisor' => $user->hasRole('site_supervisor'),
            'client' => $user->hasRole('client'),
            'member' => $user->hasAnyRole(['company_admin', 'project_manager', 'site_supervisor']),
            default => false,
        };
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot([
            'id', 'company_id', 'assignment_type', 'assigned_by', 'assigned_at',
        ])->withTimestamps();
    }

    public function projectWorkers(): HasMany
    {
        return $this->hasMany(ProjectWorker::class);
    }

    public function workerAttendance(): HasMany
    {
        return $this->hasMany(WorkerAttendance::class);
    }

    public function phases(): HasMany
    {
        return $this->hasMany(ProjectPhase::class)->orderBy('sequence')->orderBy('id');
    }

    public function milestones(): HasMany
    {
        return $this->hasMany(Milestone::class)->orderBy('due_date')->orderBy('id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function dailySiteReports(): HasMany
    {
        return $this->hasMany(DailySiteReport::class);
    }

    public function sitePhotos(): HasMany
    {
        return $this->hasMany(SitePhoto::class);
    }

    public function inventories(): HasMany
    {
        return $this->hasMany(ProjectInventory::class);
    }

    public function inventoryTransactions(): HasMany
    {
        return $this->hasMany(InventoryTransaction::class);
    }

    public function materialDeliveries(): HasMany
    {
        return $this->hasMany(MaterialDelivery::class);
    }

    public function scopeForCompany(Builder $query, int $companyId): Builder
    {
        return $query->where('company_id', $companyId);
    }

    public function scopeAccessibleTo(Builder $query, User $user): Builder
    {
        if ($user->hasRole('company_admin')) {
            return $query;
        }

        return $query->whereHas('members', fn (Builder $members) => $members->where('users.id', $user->id));
    }
}
