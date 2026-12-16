<?php

namespace App\Http\Controllers;

use App\Models\GrowingCycle;
use App\Models\MushroomMeasurement;
use App\Models\SensorReading;
use App\Models\UserLog;
use App\Services\GrowthVisionService;
use App\Services\ThresholdService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

class GrowingCycleController extends Controller
{
    public function index(Request $request): Response
    {
        $status = $request->query('status');

        $cycles = GrowingCycle::query()
            ->withCount('measurements')
            ->withSum('measurements', 'bags_harvested')
            ->when($status, fn ($q) => $q->where('status', $status))
            ->orderByRaw("FIELD(status, 'active', 'completed', 'cancelled')")
            ->orderByDesc('start_date')
            ->paginate(15)
            ->withQueryString();

        $cycleIds = $cycles->getCollection()->pluck('id');
        $flushRowsByCycle = MushroomMeasurement::query()
            ->whereIn('growing_cycle_id', $cycleIds)
            ->whereNotNull('bags_harvested')
            ->get(['growing_cycle_id', 'flush_number', 'bags_harvested'])
            ->groupBy('growing_cycle_id');

        $cycles->getCollection()->each(function (GrowingCycle $cycle) use ($flushRowsByCycle): void {
            /** @var Collection<int, MushroomMeasurement> $rows */
            $rows = $flushRowsByCycle->get($cycle->id, collect());
            $cycle->setAttribute('flush_progress', $this->buildFlushProgress($rows));
        });

        $comparableCycles = GrowingCycle::query()
            ->withCount('measurements')
            ->whereIn('status', ['active', 'completed'])
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->get(['id', 'name', 'mushroom_variety', 'status', 'start_date', 'end_date']);

        return Inertia::render('cycles/Index', [
            'cycles' => $cycles,
            'comparableCycles' => $comparableCycles,
            'filters' => ['status' => $status],
            'hasActiveCycle' => GrowingCycle::where('status', 'active')->exists(),
        ]);
    }

