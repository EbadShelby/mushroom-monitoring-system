<?php

use App\Console\Commands\AnalyzePendingSnapshots;
use App\Console\Commands\EnforceLedSchedule;
use App\Console\Commands\RunHumidifierBoost;
use App\Http\Controllers\Api\CameraSnapshotController;
use App\Models\GrowingCycle;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

// Run every minute to enforce the LED on/off schedule
Schedule::command(EnforceLedSchedule::class)->everyMinute()->withoutOverlapping(2);

// Run every minute to analyze pending camera snapshots (and auto-retry transient 503/429 failures)
Schedule::command(AnalyzePendingSnapshots::class, ['--retry-transient', '--limit=10'])->everyMinute()->withoutOverlapping(5);

// Morning & evening sensor-capped misting boost (7:00 AM & 7:00 PM; skips if RH >= 85%)
Schedule::command(RunHumidifierBoost::class)->cron('0 7,19 * * *')->timezone('Asia/Manila')->withoutOverlapping(2);

// Afternoon conditional misting boost (1:00 PM; skips if RH >= 85% or humidifier ran within boost_min_idle_hours)
Schedule::command(RunHumidifierBoost::class, ['--require-idle'])->cron('0 13 * * *')->timezone('Asia/Manila')->withoutOverlapping(2);

$scheduleCapture = static function (): void {
    if (! GrowingCycle::query()->where('status', 'active')->exists()) {
        return;
    }

    Cache::add(
        CameraSnapshotController::CAPTURE_REQUEST_KEY,
        ['scheduled' => true],
        now()->addMinutes(5),
    );
};

// Daytime captures using the grow LED: 06:01 (after 6am ON), 09:00, 12:00, 15:00, 17:59 (before 6pm OFF)
Schedule::call($scheduleCapture)->cron('1 6 * * *')->timezone('Asia/Manila')->name('camera-capture-6am');
Schedule::call($scheduleCapture)->cron('0 9,12,15 * * *')->timezone('Asia/Manila')->name('camera-capture-day');
Schedule::call($scheduleCapture)->cron('59 17 * * *')->timezone('Asia/Manila')->name('camera-capture-6pm');

// Nighttime captures (rely on ESP32-CAM flash): 9pm, 12am, 3am
Schedule::call($scheduleCapture)->cron('0 0,3,21 * * *')->timezone('Asia/Manila')->name('camera-capture-night');
