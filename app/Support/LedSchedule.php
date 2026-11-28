<?php

namespace App\Support;

use App\Models\Setting;
use Carbon\CarbonInterface;

class LedSchedule
{
    /**
     * Configured LED ON/OFF hours (0-23).
     *
     * @return array{on_hour: int, off_hour: int}
     */
    public static function window(): array
    {
        return [
            'on_hour' => (int) Setting::get('led_on_hour', 6),
            'off_hour' => (int) Setting::get('led_off_hour', 18),
        ];
    }

    /**
     * Determine whether the given hour (or current hour) falls inside the LED ON window.
     * Handles both daytime ranges (e.g. 6 -> 18) and overnight ranges (e.g. 20 -> 6).
     */
    public static function isWithinOnWindow(?int $hour = null): bool
    {
        ['on_hour' => $onHour, 'off_hour' => $offHour] = self::window();
        $currentHour = $hour ?? (int) now()->format('G');

        return $onHour < $offHour
            ? $currentHour >= $onHour && $currentHour < $offHour
            : $currentHour >= $onHour || $currentHour < $offHour;
    }

    /**
     * Start timestamp of the active LED ON window (or null if currently outside it).
     */
    public static function currentOnWindowStart(): ?CarbonInterface
    {
        if (! self::isWithinOnWindow()) {
            return null;
        }

        ['on_hour' => $onHour, 'off_hour' => $offHour] = self::window();
        $now = now();
        $currentHour = (int) $now->format('G');

        $start = $now->copy()->setTime($onHour, 0, 0);

        if ($onHour >= $offHour && $currentHour < $offHour) {
            return $start->subDay();
        }

        return $start;
    }

    /**
     * Same as isWithinOnWindow(), but skips the first few minutes after on_hour
     * so the ESP32 relay has time to physically switch the grow LED on.
     */
    public static function isWithinOnWindowAfterGrace(int $graceMinutes = 2): bool
    {
        if (! self::isWithinOnWindow()) {
            return false;
        }

        ['on_hour' => $onHour] = self::window();
        $now = now();

        if ((int) $now->format('G') === $onHour && (int) $now->format('i') < $graceMinutes) {
            return false;
        }

        return true;
    }
}
