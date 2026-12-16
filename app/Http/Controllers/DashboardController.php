<?php

namespace App\Http\Controllers;

use App\Models\ActuatorLog;
use App\Models\AlertLog;
use App\Models\CameraSnapshot;
use App\Models\GrowingCycle;
use App\Services\GrowthVisionService;
use App\Services\HumidifierMistService;
use App\Services\ThresholdService;
use App\Support\LedSchedule;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __construct(
        private HumidifierMistService $mist,
        private ThresholdService $thresholdService,
        private GrowthVisionService $vision,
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
                    ->first([
                        'id', 'growing_cycle_id', 'file_path', 'file_name', 'flush_number',
                        'captured_date', 'created_at', 'ai_status', 'ai_growth_stage',
                        'ai_summary', 'ai_pin_count', 'ai_avg_height_cm', 'ai_max_height_cm',
                        'ai_avg_cap_diameter_cm', 'ai_max_cap_diameter_cm', 'ai_detections',
                        'ai_annotated_path', 'ai_analyzed_at',
                    ]);

                if ($snapshot) {
                    $snapshot->setAttribute(
                        'snapshot_number',
                        CameraSnapshot::where('growing_cycle_id', $activeCycle->id)->count()
                    );
                    $this->vision->attachDeltaForSnapshot($snapshot);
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

                $readings = DB::table('sensor_readings')
                    ->where('recorded_at', '>=', $timeWindow)
                    ->orderBy('recorded_at')
                    ->select(['recorded_at', 'temperature', 'humidity'])
                    ->cursor();

                if ($interval === '1m') {
                    $points = [];
                    foreach ($readings as $r) {
                        $points[] = [
                            'time' => Carbon::parse((string) $r->recorded_at)->toIso8601String(),
                            'temperature' => $r->temperature !== null ? (float) $r->temperature : null,
                            'humidity' => $r->humidity !== null ? (float) $r->humidity : null,
                        ];
                    }

                    return $points;
                }

                $intervalSeconds = match ($interval) {
                    '15m' => 15 * 60,
                    '1h' => 60 * 60,
                    default => 5 * 60,
                };

                /** @var array<int, array{tempSum: float, tempCount: int, humSum: float, humCount: int}> $grouped */
                $grouped = [];
                foreach ($readings as $r) {
                    $rawTs = strtotime((string) $r->recorded_at);
                    $timestamp = $rawTs !== false ? $rawTs : Carbon::parse((string) $r->recorded_at)->getTimestamp();
                    $roundedTime = (int) (floor($timestamp / $intervalSeconds) * $intervalSeconds);

                    if (! isset($grouped[$roundedTime])) {
                        $grouped[$roundedTime] = ['tempSum' => 0.0, 'tempCount' => 0, 'humSum' => 0.0, 'humCount' => 0];
                    }

                    if ($r->temperature !== null) {
                        $grouped[$roundedTime]['tempSum'] += (float) $r->temperature;
                        $grouped[$roundedTime]['tempCount']++;
                    }

                    if ($r->humidity !== null) {
                        $grouped[$roundedTime]['humSum'] += (float) $r->humidity;
                        $grouped[$roundedTime]['humCount']++;
                    }
                }

                $chartData = [];
                foreach ($grouped as $time => $values) {
                    $chartData[] = [
                        'time' => Carbon::createFromTimestamp($time)->toIso8601String(),
                        'temperature' => $values['tempCount'] > 0
                            ? round($values['tempSum'] / $values['tempCount'], 1)
                            : null,
                        'humidity' => $values['humCount'] > 0
                            ? round($values['humSum'] / $values['humCount'], 1)
                            : null,
                    ];
                }

                return $chartData;
            }),
        ]);
    }
}
