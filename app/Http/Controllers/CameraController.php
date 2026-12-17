<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\CameraSnapshotController;
use App\Models\CameraSnapshot;
use App\Models\GrowingCycle;
use App\Models\UserLog;
use App\Services\GrowthVisionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class CameraController extends Controller
{
    public function index(Request $request, GrowthVisionService $vision): Response
    {
        $cycleId = $request->query('cycle_id');
        $date = $request->query('date');

        $cycles = GrowingCycle::orderByRaw("FIELD(status, 'active', 'completed', 'cancelled')")
            ->orderByDesc('start_date')
            ->get(['id', 'name', 'status']);

        $snapshots = CameraSnapshot::query()
            ->with('growingCycle:id,name')
            ->with('uploader:id,name')
            ->when($cycleId, fn ($q) => $q->where('growing_cycle_id', $cycleId))
            ->when($date, fn ($q) => $q->whereDate('captured_date', $date))
            ->orderByDesc('captured_date')
            ->orderByDesc('id')
            ->get([
                'id', 'growing_cycle_id', 'file_path', 'file_name', 'flush_number',
                'captured_date', 'notes', 'uploaded_by', 'created_at',
                'ai_status', 'ai_model', 'ai_growth_stage', 'ai_summary',
                'ai_pin_count', 'ai_avg_height_cm', 'ai_max_height_cm',
                'ai_avg_cap_diameter_cm', 'ai_max_cap_diameter_cm',
                'ai_detections', 'ai_annotated_path', 'ai_error', 'ai_analyzed_at',
            ]);

        $vision->attachGrowthDeltas($snapshots, lookupPriorForFirst: $date !== null);

        return Inertia::render('camera/Index', [
            'snapshots' => $snapshots,
            'cycles' => $cycles,
            'filters' => ['cycle_id' => $cycleId ? (int) $cycleId : null, 'date' => $date],
        ]);
    }

    public function store(Request $request, GrowthVisionService $vision): JsonResponse
    {
        $data = $request->validate([
            'growing_cycle_id' => ['required', 'integer', 'exists:growing_cycles,id'],
            'flush_number' => ['nullable', 'integer', 'min:1'],
            'captured_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
        ], [
            'growing_cycle_id.required' => 'Please select a growing cycle.',
            'growing_cycle_id.exists' => 'The selected growing cycle does not exist.',
            'photo.uploaded' => 'The photo exceeds the server upload size limit or failed to upload.',
        ]);

        $path = $request->file('photo')->store('snapshots', 'public');

        if ($path === false) {
            return response()->json(['error' => 'File upload failed.'], 500);
        }

        $fileName = basename($path);

        $snapshot = CameraSnapshot::create([
            'growing_cycle_id' => $data['growing_cycle_id'],
            'flush_number' => $data['flush_number'] ?? 1,
            'captured_date' => $data['captured_date'],
            'notes' => $data['notes'] ?? null,
            'file_path' => $path,
            'file_name' => $fileName,
            'uploaded_by' => $request->user()?->id,
            'ai_status' => $vision->shouldAutoAnalyze() ? 'pending' : null,
        ]);

        UserLog::record('Uploaded camera snapshot', $snapshot->file_name);

        return response()->json(['success' => true, 'snapshot' => $snapshot]);
    }

    public function requestCapture(Request $request): JsonResponse
    {
        $user = $request->user();

        $isNewRequest = Cache::add(
            CameraSnapshotController::CAPTURE_REQUEST_KEY,
            ['id' => $user?->id, 'name' => $user->name ?? 'Unknown'],
            now()->addMinute(),
        );

        if ($isNewRequest) {
            UserLog::record('Requested camera capture', $user->name ?? 'Unknown');
        }

        return response()->json(['success' => true, 'already_pending' => ! $isNewRequest], 202);
    }

    public function destroy(CameraSnapshot $cameraSnapshot): JsonResponse
    {
        $fileName = $cameraSnapshot->file_name;
        Storage::disk('public')->delete($cameraSnapshot->file_path);

        if ($cameraSnapshot->ai_annotated_path !== null) {
            Storage::disk('public')->delete($cameraSnapshot->ai_annotated_path);
        }

        $cameraSnapshot->delete();

        UserLog::record('Deleted camera snapshot', $fileName);

        return response()->json(['success' => true]);
    }
}
