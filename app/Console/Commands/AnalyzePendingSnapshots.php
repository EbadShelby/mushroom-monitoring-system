<?php

namespace App\Console\Commands;

use App\Models\CameraSnapshot;
use App\Services\GrowthVisionService;
use Illuminate\Console\Command;
use RuntimeException;

class AnalyzePendingSnapshots extends Command
{
    protected $signature = 'camera:analyze-pending
        {--limit=3 : Maximum number of snapshots to analyze per run}
        {--id= : Analyze a specific snapshot database ID}
        {--cycle= : Limit analysis to a specific growing cycle ID}
        {--from-number= : Start from this 1-based chronological Snapshot number (matching the UI)}
        {--from-date= : Start chronologically from this date (YYYY-MM-DD)}
        {--daytime-only : Only include daytime captures (06:00-18:59)}
        {--model= : Temporarily override Gemini model (forces gemini driver for this run)}
        {--all : Also analyze older ESP32-CAM snapshots that have never been analyzed}
        {--force : Re-analyze matching chamber snapshots even if already completed}
        {--retry-failed : Include snapshots whose previous analysis failed}
        {--retry-transient : Include recent failed snapshots from transient 503/429/timeout errors}
        {--reanalyze-model= : Re-analyze snapshots that were previously analyzed by this model}
        {--until-done : Keep retrying any failed snapshots across multiple passes until none fail}
        {--max-passes=5 : Maximum retry passes when --until-done is used}
        {--delay=0 : Seconds to pause between snapshots in a batch (e.g. --delay=13 for Gemini free tier)}';

    protected $description = 'Run mushroom growth measurement (local YOLOv11 or Gemini) on pending camera snapshots.';

    public function handle(GrowthVisionService $vision): int
    {
        $overrideModel = $this->option('model') !== null ? trim((string) $this->option('model')) : '';

        if ($overrideModel !== '') {
            config([
                'services.vision.driver' => 'gemini',
                'services.gemini.model' => $overrideModel,
                'services.gemini.fallback_models' => [],
            ]);
        }

        if (! $vision->isConfigured()) {
            $driver = $vision->driver();
            $this->line("Vision driver [{$driver}] is not configured — skipping snapshot analysis.");

            return self::SUCCESS;
        }

        $specificId = $this->option('id');

        if ($specificId !== null) {
            $snapshot = CameraSnapshot::find((int) $specificId);

            if ($snapshot === null) {
                $this->error("Snapshot #{$specificId} not found.");

                return self::FAILURE;
            }

            return $this->runSingle($vision, $snapshot) === null ? self::SUCCESS : self::FAILURE;
        }

        $targets = $this->selectSnapshots();

        if ($targets === []) {
            return self::SUCCESS;
        }

        // Local YOLOv11 runs all selected images in a single GPU/CPU batch pass (~0.02s/photo)
        if ($vision->driver() === 'yolo') {
            $batchModels = array_map(static fn (array $item): CameraSnapshot => $item['snapshot'], $targets);
            $outcomes = $vision->analyzeBatchWithYolo($batchModels);

            foreach ($targets as $item) {
                $snap = $item['snapshot'];
                $result = $outcomes[$snap->id] ?? null;
                $prefix = $this->snapshotPrefix($snap, $item['number']);

                if ($result === null || $result['error'] !== null) {
                    $this->warn("{$prefix} failed: ".($result['error'] ?? 'Unknown error'));

                    continue;
                }

                $this->printSuccess($prefix, $result['snapshot']);
            }

            return self::SUCCESS;
        }

        $untilDone = (bool) $this->option('until-done');
        $maxPasses = $untilDone ? max(1, (int) $this->option('max-passes')) : 1;
        $pauseSeconds = max(0, (int) config('services.gemini.retry_delay_seconds', 3)) * 3;
        $itemDelay = max(0, (int) $this->option('delay'));

        $queue = $targets;

        for ($pass = 1; $pass <= $maxPasses; $pass++) {
            if ($pass > 1) {
                $this->line(sprintf(
                    'Retry pass %d/%d for %d failed snapshot(s)...',
                    $pass,
                    $maxPasses,
                    count($queue),
                ));

                if ($pauseSeconds > 0) {
                    sleep($pauseSeconds);
                }
            }

            /** @var list<array{snapshot: CameraSnapshot, number: int|null}> $failed */
            $failed = [];
            $consecutive429 = 0;

            foreach ($queue as $idx => $item) {
                if ($idx > 0 && $itemDelay > 0) {
                    sleep($itemDelay);
                }

                $fresh = $item['snapshot']->fresh();

                if ($fresh === null) {
                    continue;
                }

                $error = $this->runSingle($vision, $fresh, $item['number']);

                if ($error !== null) {
                    $failed[] = ['snapshot' => $fresh, 'number' => $item['number']];

                    if (str_contains($error, 'HTTP 429')) {
                        $consecutive429++;

                        if ($this->isDailyQuotaError($error) || $consecutive429 >= 3) {
                            $this->error('Stopping batch early: Gemini API quota/rate limit hit (HTTP 429). Check https://aistudio.google.com/rate-limit or retry after quota resets.');

                            return self::SUCCESS;
                        }
                    } else {
                        $consecutive429 = 0;
                    }
                } else {
                    $consecutive429 = 0;
                }
            }

            if ($failed === []) {
                if ($pass > 1) {
                    $this->info('All snapshots succeeded with 0 failures.');
                }

                return self::SUCCESS;
            }

            $queue = $failed;
        }

        if ($untilDone) {
            $this->warn(sprintf(
                '%d snapshot(s) still failed after %d passes.',
                count($queue),
                $maxPasses,
            ));
        }

        return self::SUCCESS;
    }

