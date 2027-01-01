<?php

namespace App\Models;

use App\Enums\AttendanceStatus;
use App\Enums\WorkerTrade;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class WorkerAttendance extends Model
{
    use BelongsToCompany;

    protected $table = 'worker_attendance';

    protected $guarded = ['*'];

    protected $hidden = ['daily_rate_snapshot', 'remarks', 'marker', 'revisions', 'worker', 'project', 'projectWorker'];

    protected function casts(): array
    {
        return [
            'status' => AttendanceStatus::class,
            'trade_snapshot' => WorkerTrade::class,
            'attendance_date' => 'date',
            'overtime_hours' => 'decimal:2',
            'daily_rate_snapshot' => 'decimal:2',
            'lock_version' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $attendance): void {
            if ($attendance->isDirty([
                'project_id', 'worker_id', 'project_worker_id', 'attendance_date',
                'marked_by', 'trade_snapshot', 'daily_rate_snapshot',
            ])) {
                throw new LogicException('Attendance identity and original snapshots are immutable.');
            }
        });

        static::deleting(function (): never {
            throw new LogicException('Attendance history cannot be deleted.');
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

    public function projectWorker(): BelongsTo
    {
        return $this->belongsTo(ProjectWorker::class);
    }

    public function marker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'marked_by')->withTrashed();
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(WorkerAttendanceRevision::class);
    }
}
