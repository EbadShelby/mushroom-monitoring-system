<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GrowingCycle;
use App\Models\SensorReading;
use App\Models\Setting;
use App\Services\FirebaseService;
use App\Services\HumidifierMistService;
use App\Services\SmsService;
use App\Services\ThresholdService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class SensorController extends Controller
{
    public function __construct(
        private FirebaseService $firebase,
        private SmsService $sms,
        private ThresholdService $threshold,
        private HumidifierMistService $mist,
    ) {}

    /**
     * POST /api/sensor-data
     *
     * Entry point for the ESP32. Validates incoming sensor payload, persists it
     * to MySQL, syncs the latest values to Firebase, checks thresholds and sends
     * SMS alerts / triggers actuator commands as needed.
     *
     * Actuator commands returned by ThresholdService are applied here — not inside
     * the service — so that all Firebase writes and logging are consolidated in one
     * place. Commands are skipped for any actuator with an active manual override.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'temperature' => ['nullable', 'numeric', 'min:-20', 'max:80'],
            'humidity' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'co2_raw' => ['nullable', 'integer', 'min:0', 'max:4095'],
            'light_level' => ['nullable', 'numeric', 'min:0'],
            'soil_moisture' => ['nullable', 'integer', 'min:0', 'max:100'],
            'soil_status' => ['nullable', 'string', 'in:moist,dry,critical,MOIST,DRY,CRITICAL'],
        ]);

        // ── 1. Find the active growing cycle (nullable — sensors may run without one) ──
        $activeCycle = GrowingCycle::where('status', 'active')->latest('start_date')->first();

        // ── 2. Persist to MySQL ────────────────────────────────────────────────
        $reading = SensorReading::create([
            'growing_cycle_id' => $activeCycle?->id,
            'temperature' => $data['temperature'] ?? null,
            'humidity' => $data['humidity'] ?? null,
            'co2_raw' => $data['co2_raw'] ?? null,
            'light_level' => $data['light_level'] ?? null,
            'soil_moisture' => $data['soil_moisture'] ?? null,
            'soil_status' => $data['soil_status'] ?? null,
            'recorded_at' => now(),
        ]);

        // ── 3. Push latest values to Firebase (non-blocking best-effort) ──────
        $this->firebase->updateSensors([
            'temperature' => $data['temperature'] ?? null,
            'humidity' => $data['humidity'] ?? null,
            'co2_raw' => $data['co2_raw'] ?? null,
            'light_level' => $data['light_level'] ?? null,
            'soil_moisture' => $data['soil_moisture'] ?? null,
            'soil_status' => $data['soil_status'] ?? null,
            'last_updated' => now()->toISOString(),
        ]);

        // ── 4. Evaluate thresholds ─────────────────────────────────────────────
        $result = $this->threshold->evaluate($data, $activeCycle, $reading->id);

        // Close any stale "on" log when Firebase explicitly confirms the actuator is already "off"
        foreach ($result['reconcile'] as $actuator => $reconciledState) {
            $this->threshold->logActuatorCommand(
                actuator: $actuator,
                action: $reconciledState,
                trigger: 'automatic',
                triggeredBy: 'state_sync',
            );
        }

        // ── 5. Dispatch SMS alerts ─────────────────────────────────────────────
        // Environmental SMS alerts only run during an active growing cycle so
        // an empty/idle chamber does not burn SMS credits.
        $alertsTriggered = 0;

        if ($activeCycle !== null) {
            foreach ($result['alerts'] as $alert) {
                $this->sms->sendAlert([
                    'growing_cycle_id' => $activeCycle->id,
                    'sensor' => $alert['sensor'],
                    'value' => $alert['value'],
                    'threshold' => $alert['threshold'],
                    'message' => $alert['message'],
                ]);
                $alertsTriggered++;
            }
        }

        // Low water tank warning (only while misting during an active cycle, long cooldown to avoid SMS flooding)
        if ($activeCycle !== null && $this->mist->isRunning() && ($tankAlert = $this->mist->lowTankAlert()) !== null) {
            $this->sms->sendAlert([
                ...$tankAlert,
                'growing_cycle_id' => $activeCycle->id,
            ], (int) config('humidifier.low_tank_alert_cooldown_minutes'));
            $alertsTriggered++;
        }

        // ── 6. Apply actuator commands ─────────────────────────────────────────
        // Skip any actuator that has an active manual override (set via the UI).
        // This prevents automation from overwriting manual control during demos
        // or whenever the operator needs direct relay control.
        $commandsApplied = 0;

        foreach ($result['commands'] as $actuator => $desiredState) {
            if ($desiredState === null) {
                continue; // no change needed
            }

            if (Setting::get("override_{$actuator}") === '1') {
                continue; // manual override active — automation is paused for this relay
            }

            $this->firebase->setActuator($actuator, $desiredState);

            $this->threshold->logActuatorCommand(
                actuator: $actuator,
                action: $desiredState,
                trigger: 'automatic',
            );

            $commandsApplied++;
        }

        return response()->json([
            'success' => true,
            'reading_id' => $reading->id,
            'cycle_id' => $activeCycle?->id,
            'alerts_triggered' => $alertsTriggered,
            'commands_applied' => $commandsApplied,
            'recorded_at' => $reading->recorded_at,
        ], 201);
    }

    /**
     * POST /api/sensor-data/batch
     *
     * Accepts offline readings buffered on the ESP32 (LittleFS) while Wi-Fi or
     * internet was unavailable and backfills them into MySQL using their
     * original recorded_at timestamps. Deduplicates by recorded_at so retries
     * are idempotent, and intentionally skips live Firebase overwrites, SMS
     * alerts, and actuator commands so stale data never disrupts live state.
     */
    public function storeBatch(Request $request): JsonResponse
    {
        $data = $request->validate([
            'readings' => ['required', 'array', 'min:1', 'max:100'],
            'readings.*.temperature' => ['nullable', 'numeric', 'min:-20', 'max:80'],
            'readings.*.humidity' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'readings.*.co2_raw' => ['nullable', 'integer', 'min:0', 'max:4095'],
            'readings.*.light_level' => ['nullable', 'numeric', 'min:0'],
            'readings.*.soil_moisture' => ['nullable', 'integer', 'min:0', 'max:100'],
            'readings.*.soil_status' => ['nullable', 'string', 'in:moist,dry,critical,MOIST,DRY,CRITICAL'],
            'readings.*.recorded_at' => ['required', 'date', 'after_or_equal:2024-01-01'],
        ]);

        $activeCycle = GrowingCycle::where('status', 'active')->latest('start_date')->first();
        $now = now();
        $appTimezone = (string) config('app.timezone', 'UTC');

        $normalized = [];

        foreach ($data['readings'] as $item) {
            $recordedAt = Carbon::parse($item['recorded_at'])->timezone($appTimezone);

            if ($recordedAt->gt($now)) {
                $recordedAt = $now->copy();
            }

            $normalized[] = [
                'recorded_at' => $recordedAt->format('Y-m-d H:i:s'),
                'temperature' => $item['temperature'] ?? null,
                'humidity' => $item['humidity'] ?? null,
                'co2_raw' => $item['co2_raw'] ?? null,
                'light_level' => $item['light_level'] ?? null,
                'soil_moisture' => $item['soil_moisture'] ?? null,
                'soil_status' => isset($item['soil_status']) ? strtolower((string) $item['soil_status']) : null,
            ];
        }

        $timestamps = array_column($normalized, 'recorded_at');

        if ($timestamps === []) {
            return response()->json([
                'success' => true,
                'inserted' => 0,
                'skipped' => 0,
                'cycle_id' => $activeCycle?->id,
            ], 201);
        }

        $minTimestamp = min($timestamps);
        $maxTimestamp = max($timestamps);

        $existingTimestamps = SensorReading::query()
            ->whereBetween('recorded_at', [$minTimestamp, $maxTimestamp])
            ->pluck('recorded_at')
            ->map(static fn ($ts): string => Carbon::parse((string) $ts)->format('Y-m-d H:i:s'))
            ->flip()
            ->all();

        $rowsToInsert = [];
        $seenInBatch = [];
        $skipped = 0;
        $nowFormatted = $now->format('Y-m-d H:i:s');

        foreach ($normalized as $entry) {
            $tsKey = $entry['recorded_at'];

            if (isset($existingTimestamps[$tsKey]) || isset($seenInBatch[$tsKey])) {
                $skipped++;

                continue;
            }

            $seenInBatch[$tsKey] = true;
            $rowsToInsert[] = [
                'growing_cycle_id' => $activeCycle?->id,
                'temperature' => $entry['temperature'],
                'humidity' => $entry['humidity'],
                'co2_raw' => $entry['co2_raw'],
                'light_level' => $entry['light_level'],
                'soil_moisture' => $entry['soil_moisture'],
                'soil_status' => $entry['soil_status'],
                'recorded_at' => $tsKey,
                'created_at' => $nowFormatted,
                'updated_at' => $nowFormatted,
            ];
        }

        if ($rowsToInsert !== []) {
            SensorReading::insert($rowsToInsert);
        }

        return response()->json([
            'success' => true,
            'inserted' => count($rowsToInsert),
            'skipped' => $skipped,
            'cycle_id' => $activeCycle?->id,
        ], 201);
    }
}
