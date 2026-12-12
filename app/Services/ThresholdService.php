<?php

namespace App\Services;

use App\Models\ActuatorLog;
use App\Models\GrowingCycle;
use App\Models\SensorReading;
use App\Models\Setting;
use App\Support\LedSchedule;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

class ThresholdService
{
    public const BOOST_UNTIL_KEY = 'humidifier:boost_until';

    private const DEFAULTS = [
        'temp_min' => 22.0,      // ideal 22–30°C
        'temp_max' => 30.0,
        'humidity_low' => 75.0,  // humidifier ON below 75%
        'humidity_high' => 95.0, // humidifier OFF at 95%
        'co2_max' => 1000,       // keep below 1000 ppm
        'light_min' => 200.0,    // need indirect light — alert if < 200 lux
        'light_max' => 800.0,    // alert if > 800 lux
        'soil_warning' => 60,    // substrate moisture warning (matches firmware SOIL_DRY)
        'soil_critical' => 40,   // substrate moisture critical (matches firmware SOIL_CRITICAL)
    ];

    /**
     * Max continuous runtime for the humidifier before forcing a resting cooldown (in minutes).
     * Protects the ultrasonic mist maker from running dry and overheating.
     */
    private const HUMIDIFIER_MAX_RUN_MINUTES = 15;

    /**
     * Cooldown period for the humidifier after being turned off (in minutes).
     * Gives the transducer plate rest before allowing another activation.
     */
    private const HUMIDIFIER_REST_MINUTES = 3;

    /**
     * Minutes of continuous humidifier runtime after which humidity still below the
     * low threshold is treated as a fault (empty tank, blocked mist or faulty sensor).
     */
    private const HUMIDIFIER_STALL_MINUTES = 5;

    /**
     * Consecutive recent temperature readings required out of range before
     * raising a temperature alert, filtering out transient DHT22 bit-shift glitches.
     */
    public const TEMPERATURE_ALERT_CONSECUTIVE_READINGS = 3;

    /**
     * Maximum age (in minutes) of prior readings counted as consecutive for
     * temperature alert debouncing, so stale readings from before an outage are ignored.
     */
    public const TEMPERATURE_DEBOUNCE_WINDOW_MINUTES = 5;

    /**
     * Consecutive recent humidity readings required out of range before
     * activating the humidifier or raising a humidity alert, filtering out
     * transient DHT22 bit-shift glitches.
     */
    public const HUMIDITY_ALERT_CONSECUTIVE_READINGS = 3;

    /**
     * Maximum age (in minutes) of prior readings counted as consecutive for
     * humidity debouncing, so stale readings from before an outage are ignored.
     */
    public const HUMIDITY_DEBOUNCE_WINDOW_MINUTES = 5;

    /**
     * Consecutive recent light readings required below light_min before
     * raising a low-light alert, filtering out transient drops (e.g. first
     * reading after a reconnect before the ESP32 polls actuator commands).
     */
    private const LIGHT_ALERT_CONSECUTIVE_READINGS = 3;

    /**
     * Maximum age (in minutes) of prior readings counted as consecutive for
     * low-light alert debouncing, so stale readings from before an outage are ignored.
     */
    private const LIGHT_DEBOUNCE_WINDOW_MINUTES = 5;

    /**
     * Consecutive recent soil moisture readings required below a threshold before
     * raising a soil alert, filtering out transient ADC/wiring glitches to 0%.
     */
    public const SOIL_ALERT_CONSECUTIVE_READINGS = 3;

    /**
     * Maximum age (in minutes) of prior readings counted as consecutive for soil
     * alert debouncing, so stale readings from before an outage are ignored.
     */
    public const SOIL_DEBOUNCE_WINDOW_MINUTES = 5;

    /**
     * Consecutive recent CO2 readings required above co2_max before raising
     * a CO2 alert, filtering out transient ADC/relay noise spikes.
     */
    public const CO2_ALERT_CONSECUTIVE_READINGS = 3;

    /**
     * Maximum age (in minutes) of prior readings counted as consecutive for CO2
     * alert debouncing, so stale readings from before an outage are ignored.
     */
    public const CO2_DEBOUNCE_WINDOW_MINUTES = 5;

