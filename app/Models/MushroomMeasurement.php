<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $growing_cycle_id
 * @property int $user_id
 * @property string $observed_date
 * @property int $flush_number
 * @property float|null $weight_g
 * @property float|null $height_cm
 * @property float|null $width_cm
 * @property float|null $cap_diameter_cm
 * @property list<array{height_cm: float|null, width_cm: float|null, cap_diameter_cm: float|null}>|null $pin_measurements
 * @property int|null $fruiting_body_count
 * @property int|null $bags_harvested
 * @property string|null $photo_path
 * @property string|null $notes
 */
class MushroomMeasurement extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'growing_cycle_id',
        'user_id',
        'observed_date',
        'flush_number',
        'weight_g',
        'height_cm',
        'width_cm',
        'cap_diameter_cm',
        'pin_measurements',
        'fruiting_body_count',
        'bags_harvested',
        'photo_path',
        'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'pin_measurements' => 'array',
        ];
    }

    /**
     * Filter out blank pin rows and normalize numeric values for storage.
     *
     * @param  array<int, array<string, mixed>>|null  $pins
     * @return list<array{height_cm: float|null, width_cm: float|null, cap_diameter_cm: float|null}>|null
     */
    public static function normalizePinMeasurements(?array $pins): ?array
    {
        if (empty($pins)) {
            return null;
        }

        $normalized = [];

        foreach ($pins as $pin) {
            $height = isset($pin['height_cm']) && $pin['height_cm'] !== '' ? (float) $pin['height_cm'] : null;
            $width = isset($pin['width_cm']) && $pin['width_cm'] !== '' ? (float) $pin['width_cm'] : null;
            $cap = isset($pin['cap_diameter_cm']) && $pin['cap_diameter_cm'] !== '' ? (float) $pin['cap_diameter_cm'] : null;

            if ($height === null && $width === null && $cap === null) {
                continue;
            }

            $normalized[] = [
                'height_cm' => $height,
                'width_cm' => $width,
                'cap_diameter_cm' => $cap,
            ];
        }

        return $normalized !== [] ? $normalized : null;
    }

    /** @return BelongsTo<GrowingCycle, $this> */
    public function growingCycle(): BelongsTo
    {
        return $this->belongsTo(GrowingCycle::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
