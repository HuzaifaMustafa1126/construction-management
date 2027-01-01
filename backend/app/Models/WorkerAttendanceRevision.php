<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class WorkerAttendanceRevision extends Model
{
    use BelongsToCompany;

    protected $guarded = ['*'];

    protected $visible = ['id', 'company_id', 'worker_attendance_id', 'version', 'corrected_at'];

    protected function casts(): array
    {
        return [
            'previous_values' => 'array',
            'updated_values' => 'array',
            'corrected_at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $revision): void {
            $editable = ['status', 'check_in', 'check_out', 'overtime_hours', 'remarks'];
            foreach ([$revision->previous_values, $revision->updated_values] as $values) {
                if (! is_array($values) || array_diff(array_keys($values), $editable)) {
                    throw new LogicException('Only editable attendance fields belong in revision history.');
                }
                foreach ($values as $value) {
                    if ($value !== null && ! is_scalar($value)) {
                        throw new LogicException('Nested revision fields are prohibited.');
                    }
                }
            }
        });

        static::updating(function (): never {
            throw new LogicException('Attendance revisions cannot be edited.');
        });

        static::deleting(function (): never {
            throw new LogicException('Attendance revisions cannot be deleted.');
        });
    }

    public function workerAttendance(): BelongsTo
    {
        return $this->belongsTo(WorkerAttendance::class);
    }

    public function originalMarker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'original_marked_by')->withTrashed();
    }

    public function corrector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'corrected_by')->withTrashed();
    }
}