    /** @var array<string, mixed> */
    private array $thresholds;

    public function __construct(private FirebaseService $firebase)
    {
        $this->thresholds = $this->loadThresholds();
    }

    /**
     * Default threshold values keyed by their setting key name.
     *
     * @return array<string, float|int>
     */
    public static function defaultThresholdSettings(): array
    {
        $defaults = [];

        foreach (self::DEFAULTS as $key => $value) {
            $defaults["threshold_{$key}"] = $value;
        }

        $defaults['humidifier_on_at'] = self::DEFAULTS['humidity_low'] + (float) config('humidifier.humidity_on_margin', 3);
        $defaults['humidifier_off_at'] = self::DEFAULTS['humidity_high'] - (float) config('humidifier.humidity_off_margin', 2);

        return $defaults;
    }

    /**
     * Load threshold settings from DB.
     *
     * DB keys follow pattern: threshold_{key}
     * e.g. threshold_temp_min, threshold_humidity_low
     *
     * @return array<string, mixed>
     */
    private function loadThresholds(): array
    {
        $dbKeys = [
            ...array_map(fn ($k) => "threshold_{$k}", array_keys(self::DEFAULTS)),
            'humidifier_on_at',
            'humidifier_off_at',
        ];

        $settings = Setting::whereIn('key', $dbKeys)->pluck('value', 'key');

        $thresholds = [];
        foreach (self::DEFAULTS as $key => $default) {
            $dbKey = "threshold_{$key}";
            $thresholds[$key] = $settings->has($dbKey) && $settings[$dbKey] !== '' ? (float) $settings[$dbKey] : $default;
        }

        foreach (['humidifier_on_at', 'humidifier_off_at'] as $controlKey) {
            if ($settings->has($controlKey) && $settings[$controlKey] !== '') {
                $thresholds[$controlKey] = (float) $settings[$controlKey];
            }
        }

        return $thresholds;
    }

    /**
     * Get the active threshold set.
     *
     * @return array<string, mixed>
     */
    public function thresholds(): array
    {
        return $this->thresholds;
    }

