<?php

namespace App\Services;

use App\Models\CameraSnapshot;
use GdImage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class GrowthVisionService
{
    /** @var list<string> */
    private const VALID_STAGES = ['none', 'pinning', 'developing', 'harvest_ready'];

    public function driver(): string
    {
        return strtolower(trim((string) config('services.vision.driver', 'yolo')));
    }

    public function isConfigured(): bool
    {
        if ($this->driver() === 'yolo') {
            $python = (string) config('services.vision.yolo.python', '');
            $script = (string) config('services.vision.yolo.script', '');
            $model = (string) config('services.vision.yolo.model', '');

            return $python !== '' && $script !== '' && $model !== ''
                && (is_file($python) || is_link($python))
                && is_file($script)
                && is_file($model);
        }

        return trim((string) config('services.gemini.api_key', '')) !== '';
    }

    public function shouldAutoAnalyze(): bool
    {
        $autoAnalyze = (bool) config('services.vision.auto_analyze', config('services.gemini.auto_analyze', true));

        return $this->isConfigured() && $autoAnalyze;
    }

    /**
     * Analyze a camera snapshot (via local YOLOv11 or Gemini Vision), compute 2D
     * growth estimates in centimetres using the calibrated chamber scale, render
     * an annotated JPEG copy with PHP GD, and persist the results onto the snapshot.
     *
     * @throws RuntimeException
     */
    public function analyze(CameraSnapshot $snapshot): CameraSnapshot
    {
        if ($this->driver() === 'yolo') {
            return $this->analyzeWithYolo($snapshot);
        }

        return $this->analyzeWithGemini($snapshot);
    }

    /**
     * Batch-analyze multiple snapshots in a single local YOLOv11 GPU/CPU pass
     * so model weights are loaded only once.
     *
     * @param  list<CameraSnapshot>  $snapshots
     * @return array<int, array{snapshot: CameraSnapshot, error: string|null}>
     */
    public function analyzeBatchWithYolo(array $snapshots): array
    {
        if ($snapshots === []) {
            return [];
        }

        $disk = Storage::disk('public');
        /** @var array<int, array{snapshot: CameraSnapshot, error: string|null}> $outcomes */
        $outcomes = [];
        /** @var array<string, list<array{snapshot: CameraSnapshot, bytes: string, width: int, height: int}>> $pathMap */
        $pathMap = [];

        foreach ($snapshots as $snapshot) {
            if (! $disk->exists($snapshot->file_path)) {
                $msg = 'Snapshot image file could not be found.';
                $this->markFailed($snapshot, $msg);
                $outcomes[$snapshot->id] = ['snapshot' => $snapshot->fresh() ?? $snapshot, 'error' => $msg];

                continue;
            }

            $bytes = $disk->get($snapshot->file_path);

            if ($bytes === null || $bytes === '') {
                $msg = 'Snapshot image file could not be read.';
                $this->markFailed($snapshot, $msg);
                $outcomes[$snapshot->id] = ['snapshot' => $snapshot->fresh() ?? $snapshot, 'error' => $msg];

                continue;
            }

            $size = @getimagesizefromstring($bytes);

            if ($size === false || $size[0] <= 0 || $size[1] <= 0) {
                $msg = 'Snapshot file is not a valid image.';
                $this->markFailed($snapshot, $msg);
                $outcomes[$snapshot->id] = ['snapshot' => $snapshot->fresh() ?? $snapshot, 'error' => $msg];

                continue;
            }

            $absPath = $disk->path($snapshot->file_path);
            $pathMap[$absPath][] = [
                'snapshot' => $snapshot,
                'bytes' => $bytes,
                'width' => (int) $size[0],
                'height' => (int) $size[1],
            ];
        }

        if ($pathMap === []) {
            return $outcomes;
        }

        $allPaths = array_keys($pathMap);
        $modelName = trim((string) config('services.vision.yolo.model_name', 'yolo11s'));

        foreach (array_chunk($allPaths, 64) as $chunkPaths) {
            try {
                $rawResults = $this->runYoloDetector($chunkPaths);
            } catch (RuntimeException $e) {
                foreach ($chunkPaths as $path) {
                    foreach ($pathMap[$path] as $entry) {
                        $this->markFailed($entry['snapshot'], $e->getMessage());
                        $outcomes[$entry['snapshot']->id] = [
                            'snapshot' => $entry['snapshot']->fresh() ?? $entry['snapshot'],
                            'error' => $e->getMessage(),
                        ];
                    }
                }

                continue;
            }

            foreach ($chunkPaths as $path) {
                $rawBoxes = $rawResults[$path] ?? [];

                foreach ($pathMap[$path] as $entry) {
                    $updated = $this->persistYoloResults(
                        $entry['snapshot'],
                        $entry['bytes'],
                        $entry['width'],
                        $entry['height'],
                        $rawBoxes,
                        $modelName !== '' ? $modelName : 'yolo11s',
                    );
                    $outcomes[$entry['snapshot']->id] = ['snapshot' => $updated, 'error' => null];
                }
            }
        }

        return $outcomes;
    }

    private function analyzeWithYolo(CameraSnapshot $snapshot): CameraSnapshot
    {
        $outcomes = $this->analyzeBatchWithYolo([$snapshot]);
        $result = $outcomes[$snapshot->id] ?? null;

        if ($result === null) {
            throw new RuntimeException('YOLO analysis returned no result.');
        }

        if ($result['error'] !== null) {
            throw new RuntimeException($result['error']);
        }

        return $result['snapshot'];
    }

    /**
     * @param  list<string>  $imagePaths
     * @return array<string, list<array{box_2d: list<int>, conf: float}>>
     */
    private function runYoloDetector(array $imagePaths): array
    {
        $python = (string) config('services.vision.yolo.python', '');
        $script = (string) config('services.vision.yolo.script', '');
        $model = (string) config('services.vision.yolo.model', '');

        if ($python === '' || ! is_file($python)) {
            throw new RuntimeException("YOLO Python binary not found at {$python}.");
        }

        if ($script === '' || ! is_file($script)) {
            throw new RuntimeException("YOLO detection script not found at {$script}.");
        }

        if ($model === '' || ! is_file($model)) {
            throw new RuntimeException("YOLO trained weights not found at {$model}.");
        }

        $conf = (float) config('services.vision.yolo.conf', 0.40);
        $iou = (float) config('services.vision.yolo.iou', 0.45);
        $imgsz = max(320, (int) config('services.vision.yolo.imgsz', 800));
        $maxDet = max(1, (int) config('services.vision.yolo.max_det', 6));
        $timeout = max(30, (int) config('services.vision.yolo.timeout_seconds', 120));

        $command = array_merge([
            $python,
            $script,
            '--model', $model,
            '--conf', (string) $conf,
            '--iou', (string) $iou,
            '--imgsz', (string) $imgsz,
            '--max-det', (string) $maxDet,
        ], $imagePaths);

        $process = Process::timeout($timeout)
            ->env([
                'YOLO_VERBOSE' => 'False',
                'YOLO_CONFIG_DIR' => '/tmp/ultralytics',
            ])
            ->run($command);

        $stdout = trim($process->output());
        $decoded = $stdout !== '' ? json_decode($stdout, true) : null;

        if (! $process->successful() || ! is_array($decoded)) {
            $errMsg = is_array($decoded) && is_string($decoded['error'] ?? null)
                ? $decoded['error']
                : trim($process->errorOutput() ?: $stdout ?: 'YOLO process exited with error.');

            Log::error('GrowthVisionService YOLO inference failed', [
                'exit_code' => $process->exitCode(),
                'error' => mb_substr($errMsg, 0, 500),
            ]);

            throw new RuntimeException('YOLO detection failed: '.mb_substr($errMsg, 0, 300));
        }

        $rawResults = $decoded['results'] ?? null;

        if (! is_array($rawResults)) {
            throw new RuntimeException('YOLO detector returned an unexpected JSON payload.');
        }

        /** @var array<string, list<array{box_2d: list<int>, conf: float}>> $validated */
        $validated = [];
        foreach ($rawResults as $path => $items) {
            if (! is_string($path) || ! is_array($items)) {
                continue;
            }

            $list = [];
            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $box = $this->normalizeBox($item['box_2d'] ?? null);
                if ($box === null) {
                    continue;
                }

                $list[] = [
                    'box_2d' => $box,
                    'conf' => is_numeric($item['conf'] ?? null) ? round((float) $item['conf'], 3) : 0.0,
                ];
            }

            $validated[$path] = $list;
        }

        return $validated;
    }

    /**
     * @param  list<array{box_2d: list<int>, conf: float}>  $rawBoxes
     */
    private function persistYoloResults(
        CameraSnapshot $snapshot,
        string $bytes,
        int $imgW,
        int $imgH,
        array $rawBoxes,
        string $modelName,
    ): CameraSnapshot {
        $basePxPerCm = max(0.1, (float) config('services.vision.px_per_cm_at_800', config('services.gemini.px_per_cm_at_800', 7.92)));
        $pxPerCm = $basePxPerCm * ($imgW / 800.0);

        /** @var list<array{label: string, height_cm: float, cap_diameter_cm: float, body_box: list<int>, cap_box: list<int>}> $detections */
        $detections = [];
        $heights = [];
        $caps = [];

        foreach (array_slice($rawBoxes, 0, 8) as $idx => $item) {
            $box = $item['box_2d'];
            $heightPx = (($box[2] - $box[0]) / 1000.0) * $imgH;
            $widthPx = (($box[3] - $box[1]) / 1000.0) * $imgW;

            $heightCm = round(max(0.1, $heightPx / $pxPerCm), 1);
            $capWidthCm = round(max(0.1, $widthPx / $pxPerCm), 1);

            $detections[] = [
                'label' => 'Pin #'.($idx + 1),
                'height_cm' => $heightCm,
                'cap_diameter_cm' => $capWidthCm,
                'body_box' => $box,
                'cap_box' => $box,
            ];

            $heights[] = $heightCm;
            $caps[] = $capWidthCm;
        }

        $pinCount = count($detections);
        $avgHeightCm = $heights !== [] ? round(array_sum($heights) / count($heights), 1) : null;
        $maxHeightCm = $heights !== [] ? round(max($heights), 1) : null;
        $avgCapCm = $caps !== [] ? round(array_sum($caps) / count($caps), 1) : null;
        $maxCapCm = $caps !== [] ? round(max($caps), 1) : null;

        $annotatedPath = $pinCount > 0
            ? $this->renderAnnotatedImage($snapshot, $bytes, $imgW, $imgH, $detections)
            : null;

        $disk = Storage::disk('public');

        if ($snapshot->ai_annotated_path !== null
            && $snapshot->ai_annotated_path !== $annotatedPath) {
            $disk->delete($snapshot->ai_annotated_path);
        }

        $snapshot->update([
            'ai_status' => 'completed',
            'ai_model' => $modelName,
            'ai_growth_stage' => $pinCount > 0 ? 'developing' : 'none',
            'ai_summary' => null,
            'ai_pin_count' => $pinCount,
            'ai_avg_height_cm' => $avgHeightCm,
            'ai_max_height_cm' => $maxHeightCm,
            'ai_avg_cap_diameter_cm' => $avgCapCm,
            'ai_max_cap_diameter_cm' => $maxCapCm,
            'ai_detections' => $detections,
            'ai_annotated_path' => $annotatedPath,
            'ai_error' => null,
            'ai_analyzed_at' => now(),
        ]);

        return $snapshot->fresh() ?? $snapshot;
    }

    private function analyzeWithGemini(CameraSnapshot $snapshot): CameraSnapshot
    {
        $apiKey = trim((string) config('services.gemini.api_key', ''));

        if ($apiKey === '') {
            throw new RuntimeException('Gemini API key is not configured. Add GEMINI_API_KEY to .env first.');
        }

        $disk = Storage::disk('public');

        if (! $disk->exists($snapshot->file_path)) {
            $this->markFailed($snapshot, 'Snapshot image file not found on disk.');

            throw new RuntimeException('Snapshot image file could not be found.');
        }

        $bytes = $disk->get($snapshot->file_path);

        if ($bytes === null || $bytes === '') {
            $this->markFailed($snapshot, 'Snapshot image file could not be read.');

            throw new RuntimeException('Snapshot image file could not be read.');
        }

        $size = @getimagesizefromstring($bytes);

        if ($size === false || $size[0] <= 0 || $size[1] <= 0) {
            $this->markFailed($snapshot, 'Snapshot file is not a valid image.');

            throw new RuntimeException('Snapshot file is not a valid image.');
        }

        $imgW = (int) $size[0];
        $imgH = (int) $size[1];
        $mimeType = $size['mime'] !== '' ? $size['mime'] : 'image/jpeg';

        $models = $this->modelChain();

        if ($models === []) {
            $this->markFailed($snapshot, 'No Gemini vision model configured.');

            throw new RuntimeException('No Gemini vision model is configured.');
        }

        $basePayload = $this->buildPayload($bytes, $mimeType);
        $timeout = max(15, (int) config('services.gemini.timeout_seconds', 75));
        $maxAttempts = max(1, (int) config('services.gemini.retry_attempts', 3));
        $retryDelaySeconds = max(0, (int) config('services.gemini.retry_delay_seconds', 3));

        $parsed = null;
        $usedModel = null;
        $lastError = 'Gemini Vision request failed.';

        foreach ($models as $model) {
            $payload = $basePayload;

            if (str_starts_with($model, 'gemini-4-')) {
                $payload['generationConfig']['thinkingConfig'] = [
                    'thinkingLevel' => 'MEDIUM',
                ];
            }

            $url = sprintf(
                'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent',
                rawurlencode($model),
            );

            $nonRetryable = false;

            for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                try {
                    $response = Http::connectTimeout(10)
                        ->timeout($timeout)
                        ->withHeaders(['x-goog-api-key' => $apiKey])
                        ->acceptJson()
                        ->asJson()
                        ->post($url, $payload);
                } catch (ConnectionException $e) {
                    $lastError = "{$model} connection timed out: {$e->getMessage()}";
                    Log::warning('GrowthVisionService timeout/connection failure', [
                        'snapshot_id' => $snapshot->id,
                        'model' => $model,
                        'attempt' => $attempt,
                        'error' => $e->getMessage(),
                    ]);

                    if ($attempt < $maxAttempts && $retryDelaySeconds > 0) {
                        sleep($retryDelaySeconds * $attempt);
                    }

                    continue;
                }

                if ($response->status() === 429) {
                    $apiMessage = trim((string) ($response->json('error.message') ?? ''));
                    $isDailyQuota = $this->isDailyQuotaMessage($apiMessage);
                    $lastError = $apiMessage !== ''
                        ? "{$model} rate limit (HTTP 429): {$apiMessage}"
                        : "{$model} unavailable (HTTP 429)";

                    Log::warning('GrowthVisionService rate limited (HTTP 429)', [
                        'snapshot_id' => $snapshot->id,
                        'model' => $model,
                        'attempt' => $attempt,
                        'daily_quota' => $isDailyQuota,
                        'message' => $apiMessage,
                    ]);

                    if ($isDailyQuota) {
                        break;
                    }

                    if ($attempt < $maxAttempts && $retryDelaySeconds > 0) {
                        sleep($retryDelaySeconds * $attempt);
                    }

                    continue;
                }

                if ($response->serverError()) {
                    $lastError = "{$model} unavailable (HTTP {$response->status()})";
                    Log::warning('GrowthVisionService transient HTTP error', [
                        'snapshot_id' => $snapshot->id,
                        'model' => $model,
                        'attempt' => $attempt,
                        'status' => $response->status(),
                    ]);

                    if ($attempt < $maxAttempts && $retryDelaySeconds > 0) {
                        sleep($retryDelaySeconds * $attempt);
                    }

                    continue;
                }

                if (! $response->successful()) {
                    $apiMessage = (string) ($response->json('error.message') ?? "HTTP {$response->status()}");
                    $lastError = "{$model} rejected request: {$apiMessage}";
                    Log::error('GrowthVisionService non-retryable API error', [
                        'snapshot_id' => $snapshot->id,
                        'model' => $model,
                        'status' => $response->status(),
                        'message' => $apiMessage,
                    ]);

                    $nonRetryable = true;

                    break;
                }

                $text = $response->json('candidates.0.content.parts.0.text');
                $decoded = is_string($text) ? json_decode($text, true) : null;

                if (! is_array($decoded)) {
                    $lastError = "{$model} returned unexpected non-JSON payload.";
                    Log::warning('GrowthVisionService invalid JSON output', [
                        'snapshot_id' => $snapshot->id,
                        'model' => $model,
                        'attempt' => $attempt,
                    ]);

                    if ($attempt < $maxAttempts && $retryDelaySeconds > 0) {
                        sleep($retryDelaySeconds * $attempt);
                    }

                    continue;
                }

                $parsed = $decoded;
                $usedModel = $model;

                break;
            }

            if ($parsed !== null || $nonRetryable) {
                break;
            }
        }

        if ($parsed === null || $usedModel === null) {
            $this->markFailed($snapshot, $lastError);

            throw new RuntimeException($lastError);
        }

        $basePxPerCm = max(0.1, (float) config('services.gemini.px_per_cm_at_800', 7.92));
        $pxPerCm = $basePxPerCm * ($imgW / 800.0);

        $rawStage = strtolower(trim((string) ($parsed['growth_stage'] ?? 'none')));
        $growthStage = in_array($rawStage, self::VALID_STAGES, true) ? $rawStage : 'none';
        $summary = trim((string) ($parsed['summary'] ?? ''));

        /** @var list<array{label: string, height_cm: float, cap_diameter_cm: float, body_box: list<int>, cap_box: list<int>}> $detections */
        $detections = [];
        $heights = [];
        $caps = [];

        $rawPins = is_array($parsed['pins'] ?? null) ? $parsed['pins'] : [];

        foreach (array_slice($rawPins, 0, 8) as $idx => $pin) {
            if (! is_array($pin)) {
                continue;
            }

            $bodyBox = $this->normalizeBox($pin['body_box_2d'] ?? null);

            if ($bodyBox === null) {
                continue;
            }

            $capBox = $this->normalizeBox($pin['cap_box_2d'] ?? null) ?? $bodyBox;

            $bodyHeightPx = (($bodyBox[2] - $bodyBox[0]) / 1000.0) * $imgH;
            $capWidthPx = (($capBox[3] - $capBox[1]) / 1000.0) * $imgW;
            $capHeightPx = (($capBox[2] - $capBox[0]) / 1000.0) * $imgH;

            $heightCm = round(max(0.1, $bodyHeightPx / $pxPerCm), 1);
            $capDiameterCm = round(max(0.1, max($capWidthPx, $capHeightPx) / $pxPerCm), 1);

            $label = trim((string) ($pin['label'] ?? ''));

            if ($label === '') {
                $label = 'Pin #'.($idx + 1);
            }

            $detections[] = [
                'label' => mb_substr($label, 0, 60),
                'height_cm' => $heightCm,
                'cap_diameter_cm' => $capDiameterCm,
                'body_box' => $bodyBox,
                'cap_box' => $capBox,
            ];

            $heights[] = $heightCm;
            $caps[] = $capDiameterCm;
        }

        $pinCount = count($detections);
        $avgHeightCm = $heights !== [] ? round(array_sum($heights) / count($heights), 1) : null;
        $maxHeightCm = $heights !== [] ? round(max($heights), 1) : null;
        $avgCapCm = $caps !== [] ? round(array_sum($caps) / count($caps), 1) : null;
        $maxCapCm = $caps !== [] ? round(max($caps), 1) : null;

        $annotatedPath = $this->renderAnnotatedImage(
            $snapshot,
            $bytes,
            $imgW,
            $imgH,
            $detections,
        );

        if ($snapshot->ai_annotated_path !== null
            && $annotatedPath !== null
            && $snapshot->ai_annotated_path !== $annotatedPath) {
            $disk->delete($snapshot->ai_annotated_path);
        }

        $snapshot->update([
            'ai_status' => 'completed',
            'ai_model' => $usedModel,
            'ai_growth_stage' => $growthStage,
            'ai_summary' => $summary !== '' ? mb_substr($summary, 0, 500) : null,
            'ai_pin_count' => $pinCount,
            'ai_avg_height_cm' => $avgHeightCm,
            'ai_max_height_cm' => $maxHeightCm,
            'ai_avg_cap_diameter_cm' => $avgCapCm,
            'ai_max_cap_diameter_cm' => $maxCapCm,
            'ai_detections' => $detections,
            'ai_annotated_path' => $annotatedPath,
            'ai_error' => null,
            'ai_analyzed_at' => now(),
        ]);

        return $snapshot->fresh() ?? $snapshot;
    }

    /**
     * Attach capture-to-capture growth deltas (`ai_delta`) onto a collection of
     * snapshots grouped by growing cycle in chronological order.
     *
     * @param  Collection<int, CameraSnapshot>  $snapshots
     */
    public function attachGrowthDeltas(Collection $snapshots, bool $lookupPriorForFirst = false): void
    {
        if ($snapshots->isEmpty()) {
            return;
        }

        /** @var array<string, list<CameraSnapshot>> $groups */
        $groups = [];
        foreach ($snapshots as $snapshot) {
            $key = $snapshot->growing_cycle_id !== null ? (string) $snapshot->growing_cycle_id : 'none';
            $groups[$key][] = $snapshot;
        }

        foreach ($groups as $items) {
            usort($items, static function (CameraSnapshot $a, CameraSnapshot $b): int {
                $dateCmp = strcmp($a->captured_date, $b->captured_date);

                return $dateCmp !== 0 ? $dateCmp : ($a->id <=> $b->id);
            });

            $previousMeasured = null;
            $resolvedFirstPrior = false;

            foreach ($items as $snapshot) {
                $this->ensureMaxHeightAttribute($snapshot);

                if (! $this->hasMeasuredGrowth($snapshot)) {
                    $snapshot->setAttribute('ai_delta', null);

                    continue;
                }

                if ($previousMeasured === null && $lookupPriorForFirst && ! $resolvedFirstPrior) {
                    $previousMeasured = $this->findPreviousMeasuredSnapshot($snapshot);
                    $resolvedFirstPrior = true;
                }

                $snapshot->setAttribute('ai_delta', $this->buildDelta($snapshot, $previousMeasured));
                $previousMeasured = $snapshot;
            }
        }
    }

    /**
     * Attach the capture-to-capture growth delta (`ai_delta`) onto a single snapshot
     * by comparing it against the immediately preceding measured snapshot in the same cycle.
     */
    public function attachDeltaForSnapshot(CameraSnapshot $snapshot): void
    {
        $this->ensureMaxHeightAttribute($snapshot);

        if (! $this->hasMeasuredGrowth($snapshot)) {
            $snapshot->setAttribute('ai_delta', null);

            return;
        }

        $previous = $this->findPreviousMeasuredSnapshot($snapshot);
        $snapshot->setAttribute('ai_delta', $this->buildDelta($snapshot, $previous));
    }

    private function hasMeasuredGrowth(CameraSnapshot $snapshot): bool
    {
        return $snapshot->ai_status === 'completed'
            && ($snapshot->ai_max_height_cm !== null || $snapshot->ai_max_cap_diameter_cm !== null);
    }

    private function findPreviousMeasuredSnapshot(CameraSnapshot $snapshot): ?CameraSnapshot
    {
        return CameraSnapshot::query()
            ->where('ai_status', 'completed')
            ->where(static function ($q): void {
                $q->whereNotNull('ai_max_height_cm')
                    ->orWhereNotNull('ai_max_cap_diameter_cm');
            })
            ->when(
                $snapshot->growing_cycle_id !== null,
                static fn ($q) => $q->where('growing_cycle_id', $snapshot->growing_cycle_id),
                static fn ($q) => $q->whereNull('growing_cycle_id'),
            )
            ->where(static function ($q) use ($snapshot): void {
                $q->where('captured_date', '<', $snapshot->captured_date)
                    ->orWhere(static function ($q2) use ($snapshot): void {
                        $q2->where('captured_date', $snapshot->captured_date)
                            ->where('id', '<', $snapshot->id);
                    });
            })
            ->orderByDesc('captured_date')
            ->orderByDesc('id')
            ->first([
                'id', 'growing_cycle_id', 'captured_date', 'created_at',
                'ai_status', 'ai_growth_stage', 'ai_avg_height_cm', 'ai_max_height_cm',
                'ai_avg_cap_diameter_cm', 'ai_max_cap_diameter_cm', 'ai_detections',
            ]);
    }

    private function ensureMaxHeightAttribute(CameraSnapshot $snapshot): void
    {
        if ($snapshot->ai_max_height_cm !== null) {
            return;
        }

        $detections = $snapshot->ai_detections;

        if (! is_array($detections) || $detections === []) {
            return;
        }

        $heights = array_column($detections, 'height_cm');
        $snapshot->setAttribute('ai_max_height_cm', round((float) max($heights), 1));
    }

    /**
     * @return array{
     *     is_baseline: bool,
     *     previous_snapshot_id: int|null,
     *     previous_captured_at: string|null,
     *     hours_since_previous: float|null,
     *     max_height_cm: float|null,
     *     max_cap_diameter_cm: float|null,
     *     avg_height_cm: float|null,
     *     avg_cap_diameter_cm: float|null
     * }
     */
    private function buildDelta(CameraSnapshot $current, ?CameraSnapshot $previous): array
    {
        if ($previous === null) {
            return [
                'is_baseline' => true,
                'previous_snapshot_id' => null,
                'previous_captured_at' => null,
                'hours_since_previous' => null,
                'max_height_cm' => null,
                'max_cap_diameter_cm' => null,
                'avg_height_cm' => null,
                'avg_cap_diameter_cm' => null,
            ];
        }

        $this->ensureMaxHeightAttribute($previous);

        $currAt = $current->created_at ?? Carbon::parse($current->captured_date);
        $prevAt = $previous->created_at ?? Carbon::parse($previous->captured_date);
        $hoursSince = $currAt->greaterThanOrEqualTo($prevAt)
            ? round($prevAt->diffInMinutes($currAt) / 60, 1)
            : null;

        return [
            'is_baseline' => false,
            'previous_snapshot_id' => $previous->id,
            'previous_captured_at' => $prevAt->toIso8601String(),
            'hours_since_previous' => $hoursSince,
            'max_height_cm' => $this->metricDiff($current->ai_max_height_cm, $previous->ai_max_height_cm),
            'max_cap_diameter_cm' => $this->metricDiff($current->ai_max_cap_diameter_cm, $previous->ai_max_cap_diameter_cm),
            'avg_height_cm' => $this->metricDiff($current->ai_avg_height_cm, $previous->ai_avg_height_cm),
            'avg_cap_diameter_cm' => $this->metricDiff($current->ai_avg_cap_diameter_cm, $previous->ai_avg_cap_diameter_cm),
        ];
    }

    private function metricDiff(?float $current, ?float $previous): ?float
    {
        if ($current === null || $previous === null) {
            return null;
        }

        return round($current - $previous, 1);
    }

    /**
     * @return list<string>
     */
    private function modelChain(): array
    {
        $primary = trim((string) config('services.gemini.model', 'gemini-4-hydrogen'));
        $fallbacks = config('services.gemini.fallback_models', []);
        $list = [];

        if ($primary !== '') {
            $list[] = $primary;
        }

        if (is_array($fallbacks)) {
            foreach ($fallbacks as $model) {
                $name = trim((string) $model);
                if ($name !== '' && ! in_array($name, $list, true)) {
                    $list[] = $name;
                }
            }
        }

        return $list;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPayload(string $imageBytes, string $mimeType): array
    {
        $prompt = <<<'PROMPT'
You are analyzing an ESP32-CAM snapshot from an indoor oyster mushroom (Pleurotus spp.) fruiting chamber.

Carefully scan BOTH the left stack and the right stack of fruiting bags.
Detect individual oyster mushroom fruiting bodies (single mushrooms, NOT whole multi-mushroom clusters), adapting to the current growth stage:
- If ONLY early small emerging pins or young sprouts (around 1-3 cm) are visible with no mature flared caps yet, detect up to 6 of the clearest visible emerging individual pins so growth tracking starts from small.
- Once developing or mature fruiting bodies are present, prioritize up to 6 of the LARGEST, most prominent, clearly separated individual mushrooms whose caps and bodies are visible, and skip tiny occluded background pins.
- If no mushrooms are emerging from the bags at all, return an empty "pins" list and growth_stage "none".
- STRICTLY IGNORE cylindrical white plastic fruiting bags, mycelium-colonized bags without protruding fruiting bodies, blue circular floor grates, black mist nozzles, wooden walls, wires, sensors, and anything below the shelf.
- Do NOT predict or forecast future growth; report ONLY what is directly visible in this snapshot.

For each detected individual mushroom:
1. "label": short position label (e.g., "left large #1", "right tall #1", "front pin #1").
2. "body_box_2d": [ymin, xmin, ymax, xmax] normalized 0-1000 tightly enclosing that ONE individual mushroom from its visible base/stem up to the top of its cap.
3. "cap_box_2d": [ymin, xmin, ymax, xmax] normalized 0-1000 tightly enclosing ONLY that single mushroom's cap (widest side-to-side cap span).

Also return:
- "growth_stage": one of "none", "pinning", "developing", "harvest_ready" based strictly on what is currently visible.
- "summary": one concise sentence describing the visible mushrooms right now.
PROMPT;

        return [
            'contents' => [[
                'parts' => [
                    [
                        'inline_data' => [
                            'mime_type' => $mimeType,
                            'data' => base64_encode($imageBytes),
                        ],
                    ],
                    ['text' => $prompt],
                ],
            ]],
            'generationConfig' => [
                'temperature' => 0.1,
                'responseMimeType' => 'application/json',
                'responseSchema' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'growth_stage' => [
                            'type' => 'STRING',
                            'enum' => self::VALID_STAGES,
                        ],
                        'summary' => ['type' => 'STRING'],
                        'pins' => [
                            'type' => 'ARRAY',
                            'items' => [
                                'type' => 'OBJECT',
                                'properties' => [
                                    'label' => ['type' => 'STRING'],
                                    'body_box_2d' => [
                                        'type' => 'ARRAY',
                                        'items' => ['type' => 'INTEGER'],
                                    ],
                                    'cap_box_2d' => [
                                        'type' => 'ARRAY',
                                        'items' => ['type' => 'INTEGER'],
                                    ],
                                ],
                                'required' => ['label', 'body_box_2d', 'cap_box_2d'],
                            ],
                        ],
                    ],
                    'required' => ['growth_stage', 'summary', 'pins'],
                ],
            ],
        ];
    }

    /**
     * @return list<int>|null
     */
    private function normalizeBox(mixed $raw): ?array
    {
        if (! is_array($raw) || count($raw) !== 4) {
            return null;
        }

        $coords = [];
        foreach ($raw as $value) {
            if (! is_numeric($value)) {
                return null;
            }
            $coords[] = max(0, min(1000, (int) round((float) $value)));
        }

        $y1 = min($coords[0], $coords[2]);
        $x1 = min($coords[1], $coords[3]);
        $y2 = max($coords[0], $coords[2]);
        $x2 = max($coords[1], $coords[3]);

        if (($y2 - $y1) < 3 || ($x2 - $x1) < 3) {
            return null;
        }

        return [$y1, $x1, $y2, $x2];
    }

    /**
     * @param  list<array{label: string, height_cm: float, cap_diameter_cm: float, body_box: list<int>, cap_box: list<int>}>  $detections
     */
    private function renderAnnotatedImage(
        CameraSnapshot $snapshot,
        string $imageBytes,
        int $imgW,
        int $imgH,
        array $detections,
    ): ?string {
        if (! extension_loaded('gd')) {
            return null;
        }

        $im = @imagecreatefromstring($imageBytes);

        if (! $im instanceof GdImage) {
            return null;
        }

        $emerald = (int) imagecolorallocate($im, 16, 185, 129);
        $amber = (int) imagecolorallocate($im, 245, 158, 11);
        $bgDark = (int) imagecolorallocate($im, 15, 23, 42);
        $white = (int) imagecolorallocate($im, 255, 255, 255);

        /** @var list<array{int, int, int, int}> $placedLabels */
        $placedLabels = [];

        foreach ($detections as $idx => $det) {
            [$by1, $bx1, $by2, $bx2] = $det['body_box'];
            $y1 = (int) round(($by1 / 1000) * $imgH);
            $x1 = (int) round(($bx1 / 1000) * $imgW);
            $y2 = (int) round(($by2 / 1000) * $imgH);
            $x2 = (int) round(($bx2 / 1000) * $imgW);

            $this->drawThickRect($im, $x1, $y1, $x2, $y2, $emerald, 2);

            if ($det['cap_box'] !== $det['body_box']) {
                [$cy1, $cx1, $cy2, $cx2] = $det['cap_box'];
                $capY1 = (int) round(($cy1 / 1000) * $imgH);
                $capX1 = (int) round(($cx1 / 1000) * $imgW);
                $capY2 = (int) round(($cy2 / 1000) * $imgH);
                $capX2 = (int) round(($cx2 / 1000) * $imgW);

                $this->drawThickRect($im, $capX1, $capY1, $capX2, $capY2, $amber, 2);
            }

            $labelText = sprintf('#%d H:%.1fcm Cap:%.1fcm', $idx + 1, $det['height_cm'], $det['cap_diameter_cm']);
            $this->drawLabel($im, $placedLabels, $imgW, $imgH, $x1, $y1, $y2, $labelText, $bgDark, $white);
        }

        ob_start();
        imagejpeg($im, null, 90);
        $jpegBytes = ob_get_clean();
        unset($im);

        if ($jpegBytes === '') {
            return null;
        }

        $baseName = pathinfo($snapshot->file_name, PATHINFO_FILENAME);
        $annotatedPath = 'snapshots/annotated/'.$baseName.'.jpg';

        if (! Storage::disk('public')->put($annotatedPath, $jpegBytes)) {
            return null;
        }

        return $annotatedPath;
    }

    private function drawThickRect(GdImage $im, int $x1, int $y1, int $x2, int $y2, int $color, int $thickness): void
    {
        for ($i = 0; $i < $thickness; $i++) {
            imagerectangle($im, $x1 + $i, $y1 + $i, max($x1 + $i, $x2 - $i), max($y1 + $i, $y2 - $i), $color);
        }
    }

    /**
     * @param  list<array{int, int, int, int}>  $placedLabels
     */
    private function drawLabel(
        GdImage $im,
        array &$placedLabels,
        int $imgW,
        int $imgH,
        int $x1,
        int $y1,
        int $y2,
        string $text,
        int $bgColor,
        int $fgColor,
    ): void {
        $boxW = strlen($text) * 7 + 8;
        $boxH = 16;
        $labelX = max(4, min($x1, $imgW - $boxW - 4));
        $labelY = max(4, $y1 - $boxH - 2);

        for ($tries = 0; $tries < 8; $tries++) {
            $collides = false;

            foreach ($placedLabels as [$px1, $py1, $px2, $py2]) {
                if ($labelX < $px2 && ($labelX + $boxW) > $px1 && $labelY < $py2 && ($labelY + $boxH) > $py1) {
                    $collides = true;
                    break;
                }
            }

            if (! $collides) {
                break;
            }

            if ($tries < 4 && $labelY - $boxH - 3 >= 4) {
                $labelY -= ($boxH + 3);
            } else {
                $labelY = min($imgH - $boxH - 4, $tries === 4 ? $y2 + 3 : $labelY + $boxH + 3);
            }
        }

        $placedLabels[] = [$labelX, $labelY, $labelX + $boxW, $labelY + $boxH];
        imagefilledrectangle($im, $labelX, $labelY, min($imgW - 1, $labelX + $boxW), $labelY + $boxH, $bgColor);
        imagestring($im, 3, $labelX + 4, $labelY + 2, $text, $fgColor);
    }

    private function isDailyQuotaMessage(string $message): bool
    {
        if ($message === '') {
            return false;
        }

        $lower = strtolower($message);

        return str_contains($lower, 'perday')
            || str_contains($lower, 'per day')
            || str_contains($lower, 'daily')
            || str_contains($lower, 'requestsperday');
    }

    private function markFailed(CameraSnapshot $snapshot, string $reason): void
    {
        $snapshot->update([
            'ai_status' => 'failed',
            'ai_error' => mb_substr($reason, 0, 500),
        ]);
    }
}
