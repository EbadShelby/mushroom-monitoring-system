<?php

use App\Models\CameraSnapshot;
use App\Models\GrowingCycle;
use App\Models\User;
use App\Services\GrowthVisionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

function makeRealJpegBytes(int $width = 800, int $height = 600): string
{
    $im = imagecreatetruecolor($width, $height);
    $bg = (int) imagecolorallocate($im, 40, 48, 56);
    imagefilledrectangle($im, 0, 0, $width - 1, $height - 1, $bg);

    ob_start();
    imagejpeg($im, null, 85);
    $bytes = (string) ob_get_clean();
    unset($im);

    return $bytes;
}

/**
 * @param  array<string, mixed>  $structured
 * @return array<string, mixed>
 */
function geminiVisionResponse(array $structured): array
{
    return [
        'candidates' => [[
            'content' => [
                'parts' => [[
                    'text' => json_encode($structured, JSON_THROW_ON_ERROR),
                ]],
            ],
        ]],
    ];
}

function seedSnapshotOnDisk(array $overrides = []): CameraSnapshot
{
    $fileName = $overrides['file_name'] ?? '20261211_120005_test.jpg';
    $filePath = $overrides['file_path'] ?? 'snapshots/'.$fileName;

    Storage::disk('public')->put($filePath, makeRealJpegBytes());

    return CameraSnapshot::create(array_merge([
        'file_path' => $filePath,
        'file_name' => $fileName,
        'captured_date' => '2026-12-11',
        'notes' => 'Auto-captured by ESP32-CAM',
    ], $overrides));
}

beforeEach(function () {
    Storage::fake('public');

    config([
        'services.camera.token' => 'secret-camera-token',
        'services.vision.driver' => 'gemini',
        'services.vision.auto_analyze' => true,
        'services.vision.px_per_cm_at_800' => 7.92,
        'services.gemini.api_key' => 'test-gemini-key',
        'services.gemini.model' => 'gemini-4-hydrogen',
        'services.gemini.fallback_models' => [],
        'services.gemini.px_per_cm_at_800' => 7.92,
        'services.gemini.auto_analyze' => true,
        'services.gemini.timeout_seconds' => 30,
        'services.gemini.retry_attempts' => 2,
        'services.gemini.retry_delay_seconds' => 0,
    ]);
});

test('vision service persists calibrated height and cap measurements and generates annotated jpeg', function () {
    $snapshot = seedSnapshotOnDisk();

    Http::fake([
        'generativelanguage.googleapis.com/v1beta/models/gemini-4-hydrogen:generateContent*' => Http::response(
            geminiVisionResponse([
                'growth_stage' => 'harvest_ready',
                'summary' => 'Two fruiting bodies visible.',
                'pins' => [
                    [
                        'label' => 'right #1',
                        'body_box_2d' => [200, 500, 400, 600],
                        'cap_box_2d' => [200, 480, 260, 580],
                    ],
                    [
                        'label' => 'left #1',
                        'body_box_2d' => [300, 100, 400, 200],
                        'cap_box_2d' => [300, 100, 350, 180],
                    ],
                ],
            ]),
            200,
        ),
    ]);

    $updated = app(GrowthVisionService::class)->analyze($snapshot);

    expect($updated->ai_status)->toBe('completed')
        ->and($updated->ai_model)->toBe('gemini-4-hydrogen')
        ->and($updated->ai_pin_count)->toBe(2)
        ->and($updated->ai_avg_height_cm)->toBe(11.4)
        ->and($updated->ai_max_height_cm)->toBe(15.2)
        ->and($updated->ai_avg_cap_diameter_cm)->toBe(9.1)
        ->and($updated->ai_max_cap_diameter_cm)->toBe(10.1)
        ->and($updated->ai_annotated_path)->toBe('snapshots/annotated/20261211_120005_test.jpg')
        ->and($updated->ai_analyzed_at)->not->toBeNull()
        ->and($updated->ai_detections)->toHaveCount(2);

    Storage::disk('public')->assertExists($updated->ai_annotated_path);

    $annotatedBytes = Storage::disk('public')->get($updated->ai_annotated_path);
    $dimensions = @getimagesizefromstring((string) $annotatedBytes);
    expect($dimensions)->not->toBeFalse()
        ->and($dimensions[0])->toBe(800)
        ->and($dimensions[1])->toBe(600);
});

