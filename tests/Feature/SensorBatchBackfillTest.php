<?php

use App\Models\GrowingCycle;
use App\Models\SensorReading;
use App\Services\FirebaseService;
use App\Services\SmsService;

beforeEach(function () {
    config(['services.device.token' => 'secret-device-token']);
});

test('sensor-data batch rejects missing or invalid device token', function (?string $token) {
    $headers = $token !== null ? ['X-Device-Token' => $token] : [];

    $this->postJson('/api/sensor-data/batch', [
        'readings' => [
            ['temperature' => 26.5, 'recorded_at' => '2026-12-06T00:00:00Z'],
        ],
    ], $headers)->assertUnauthorized();
})->with([null, 'wrong-token']);

test('sensor-data batch backfills buffered readings into mysql without triggering firebase or sms alerts', function () {
    $cycle = GrowingCycle::create([
        'name' => 'Batch Offline Test',
        'mushroom_variety' => 'White Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => '2026-12-01',
        'status' => 'active',
    ]);

    $firebase = Mockery::mock(FirebaseService::class);
    $firebase->shouldNotReceive('updateSensors');
    $firebase->shouldNotReceive('setActuator');
    $this->app->instance(FirebaseService::class, $firebase);

    $sms = Mockery::mock(SmsService::class);
    $sms->shouldNotReceive('sendAlert');
    $this->app->instance(SmsService::class, $sms);

    $payload = [
        'readings' => [
            [
                'temperature' => 38.0, // extreme breach value — must NOT trigger stale SMS
                'humidity' => 60.0,
                'co2_raw' => 1500,
                'light_level' => 250.0,
                'soil_moisture' => 50,
                'soil_status' => 'dry',
                'recorded_at' => now()->subMinutes(10)->utc()->toIso8601String(),
            ],
            [
                'temperature' => 27.2,
                'humidity' => 84.5,
                'co2_raw' => 680,
                'light_level' => 310.0,
                'soil_moisture' => 75,
                'soil_status' => 'moist',
                'recorded_at' => now()->subMinutes(5)->utc()->toIso8601String(),
            ],
        ],
    ];

    $this->postJson('/api/sensor-data/batch', $payload, ['X-Device-Token' => 'secret-device-token'])
        ->assertCreated()
        ->assertJson([
            'success' => true,
            'inserted' => 2,
            'skipped' => 0,
            'cycle_id' => $cycle->id,
        ]);

    expect(SensorReading::where('growing_cycle_id', $cycle->id)->count())->toBe(2);

    // Retrying the exact same batch must be idempotent (0 duplicates)
    $this->postJson('/api/sensor-data/batch', $payload, ['X-Device-Token' => 'secret-device-token'])
        ->assertCreated()
        ->assertJson([
            'success' => true,
            'inserted' => 0,
            'skipped' => 2,
            'cycle_id' => $cycle->id,
        ]);

    expect(SensorReading::where('growing_cycle_id', $cycle->id)->count())->toBe(2);
});

test('sensor-data batch rejects pre-2024 unsynced timestamps', function () {
    $this->postJson('/api/sensor-data/batch', [
        'readings' => [
            [
                'temperature' => 26.0,
                'recorded_at' => '1970-01-01T00:00:10Z',
            ],
        ],
    ], ['X-Device-Token' => 'secret-device-token'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('readings.0.recorded_at');
});
