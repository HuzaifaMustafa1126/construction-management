<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class ProjectWorker extends Model
{
    use BelongsToCompany;

    protected $fillable = ['start_date', 'end_date'];

    protected $hidden = ['daily_rate', 'project', 'worker'];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'daily_rate' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $assignment): void {
            if ($assignment->isDirty(['project_id', 'worker_id', 'start_date', 'daily_rate'])) {
                throw new LogicException('Close the assignment and create a new period.');
            }
        });

        static::deleting(function (): never {
            throw new LogicException('Close assignments instead of deleting them.');
        });
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class)->withTrashed();
    }

    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class)->withTrashed();
    }

    public function attendanceRecords(): HasMany
    {
        return $this->hasMany(WorkerAttendance::class);
    }
}
