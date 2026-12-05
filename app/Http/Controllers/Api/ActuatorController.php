<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActuatorLog;
use App\Services\FirebaseService;
use Illuminate\Http\JsonResponse;

class ActuatorController extends Controller
{
    public function __construct(private FirebaseService $firebase) {}

    /**
     * GET /api/actuator-commands
     *
     * ESP32 polls this endpoint to get the latest desired actuator states.
     * Falls back to the latest logged MySQL actuator states if Firebase returns
     * an empty array so temporary internet blips never falsely shut off relays.
     *
     * Example response:
     * {
     *   "humidifier": "on",
     *   "led": "off"
     * }
     */
    public function getPending(): JsonResponse
    {
        $actuators = $this->firebase->getActuators();

        if ($actuators === []) {
            foreach (['humidifier', 'led'] as $actuator) {
                $latestAction = ActuatorLog::query()
                    ->where('actuator', $actuator)
                    ->orderByDesc('triggered_at')
                    ->orderByDesc('id')
                    ->value('action');

                if (in_array($latestAction, ['on', 'off'], true)) {
                    $actuators[$actuator] = $latestAction;
                }
            }
        }

        // Ensure we always return both keys with a safe default for a brand-new setup
        $defaults = ['humidifier' => 'off', 'led' => 'off'];
        $commands = array_merge($defaults, $actuators);

        return response()->json($commands);
    }
}