test('vision service falls back to secondary model when configured and primary returns 503', function () {
    config(['services.gemini.fallback_models' => ['gemini-3.8-flash']]);

    $snapshot = seedSnapshotOnDisk();

    Http::fake([
        'generativelanguage.googleapis.com/v1beta/models/gemini-4-hydrogen:generateContent*' => Http::response([
            'error' => ['code' => 503, 'message' => 'High demand'],
        ], 503),
        'generativelanguage.googleapis.com/v1beta/models/gemini-3.8-flash:generateContent*' => Http::response(
            geminiVisionResponse([
                'growth_stage' => 'developing',
                'summary' => 'Developing mushrooms.',
                'pins' => [[
                    'label' => 'left #1',
                    'body_box_2d' => [250, 200, 400, 300],
                    'cap_box_2d' => [250, 200, 310, 290],
                ]],
            ]),
            200,
        ),
    ]);

    $updated = app(GrowthVisionService::class)->analyze($snapshot);

    expect($updated->ai_status)->toBe('completed')
        ->and($updated->ai_model)->toBe('gemini-3.8-flash')
        ->and($updated->ai_pin_count)->toBe(1);

    Http::assertSentCount(3);
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'gemini-4-hydrogen')
        && ! str_contains($request->url(), 'key=')
        && $request->hasHeader('x-goog-api-key', 'test-gemini-key')
        && data_get($request->data(), 'generationConfig.thinkingConfig.thinkingLevel') === 'MEDIUM');
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'gemini-3.8-flash')
        && data_get($request->data(), 'generationConfig.thinkingConfig') === null);
});

test('vision service marks snapshot failed when all attempts return 503', function () {
    $snapshot = seedSnapshotOnDisk();

    Http::fake([
        'generativelanguage.googleapis.com/v1beta/models/*' => Http::response([
            'error' => ['code' => 503, 'message' => 'Service unavailable'],
        ], 503),
    ]);

    expect(fn () => app(GrowthVisionService::class)->analyze($snapshot))
        ->toThrow(RuntimeException::class);

    $snapshot->refresh();
    expect($snapshot->ai_status)->toBe('failed')
        ->and($snapshot->ai_error)->toContain('503');
});

test('deleting a measured snapshot removes both original and annotated files', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $annotatedPath = 'snapshots/annotated/20261211_120005_del.jpg';
    Storage::disk('public')->put($annotatedPath, makeRealJpegBytes(100, 100));

    $snapshot = seedSnapshotOnDisk([
        'file_name' => '20261211_120005_del.jpg',
        'file_path' => 'snapshots/20261211_120005_del.jpg',
        'ai_status' => 'completed',
        'ai_annotated_path' => $annotatedPath,
    ]);

    $this->actingAs($admin)
        ->deleteJson("/api/camera/{$snapshot->id}")
        ->assertOk();

    Storage::disk('public')->assertMissing($snapshot->file_path);
    Storage::disk('public')->assertMissing($annotatedPath);
});

test('esp32 auto-capture upload queues pending analysis and artisan command processes it', function () {
    GrowingCycle::create([
        'name' => 'Cycle 1',
        'mushroom_variety' => 'Oyster',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
        'status' => 'active',
    ]);

    Http::fake([
        'generativelanguage.googleapis.com/v1beta/models/gemini-4-hydrogen:generateContent*' => Http::response(
            geminiVisionResponse([
                'growth_stage' => 'pinning',
                'summary' => 'Early pins visible.',
                'pins' => [[
                    'label' => 'front #1',
                    'body_box_2d' => [400, 300, 450, 340],
                    'cap_box_2d' => [400, 305, 420, 335],
                ]],
            ]),
            200,
        ),
    ]);

    $this->call(
        'POST',
        '/api/camera-snapshot',
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'image/jpeg',
            'HTTP_X_CAMERA_TOKEN' => 'secret-camera-token',
            'HTTP_ACCEPT' => 'application/json',
        ],
        makeRealJpegBytes(),
    )->assertCreated();

    $snapshot = CameraSnapshot::first();
    expect($snapshot)->not->toBeNull()
        ->and($snapshot->ai_status)->toBe('pending');

    Http::assertNothingSent();

    $this->artisan('camera:analyze-pending', ['--limit' => 3])
        ->assertExitCode(0);

    $snapshot->refresh();
    expect($snapshot->ai_status)->toBe('completed')
        ->and($snapshot->ai_pin_count)->toBe(1)
        ->and($snapshot->ai_max_height_cm)->not->toBeNull();

    Storage::disk('public')->assertExists($snapshot->ai_annotated_path);
});

