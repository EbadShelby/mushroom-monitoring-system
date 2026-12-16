<?php

namespace App\Http\Controllers;

use App\Models\GrowingCycle;
use App\Models\SensorReading;
use App\Services\GrowthVisionService;
use App\Services\ThresholdService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

class ReportController extends Controller
{
    public function index(): Response
    {
        $cycles = GrowingCycle::orderByDesc('start_date')->get([
            'id', 'name', 'mushroom_variety', 'start_date', 'end_date', 'status', 'created_at',
        ]);

        return Inertia::render('reports/Index', [
            'cycles' => $cycles,
        ]);
    }

    public function show(GrowingCycle $cycle, GrowthVisionService $vision): HttpResponse
    {
        $dailyAverages = SensorReading::query()
            ->where('growing_cycle_id', $cycle->id)
            ->selectRaw('DATE(recorded_at) as date,
                ROUND(AVG(temperature), 1) as avg_temperature,
                ROUND(AVG(humidity), 1) as avg_humidity,
                ROUND(AVG(co2_raw), 0) as avg_co2,
                ROUND(AVG(light_level), 1) as avg_light')
            ->groupByRaw('DATE(recorded_at)')
            ->orderBy('date')
            ->get();

        $thresholds = app(ThresholdService::class)->thresholds();
        $breachSummary = $cycle->breachSummary($thresholds);

        $measurements = $cycle->measurements()
            ->with('user:id,name')
            ->orderBy('observed_date')
            ->get();

        $growthSnapshots = $cycle->snapshots()
            ->where('ai_status', 'completed')
            ->where(static function ($q): void {
                $q->whereNotNull('ai_max_height_cm')
                    ->orWhereNotNull('ai_max_cap_diameter_cm');
            })
            ->orderBy('captured_date')
            ->orderBy('id')
            ->get([
                'id', 'growing_cycle_id', 'captured_date', 'created_at', 'file_name',
                'ai_status', 'ai_growth_stage', 'ai_pin_count',
                'ai_avg_height_cm', 'ai_max_height_cm',
                'ai_avg_cap_diameter_cm', 'ai_max_cap_diameter_cm', 'ai_detections',
            ]);

        $vision->attachGrowthDeltas($growthSnapshots);

        $maxHeights = $growthSnapshots->pluck('ai_max_height_cm')->filter(static fn ($v): bool => $v !== null);
        $maxCaps = $growthSnapshots->pluck('ai_max_cap_diameter_cm')->filter(static fn ($v): bool => $v !== null);

        $growthSummary = [
            'peak_height_cm' => $maxHeights->isNotEmpty() ? round((float) $maxHeights->max(), 1) : null,
            'peak_cap_cm' => $maxCaps->isNotEmpty() ? round((float) $maxCaps->max(), 1) : null,
        ];

        $dayCount = $cycle->dayCount();

        $pdf = Pdf::loadView('reports.cycle-report', compact(
            'cycle',
            'dailyAverages',
            'breachSummary',
            'measurements',
            'growthSnapshots',
            'growthSummary',
            'dayCount',
            'thresholds',
        ))->setPaper('a4', 'portrait');

        $filename = 'cycle-report-'.str($cycle->name)->slug().'-'.now()->format('Ymd').'.pdf';

        return $pdf->download($filename);
    }
}