    /**
     * @return list<array{snapshot: CameraSnapshot, number: int|null}>
     */
    private function selectSnapshots(): array
    {
        $limit = max(1, (int) $this->option('limit'));
        $cycleId = $this->option('cycle') !== null ? (int) $this->option('cycle') : null;
        $fromNumber = $this->option('from-number') !== null ? max(1, (int) $this->option('from-number')) : null;
        $fromDate = $this->option('from-date') !== null ? trim((string) $this->option('from-date')) : null;
        $reanalyzeModel = $this->option('reanalyze-model') !== null ? trim((string) $this->option('reanalyze-model')) : null;

        $statuses = ['pending'];

        if ($this->option('retry-failed')) {
            $statuses[] = 'failed';
        }

        $includeAll = (bool) $this->option('all');
        $forceAll = (bool) $this->option('force');
        $retryTransient = (bool) $this->option('retry-transient');
        $daytimeOnly = (bool) $this->option('daytime-only');

        if ($fromNumber !== null) {
            $ordered = CameraSnapshot::query()
                ->when($cycleId !== null, static fn ($q) => $q->where('growing_cycle_id', $cycleId))
                ->when($fromDate !== null && $fromDate !== '', static fn ($q) => $q->where('captured_date', '>=', $fromDate))
                ->orderBy('captured_date')
                ->orderBy('id')
                ->get();

            $sliced = $ordered->slice($fromNumber - 1);
            $selected = [];

            foreach ($sliced as $index => $snapshot) {
                if (count($selected) >= $limit) {
                    break;
                }

                if ($daytimeOnly && ! $this->isDaytimeCapture($snapshot)) {
                    continue;
                }

                if (! $this->isEligibleSnapshot($snapshot, $statuses, $includeAll, $forceAll, $retryTransient, $reanalyzeModel)) {
                    continue;
                }

                $selected[] = ['snapshot' => $snapshot, 'number' => $index + 1];
            }

            if ($selected === []) {
                $this->line("No eligible snapshots found starting from Snapshot {$fromNumber}.");
            }

            return $selected;
        }

        $query = CameraSnapshot::query()
            ->when($cycleId !== null, static fn ($q) => $q->where('growing_cycle_id', $cycleId))
            ->when($fromDate !== null && $fromDate !== '', static fn ($q) => $q->where('captured_date', '>=', $fromDate))
            ->where(function ($q) use ($statuses, $includeAll, $forceAll, $retryTransient, $reanalyzeModel): void {
                if ($forceAll) {
                    $q->where('notes', 'like', '%ESP32-CAM%')
                        ->orWhere('notes', 'like', 'Manual capture by %');

                    return;
                }

                $q->whereIn('ai_status', $statuses);

                if ($includeAll) {
                    $q->orWhere(function ($allQuery): void {
                        $allQuery->whereNull('ai_status')
                            ->where(function ($notesQuery): void {
                                $notesQuery->where('notes', 'like', '%ESP32-CAM%')
                                    ->orWhere('notes', 'like', 'Manual capture by %');
                            });
                    });
                }

                if ($retryTransient) {
                    $q->orWhere(function ($transientQuery): void {
                        $transientQuery->where('ai_status', 'failed')
                            ->where('updated_at', '>=', now()->subHours(6))
                            ->where(function ($errQuery): void {
                                $errQuery->where('ai_error', 'like', '%HTTP 5%')
                                    ->orWhere('ai_error', 'like', '%HTTP 429%')
                                    ->orWhere('ai_error', 'like', '%timed out%');
                            });
                    });
                }

                if ($reanalyzeModel !== null && $reanalyzeModel !== '') {
                    $q->orWhere('ai_model', $reanalyzeModel);
                }
            });

        if ($fromDate !== null && $fromDate !== '') {
            $query->orderBy('captured_date')->orderBy('id');
        } else {
            $query->orderByDesc('captured_date')->orderByDesc('id');
        }

        $results = [];
        $candidates = $daytimeOnly ? $query->get() : $query->limit($limit)->get();

        foreach ($candidates as $snapshot) {
            if (count($results) >= $limit) {
                break;
            }

            if ($daytimeOnly && ! $this->isDaytimeCapture($snapshot)) {
                continue;
            }

            $results[] = ['snapshot' => $snapshot, 'number' => null];
        }

        return $results;
    }