test('esp32 snapshot upload skips pending status when auto analyze is disabled', function () {
    config([
        'services.vision.auto_analyze' => false,
        'services.gemini.auto_analyze' => false,
    ]);

    $this->call(
        'POST',
        '/api/camera-snapshot',
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'image/jpeg',
            'HTTP_X_CAMERA_TOKEN' => 'secret-camera-token',
            'HTTP_ACCEPT' => 'application/json',
        ],
        makeRealJpegBytes(),
    )->assertCreated();

    expect(CameraSnapshot::first()?->ai_status)->toBeNull();
});

test('per-capture growth deltas ignore unmeasured captures and compute exact row-to-row increases', function () {
    $cycle = GrowingCycle::create([
        'name' => 'Cycle Progression',
        'mushroom_variety' => 'Oyster',
        'substrate_type' => 'Sawdust',
        'start_date' => '2026-12-08',
        'status' => 'active',
    ]);

    $snapNone = seedSnapshotOnDisk([
        'growing_cycle_id' => $cycle->id,
        'file_name' => 'cap1_none.jpg',
        'file_path' => 'snapshots/cap1_none.jpg',
        'captured_date' => '2026-12-09',
        'ai_status' => 'completed',
        'ai_growth_stage' => 'none',
        'ai_pin_count' => 0,
    ]);
    $snapNone->forceFill(['created_at' => '2026-12-09 06:00:00'])->saveQuietly();

    $snapFirst = seedSnapshotOnDisk([
        'growing_cycle_id' => $cycle->id,
        'file_name' => 'cap2_first.jpg',
        'file_path' => 'snapshots/cap2_first.jpg',
        'captured_date' => '2026-12-09',
        'ai_status' => 'completed',
        'ai_pin_count' => 2,
        'ai_avg_height_cm' => 1.6,
        'ai_max_height_cm' => 2.0,
        'ai_avg_cap_diameter_cm' => 1.1,
        'ai_max_cap_diameter_cm' => 1.4,
    ]);
    $snapFirst->forceFill(['created_at' => '2026-12-09 12:00:00'])->saveQuietly();

    $snapSecond = seedSnapshotOnDisk([
        'growing_cycle_id' => $cycle->id,
        'file_name' => 'cap3_second.jpg',
        'file_path' => 'snapshots/cap3_second.jpg',
        'captured_date' => '2026-12-10',
        'ai_status' => 'completed',
        'ai_pin_count' => 3,
        'ai_avg_height_cm' => 5.0,
        'ai_max_height_cm' => 6.5,
        'ai_avg_cap_diameter_cm' => 4.1,
        'ai_max_cap_diameter_cm' => 5.2,
    ]);
    $snapSecond->forceFill(['created_at' => '2026-12-10 00:00:00'])->saveQuietly();

    $collection = CameraSnapshot::where('growing_cycle_id', $cycle->id)->get();
    app(GrowthVisionService::class)->attachGrowthDeltas($collection);

    $byName = $collection->keyBy('file_name');

    // Empty capture has null delta; first measured capture is the baseline; second shows exact diff
    expect($byName['cap1_none.jpg']->getAttribute('ai_delta'))->toBeNull()
        ->and($byName['cap2_first.jpg']->getAttribute('ai_delta')['is_baseline'])->toBeTrue()
        ->and($byName['cap3_second.jpg']->getAttribute('ai_delta'))->toMatchArray([
            'is_baseline' => false,
            'previous_snapshot_id' => $snapFirst->id,
            'hours_since_previous' => 12.0,
            'max_height_cm' => 4.5,
            'max_cap_diameter_cm' => 3.8,
        ]);
});