    /**
     * Evaluate all sensor readings against configured thresholds.
     *
     * Returns alerts (for SMS dispatch) and desired actuator commands (for the
     * caller to apply). The service itself performs no Firebase writes or DB logs —
     * all side-effects are handled by the caller (SensorController).
     *
     * ── Alert philosophy ────────────────────────────────────────────────────────
     * Alerts are only generated when there is something actionable or genuinely
     * abnormal. Specifically:
     *   - Humidifier: SMS only when humidity is LOW (actionable). The humidifier
     *     turning off at the high threshold is normal operation — no SMS.
     *
     * @param  array<string, mixed>  $reading  { temperature, humidity, co2_raw, light_level, soil_moisture }
     * @param  GrowingCycle|null  $cycle  The active growing cycle
     * @param  int|null  $currentReadingId  ID of the just-persisted reading (excluded when looking up prior readings)
     * @return array{
     *   alerts: list<array{sensor: string, value: float|int, threshold: string, message: string}>,
     *   commands: array{humidifier: string|null},
     *   reconcile: array<string, string>
     * }
     */
    public function evaluate(array $reading, ?GrowingCycle $cycle = null, ?int $currentReadingId = null): array
    {
        $t = $this->thresholds;

        $alerts = [];

        // Load current actuator states from Firebase once
        $currentActuators = $this->firebase->getActuators();
        $humidifierCurrentlyOn = ($currentActuators['humidifier'] ?? 'off') === 'on';

        // ─── Humidifier ────────────────────────────────────────────────────────
        // null = no change, 'on' = turn on, 'off' = turn off
        $desiredHumidifier = null;

        $lastHumidifierLog = ActuatorLog::where('actuator', 'humidifier')
            ->latest('triggered_at')
            ->orderByDesc('id')
            ->first();

        if ($cycle === null) {
            if ($humidifierCurrentlyOn) {
                $desiredHumidifier = 'off';
            }

            Cache::forget(self::BOOST_UNTIL_KEY);
        } else {
            // 1. Check max runtime limit (if currently ON)
            $humidifierRuntimeExceeded = false;
            if ($humidifierCurrentlyOn && $lastHumidifierLog && $lastHumidifierLog->action === 'on') {
                if ($lastHumidifierLog->triggered_at->lte(now()->subMinutes(self::HUMIDIFIER_MAX_RUN_MINUTES))) {
                    $humidifierRuntimeExceeded = true;
                    $desiredHumidifier = 'off';

                    $alerts[] = $this->alert(
                        sensor: 'humidity',
                        value: (float) ($reading['humidity'] ?? 0),
                        threshold: '15m continuous run limit',
                        message: '[MushroomIoT] Humidifier ran for '.self::HUMIDIFIER_MAX_RUN_MINUTES.' mins and paused '.self::HUMIDIFIER_REST_MINUTES.' mins for safety. Please check the water tanks.',
                    );
                }
            }

            // 1b. Stall detection: running for a while yet humidity is still low
            if (! $humidifierRuntimeExceeded && $humidifierCurrentlyOn && $lastHumidifierLog && $lastHumidifierLog->action === 'on'
                && isset($reading['humidity']) && (float) $reading['humidity'] < $t['humidity_low']
                && $lastHumidifierLog->triggered_at->lte(now()->subMinutes(self::HUMIDIFIER_STALL_MINUTES))) {
                $humidity = (float) $reading['humidity'];
                $recentHumidityReadings = $this->recentSensorReadings(
                    'humidity',
                    $humidity,
                    $currentReadingId,
                    self::HUMIDITY_ALERT_CONSECUTIVE_READINGS,
                    self::HUMIDITY_DEBOUNCE_WINDOW_MINUTES,
                );

                if ($this->isSustainedBelow($recentHumidityReadings, (float) $t['humidity_low'], self::HUMIDITY_ALERT_CONSECUTIVE_READINGS)) {
                    $alerts[] = $this->alert(
                        sensor: 'humidity',
                        value: $humidity,
                        threshold: self::HUMIDIFIER_STALL_MINUTES.'m on, humidity not rising',
                        message: "[MushroomIoT] Humidity still LOW ({$reading['humidity']}%) after ".self::HUMIDIFIER_STALL_MINUTES.' mins of misting. Check water tanks, mist makers, and sensor.',
                    );
                }
            }

            // 2. Check resting cooldown (if currently OFF)
            $humidifierRested = true;
            if (! $humidifierCurrentlyOn && $lastHumidifierLog && $lastHumidifierLog->action === 'off') {
                if ($lastHumidifierLog->triggered_at->gt(now()->subMinutes(self::HUMIDIFIER_REST_MINUTES))) {
                    $humidifierRested = false;
                }
            }

            // 3. Sensor fail-safe: never keep misting blindly if the DHT22 reports null humidity
            if (! $humidifierRuntimeExceeded && $humidifierCurrentlyOn
                && array_key_exists('humidity', $reading) && $reading['humidity'] === null) {
                $desiredHumidifier = 'off';

                $alerts[] = $this->alert(
                    sensor: 'humidity',
                    value: 0,
                    threshold: 'DHT22 sensor unavailable',
                    message: '[MushroomIoT] DHT22 sensor unresponsive (no humidity reading). Humidifier turned OFF for safety. Please check sensor wiring or power-cycle the ESP32.',
                );
            }

            // 4. Normal humidity evaluation (only if runtime limit not exceeded)
            if (! $humidifierRuntimeExceeded && isset($reading['humidity'])) {
                $humidity = (float) $reading['humidity'];

                // Control band sits inside the alert band so humidity is corrected
                // before it leaves the target range.
                ['on_at' => $turnOnAt, 'off_at' => $turnOffAt] = $this->humidityControlBand($t);

                if ($humidity <= $turnOnAt) {
                    if (! $humidifierCurrentlyOn && $humidifierRested) {
                        $recentHumidityReadings = $this->recentSensorReadings(
                            'humidity',
                            $humidity,
                            $currentReadingId,
                            self::HUMIDITY_ALERT_CONSECUTIVE_READINGS,
                            self::HUMIDITY_DEBOUNCE_WINDOW_MINUTES,
                        );

                        if ($this->isSustainedAtOrBelow($recentHumidityReadings, $turnOnAt, self::HUMIDITY_ALERT_CONSECUTIVE_READINGS)) {
                            $desiredHumidifier = 'on';

                            // SMS only when humidity actually left the target range (sustained).
                            if ($humidity < $t['humidity_low']
                                && $this->isSustainedBelow($recentHumidityReadings, (float) $t['humidity_low'], self::HUMIDITY_ALERT_CONSECUTIVE_READINGS)) {
                                $alerts[] = $this->alert(
                                    sensor: 'humidity',
                                    value: $humidity,
                                    threshold: "below {$t['humidity_low']}%",
                                    message: "[MushroomIoT] Humidity LOW: {$humidity}% (min: {$t['humidity_low']}%). Humidifier activated.",
                                );
                            }
                        }
                    }
                } elseif ($humidity >= $turnOffAt && $humidifierCurrentlyOn) {
                    $desiredHumidifier = 'off';
                    Cache::forget(self::BOOST_UNTIL_KEY);
                } elseif ($humidifierCurrentlyOn) {
                    /** @var int|null $boostUntil */
                    $boostUntil = Cache::get(self::BOOST_UNTIL_KEY);

                    if ($boostUntil !== null && now()->getTimestamp() >= $boostUntil) {
                        $desiredHumidifier = 'off';
                        Cache::forget(self::BOOST_UNTIL_KEY);
                    }
                }
            }

            if ($desiredHumidifier === 'off' || ! $humidifierCurrentlyOn) {
                Cache::forget(self::BOOST_UNTIL_KEY);
            }
        }

        // ─── Temperature ──────────────────────────────────────────────────────
        if (isset($reading['temperature'])) {
            $temp = (float) $reading['temperature'];

            if ($temp < $t['temp_min']) {
                $recentTempReadings = $this->recentSensorReadings(
                    'temperature',
                    $temp,
                    $currentReadingId,
                    self::TEMPERATURE_ALERT_CONSECUTIVE_READINGS,
                    self::TEMPERATURE_DEBOUNCE_WINDOW_MINUTES,
                );

                if ($this->isSustainedBelow($recentTempReadings, (float) $t['temp_min'], self::TEMPERATURE_ALERT_CONSECUTIVE_READINGS)) {
                    $alerts[] = $this->alert(
                        sensor: 'temperature',
                        value: $temp,
                        threshold: "below {$t['temp_min']}°C",
                        message: "[MushroomIoT] Temperature LOW: {$temp}C (min: {$t['temp_min']}C). Please check chamber enclosure and ambient temperature.",
                    );
                }
            } elseif ($temp > $t['temp_max']) {
                $recentTempReadings = $this->recentSensorReadings(
                    'temperature',
                    $temp,
                    $currentReadingId,
                    self::TEMPERATURE_ALERT_CONSECUTIVE_READINGS,
                    self::TEMPERATURE_DEBOUNCE_WINDOW_MINUTES,
                );

                if ($this->isSustainedAbove($recentTempReadings, (float) $t['temp_max'], self::TEMPERATURE_ALERT_CONSECUTIVE_READINGS)) {
                    $alerts[] = $this->alert(
                        sensor: 'temperature',
                        value: $temp,
                        threshold: "above {$t['temp_max']}°C",
                        message: "[MushroomIoT] Temperature HIGH: {$temp}C (max: {$t['temp_max']}C). Please check chamber airflow and surrounding environment.",
                    );
                }
            }
        }

        // ─── CO₂ ──────────────────────────────────────────────────────────────
        if (isset($reading['co2_raw'])) {
            $co2 = (int) $reading['co2_raw'];

            if ($co2 > $t['co2_max']) {
                $recentCo2Readings = $this->recentSensorReadings(
                    'co2_raw',
                    (float) $co2,
                    $currentReadingId,
                    self::CO2_ALERT_CONSECUTIVE_READINGS,
                    self::CO2_DEBOUNCE_WINDOW_MINUTES,
                );

                if ($this->isSustainedAbove($recentCo2Readings, (float) $t['co2_max'], self::CO2_ALERT_CONSECUTIVE_READINGS)) {
                    $alerts[] = $this->alert(
                        sensor: 'co2',
                        value: $co2,
                        threshold: "above {$t['co2_max']} ppm",
                        message: "[MushroomIoT] CO2 HIGH: {$co2} ppm (max: {$t['co2_max']} ppm). Fresh air exchange recommended.",
                    );
                }
            }
        }

        // ─── Light Level ──────────────────────────────────────────────────────
        if (isset($reading['light_level'])) {
            $light = (float) $reading['light_level'];

            // Only alert on low light during the active LED ON window (after a short turn-on grace period),
            // when manual LED override is not active, and only after sustained low readings.
            if ($light < $t['light_min']
                && LedSchedule::isWithinOnWindowAfterGrace()
                && Setting::get('override_led') !== '1') {
                $recentLightReadings = $this->recentLightReadings($light, $currentReadingId);

                if ($this->isSustainedBelow($recentLightReadings, (float) $t['light_min'], self::LIGHT_ALERT_CONSECUTIVE_READINGS)) {
                    $alerts[] = $this->alert(
                        sensor: 'light',
                        value: $light,
                        threshold: "below {$t['light_min']} lux",
                        message: "[MushroomIoT] Light LOW: {$light} lux (min: {$t['light_min']} lux). Please check the grow light and light sensor.",
                    );
                }
            } elseif ($light > $t['light_max']) {
                $recentLightReadings = $this->recentSensorReadings(
                    'light_level',
                    $light,
                    $currentReadingId,
                    self::LIGHT_ALERT_CONSECUTIVE_READINGS,
                    self::LIGHT_DEBOUNCE_WINDOW_MINUTES,
                );

                if ($this->isSustainedAbove($recentLightReadings, (float) $t['light_max'], self::LIGHT_ALERT_CONSECUTIVE_READINGS)) {
                    $alerts[] = $this->alert(
                        sensor: 'light',
                        value: $light,
                        threshold: "above {$t['light_max']} lux",
                        message: "[MushroomIoT] Light HIGH: {$light} lux (max: {$t['light_max']} lux). Please reduce direct light exposure.",
                    );
                }
            }
        }

        // ─── Soil Moisture ────────────────────────────────────────────────────
        if (isset($reading['soil_moisture'])) {
            $soil = (int) $reading['soil_moisture'];
            $soilWarning = (float) $t['soil_warning'];
            $soilCritical = (float) $t['soil_critical'];

            if ($soil < max($soilWarning, $soilCritical)) {
                $recentSoilReadings = $this->recentSensorReadings(
                    'soil_moisture',
                    (float) $soil,
                    $currentReadingId,
                    self::SOIL_ALERT_CONSECUTIVE_READINGS,
                    self::SOIL_DEBOUNCE_WINDOW_MINUTES,
                );

                if ($this->isSustainedBelow($recentSoilReadings, $soilCritical, self::SOIL_ALERT_CONSECUTIVE_READINGS)) {
                    $alerts[] = $this->alert(
                        sensor: 'soil_moisture',
                        value: $soil,
                        threshold: "below {$t['soil_critical']}% (CRITICAL)",
                        message: "[MushroomIoT] Substrate Moisture CRITICAL: {$soil}% (min: {$t['soil_critical']}%). Immediate inspection or hydration needed.",
                    );
                } elseif ($this->isSustainedBelow($recentSoilReadings, $soilWarning, self::SOIL_ALERT_CONSECUTIVE_READINGS)) {
                    $alerts[] = $this->alert(
                        sensor: 'soil_moisture',
                        value: $soil,
                        threshold: "below {$t['soil_warning']}% (DRY)",
                        message: "[MushroomIoT] Substrate Moisture LOW: {$soil}% (min: {$t['soil_warning']}%). Please inspect or hydrate the substrate.",
                    );
                }
            }
        }

        $reconcile = [];

        if (! $humidifierCurrentlyOn
            && ($currentActuators['humidifier'] ?? null) === 'off'
            && $desiredHumidifier === null
            && $lastHumidifierLog !== null
            && $lastHumidifierLog->action === 'on'
            && $lastHumidifierLog->triggered_at->lte(now()->subSeconds(15))) {
            $reconcile['humidifier'] = 'off';
        }

        return [
            'alerts' => $alerts,
            'commands' => [
                'humidifier' => $desiredHumidifier,
            ],
            'reconcile' => $reconcile,
        ];
    }

