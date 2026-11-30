<?php

namespace App\Models;

use App\Services\ThresholdService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * @property int $id
 * @property string $name
 * @property string $mushroom_variety
 * @property list<array{variety: string, count: int}>|null $fruiting_bags
 * @property string $substrate_type
 * @property string $start_date
 * @property string|null $end_date
 * @property string $status
 * @property string|null $notes
 */
class GrowingCycle extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'mushroom_variety',
        'fruiting_bags',
        'substrate_type',
        'start_date',
        'end_date',
        'status',
        'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fruiting_bags' => 'array',
        ];
    }

    /** @return HasMany<SensorReading, $this> */
    public function sensorReadings(): HasMany
    {
        return $this->hasMany(SensorReading::class);
    }

    /** @return HasMany<MushroomMeasurement, $this> */
    public function measurements(): HasMany
    {
        return $this->hasMany(MushroomMeasurement::class);
    }

    /** @return HasMany<CameraSnapshot, $this> */
    public function snapshots(): HasMany
    {
        return $this->hasMany(CameraSnapshot::class);
    }

    /** @return HasMany<AlertLog, $this> */
    public function alertLogs(): HasMany
    {
        return $this->hasMany(AlertLog::class);
    }

    /**
     * Number of days elapsed in this cycle (1-indexed, minimum 1).
     */
    public function dayCount(): int
    {
        $start = Carbon::parse($this->start_date)->startOfDay();
        $end = ($this->end_date !== null ? Carbon::parse($this->end_date) : now())->startOfDay();

        return max(1, (int) $start->diffInDays($end) + 1);
    }

    /**
     * Count out-of-range threshold breaches per sensor using a rolling 15-minute
     * cooldown (matching the SMS alert cooldown). High-humidity spikes above the
     * upper target within 3 minutes after the humidifier shuts off are ignored
     * while mist settles, and all sensors require the same consecutive-reading
     * streak as ThresholdService so transient DHT22/ADC glitches are not counted
     * as real breaches.
     *
     * @param  array<string, mixed>|null  $thresholds
     * @return array{temperature: int, humidity: int, co2: int, soil_moisture: int, total_readings: int}
     */
    public function breachSummary(?array $thresholds = null): array
    {
        $t = $thresholds ?? app(ThresholdService::class)->thresholds();
        $tempMin = (float) $t['temp_min'];
        $tempMax = (float) $t['temp_max'];
        $humLow = (float) $t['humidity_low'];
        $humHigh = (float) $t['humidity_high'];
        $co2Max = (float) $t['co2_max'];
        $soilWarning = (float) $t['soil_warning'];

        $readings = $this->sensorReadings()
            ->orderBy('recorded_at')
            ->orderBy('id')
            ->get(['temperature', 'humidity', 'co2_raw', 'soil_moisture', 'recorded_at']);

        $offTimestamps = ActuatorLog::query()
            ->where('actuator', 'humidifier')
            ->where('action', 'off')
            ->where('triggered_at', '>=', Carbon::parse($this->start_date)->startOfDay()->subMinutes(3))
            ->when($this->end_date !== null, fn ($q) => $q->where('triggered_at', '<=', Carbon::parse($this->end_date)->endOfDay()))
            ->pluck('triggered_at')
            ->map(fn ($ts) => Carbon::parse($ts)->getTimestamp())
            ->all();

        $isPostOffSettling = static function (SensorReading $r) use ($offTimestamps): bool {
            $ts = Carbon::parse($r->recorded_at)->getTimestamp();

            foreach ($offTimestamps as $offTs) {
                $diff = $ts - $offTs;
                if ($diff >= 0 && $diff <= 180) {
                    return true;
                }
            }

            return false;
        };

        return [
            'temperature' => $this->countBreachesWithCooldown(
                $readings,
                static fn (SensorReading $r): bool => $r->temperature !== null,
                static fn (SensorReading $r): bool => $r->temperature < $tempMin || $r->temperature > $tempMax,
                requiredConsecutive: ThresholdService::TEMPERATURE_ALERT_CONSECUTIVE_READINGS,
                debounceWindowSeconds: ThresholdService::TEMPERATURE_DEBOUNCE_WINDOW_MINUTES * 60,
            ),
            'humidity' => $this->countBreachesWithCooldown(
                $readings,
                static fn (SensorReading $r): bool => $r->humidity !== null,
                static fn (SensorReading $r): bool => $r->humidity < $humLow || ($r->humidity > $humHigh && ! $isPostOffSettling($r)),
                requiredConsecutive: ThresholdService::HUMIDITY_ALERT_CONSECUTIVE_READINGS,
                debounceWindowSeconds: ThresholdService::HUMIDITY_DEBOUNCE_WINDOW_MINUTES * 60,
            ),
            'co2' => $this->countBreachesWithCooldown(
                $readings,
                static fn (SensorReading $r): bool => $r->co2_raw !== null,
                static fn (SensorReading $r): bool => $r->co2_raw > $co2Max,
                requiredConsecutive: ThresholdService::CO2_ALERT_CONSECUTIVE_READINGS,
                debounceWindowSeconds: ThresholdService::CO2_DEBOUNCE_WINDOW_MINUTES * 60,
            ),
            'soil_moisture' => $this->countBreachesWithCooldown(
                $readings,
                static fn (SensorReading $r): bool => $r->soil_moisture !== null,
                static fn (SensorReading $r): bool => $r->soil_moisture < $soilWarning,
                requiredConsecutive: ThresholdService::SOIL_ALERT_CONSECUTIVE_READINGS,
                debounceWindowSeconds: ThresholdService::SOIL_DEBOUNCE_WINDOW_MINUTES * 60,
            ),
            'total_readings' => $readings->count(),
        ];
    }

    /**
     * Count chronologically ordered breaches with a rolling cooldown window.
     *
     * When $requiredConsecutive > 1, a breach is only counted once that many
     * consecutive non-null readings within $debounceWindowSeconds remain out
     * of range, filtering out single-sample ADC spikes.
     *
     * @param  Collection<int, SensorReading>  $readings
     * @param  callable(SensorReading): bool  $hasValue
     * @param  callable(SensorReading): bool  $isBreach
     */
    private function countBreachesWithCooldown(
        Collection $readings,
        callable $hasValue,
        callable $isBreach,
        int $cooldownSeconds = 900,
        int $requiredConsecutive = 1,
        int $debounceWindowSeconds = 300,
    ): int {
        $count = 0;
        $lastCountedTs = null;
        /** @var list<int> $streakTimestamps */
        $streakTimestamps = [];

        foreach ($readings as $reading) {
            if (! $hasValue($reading)) {
                continue;
            }

            if (! $isBreach($reading)) {
                $streakTimestamps = [];

                continue;
            }

            $ts = Carbon::parse($reading->recorded_at)->getTimestamp();
            $streakTimestamps[] = $ts;

            if ($requiredConsecutive > 1) {
                $windowStart = $ts - $debounceWindowSeconds;
                $streakTimestamps = array_values(array_filter(
                    $streakTimestamps,
                    static fn (int $priorTs): bool => $priorTs >= $windowStart,
                ));

                if (count($streakTimestamps) < $requiredConsecutive) {
                    continue;
                }
            }

            if ($lastCountedTs === null || ($ts - $lastCountedTs) >= $cooldownSeconds) {
                $count++;
                $lastCountedTs = $ts;
            }
        }

        return $count;
    }
}