test('camera:analyze-pending supports --from-number, --from-date, --until-done, and --reanalyze-model', function () {
    $cycle = GrowingCycle::create([
        'name' => 'Cycle Backfill',
        'mushroom_variety' => 'Oyster',
        'substrate_type' => 'Sawdust',
        'start_date' => '2026-12-01',
        'status' => 'active',
    ]);

    $s1 = seedSnapshotOnDisk([
        'growing_cycle_id' => $cycle->id,
        'file_name' => 's1.jpg',
        'file_path' => 'snapshots/s1.jpg',
        'captured_date' => '2026-12-06',
        'notes' => 'Auto-captured by ESP32-CAM',
    ]);
    $s2 = seedSnapshotOnDisk([
        'growing_cycle_id' => $cycle->id,
        'file_name' => 's2_manual.jpg',
        'file_path' => 'snapshots/s2_manual.jpg',
        'captured_date' => '2026-12-07',
        'notes' => 'Manual upload photo',
    ]);
    $s3 = seedSnapshotOnDisk([
        'growing_cycle_id' => $cycle->id,
        'file_name' => 's3.jpg',
        'file_path' => 'snapshots/s3.jpg',
        'captured_date' => '2026-12-08',
        'notes' => 'Auto-captured by ESP32-CAM',
    ]);
    $s4 = seedSnapshotOnDisk([
        'growing_cycle_id' => $cycle->id,
        'file_name' => 's4_lite.jpg',
        'file_path' => 'snapshots/s4_lite.jpg',
        'captured_date' => '2026-12-09',
        'ai_status' => 'completed',
        'ai_model' => 'gemini-3.5-flash-lite',
    ]);

    Http::fake([
        'generativelanguage.googleapis.com/v1beta/models/*' => Http::sequence()
            // s3 succeeds immediately
            ->push(geminiVisionResponse([
                'growth_stage' => 'pinning',
                'summary' => 'Early pins.',
                'pins' => [[
                    'label' => 'pin #1',
                    'body_box_2d' => [300, 600, 360, 650],
                    'cap_box_2d' => [300, 605, 325, 645],
                ]],
            ]), 200)
            // s4 pass 1 fails both retry attempts
            ->push(['error' => ['code' => 503, 'message' => 'High demand']], 503)
            ->push(['error' => ['code' => 503, 'message' => 'High demand']], 503)
            // s4 pass 2 succeeds on hydrogen
            ->push(geminiVisionResponse([
                'growth_stage' => 'developing',
                'summary' => 'Measured.',
                'pins' => [[
                    'label' => 'pin #1',
                    'body_box_2d' => [300, 600, 380, 660],
                    'cap_box_2d' => [300, 600, 340, 660],
                ]],
            ]), 200),
    ]);

    $this->artisan('camera:analyze-pending', [
        '--all' => true,
        '--cycle' => $cycle->id,
        '--from-number' => 2,
        '--limit' => 5,
    ])->assertExitCode(0);

    expect($s1->fresh()->ai_status)->toBeNull()
        ->and($s2->fresh()->ai_status)->toBeNull()
        ->and($s3->fresh()->ai_status)->toBe('completed');

    $this->artisan('camera:analyze-pending', [
        '--from-date' => '2026-12-09',
        '--reanalyze-model' => 'gemini-3.5-flash-lite',
        '--until-done' => true,
        '--max-passes' => 3,
        '--limit' => 5,
    ])->assertExitCode(0);

    expect($s4->fresh()->ai_status)->toBe('completed')
        ->and($s4->fresh()->ai_model)->toBe('gemini-4-hydrogen');
});

