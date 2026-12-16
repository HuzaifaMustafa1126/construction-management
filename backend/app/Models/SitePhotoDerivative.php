<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SitePhotoDerivative extends Model
{
    public const VARIANT_THUMBNAIL = 'thumbnail';

    public const VARIANT_PREVIEW = 'preview';

    public const STATUS_PENDING = 'pending';

    public const STATUS_READY = 'ready';

    public const STATUS_FAILED = 'failed';

    public const PROCESSING_VERSION = 1;

    protected $guarded = ['*'];

    protected $attributes = [
        'status' => self::STATUS_PENDING,
        'processing_version' => self::PROCESSING_VERSION,
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('live_photo', function (Builder $query): void {
            $query->whereHas('photo');
        });
    }

    protected function casts(): array
    {
        return [
            'site_photo_id' => 'integer',
            'size_bytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'processing_version' => 'integer',
        ];
    }

    public function photo(): BelongsTo
    {
        return $this->belongsTo(SitePhoto::class, 'site_photo_id');
    }
}
