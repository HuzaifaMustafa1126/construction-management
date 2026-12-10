<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailySiteReportActivity extends Model
{
    use BelongsToCompany;

    protected $fillable = ['description', 'quantity', 'unit', 'progress_percentage'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'progress_percentage' => 'decimal:2'];
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(DailySiteReport::class, 'daily_site_report_id');
    }

    public function phase(): BelongsTo
    {
        return $this->belongsTo(ProjectPhase::class);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class)->withTrashed();
    }
}