test('camera:analyze-pending stops batch early on HTTP 429 daily quota error', function () {
    $a = seedSnapshotOnDisk(['file_name' => 'q1.jpg', 'file_path' => 'snapshots/q1.jpg', 'captured_date' => '2026-12-01']);
    $b = seedSnapshotOnDisk(['file_name' => 'q2.jpg', 'file_path' => 'snapshots/q2.jpg', 'captured_date' => '2026-12-02']);

    Http::fake([
        'generativelanguage.googleapis.com/v1beta/models/*' => Http::response([
            'error' => ['code' => 429, 'message' => 'Quota exceeded for GenerateRequestsPerDayPerProjectPerModel-FreeTier.'],
        ], 429),
    ]);

    $this->artisan('camera:analyze-pending', [
        '--all' => true,
        '--from-date' => '2026-12-01',
        '--limit' => 10,
        '--until-done' => true,
    ])->assertExitCode(0);

    // Daily quota stops on first request without retrying or touching remaining snapshots
    Http::assertSentCount(1);
    expect($a->fresh()->ai_status)->toBe('failed')
        ->and($a->fresh()->ai_error)->toContain('PerDay')
        ->and($b->fresh()->ai_status)->toBeNull();
});

test('camera:analyze-pending supports --model override and --daytime-only filter', function () {
    $night = seedSnapshotOnDisk([
        'file_name' => '20261202_210005_night.jpg',
        'file_path' => 'snapshots/20261202_210005_night.jpg',
        'captured_date' => '2026-12-02',
    ]);
    $day = seedSnapshotOnDisk([
        'file_name' => '20261202_120005_day.jpg',
        'file_path' => 'snapshots/20261202_120005_day.jpg',
        'captured_date' => '2026-12-02',
    ]);

    Http::fake([
        'generativelanguage.googleapis.com/v1beta/models/gemini-3.8-flash:generateContent*' => Http::response(
            geminiVisionResponse([
                'growth_stage' => 'pinning',
                'summary' => 'Daytime pins.',
                'pins' => [[
                    'label' => 'pin #1',
                    'body_box_2d' => [300, 600, 360, 650],
                    'cap_box_2d' => [300, 605, 325, 645],
                ]],
            ]),
            200,
        ),
    ]);

    $this->artisan('camera:analyze-pending', [
        '--all' => true,
        '--from-date' => '2026-12-02',
        '--daytime-only' => true,
        '--model' => 'gemini-3.8-flash',
        '--limit' => 5,
    ])->assertExitCode(0);

    expect($night->fresh()->ai_status)->toBeNull()
        ->and($day->fresh()->ai_status)->toBe('completed')
        ->and($day->fresh()->ai_model)->toBe('gemini-3.8-flash');
});

