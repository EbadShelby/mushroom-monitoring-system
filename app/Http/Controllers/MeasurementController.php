<?php

namespace App\Http\Controllers;

use App\Models\MushroomMeasurement;
use App\Models\UserLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MeasurementController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'growing_cycle_id' => ['required', 'integer', 'exists:growing_cycles,id'],
            'observed_date' => ['required', 'date'],
            'flush_number' => ['nullable', 'integer', 'min:1', 'max:20'],
            'height_cm' => ['nullable', 'numeric', 'min:0'],
            'width_cm' => ['nullable', 'numeric', 'min:0'],
            'cap_diameter_cm' => ['nullable', 'numeric', 'min:0'],
            'pin_measurements' => ['nullable', 'array', 'max:200'],
            'pin_measurements.*.height_cm' => ['nullable', 'numeric', 'min:0'],
            'pin_measurements.*.width_cm' => ['nullable', 'numeric', 'min:0'],
            'pin_measurements.*.cap_diameter_cm' => ['nullable', 'numeric', 'min:0'],
            'fruiting_body_count' => ['nullable', 'integer', 'min:0'],
            'bags_harvested' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $measurement = MushroomMeasurement::create([
            ...$data,
            'flush_number' => $data['flush_number'] ?? 1,
            'pin_measurements' => MushroomMeasurement::normalizePinMeasurements($data['pin_measurements'] ?? null),
            'user_id' => $request->user()?->id,
        ]);

        $measurement->load('user:id,name');

        UserLog::record('Logged mushroom measurement', "Cycle #{$measurement->growing_cycle_id} ({$measurement->observed_date})");

        return response()->json(['success' => true, 'measurement' => $measurement]);
    }

    public function update(Request $request, MushroomMeasurement $mushroomMeasurement): JsonResponse
    {
        $data = $request->validate([
            'observed_date' => ['required', 'date'],
            'flush_number' => ['nullable', 'integer', 'min:1', 'max:20'],
            'height_cm' => ['nullable', 'numeric', 'min:0'],
            'width_cm' => ['nullable', 'numeric', 'min:0'],
            'cap_diameter_cm' => ['nullable', 'numeric', 'min:0'],
            'pin_measurements' => ['nullable', 'array', 'max:200'],
            'pin_measurements.*.height_cm' => ['nullable', 'numeric', 'min:0'],
            'pin_measurements.*.width_cm' => ['nullable', 'numeric', 'min:0'],
            'pin_measurements.*.cap_diameter_cm' => ['nullable', 'numeric', 'min:0'],
            'fruiting_body_count' => ['nullable', 'integer', 'min:0'],
            'bags_harvested' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $payload = [
            ...$data,
            'flush_number' => $data['flush_number'] ?? $mushroomMeasurement->flush_number,
        ];

        if ($request->exists('pin_measurements')) {
            $payload['pin_measurements'] = MushroomMeasurement::normalizePinMeasurements($data['pin_measurements'] ?? null);
        }

        $mushroomMeasurement->update($payload);
        $mushroomMeasurement->load('user:id,name');

        UserLog::record('Updated mushroom measurement', "Cycle #{$mushroomMeasurement->growing_cycle_id} ({$mushroomMeasurement->observed_date})");

        return response()->json(['success' => true, 'measurement' => $mushroomMeasurement]);
    }

    public function destroy(MushroomMeasurement $mushroomMeasurement): JsonResponse
    {
        $details = "Cycle #{$mushroomMeasurement->growing_cycle_id} ({$mushroomMeasurement->observed_date})";
        $mushroomMeasurement->delete();

        UserLog::record('Deleted mushroom measurement', $details);

        return response()->json(['success' => true]);
    }
}
