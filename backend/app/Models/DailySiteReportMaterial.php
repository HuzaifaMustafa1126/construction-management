<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailySiteReportMaterial extends Model
{
    use BelongsToCompany;

    protected $fillable = ['quantity', 'notes'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3'];
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(DailySiteReport::class, 'daily_site_report_id');
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class)->withTrashed();
    }
}