test('local yolo driver batch-analyzes snapshots with accurate height and horizontal cap width and skips empty annotations', function () {
    $empty = seedSnapshotOnDisk([
        'file_name' => '20261201_060108_empty.jpg',
        'file_path' => 'snapshots/20261201_060108_empty.jpg',
        'captured_date' => '2026-12-01',
    ]);
    $mature = seedSnapshotOnDisk([
        'file_name' => '20261211_120005_mature.jpg',
        'file_path' => 'snapshots/20261211_120005_mature.jpg',
        'captured_date' => '2026-12-11',
        'ai_status' => 'failed',
        'ai_error' => 'Old API error',
    ]);

    $emptyPath = Storage::disk('public')->path($empty->file_path);
    $maturePath = Storage::disk('public')->path($mature->file_path);

    // Point yolo config at real existing files so isConfigured() passes in tests
    config([
        'services.vision.driver' => 'yolo',
        'services.vision.yolo.python' => PHP_BINARY,
        'services.vision.yolo.script' => resource_path('python/detect_mushrooms.py'),
        'services.vision.yolo.model' => $maturePath,
        'services.vision.yolo.model_name' => 'yolo11s',
    ]);

    Process::fake([
        '*' => Process::result(output: json_encode([
            'model' => 'best',
            'device' => 'cuda:0',
            'results' => [
                $emptyPath => [],
                // Tall pin: height = 0.2 * 600 / 7.92 = 15.2 cm; horizontal width = 0.1 * 800 / 7.92 = 10.1 cm
                $maturePath => [
                    ['box_2d' => [200, 500, 400, 600], 'conf' => 0.91],
                    ['box_2d' => [300, 100, 400, 180], 'conf' => 0.87],
                ],
            ],
        ], JSON_THROW_ON_ERROR)),
    ]);

    $this->artisan('camera:analyze-pending', [
        '--from-date' => '2026-12-01',
        '--force' => true,
        '--limit' => 10,
    ])->assertExitCode(0);

    // Entire batch ran in ONE single Python/GPU process call
    Process::assertRanTimes(fn () => true, 1);

    $empty->refresh();
    $mature->refresh();

    expect($empty->ai_status)->toBe('completed')
        ->and($empty->ai_model)->toBe('yolo11s')
        ->and($empty->ai_pin_count)->toBe(0)
        ->and($empty->ai_max_height_cm)->toBeNull()
        ->and($empty->ai_annotated_path)->toBeNull();

    expect($mature->ai_status)->toBe('completed')
        ->and($mature->ai_model)->toBe('yolo11s')
        ->and($mature->ai_pin_count)->toBe(2)
        ->and($mature->ai_max_height_cm)->toBe(15.2)
        ->and($mature->ai_max_cap_diameter_cm)->toBe(10.1)
        ->and($mature->ai_avg_height_cm)->toBe(11.4)
        ->and($mature->ai_avg_cap_diameter_cm)->toBe(9.1)
        ->and($mature->ai_annotated_path)->toBe('snapshots/annotated/20261211_120005_mature.jpg');

    Storage::disk('public')->assertExists($mature->ai_annotated_path);
});

test('cycle pdf report includes growth progression data when measured snapshots exist', function () {
    $user = User::factory()->create(['role' => 'admin']);
    $cycle = GrowingCycle::create([
        'name' => 'PDF Growth Cycle',
        'mushroom_variety' => 'Oyster',
        'substrate_type' => 'Sawdust',
        'start_date' => '2026-12-01',
        'status' => 'active',
    ]);

    seedSnapshotOnDisk([
        'growing_cycle_id' => $cycle->id,
        'file_name' => '20261202_060107_a.jpg',
        'file_path' => 'snapshots/20261202_060107_a.jpg',
        'captured_date' => '2026-12-02',
        'ai_status' => 'completed',
        'ai_pin_count' => 1,
        'ai_max_height_cm' => 3.3,
        'ai_avg_height_cm' => 3.3,
        'ai_max_cap_diameter_cm' => 2.2,
        'ai_avg_cap_diameter_cm' => 2.2,
    ]);

    seedSnapshotOnDisk([
        'growing_cycle_id' => $cycle->id,
        'file_name' => '20261203_120007_b.jpg',
        'file_path' => 'snapshots/20261203_120007_b.jpg',
        'captured_date' => '2026-12-03',
        'ai_status' => 'completed',
        'ai_pin_count' => 2,
        'ai_max_height_cm' => 10.9,
        'ai_avg_height_cm' => 8.1,
        'ai_max_cap_diameter_cm' => 7.4,
        'ai_avg_cap_diameter_cm' => 5.3,
    ]);

    $response = $this->actingAs($user)->get("/reports/{$cycle->id}");

    $response->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    // Verify rendered HTML view directly contains the Growth Progression rows and deltas
    $html = view('reports.cycle-report', [
        'cycle' => $cycle,
        'dailyAverages' => collect(),
        'breachSummary' => ['temperature' => 0, 'humidity' => 0, 'co2' => 0, 'soil_moisture' => 0, 'total_readings' => 0],
        'measurements' => collect(),
        'growthSnapshots' => tap(
            $cycle->snapshots()->orderBy('captured_date')->orderBy('id')->get(),
            fn ($col) => app(GrowthVisionService::class)->attachGrowthDeltas($col),
        ),
        'growthSummary' => ['peak_height_cm' => 10.9, 'peak_cap_cm' => 7.4],
        'dayCount' => 3,
        'thresholds' => ['temp_min' => 22, 'temp_max' => 30, 'humidity_low' => 75, 'humidity_high' => 95, 'co2_max' => 1000, 'soil_warning' => 40],
    ])->render();

    expect($html)->toContain('Growth Progression')
        ->and($html)->toContain('Peak H: 10.9 cm')
        ->and($html)->toContain('Peak Cap: 7.4 cm')
        ->and($html)->toContain('+7.6 cm')
        ->and($html)->toContain('+5.2 cm')
        ->and($html)->toContain('(baseline)');
});

