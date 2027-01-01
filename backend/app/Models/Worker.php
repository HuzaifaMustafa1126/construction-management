<?php

namespace App\Models;

use App\Enums\WorkerStatus;
use App\Enums\WorkerTrade;
use App\Models\Concerns\BelongsToCompany;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;

class Worker extends Model
{
    use BelongsToCompany, SoftDeletes;

    protected $fillable = ['name', 'trade', 'joining_date', 'status'];

    protected $hidden = ['phone', 'cnic_encrypted', 'cnic_lookup_digest', 'daily_rate'];

    protected function casts(): array
    {
        return [
            'status' => WorkerStatus::class,
            'trade' => WorkerTrade::class,
            'joining_date' => 'date',
            'daily_rate' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $worker): void {
            if ($worker->isDirty(['cnic_encrypted', 'cnic_lookup_digest'])) {
                throw new LogicException('CNIC writes require the approved identity storage service.');
            }
        });

        static::deleting(function (self $worker): void {
            if ((int) $worker->getRawOriginal('company_id') !== app(TenantContext::class)->companyId()) {
                throw new LogicException('Cross-company deletion is prohibited.');
            }
        });

        static::forceDeleting(function (): never {
            throw new LogicException('Workers may only be soft deleted.');
        });
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(ProjectWorker::class);
    }

    public function attendanceRecords(): HasMany
    {
        return $this->hasMany(WorkerAttendance::class);
    }
}