    /**
     * @param  list<string>  $statuses
     */
    private function isEligibleSnapshot(
        CameraSnapshot $snapshot,
        array $statuses,
        bool $includeAll,
        bool $forceAll,
        bool $retryTransient,
        ?string $reanalyzeModel,
    ): bool {
        $isChamberCapture = str_contains((string) $snapshot->notes, 'ESP32-CAM')
            || str_starts_with((string) $snapshot->notes, 'Manual capture by ');

        if ($forceAll && $isChamberCapture) {
            return true;
        }

        if (in_array($snapshot->ai_status, $statuses, true)) {
            return true;
        }

        if ($includeAll && $snapshot->ai_status === null && $isChamberCapture) {
            return true;
        }

        if ($retryTransient
            && $snapshot->ai_status === 'failed'
            && $snapshot->updated_at !== null
            && $snapshot->updated_at->greaterThanOrEqualTo(now()->subHours(6))
            && $this->isTransientError($snapshot->ai_error)) {
            return true;
        }

        if ($reanalyzeModel !== null
            && $reanalyzeModel !== ''
            && $snapshot->ai_model === $reanalyzeModel) {
            return true;
        }

        return false;
    }

    private function isDaytimeCapture(CameraSnapshot $snapshot): bool
    {
        if (preg_match('/^\d{8}_(\d{2})\d{4}_/', $snapshot->file_name, $match) === 1) {
            $hour = (int) $match[1];

            return $hour >= 6 && $hour <= 18;
        }

        if ($snapshot->created_at !== null) {
            $hour = (int) $snapshot->created_at->format('G');

            return $hour >= 6 && $hour <= 18;
        }

        return true;
    }

    private function isTransientError(?string $error): bool
    {
        if ($error === null || $error === '') {
            return false;
        }

        return str_contains($error, 'HTTP 5')
            || str_contains($error, 'HTTP 429')
            || str_contains($error, 'timed out');
    }

    private function isDailyQuotaError(string $error): bool
    {
        $lower = strtolower($error);

        return str_contains($lower, 'perday')
            || str_contains($lower, 'per day')
            || str_contains($lower, 'daily')
            || str_contains($lower, 'requestsperday');
    }

    private function snapshotPrefix(CameraSnapshot $snapshot, ?int $snapshotNumber = null): string
    {
        return $snapshotNumber !== null
            ? "Snapshot {$snapshotNumber} (ID #{$snapshot->id}, {$snapshot->file_name})"
            : "Snapshot #{$snapshot->id} ({$snapshot->file_name})";
    }

    private function printSuccess(string $prefix, CameraSnapshot $updated): void
    {
        $this->info(sprintf(
            '%s: pins=%d, maxH=%s cm, maxCap=%s cm, avgH=%s cm, avgCap=%s cm [%s]',
            $prefix,
            $updated->ai_pin_count ?? 0,
            $updated->ai_max_height_cm !== null ? number_format($updated->ai_max_height_cm, 1) : 'n/a',
            $updated->ai_max_cap_diameter_cm !== null ? number_format($updated->ai_max_cap_diameter_cm, 1) : 'n/a',
            $updated->ai_avg_height_cm !== null ? number_format($updated->ai_avg_height_cm, 1) : 'n/a',
            $updated->ai_avg_cap_diameter_cm !== null ? number_format($updated->ai_avg_cap_diameter_cm, 1) : 'n/a',
            $updated->ai_model ?? 'unknown',
        ));
    }

    private function runSingle(GrowthVisionService $vision, CameraSnapshot $snapshot, ?int $snapshotNumber = null): ?string
    {
        $prefix = $this->snapshotPrefix($snapshot, $snapshotNumber);

        try {
            $updated = $vision->analyze($snapshot);
            $this->printSuccess($prefix, $updated);

            return null;
        } catch (RuntimeException $e) {
            $this->warn("{$prefix} failed: {$e->getMessage()}");

            return $e->getMessage();
        }
    }
}
