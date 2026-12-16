<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $growing_cycle_id
 * @property string $file_path
 * @property string $file_name
 * @property int $flush_number
 * @property string $captured_date
 * @property string|null $notes
 * @property int|null $uploaded_by
 * @property string|null $ai_status
 * @property string|null $ai_model
 * @property string|null $ai_growth_stage
 * @property string|null $ai_summary
 * @property int|null $ai_pin_count
 * @property float|null $ai_avg_height_cm
 * @property float|null $ai_max_height_cm
 * @property float|null $ai_avg_cap_diameter_cm
 * @property float|null $ai_max_cap_diameter_cm
 * @property list<array{label: string, height_cm: float, cap_diameter_cm: float, body_box: list<int>, cap_box: list<int>}>|null $ai_detections
 * @property string|null $ai_annotated_path
 * @property string|null $ai_error
 * @property Carbon|null $ai_analyzed_at
 */
class CameraSnapshot extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'growing_cycle_id',
        'file_path',
        'file_name',
        'flush_number',
        'captured_date',
        'notes',
        'uploaded_by',
        'ai_status',
        'ai_model',
        'ai_growth_stage',
        'ai_summary',
        'ai_pin_count',
        'ai_avg_height_cm',
        'ai_max_height_cm',
        'ai_avg_cap_diameter_cm',
        'ai_max_cap_diameter_cm',
        'ai_detections',
        'ai_annotated_path',
        'ai_error',
        'ai_analyzed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ai_pin_count' => 'integer',
            'ai_avg_height_cm' => 'float',
            'ai_max_height_cm' => 'float',
            'ai_avg_cap_diameter_cm' => 'float',
            'ai_max_cap_diameter_cm' => 'float',
            'ai_detections' => 'array',
            'ai_analyzed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<GrowingCycle, $this> */
    public function growingCycle(): BelongsTo
    {
        return $this->belongsTo(GrowingCycle::class);
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
