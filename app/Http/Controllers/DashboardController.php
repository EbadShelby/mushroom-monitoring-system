<?php

namespace App\Http\Controllers;

use App\Models\ActuatorLog;
use App\Models\AlertLog;
use App\Models\CameraSnapshot;
use App\Models\GrowingCycle;
use App\Models\SensorReading;
use App\Services\HumidifierMistService;
use App\Services\ThresholdService;
use App\Support\LedSchedule;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __construct(
        private HumidifierMistService $mist,
        private ThresholdService $thresholdService,
    ) {}

    public function index(Request $request): Response
    {
        $activeCycle = GrowingCycle::where('status', 'active')
            ->orderByDesc('start_date')
            ->first();

        return Inertia::render('Dashboard', [
            'tank' => $this->mist->tank(now()),
            'mist' => fn () => $this->mist->summary(),
            'ledSchedule' => fn () => LedSchedule::window(),
            'thresholds' => fn () => $this->thresholdService->thresholds(),
            'lastHumidifierOffAt' => fn () => ActuatorLog::query()
                ->where('actuator', 'humidifier')
                ->where('action', 'off')
                ->latest('triggered_at')
                ->value('triggered_at')?->toIso8601String(),
            'activeCycle' => Inertia::defer(fn () => $activeCycle ? [
                'id' => $activeCycle->id,
                'name' => $activeCycle->name,
                'mushroom_variety' => $activeCycle->mushroom_variety,
                'substrate_type' => $activeCycle->substrate_type,
                'start_date' => $activeCycle->start_date,
                'status' => $activeCycle->status,
                'day_count' => $activeCycle->dayCount(),
            ] : null),

            'latestSnapshot' => Inertia::defer(function () use ($activeCycle) {
                if (! $activeCycle) {
                    return null;
                }

                $snapshot = CameraSnapshot::where('growing_cycle_id', $activeCycle->id)
                    ->orderByDesc('captured_date')
                    ->orderByDesc('id')
                    ->first(['id', 'file_path', 'file_name', 'flush_number', 'captured_date']);

                if ($snapshot) {
                    $snapshot->setAttribute(
                        'snapshot_number',
                        CameraSnapshot::where('growing_cycle_id', $activeCycle->id)->count()
                    );
                }

                return $snapshot;
            }),

            'lastAlert' => Inertia::defer(fn () => AlertLog::orderByDesc('sent_at')
                ->first(['id', 'sensor', 'value_at_alert', 'threshold_exceeded', 'message', 'status', 'sent_at'])),

            'chartData' => Inertia::defer(function () use ($request) {
                $interval = $request->query('chart_interval', '5m');
                $timeWindow = match ($interval) {
                    '1m' => now()->subHour(),
                    '15m' => now()->subHours(24),
                    '1h' => now()->subDays(7),
                    default => now()->subHours(6),
                };

                $readings = SensorReading::where('recorded_at', '>=', $timeWindow)
                    ->orderBy('recorded_at')
                    ->get(['recorded_at', 'temperature', 'humidity']);

                if ($interval === '1m') {
                    return array_values($readings->map(fn (SensorReading $r) => [
                        'time' => Carbon::parse($r->recorded_at)->toIso8601String(),
                        'temperature' => $r->temperature,
                        'humidity' => $r->humidity,
                    ])->all());
                }

                $intervalSeconds = match ($interval) {
                    '15m' => 15 * 60,
                    '1h' => 60 * 60,
                    default => 5 * 60,
                };

                /** @var array<int, array{temp: list<float|null>, hum: list<float|null>}> $grouped */
                $grouped = [];
                foreach ($readings as $r) {
                    $timestamp = (int) Carbon::parse($r->recorded_at)->timestamp;
                    $roundedTime = (int) (floor($timestamp / $intervalSeconds) * $intervalSeconds);

                    if (! isset($grouped[$roundedTime])) {
                        $grouped[$roundedTime] = ['temp' => [], 'hum' => []];
                    }
                    $grouped[$roundedTime]['temp'][] = $r->temperature;
                    $grouped[$roundedTime]['hum'][] = $r->humidity;
                }

                $chartData = [];
                foreach ($grouped as $time => $values) {
                    $chartData[] = [
                        'time' => Carbon::createFromTimestamp($time)->toIso8601String(),
                        'temperature' => round(array_sum($values['temp']) / count($values['temp']), 1),
                        'humidity' => round(array_sum($values['hum']) / count($values['hum']), 1),
                    ];
                }

                return $chartData;
            }),
        ]);
    }
}