test('manual web photo upload queues pending analysis and yolo command measures it', function () {
    $user = User::factory()->create(['role' => 'admin']);
    $cycle = GrowingCycle::create([
        'name' => 'Demo Cycle',
        'mushroom_variety' => 'Oyster',
        'substrate_type' => 'Sawdust',
        'start_date' => '2026-12-01',
        'status' => 'active',
    ]);

    // Create a symlink for python to mirror uv venv behavior under php-fpm
    $tmpDir = sys_get_temp_dir().'/yolo-link-test-'.uniqid();
    mkdir($tmpDir, 0755, true);
    $pythonLink = $tmpDir.'/python';
    symlink(PHP_BINARY, $pythonLink);
    $fakeModel = $tmpDir.'/best.pt';
    file_put_contents($fakeModel, 'weights');

    try {
        config([
            'services.vision.driver' => 'yolo',
            'services.vision.auto_analyze' => true,
            'services.vision.yolo.python' => $pythonLink,
            'services.vision.yolo.script' => resource_path('python/detect_mushrooms.py'),
            'services.vision.yolo.model' => $fakeModel,
            'services.vision.yolo.model_name' => 'yolo11s',
        ]);

        $response = $this->actingAs($user)->postJson('/api/camera/upload', [
            'growing_cycle_id' => $cycle->id,
            'captured_date' => '2026-12-11',
            'notes' => 'Live defense demo',
            'photo' => UploadedFile::fake()->image('chamber.jpg', 800, 600),
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('snapshot.ai_status', 'pending');

        $snapshot = CameraSnapshot::firstOrFail();
        $diskPath = Storage::disk('public')->path($snapshot->file_path);

        Process::fake([
            '*' => Process::result(output: json_encode([
                'model' => 'best',
                'device' => 'cuda:0',
                'results' => [
                    $diskPath => [
                        ['box_2d' => [200, 500, 320, 610], 'conf' => 0.92],
                    ],
                ],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $this->artisan('camera:analyze-pending', ['--limit' => 10])
            ->assertExitCode(0);

        $snapshot->refresh();

        expect($snapshot->ai_status)->toBe('completed')
            ->and($snapshot->ai_model)->toBe('yolo11s')
            ->and($snapshot->ai_pin_count)->toBe(1)
            ->and($snapshot->ai_max_height_cm)->toBe(9.1)
            ->and($snapshot->ai_max_cap_diameter_cm)->toBe(11.1)
            ->and($snapshot->ai_annotated_path)->not->toBeNull();

        Storage::disk('public')->assertExists($snapshot->ai_annotated_path);
    } finally {
        @unlink($pythonLink);
        @unlink($fakeModel);
        @rmdir($tmpDir);
    }
});

test('manual web photo upload skips pending status when auto analyze is disabled', function () {
    config([
        'services.vision.auto_analyze' => false,
        'services.gemini.auto_analyze' => false,
    ]);

    $user = User::factory()->create(['role' => 'admin']);
    $cycle = GrowingCycle::create([
        'name' => 'No Auto Cycle',
        'mushroom_variety' => 'Oyster',
        'substrate_type' => 'Sawdust',
        'start_date' => '2026-12-01',
        'status' => 'active',
    ]);

    $this->actingAs($user)
        ->postJson('/api/camera/upload', [
            'growing_cycle_id' => $cycle->id,
            'captured_date' => '2026-12-11',
            'photo' => UploadedFile::fake()->image('chamber.jpg', 800, 600),
        ])
        ->assertOk()
        ->assertJsonPath('snapshot.ai_status', null);
});
