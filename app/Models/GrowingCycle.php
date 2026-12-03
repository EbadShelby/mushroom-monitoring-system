<?php

namespace App\Models;

use App\Services\ThresholdService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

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
     * Total number of fruiting bags configured for this cycle.
     */
    public function totalBags(): int
    {
        if (empty($this->fruiting_bags)) {
            return 0;
        }

        return array_sum(array_map(
            static fn (array $bag): int => (int) ($bag['count'] ?? 0),
            $this->fruiting_bags,
        ));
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

        $offTimestamps = DB::table('actuator_logs')
            ->where('actuator', 'humidifier')
            ->where('action', 'off')
            ->where('triggered_at', '>=', Carbon::parse($this->start_date)->startOfDay()->subMinutes(3))
            ->when($this->end_date !== null, fn ($q) => $q->where('triggered_at', '<=', Carbon::parse($this->end_date)->endOfDay()))
            ->orderBy('triggered_at')
            ->pluck('triggered_at')
            ->map(static fn ($ts): int => self::parseTimestamp((string) $ts))
            ->all();

        $offCount = count($offTimestamps);
        $offIdx = 0;

        /** @var array<string, array{count: int, lastCountedTs: int|null, streak: list<int>, requiredConsecutive: int, debounceWindowSeconds: int}> $trackers */
        $trackers = [
            'temperature' => [
                'count' => 0,
                'lastCountedTs' => null,
                'streak' => [],
                'requiredConsecutive' => ThresholdService::TEMPERATURE_ALERT_CONSECUTIVE_READINGS,
                'debounceWindowSeconds' => ThresholdService::TEMPERATURE_DEBOUNCE_WINDOW_MINUTES * 60,
            ],
            'humidity' => [
                'count' => 0,
                'lastCountedTs' => null,
                'streak' => [],
                'requiredConsecutive' => ThresholdService::HUMIDITY_ALERT_CONSECUTIVE_READINGS,
                'debounceWindowSeconds' => ThresholdService::HUMIDITY_DEBOUNCE_WINDOW_MINUTES * 60,
            ],
            'co2' => [
                'count' => 0,
                'lastCountedTs' => null,
                'streak' => [],
                'requiredConsecutive' => ThresholdService::CO2_ALERT_CONSECUTIVE_READINGS,
                'debounceWindowSeconds' => ThresholdService::CO2_DEBOUNCE_WINDOW_MINUTES * 60,
            ],
            'soil_moisture' => [
                'count' => 0,
                'lastCountedTs' => null,
                'streak' => [],
                'requiredConsecutive' => ThresholdService::SOIL_ALERT_CONSECUTIVE_READINGS,
                'debounceWindowSeconds' => ThresholdService::SOIL_DEBOUNCE_WINDOW_MINUTES * 60,
            ],
        ];

        $totalReadings = 0;

        $readings = DB::table('sensor_readings')
            ->where('growing_cycle_id', $this->id)
            ->orderBy('recorded_at')
            ->orderBy('id')
            ->select(['temperature', 'humidity', 'co2_raw', 'soil_moisture', 'recorded_at'])
            ->cursor();

        foreach ($readings as $reading) {
            $totalReadings++;
            $ts = self::parseTimestamp((string) $reading->recorded_at);

            while ($offIdx < $offCount && ($ts - $offTimestamps[$offIdx]) > 180) {
                $offIdx++;
            }

            $isPostOffSettling = $offIdx < $offCount
                && ($ts - $offTimestamps[$offIdx]) >= 0
                && ($ts - $offTimestamps[$offIdx]) <= 180;

            if ($reading->temperature !== null) {
                $temperature = (float) $reading->temperature;
                $this->recordBreachSample(
                    $trackers['temperature'],
                    $temperature < $tempMin || $temperature > $tempMax,
                    $ts,
                );
            }

            if ($reading->humidity !== null) {
                $humidity = (float) $reading->humidity;
                $this->recordBreachSample(
                    $trackers['humidity'],
                    $humidity < $humLow || ($humidity > $humHigh && ! $isPostOffSettling),
                    $ts,
                );
            }

            if ($reading->co2_raw !== null) {
                $co2 = (float) $reading->co2_raw;
                $this->recordBreachSample(
                    $trackers['co2'],
                    $co2 > $co2Max,
                    $ts,
                );
            }

            if ($reading->soil_moisture !== null) {
                $soilMoisture = (float) $reading->soil_moisture;
                $this->recordBreachSample(
                    $trackers['soil_moisture'],
                    $soilMoisture < $soilWarning,
                    $ts,
                );
            }
        }

        return [
            'temperature' => $trackers['temperature']['count'],
            'humidity' => $trackers['humidity']['count'],
            'co2' => $trackers['co2']['count'],
            'soil_moisture' => $trackers['soil_moisture']['count'],
            'total_readings' => $totalReadings,
        ];
    }

    /**
     * Advance a single sensor's rolling breach streak and cooldown tracker.
     *
     * When requiredConsecutive > 1, a breach is only counted once that many
     * consecutive non-null readings within debounceWindowSeconds remain out
     * of range, filtering out single-sample ADC spikes.
     *
     * @param  array{count: int, lastCountedTs: int|null, streak: list<int>, requiredConsecutive: int, debounceWindowSeconds: int}  $tracker
     */
    private function recordBreachSample(
        array &$tracker,
        bool $isBreach,
        int $ts,
        int $cooldownSeconds = 900,
    ): void {
        if (! $isBreach) {
            $tracker['streak'] = [];

            return;
        }

        if ($tracker['requiredConsecutive'] > 1) {
            $tracker['streak'][] = $ts;
            $windowStart = $ts - $tracker['debounceWindowSeconds'];
            $tracker['streak'] = array_values(array_filter(
                $tracker['streak'],
                static fn (int $priorTs): bool => $priorTs >= $windowStart,
            ));

            if (count($tracker['streak']) < $tracker['requiredConsecutive']) {
                return;
            }
        }

        if ($tracker['lastCountedTs'] === null || ($ts - $tracker['lastCountedTs']) >= $cooldownSeconds) {
            $tracker['count']++;
            $tracker['lastCountedTs'] = $ts;
        }
    }

    private static function parseTimestamp(string $value): int
    {
        $ts = strtotime($value);

        return $ts !== false ? $ts : Carbon::parse($value)->getTimestamp();
    }
}