    /**
     * Humidity levels at which the humidifier switches ON (at or below) and OFF (at or above).
     *
     * @param  array<string, mixed>  $thresholds
     * @return array{on_at: float, off_at: float}
     */
    public function humidityControlBand(array $thresholds): array
    {
        $offAt = isset($thresholds['humidifier_off_at'])
            ? (float) $thresholds['humidifier_off_at']
            : (float) $thresholds['humidity_high'] - (float) config('humidifier.humidity_off_margin');

        $rawOnAt = isset($thresholds['humidifier_on_at'])
            ? (float) $thresholds['humidifier_on_at']
            : (float) $thresholds['humidity_low'] + (float) config('humidifier.humidity_on_margin');

        $onAt = min($rawOnAt, $offAt - 1);

        return ['on_at' => $onAt, 'off_at' => $offAt];
    }

    /**
     * Log an actuator command to actuator_logs (system-triggered).
     */
    public function logActuatorCommand(
        string $actuator,
        string $action,
        string $trigger,
        string $triggeredBy = 'system',
    ): void {
        ActuatorLog::create([
            'actuator' => $actuator,
            'action' => $action,
            'trigger' => $trigger,
            'triggered_by' => $triggeredBy,
            'triggered_at' => now(),
        ]);
    }

    /**
     * Return the current light level followed by the most recent prior
     * non-null readings within the debounce window (clamped to the current
     * LED ON window start so nighttime readings are never counted).
     *
     * @return list<float>
     */
    private function recentLightReadings(float $currentLight, ?int $currentReadingId): array
    {
        return $this->recentSensorReadings(
            'light_level',
            $currentLight,
            $currentReadingId,
            self::LIGHT_ALERT_CONSECUTIVE_READINGS,
            self::LIGHT_DEBOUNCE_WINDOW_MINUTES,
            LedSchedule::currentOnWindowStart(),
        );
    }