    /**
     * Return side-by-side climate averages, breach counts, and harvest measurement
     * summaries for 2 to 10 selected growing cycles.
     */
    public function compare(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:2', 'max:10'],
            'ids.*' => ['integer', 'distinct', 'exists:growing_cycles,id'],
        ]);

        $ids = array_map('intval', $data['ids']);

        $cycles = GrowingCycle::query()
            ->whereIn('id', $ids)
            ->orderBy('start_date')
            ->orderBy('id')
            ->get();

        $sensorAverages = SensorReading::query()
            ->whereIn('growing_cycle_id', $ids)
            ->selectRaw('growing_cycle_id,
                COUNT(*) as readings_count,
                ROUND(AVG(temperature), 1) as avg_temperature,
                ROUND(AVG(humidity), 1) as avg_humidity,
                ROUND(AVG(co2_raw), 0) as avg_co2,
                ROUND(AVG(light_level), 1) as avg_light,
                ROUND(AVG(soil_moisture), 1) as avg_moisture')
            ->groupBy('growing_cycle_id')
            ->get()
            ->keyBy('growing_cycle_id');

        $measurementsByCycle = MushroomMeasurement::query()
            ->whereIn('growing_cycle_id', $ids)
            ->get([
                'growing_cycle_id',
                'flush_number',
                'fruiting_body_count',
                'bags_harvested',
                'height_cm',
                'width_cm',
                'cap_diameter_cm',
            ])
            ->groupBy('growing_cycle_id');

        $thresholds = app(ThresholdService::class)->thresholds();

        $payload = $cycles->map(function (GrowingCycle $cycle) use ($sensorAverages, $measurementsByCycle, $thresholds): array {
            $avg = $sensorAverages->get($cycle->id);
            /** @var Collection<int, MushroomMeasurement> $cycleMeasurements */
            $cycleMeasurements = $measurementsByCycle->get($cycle->id, collect());
            $breaches = $cycle->breachSummary($thresholds);
            $totalBreaches = $breaches['temperature']
                + $breaches['humidity']
                + $breaches['co2']
                + $breaches['soil_moisture'];

            $hasFruitingBodies = $cycleMeasurements->contains(
                static fn (MushroomMeasurement $m): bool => $m->fruiting_body_count !== null,
            );
            $hasBagsHarvested = $cycleMeasurements->contains(
                static fn (MushroomMeasurement $m): bool => $m->bags_harvested !== null,
            );

            return [
                'id' => $cycle->id,
                'name' => $cycle->name,
                'mushroom_variety' => $cycle->mushroom_variety,
                'substrate_type' => $cycle->substrate_type,
                'status' => $cycle->status,
                'start_date' => $cycle->start_date,
                'end_date' => $cycle->end_date,
                'day_count' => $cycle->dayCount(),
                'readings_count' => $avg ? (int) $avg->readings_count : 0,
                'averages' => [
                    'temperature' => $avg?->avg_temperature !== null ? (float) $avg->avg_temperature : null,
                    'humidity' => $avg?->avg_humidity !== null ? (float) $avg->avg_humidity : null,
                    'co2' => $avg?->avg_co2 !== null ? (float) $avg->avg_co2 : null,
                    'light' => $avg?->avg_light !== null ? (float) $avg->avg_light : null,
                    'soil_moisture' => $avg?->avg_moisture !== null ? (float) $avg->avg_moisture : null,
                ],
                'breaches' => [
                    'temperature' => $breaches['temperature'],
                    'humidity' => $breaches['humidity'],
                    'co2' => $breaches['co2'],
                    'soil_moisture' => $breaches['soil_moisture'],
                    'total' => $totalBreaches,
                ],
                'harvest' => [
                    'records_count' => $cycleMeasurements->count(),
                    'total_fruiting_bodies' => $hasFruitingBodies ? (int) $cycleMeasurements->sum('fruiting_body_count') : null,
                    'total_bags_harvested' => $hasBagsHarvested ? (int) $cycleMeasurements->sum('bags_harvested') : null,
                    'total_bags' => $cycle->totalBags(),
                    'flush_progress' => $this->buildFlushProgress($cycleMeasurements),
                    'avg_height_cm' => $this->weightedHarvestAverage($cycleMeasurements, 'height_cm'),
                    'avg_width_cm' => $this->weightedHarvestAverage($cycleMeasurements, 'width_cm'),
                    'avg_cap_diameter_cm' => $this->weightedHarvestAverage($cycleMeasurements, 'cap_diameter_cm'),
                ],
            ];
        })->values()->all();

        return response()->json([
            'cycles' => $payload,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (GrowingCycle::where('status', 'active')->exists()) {
            return response()->json([
                'message' => 'An active growing cycle is already running. Please end or cancel it before creating a new one.',
            ], 422);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'mushroom_variety' => ['required_without:fruiting_bags', 'nullable', 'string', 'max:255'],
            'fruiting_bags' => ['nullable', 'array', 'min:1'],
            'fruiting_bags.*.variety' => ['required', 'string', 'max:255'],
            'fruiting_bags.*.count' => ['required', 'integer', 'min:1', 'max:10000'],
            'substrate_type' => ['required', 'string', 'max:255'],
            'start_date' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        if (! empty($data['fruiting_bags'])) {
            $summary = collect($data['fruiting_bags'])
                ->map(fn (array $bag): string => "{$bag['count']}× {$bag['variety']}")
                ->implode(', ');
            $data['mushroom_variety'] = mb_substr($summary, 0, 255);
        }

        $cycle = GrowingCycle::create([
            ...$data,
            'status' => 'active',
        ]);

        UserLog::record('Created growing cycle', $cycle->name);

        return response()->json(['success' => true, 'cycle' => $cycle]);
    }

    public function show(GrowingCycle $cycle): Response
    {
        $thresholds = app(ThresholdService::class)->thresholds();
        $flushRows = $cycle->measurements()
            ->whereNotNull('bags_harvested')
            ->get(['flush_number', 'bags_harvested']);

        return Inertia::render('cycles/Show', [
            'thresholds' => $thresholds,
            'cycle' => [
                'id' => $cycle->id,
                'name' => $cycle->name,
                'mushroom_variety' => $cycle->mushroom_variety,
                'fruiting_bags' => $cycle->fruiting_bags,
                'substrate_type' => $cycle->substrate_type,
                'start_date' => $cycle->start_date,
                'end_date' => $cycle->end_date,
                'status' => $cycle->status,
                'notes' => $cycle->notes,
                'day_count' => $cycle->dayCount(),
                'total_bags' => $cycle->totalBags(),
                'bags_harvested' => (int) $flushRows->sum('bags_harvested'),
                'flush_progress' => $this->buildFlushProgress($flushRows),
            ],

            'dailyAverages' => Inertia::defer(function () use ($cycle) {
                return SensorReading::query()
                    ->where('growing_cycle_id', $cycle->id)
                    ->selectRaw('DATE(recorded_at) as date,
                        ROUND(AVG(temperature), 1) as avg_temperature,
                        ROUND(AVG(humidity), 1) as avg_humidity,
                        ROUND(AVG(co2_raw), 0) as avg_co2,
                        ROUND(AVG(light_level), 1) as avg_light')
                    ->groupByRaw('DATE(recorded_at)')
                    ->orderBy('date')
                    ->get();
            }),

            'breachSummary' => Inertia::defer(fn () => $cycle->breachSummary($thresholds)),

            'measurements' => Inertia::defer(fn () => $cycle->measurements()
                ->with('user:id,name')
                ->orderByDesc('observed_date')
                ->orderByDesc('id')
                ->get([
                    'id', 'growing_cycle_id', 'user_id', 'observed_date',
                    'flush_number', 'weight_g', 'height_cm', 'width_cm', 'cap_diameter_cm',
                    'pin_measurements', 'fruiting_body_count', 'bags_harvested', 'notes',
                ])),

            'snapshots' => Inertia::defer(function () use ($cycle) {
                $snapshots = $cycle->snapshots()
                    ->orderByDesc('captured_date')
                    ->orderByDesc('id')
                    ->get([
                        'id', 'growing_cycle_id', 'file_path', 'file_name', 'flush_number',
                        'captured_date', 'notes', 'created_at',
                        'ai_status', 'ai_model', 'ai_growth_stage', 'ai_summary',
                        'ai_pin_count', 'ai_avg_height_cm', 'ai_max_height_cm',
                        'ai_avg_cap_diameter_cm', 'ai_max_cap_diameter_cm',
                        'ai_detections', 'ai_annotated_path', 'ai_error', 'ai_analyzed_at',
                    ]);

                app(GrowthVisionService::class)->attachGrowthDeltas($snapshots);

                return $snapshots;
            }),
        ]);
    }

    public function update(Request $request, GrowingCycle $cycle): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'mushroom_variety' => ['sometimes', 'nullable', 'string', 'max:255'],
            'fruiting_bags' => ['sometimes', 'nullable', 'array', 'min:1'],
            'fruiting_bags.*.variety' => ['required', 'string', 'max:255'],
            'fruiting_bags.*.count' => ['required', 'integer', 'min:1', 'max:10000'],
            'substrate_type' => ['sometimes', 'string', 'max:255'],
            'start_date' => ['sometimes', 'date'],
            'end_date' => ['nullable', 'date'],
            'status' => ['sometimes', 'string', 'in:active,completed,cancelled'],
            'notes' => ['nullable', 'string'],
        ]);

        $isReactivating = ($data['status'] ?? null) === 'active' && $cycle->status !== 'active';

        if ($isReactivating) {
            if (GrowingCycle::where('status', 'active')->where('id', '!=', $cycle->id)->exists()) {
                return response()->json([
                    'message' => 'Another growing cycle is already active. Please end or cancel it before reactivating this cycle.',
                ], 422);
            }

            if (! array_key_exists('end_date', $data)) {
                $data['end_date'] = null;
            }
        }

        if (! empty($data['fruiting_bags'])) {
            $summary = collect($data['fruiting_bags'])
                ->map(fn (array $bag): string => "{$bag['count']}× {$bag['variety']}")
                ->implode(', ');
            $data['mushroom_variety'] = mb_substr($summary, 0, 255);
        }

        $cycle->update($data);

        UserLog::record(
            $isReactivating ? 'Reactivated growing cycle' : 'Updated growing cycle',
            $cycle->name,
        );

        return response()->json(['success' => true, 'cycle' => $cycle->fresh()]);
    }

    public function endCycle(Request $request, GrowingCycle $cycle): JsonResponse
    {
        $data = $request->validate([
            'observed_date' => ['nullable', 'date'],
            'flush_number' => ['nullable', 'integer', 'min:1', 'max:20'],
            'fruiting_body_count' => ['nullable', 'integer', 'min:0'],
            'bags_harvested' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'height_cm' => ['nullable', 'numeric', 'min:0'],
            'width_cm' => ['nullable', 'numeric', 'min:0'],
            'cap_diameter_cm' => ['nullable', 'numeric', 'min:0'],
            'pin_measurements' => ['nullable', 'array', 'max:200'],
            'pin_measurements.*.height_cm' => ['nullable', 'numeric', 'min:0'],
            'pin_measurements.*.width_cm' => ['nullable', 'numeric', 'min:0'],
            'pin_measurements.*.cap_diameter_cm' => ['nullable', 'numeric', 'min:0'],
            'harvest_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $pinMeasurements = MushroomMeasurement::normalizePinMeasurements($data['pin_measurements'] ?? null);

        $hasHarvestData = ($data['fruiting_body_count'] ?? null) !== null
            || ($data['bags_harvested'] ?? null) !== null
            || ($data['height_cm'] ?? null) !== null
            || ($data['width_cm'] ?? null) !== null
            || ($data['cap_diameter_cm'] ?? null) !== null
            || $pinMeasurements !== null
            || trim((string) ($data['harvest_notes'] ?? '')) !== '';

        if ($hasHarvestData) {
            MushroomMeasurement::create([
                'growing_cycle_id' => $cycle->id,
                'user_id' => $request->user()?->id,
                'observed_date' => $data['observed_date'] ?? now()->toDateString(),
                'flush_number' => $data['flush_number'] ?? 1,
                'fruiting_body_count' => $data['fruiting_body_count'] ?? null,
                'bags_harvested' => $data['bags_harvested'] ?? null,
                'height_cm' => $data['height_cm'] ?? null,
                'width_cm' => $data['width_cm'] ?? null,
                'cap_diameter_cm' => $data['cap_diameter_cm'] ?? null,
                'pin_measurements' => $pinMeasurements,
                'notes' => $data['harvest_notes'] ?? null,
            ]);
        }

        $cycle->update([
            'status' => 'completed',
            'end_date' => now()->toDateString(),
        ]);

        UserLog::record('Ended growing cycle', $cycle->name);

        return response()->json(['success' => true, 'cycle' => $cycle->fresh()]);
    }

    public function destroy(GrowingCycle $cycle): JsonResponse
    {
        $cycle->update(['status' => 'cancelled']);

        UserLog::record('Cancelled growing cycle', $cycle->name);

        return response()->json(['success' => true]);
    }

    /**
     * Group bags harvested per flush number in ascending flush order.
     *
     * @param  Collection<int, MushroomMeasurement>  $rows
     * @return list<array{flush_number: int, bags_harvested: int}>
     */
    private function buildFlushProgress(Collection $rows): array
    {
        return $rows
            ->filter(static fn (MushroomMeasurement $row): bool => ($row->bags_harvested ?? 0) > 0)
            ->groupBy(static fn (MushroomMeasurement $row): int => max(1, (int) ($row->flush_number ?: 1)))
            ->sortKeys()
            ->map(static fn (Collection $group, int $flush): array => [
                'flush_number' => $flush,
                'bags_harvested' => (int) $group->sum('bags_harvested'),
            ])
            ->values()
            ->all();
    }

    /**
     * Compute a weighted average for a harvest metric across a cycle's records.
     * Prefers fruiting_body_count weighting, then bags_harvested weighting, and
     * falls back to a simple mean if any record with the metric lacks a weight.
     *
     * @param  Collection<int, MushroomMeasurement>  $rows
     */
    private function weightedHarvestAverage(Collection $rows, string $column): ?float
    {
        $metricRows = $rows->filter(
            static fn (MushroomMeasurement $row): bool => $row->getAttribute($column) !== null,
        );

        if ($metricRows->isEmpty()) {
            return null;
        }

        foreach (['fruiting_body_count', 'bags_harvested'] as $weightColumn) {
            $allWeighted = $metricRows->every(
                static fn (MushroomMeasurement $row): bool => ((int) ($row->getAttribute($weightColumn) ?? 0)) > 0,
            );

            if ($allWeighted) {
                $weightedSum = 0.0;
                $totalWeight = 0;

                foreach ($metricRows as $row) {
                    $weight = (int) $row->getAttribute($weightColumn);
                    $weightedSum += ((float) $row->getAttribute($column)) * $weight;
                    $totalWeight += $weight;
                }

                return round($weightedSum / $totalWeight, 1);
            }
        }

        $sum = $metricRows->sum(
            static fn (MushroomMeasurement $row): float => (float) $row->getAttribute($column),
        );

        return round($sum / $metricRows->count(), 1);
    }
}