    /**
     * Return the current sensor reading followed by the most recent prior
     * non-null readings within the debounce window.
     *
     * @return list<float>
     */
    private function recentSensorReadings(
        string $column,
        float $currentValue,
        ?int $currentReadingId,
        int $requiredConsecutive,
        int $debounceWindowMinutes,
        ?CarbonInterface $minSince = null,
    ): array {
        $priorNeeded = $requiredConsecutive - 1;
        $since = now()->subMinutes($debounceWindowMinutes);

        if ($minSince !== null && $minSince->gt($since)) {
            $since = $minSince;
        }

        $prior = SensorReading::query()
            ->whereNotNull($column)
            ->where('recorded_at', '>=', $since)
            ->when($currentReadingId !== null, fn ($query) => $query->where('id', '<', $currentReadingId))
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->limit($priorNeeded)
            ->pluck($column)
            ->map(static fn ($value): float => (float) $value)
            ->all();

        return [$currentValue, ...array_values($prior)];
    }

    /**
     * @param  list<float>  $readings
     */
    private function isSustainedBelow(array $readings, float $threshold, int $requiredConsecutive): bool
    {
        if (count($readings) < $requiredConsecutive) {
            return false;
        }

        foreach ($readings as $value) {
            if ($value >= $threshold) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<float>  $readings
     */
    private function isSustainedAtOrBelow(array $readings, float $threshold, int $requiredConsecutive): bool
    {
        if (count($readings) < $requiredConsecutive) {
            return false;
        }

        foreach ($readings as $value) {
            if ($value > $threshold) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<float>  $readings
     */
    private function isSustainedAbove(array $readings, float $threshold, int $requiredConsecutive): bool
    {
        if (count($readings) < $requiredConsecutive) {
            return false;
        }

        foreach ($readings as $value) {
            if ($value <= $threshold) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{sensor: string, value: float|int, threshold: string, message: string}
     */
    private function alert(
        string $sensor,
        float|int $value,
        string $threshold,
        string $message,
    ): array {
        return [
            'sensor' => $sensor,
            'value' => $value,
            'threshold' => $threshold,
            'message' => $message,
        ];
    }
}
