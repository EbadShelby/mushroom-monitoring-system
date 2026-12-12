<?php

use App\Models\ActuatorLog;
use App\Models\GrowingCycle;
use App\Models\SensorReading;
use App\Models\Setting;
use App\Services\FirebaseService;
use App\Services\HumidifierMistService;
use App\Services\SmsService;
use App\Services\ThresholdService;
use Illuminate\Support\Facades\Cache;

/**
 * @param  array<string, string>  $actuators
 */
function thresholdServiceWithActuators(array $actuators): ThresholdService
{
    $firebase = Mockery::mock(FirebaseService::class);
    $firebase->shouldReceive('getActuators')->once()->andReturn($actuators);

    return new ThresholdService($firebase);
}

test('low humidity turns on humidifier when rested', function () {
    $service = thresholdServiceWithActuators([
        'humidifier' => 'off',
    ]);
    $cycle = GrowingCycle::create([
        'name' => 'Test Cycle',
        'mushroom_variety' => 'Gray Oyster',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
        'status' => 'active',
    ]);

    SensorReading::create(['humidity' => 71.0, 'recorded_at' => now()->subSeconds(20)]);
    SensorReading::create(['humidity' => 70.5, 'recorded_at' => now()->subSeconds(10)]);

    $result = $service->evaluate([
        'humidity' => 70.0, // below 75% min
        'co2_raw' => 1200,   // above 1000 ppm, but below 2000 ppm emergency
        'temperature' => 26.0,
    ], $cycle);

    expect($result['commands']['humidifier'])->toBe('on');
    expect($result['commands'])->not->toHaveKey('fan');
});

test('humidifier continuous runtime limit shuts off after 15 minutes', function () {
    $service = thresholdServiceWithActuators([
        'humidifier' => 'on',
    ]);

    // Create an actuator log indicating humidifier has been running for 16 minutes
    ActuatorLog::create([
        'actuator' => 'humidifier',
        'action' => 'on',
        'trigger' => 'automatic',
        'triggered_by' => 'system',
        'triggered_at' => now()->subMinutes(16),
    ]);

    $cycle = GrowingCycle::create([
        'name' => 'Test Cycle',
        'mushroom_variety' => 'Gray Oyster',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
        'status' => 'active',
    ]);

    $result = $service->evaluate([
        'humidity' => 72.0,
        'co2_raw' => 800,
        'temperature' => 26.0,
    ], $cycle);

    expect($result['commands']['humidifier'])->toBe('off');

    $alerts = collect($result['alerts']);
    expect($alerts->contains(fn ($a) => str_contains($a['message'], 'Humidifier ran for 15 mins')))->toBeTrue();
});

test('humidifier shuts off immediately as a fail-safe when DHT22 reports null humidity while running', function () {
    $cycle = GrowingCycle::create([
        'name' => 'DHT22 Fail-safe Cycle',
        'mushroom_variety' => 'Gray Oyster',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
        'status' => 'active',
    ]);

    $onResult = thresholdServiceWithActuators(['humidifier' => 'on'])->evaluate([
        'temperature' => null,
        'humidity' => null,
        'co2_raw' => 650,
        'light_level' => 250,
        'soil_moisture' => 68,
    ], $cycle);

    expect($onResult['commands']['humidifier'])->toBe('off')
        ->and($onResult['alerts'])->toHaveCount(1)
        ->and($onResult['alerts'][0]['threshold'])->toBe('DHT22 sensor unavailable');

    // Once turned off, subsequent null readings do not re-trigger commands or burn SMS alerts
    $offResult = thresholdServiceWithActuators(['humidifier' => 'off'])->evaluate([
        'temperature' => null,
        'humidity' => null,
        'co2_raw' => 650,
        'light_level' => 250,
        'soil_moisture' => 68,
    ], $cycle);

    expect($offResult['commands']['humidifier'])->toBeNull()
        ->and($offResult['alerts'])->toBeEmpty();
});

test('stale humidifier on log is reconciled to off when firebase explicitly reports off', function () {
    config()->set('services.device.token', 'secret-device-token');

    $cycle = GrowingCycle::create([
        'name' => 'Reconcile Cycle',
        'mushroom_variety' => 'Gray Oyster',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
        'status' => 'active',
    ]);

    // Simulate a phantom unclosed "on" log (e.g. from a past Firebase write timeout)
    ActuatorLog::create([
        'actuator' => 'humidifier',
        'action' => 'on',
        'trigger' => 'automatic',
        'triggered_by' => 'scheduled_boost',
        'triggered_at' => now()->subMinutes(5),
    ]);

    // Tank already drained in logs, but relay is actually OFF in Firebase
    Setting::set(HumidifierMistService::REFILLED_AT_KEY, now()->subHours(8)->toIso8601String());

    $firebase = Mockery::mock(FirebaseService::class);
    $firebase->shouldReceive('updateSensors')->once();
    $firebase->shouldReceive('getActuators')->once()->andReturn(['humidifier' => 'off', 'led' => 'on']);
    $firebase->shouldNotReceive('setActuator');
    app()->instance(FirebaseService::class, $firebase);

    $sms = Mockery::mock(SmsService::class);
    $sms->shouldNotReceive('sendAlert');
    app()->instance(SmsService::class, $sms);

    $this->postJson('/api/sensor-data', [
        'temperature' => 27.0,
        'humidity' => 86.0,
        'co2_raw' => 600,
        'light_level' => 300,
        'soil_moisture' => 65,
        'soil_status' => 'moist',
    ], ['X-Device-Token' => 'secret-device-token'])
        ->assertCreated();

    $latest = ActuatorLog::where('actuator', 'humidifier')
        ->orderByDesc('triggered_at')
        ->orderByDesc('id')
        ->first();

    expect($latest)->not->toBeNull()
        ->and($latest->action)->toBe('off')
        ->and($latest->triggered_by)->toBe('state_sync');
});

test('stale humidifier on log is not reconciled when firebase is unreachable or log is brand new', function () {
    ActuatorLog::create([
        'actuator' => 'humidifier',
        'action' => 'on',
        'trigger' => 'automatic',
        'triggered_by' => 'scheduled_boost',
        'triggered_at' => now()->subMinutes(5),
    ]);

    // Empty actuator map means Firebase was unreachable — do not assume OFF
    $unreachableResult = thresholdServiceWithActuators([])->evaluate(['humidity' => 86.0]);
    expect($unreachableResult['reconcile'])->toBeEmpty();

    ActuatorLog::query()->delete();

    // Brand-new (<15s) "on" log should not be prematurely closed
    ActuatorLog::create([
        'actuator' => 'humidifier',
        'action' => 'on',
        'trigger' => 'manual',
        'triggered_by' => 'System Admin',
        'triggered_at' => now()->subSeconds(5),
    ]);

    $freshResult = thresholdServiceWithActuators(['humidifier' => 'off'])->evaluate(['humidity' => 86.0]);
    expect($freshResult['reconcile'])->toBeEmpty();
});

test('high temperature and CO2 only raise alerts without actuator commands', function () {
    $service = thresholdServiceWithActuators([
        'humidifier' => 'off',
    ]);
    $cycle = GrowingCycle::create([
        'name' => 'Test Cycle',
        'mushroom_variety' => 'Gray Oyster',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
        'status' => 'active',
    ]);

    SensorReading::create(['co2_raw' => 1200, 'temperature' => 33.5, 'recorded_at' => now()->subSeconds(20)]);
    SensorReading::create(['co2_raw' => 1250, 'temperature' => 33.8, 'recorded_at' => now()->subSeconds(10)]);

    $result = $service->evaluate([
        'humidity' => 90.0,
        'co2_raw' => 1300,
        'temperature' => 34.0,
    ], $cycle);

    expect($result['commands'])->toBe(['humidifier' => null]);

    $sensors = collect($result['alerts'])->pluck('sensor');
    expect($sensors->contains('co2'))->toBeTrue();
    expect($sensors->contains('temperature'))->toBeTrue();
});

test('humidifier stall alert fires when humidity stays low after 5 minutes of misting', function () {
    $service = thresholdServiceWithActuators([
        'humidifier' => 'on',
    ]);

    ActuatorLog::create([
        'actuator' => 'humidifier',
        'action' => 'on',
        'trigger' => 'automatic',
        'triggered_by' => 'system',
        'triggered_at' => now()->subMinutes(6),
    ]);

    $cycle = GrowingCycle::create([
        'name' => 'Test Cycle',
        'mushroom_variety' => 'Gray Oyster',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
        'status' => 'active',
    ]);

    SensorReading::create(['humidity' => 71.0, 'recorded_at' => now()->subSeconds(20)]);
    SensorReading::create(['humidity' => 70.5, 'recorded_at' => now()->subSeconds(10)]);

    $result = $service->evaluate(['humidity' => 70.0, 'temperature' => 30.0], $cycle);

    expect($result['commands']['humidifier'])->toBeNull();
    expect(collect($result['alerts'])->contains(fn ($a) => str_contains($a['message'], 'after 5 mins of misting')))->toBeTrue();
});

dataset('humidity control band (75-95)', [
    'off, 78 turns on early, no SMS' => ['off', 78.0, 'on', false],
    'off, 79 inside band does nothing' => ['off', 79.0, null, false],
    'off, 74 turns on with SMS' => ['off', 74.0, 'on', true],
    'on, 92 keeps running' => ['on', 92.0, null, false],
    'on, 93 turns off before 95' => ['on', 93.0, 'off', false],
]);

test('humidifier uses an inner control band so humidity stays in range', function (string $state, float $humidity, ?string $command, bool $sendsSms) {
    $service = thresholdServiceWithActuators(['humidifier' => $state]);

    if ($state === 'on') {
        ActuatorLog::create([
            'actuator' => 'humidifier',
            'action' => 'on',
            'trigger' => 'automatic',
            'triggered_by' => 'system',
            'triggered_at' => now()->subMinute(),
        ]);
    }

    $cycle = GrowingCycle::create([
        'name' => 'Test Cycle',
        'mushroom_variety' => 'Gray Oyster',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
        'status' => 'active',
    ]);

    SensorReading::create(['humidity' => $humidity, 'recorded_at' => now()->subSeconds(20)]);
    SensorReading::create(['humidity' => $humidity, 'recorded_at' => now()->subSeconds(10)]);

    $result = $service->evaluate(['humidity' => $humidity], $cycle);

    expect($result['commands']['humidifier'])->toBe($command)
        ->and(collect($result['alerts'])->contains('sensor', 'humidity'))->toBe($sendsSms);
})->with('humidity control band (75-95)');

test('low light triggers alert after three consecutive low readings during LED daytime schedule', function () {
    $this->travelTo(now()->setTime(12, 0));

    SensorReading::create(['light_level' => 50, 'recorded_at' => now()->subSeconds(20)]);
    SensorReading::create(['light_level' => 45, 'recorded_at' => now()->subSeconds(10)]);

    $service = thresholdServiceWithActuators(['humidifier' => 'off']);
    $result = $service->evaluate(['light_level' => 50]);

    expect(collect($result['alerts'])->pluck('sensor'))->toContain('light');
});

test('low light does not trigger alert on transient or reconnect single low reading', function () {
    $this->travelTo(now()->setTime(12, 0));

    SensorReading::create(['light_level' => 330, 'recorded_at' => now()->subSeconds(20)]);
    SensorReading::create(['light_level' => 330, 'recorded_at' => now()->subSeconds(10)]);

    $service = thresholdServiceWithActuators(['humidifier' => 'off']);
    $result = $service->evaluate(['light_level' => 0.8]);

    expect(collect($result['alerts'])->pluck('sensor'))->not->toContain('light');
});

test('low light is still suppressed after only two consecutive low readings', function () {
    $this->travelTo(now()->setTime(12, 0));

    SensorReading::create(['light_level' => 330, 'recorded_at' => now()->subSeconds(20)]);
    SensorReading::create(['light_level' => 10, 'recorded_at' => now()->subSeconds(10)]);

    $service = thresholdServiceWithActuators(['humidifier' => 'off']);
    $result = $service->evaluate(['light_level' => 0.8]);

    expect(collect($result['alerts'])->pluck('sensor'))->not->toContain('light');
});

test('stale low light readings from before an outage do not trigger a debounced alert', function () {
    $this->travelTo(now()->setTime(6, 14, 31));

    SensorReading::create(['light_level' => 0.8, 'recorded_at' => now()->setTime(5, 56, 57)]);
    SensorReading::create(['light_level' => 0.8, 'recorded_at' => now()->setTime(5, 57, 8)]);

    $service = thresholdServiceWithActuators(['humidifier' => 'off']);
    $result = $service->evaluate(['light_level' => 0.8]);

    expect(collect($result['alerts'])->pluck('sensor'))->not->toContain('light');
});

test('nighttime dark readings before led_on_hour do not count toward daytime low light debounce', function () {
    $this->travelTo(now()->setTime(6, 2, 10));

    SensorReading::create(['light_level' => 0.8, 'recorded_at' => now()->setTime(5, 59, 40)]);
    SensorReading::create(['light_level' => 0.8, 'recorded_at' => now()->setTime(5, 59, 50)]);

    $service = thresholdServiceWithActuators(['humidifier' => 'off']);
    $result = $service->evaluate(['light_level' => 0.8]);

    expect(collect($result['alerts'])->pluck('sensor'))->not->toContain('light');
});

test('low light alert is suppressed when manual LED override is active', function () {
    $this->travelTo(now()->setTime(12, 0));
    Setting::set('override_led', '1');

    SensorReading::create(['light_level' => 10, 'recorded_at' => now()->subSeconds(20)]);
    SensorReading::create(['light_level' => 10, 'recorded_at' => now()->subSeconds(10)]);

    $service = thresholdServiceWithActuators(['humidifier' => 'off']);
    $result = $service->evaluate(['light_level' => 10]);

    expect(collect($result['alerts'])->pluck('sensor'))->not->toContain('light');
});

test('low light does not trigger alert during LED nighttime schedule', function () {
    $this->travelTo(now()->setTime(20, 0));

    $service = thresholdServiceWithActuators(['humidifier' => 'off']);
    $result = $service->evaluate(['light_level' => 0]);

    expect(collect($result['alerts'])->pluck('sensor'))->not->toContain('light');
});

test('high light still triggers alert during LED nighttime schedule', function () {
    $this->travelTo(now()->setTime(20, 0));

    SensorReading::create(['light_level' => 1150, 'recorded_at' => now()->subSeconds(20)]);
    SensorReading::create(['light_level' => 1180, 'recorded_at' => now()->subSeconds(10)]);

    $service = thresholdServiceWithActuators(['humidifier' => 'off']);
    $result = $service->evaluate(['light_level' => 1200]);

    expect(collect($result['alerts'])->pluck('sensor'))->toContain('light');
});

test('low light is suppressed during the 2-minute LED turn-on grace period at 6am', function () {
    $this->travelTo(now()->setTime(6, 0, 30));

    SensorReading::create(['light_level' => 50, 'recorded_at' => now()->setTime(6, 0, 10)]);
    SensorReading::create(['light_level' => 50, 'recorded_at' => now()->setTime(6, 0, 20)]);

    $duringGrace = thresholdServiceWithActuators(['humidifier' => 'off'])->evaluate(['light_level' => 50]);
    expect(collect($duringGrace['alerts'])->pluck('sensor'))->not->toContain('light');

    $this->travelTo(now()->setTime(6, 3, 0));

    SensorReading::create(['light_level' => 50, 'recorded_at' => now()->setTime(6, 2, 40)]);
    SensorReading::create(['light_level' => 50, 'recorded_at' => now()->setTime(6, 2, 50)]);

    $afterGrace = thresholdServiceWithActuators(['humidifier' => 'off'])->evaluate(['light_level' => 50]);
    expect(collect($afterGrace['alerts'])->pluck('sensor'))->toContain('light');
});

test('soil alert is suppressed on transient drops to 0 percent', function () {
    $now = now();

    SensorReading::create(['soil_moisture' => 65, 'recorded_at' => $now->copy()->subSeconds(20)]);
    SensorReading::create(['soil_moisture' => 64, 'recorded_at' => $now->copy()->subSeconds(10)]);

    $service = thresholdServiceWithActuators(['humidifier' => 'off']);
    $result = $service->evaluate(['soil_moisture' => 0]);

    expect(collect($result['alerts'])->pluck('sensor'))->not->toContain('soil_moisture');
});

test('soil alert is still suppressed after only two consecutive low readings', function () {
    $now = now();

    SensorReading::create(['soil_moisture' => 65, 'recorded_at' => $now->copy()->subSeconds(20)]);
    SensorReading::create(['soil_moisture' => 0, 'recorded_at' => $now->copy()->subSeconds(10)]);

    $service = thresholdServiceWithActuators(['humidifier' => 'off']);
    $result = $service->evaluate(['soil_moisture' => 0]);

    expect(collect($result['alerts'])->pluck('sensor'))->not->toContain('soil_moisture');
});

test('soil critical alert fires after three consecutive critical readings', function () {
    $now = now();

    SensorReading::create(['soil_moisture' => 38, 'recorded_at' => $now->copy()->subSeconds(20)]);
    SensorReading::create(['soil_moisture' => 35, 'recorded_at' => $now->copy()->subSeconds(10)]);

    $service = thresholdServiceWithActuators(['humidifier' => 'off']);
    $result = $service->evaluate(['soil_moisture' => 32]);

    $soilAlert = collect($result['alerts'])->firstWhere('sensor', 'soil_moisture');
    expect($soilAlert)->not->toBeNull()
        ->and($soilAlert['threshold'])->toContain('below 40% (CRITICAL)')
        ->and($soilAlert['value'])->toBe(32);
});

test('soil warning alert fires after three consecutive dry readings without false critical escalation', function () {
    $now = now();

    SensorReading::create(['soil_moisture' => 58, 'recorded_at' => $now->copy()->subSeconds(20)]);
    SensorReading::create(['soil_moisture' => 55, 'recorded_at' => $now->copy()->subSeconds(10)]);

    $service = thresholdServiceWithActuators(['humidifier' => 'off']);
    $result = $service->evaluate(['soil_moisture' => 0]);

    $soilAlert = collect($result['alerts'])->firstWhere('sensor', 'soil_moisture');
    expect($soilAlert)->not->toBeNull()
        ->and($soilAlert['threshold'])->toContain('below 60% (DRY)')
        ->and($soilAlert['threshold'])->not->toContain('CRITICAL');
});

test('stale low soil readings older than five minutes do not trigger a debounced alert', function () {
    $now = now();

    SensorReading::create(['soil_moisture' => 10, 'recorded_at' => $now->copy()->subMinutes(10)]);
    SensorReading::create(['soil_moisture' => 10, 'recorded_at' => $now->copy()->subMinutes(6)]);

    $service = thresholdServiceWithActuators(['humidifier' => 'off']);
    $result = $service->evaluate(['soil_moisture' => 0]);

    expect(collect($result['alerts'])->pluck('sensor'))->not->toContain('soil_moisture');
});

test('sensor-data endpoint debounces transient soil drops and alerts on third consecutive low reading', function () {
    config(['services.device.token' => 'secret-device-token']);

    GrowingCycle::create([
        'name' => 'Soil Debounce Cycle',
        'mushroom_variety' => 'Gray Oyster',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
        'status' => 'active',
    ]);

    $firebase = Mockery::mock(FirebaseService::class);
    $firebase->shouldReceive('updateSensors')->times(4);
    $firebase->shouldReceive('getActuators')->times(4)->andReturn(['humidifier' => 'off']);
    $this->app->instance(FirebaseService::class, $firebase);

    $sms = Mockery::mock(SmsService::class);
    $sms->shouldReceive('sendAlert')
        ->once()
        ->with(Mockery::on(fn (array $payload): bool => $payload['sensor'] === 'soil_moisture' && $payload['value'] === 32));
    $this->app->instance(SmsService::class, $sms);

    $headers = ['X-Device-Token' => 'secret-device-token'];
    $basePayload = [
        'temperature' => 28.0,
        'humidity' => 85.0,
        'co2_raw' => 600,
        'light_level' => 300.0,
    ];

    // 1st low reading -> no alert
    $this->postJson('/api/sensor-data', [...$basePayload, 'soil_moisture' => 0, 'soil_status' => 'critical'], $headers)
        ->assertCreated()
        ->assertJsonPath('alerts_triggered', 0);

    // Recovers to normal -> resets streak
    $this->postJson('/api/sensor-data', [...$basePayload, 'soil_moisture' => 65, 'soil_status' => 'moist'], $headers)
        ->assertCreated()
        ->assertJsonPath('alerts_triggered', 0);

    // 2nd reading after recovery (only 1st low) -> no alert
    $this->postJson('/api/sensor-data', [...$basePayload, 'soil_moisture' => 35, 'soil_status' => 'critical'], $headers)
        ->assertCreated()
        ->assertJsonPath('alerts_triggered', 0);

    // Seed one more low reading so the next POST is the 3rd consecutive critical reading
    SensorReading::create(['soil_moisture' => 34, 'recorded_at' => now()]);

    // 3rd consecutive critical reading -> fires 1 SMS alert
    $this->postJson('/api/sensor-data', [...$basePayload, 'soil_moisture' => 32, 'soil_status' => 'critical'], $headers)
        ->assertCreated()
        ->assertJsonPath('alerts_triggered', 1);
});

test('co2 alert is suppressed on transient single-reading spikes', function () {
    $now = now();

    SensorReading::create(['co2_raw' => 520, 'recorded_at' => $now->copy()->subSeconds(20)]);
    SensorReading::create(['co2_raw' => 540, 'recorded_at' => $now->copy()->subSeconds(10)]);

    $service = thresholdServiceWithActuators(['humidifier' => 'off']);
    $result = $service->evaluate(['co2_raw' => 3100]);

    expect(collect($result['alerts'])->pluck('sensor'))->not->toContain('co2');
});

test('co2 alert is still suppressed after only two consecutive high readings', function () {
    $now = now();

    SensorReading::create(['co2_raw' => 520, 'recorded_at' => $now->copy()->subSeconds(20)]);
    SensorReading::create(['co2_raw' => 3100, 'recorded_at' => $now->copy()->subSeconds(10)]);

    $service = thresholdServiceWithActuators(['humidifier' => 'off']);
    $result = $service->evaluate(['co2_raw' => 3100]);

    expect(collect($result['alerts'])->pluck('sensor'))->not->toContain('co2');
});

test('co2 alert fires after three consecutive high readings', function () {
    $now = now();

    SensorReading::create(['co2_raw' => 1150, 'recorded_at' => $now->copy()->subSeconds(20)]);
    SensorReading::create(['co2_raw' => 1220, 'recorded_at' => $now->copy()->subSeconds(10)]);

    $service = thresholdServiceWithActuators(['humidifier' => 'off']);
    $result = $service->evaluate(['co2_raw' => 1300]);

    $co2Alert = collect($result['alerts'])->firstWhere('sensor', 'co2');
    expect($co2Alert)->not->toBeNull()
        ->and($co2Alert['threshold'])->toBe('above 1000 ppm')
        ->and($co2Alert['value'])->toBe(1300);
});

test('stale high co2 readings older than five minutes do not trigger a debounced alert', function () {
    $now = now();

    SensorReading::create(['co2_raw' => 3000, 'recorded_at' => $now->copy()->subMinutes(10)]);
    SensorReading::create(['co2_raw' => 3000, 'recorded_at' => $now->copy()->subMinutes(6)]);

    $service = thresholdServiceWithActuators(['humidifier' => 'off']);
    $result = $service->evaluate(['co2_raw' => 3100]);

    expect(collect($result['alerts'])->pluck('sensor'))->not->toContain('co2');
});

test('sensor-data endpoint debounces transient co2 spikes and alerts on third consecutive high reading', function () {
    config(['services.device.token' => 'secret-device-token']);

    GrowingCycle::create([
        'name' => 'CO2 Debounce Cycle',
        'mushroom_variety' => 'Gray Oyster',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
        'status' => 'active',
    ]);

    $firebase = Mockery::mock(FirebaseService::class);
    $firebase->shouldReceive('updateSensors')->times(4);
    $firebase->shouldReceive('getActuators')->times(4)->andReturn(['humidifier' => 'off']);
    $this->app->instance(FirebaseService::class, $firebase);

    $sms = Mockery::mock(SmsService::class);
    $sms->shouldReceive('sendAlert')
        ->once()
        ->with(Mockery::on(fn (array $payload): bool => $payload['sensor'] === 'co2' && $payload['value'] === 1350));
    $this->app->instance(SmsService::class, $sms);

    $headers = ['X-Device-Token' => 'secret-device-token'];
    $basePayload = [
        'temperature' => 28.0,
        'humidity' => 85.0,
        'light_level' => 300.0,
        'soil_moisture' => 70,
        'soil_status' => 'moist',
    ];

    // 1st high spike -> no alert
    $this->postJson('/api/sensor-data', [...$basePayload, 'co2_raw' => 3100], $headers)
        ->assertCreated()
        ->assertJsonPath('alerts_triggered', 0);

    // Recovers to normal -> resets streak
    $this->postJson('/api/sensor-data', [...$basePayload, 'co2_raw' => 550], $headers)
        ->assertCreated()
        ->assertJsonPath('alerts_triggered', 0);

    // 1st sustained high reading after recovery -> no alert
    $this->postJson('/api/sensor-data', [...$basePayload, 'co2_raw' => 1200], $headers)
        ->assertCreated()
        ->assertJsonPath('alerts_triggered', 0);

    // Seed 2nd consecutive high reading so the next POST is the 3rd consecutive high reading
    SensorReading::create(['co2_raw' => 1280, 'recorded_at' => now()]);

    // 3rd consecutive high reading -> fires 1 SMS alert
    $this->postJson('/api/sensor-data', [...$basePayload, 'co2_raw' => 1350], $headers)
        ->assertCreated()
        ->assertJsonPath('alerts_triggered', 1);
});

test('temperature alert is suppressed on transient single-reading DHT22 drops', function () {
    $now = now();

    SensorReading::create(['temperature' => 29.0, 'recorded_at' => $now->copy()->subSeconds(20)]);
    SensorReading::create(['temperature' => 29.0, 'recorded_at' => $now->copy()->subSeconds(10)]);

    $service = thresholdServiceWithActuators(['humidifier' => 'off']);
    $result = $service->evaluate(['temperature' => 14.5]);

    expect(collect($result['alerts'])->pluck('sensor'))->not->toContain('temperature');
});

test('temperature alert is still suppressed after only two consecutive low readings', function () {
    $now = now();

    SensorReading::create(['temperature' => 29.0, 'recorded_at' => $now->copy()->subSeconds(20)]);
    SensorReading::create(['temperature' => 14.5, 'recorded_at' => $now->copy()->subSeconds(10)]);

    $service = thresholdServiceWithActuators(['humidifier' => 'off']);
    $result = $service->evaluate(['temperature' => 14.5]);

    expect(collect($result['alerts'])->pluck('sensor'))->not->toContain('temperature');
});

test('temperature alert fires after three consecutive low or high readings', function () {
    $now = now();

    SensorReading::create(['temperature' => 20.5, 'recorded_at' => $now->copy()->subSeconds(20)]);
    SensorReading::create(['temperature' => 20.0, 'recorded_at' => $now->copy()->subSeconds(10)]);

    $lowResult = thresholdServiceWithActuators(['humidifier' => 'off'])->evaluate(['temperature' => 19.5]);
    $lowAlert = collect($lowResult['alerts'])->firstWhere('sensor', 'temperature');

    expect($lowAlert)->not->toBeNull()
        ->and($lowAlert['threshold'])->toBe('below 22°C')
        ->and($lowAlert['value'])->toBe(19.5);

    SensorReading::query()->delete();
    SensorReading::create(['temperature' => 31.5, 'recorded_at' => $now->copy()->subSeconds(20)]);
    SensorReading::create(['temperature' => 32.0, 'recorded_at' => $now->copy()->subSeconds(10)]);

    $highResult = thresholdServiceWithActuators(['humidifier' => 'off'])->evaluate(['temperature' => 32.5]);
    $highAlert = collect($highResult['alerts'])->firstWhere('sensor', 'temperature');

    expect($highAlert)->not->toBeNull()
        ->and($highAlert['threshold'])->toBe('above 30°C')
        ->and($highAlert['value'])->toBe(32.5);
});

test('stale out-of-range temperature readings older than five minutes do not trigger a debounced alert', function () {
    $now = now();

    SensorReading::create(['temperature' => 14.5, 'recorded_at' => $now->copy()->subMinutes(10)]);
    SensorReading::create(['temperature' => 14.5, 'recorded_at' => $now->copy()->subMinutes(6)]);

    $service = thresholdServiceWithActuators(['humidifier' => 'off']);
    $result = $service->evaluate(['temperature' => 14.5]);

    expect(collect($result['alerts'])->pluck('sensor'))->not->toContain('temperature');
});

test('transient humidity drop suppresses humidifier activation, low alert, and stall alert', function () {
    $now = now();
    $cycle = GrowingCycle::create([
        'name' => 'Transient Humidity Cycle',
        'mushroom_variety' => 'Gray Oyster',
        'substrate_type' => 'Sawdust',
        'start_date' => $now->toDateString(),
        'status' => 'active',
    ]);

    SensorReading::create(['humidity' => 84.0, 'recorded_at' => $now->copy()->subSeconds(20)]);
    SensorReading::create(['humidity' => 83.5, 'recorded_at' => $now->copy()->subSeconds(10)]);

    $offResult = thresholdServiceWithActuators(['humidifier' => 'off'])->evaluate(['humidity' => 36.7], $cycle);

    expect($offResult['commands']['humidifier'])->toBeNull()
        ->and(collect($offResult['alerts'])->pluck('sensor'))->not->toContain('humidity');

    ActuatorLog::create([
        'actuator' => 'humidifier',
        'action' => 'on',
        'trigger' => 'automatic',
        'triggered_by' => 'system',
        'triggered_at' => $now->copy()->subMinutes(6),
    ]);

    $stallResult = thresholdServiceWithActuators(['humidifier' => 'on'])->evaluate(['humidity' => 36.7], $cycle);

    expect(collect($stallResult['alerts'])->pluck('sensor'))->not->toContain('humidity');
});

test('high light alert is suppressed on transient single-reading spike', function () {
    $now = now();

    SensorReading::create(['light_level' => 320, 'recorded_at' => $now->copy()->subSeconds(20)]);
    SensorReading::create(['light_level' => 330, 'recorded_at' => $now->copy()->subSeconds(10)]);

    $result = thresholdServiceWithActuators(['humidifier' => 'off'])->evaluate(['light_level' => 1200]);

    expect(collect($result['alerts'])->pluck('sensor'))->not->toContain('light');
});

test('sensor-data endpoint debounces transient DHT22 half-value drops and alerts on third consecutive low reading', function () {
    config(['services.device.token' => 'secret-device-token']);

    GrowingCycle::create([
        'name' => 'DHT22 Debounce Cycle',
        'mushroom_variety' => 'Gray Oyster',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
        'status' => 'active',
    ]);

    $firebase = Mockery::mock(FirebaseService::class);
    $firebase->shouldReceive('updateSensors')->times(4);
    $firebase->shouldReceive('getActuators')->times(4)->andReturn(['humidifier' => 'off']);
    $firebase->shouldReceive('setActuator')->once()->with('humidifier', 'on');
    $this->app->instance(FirebaseService::class, $firebase);

    $sms = Mockery::mock(SmsService::class);
    $sms->shouldReceive('sendAlert')
        ->once()
        ->with(Mockery::on(fn (array $payload): bool => $payload['sensor'] === 'temperature' && (float) $payload['value'] === 19.5));
    $sms->shouldReceive('sendAlert')
        ->once()
        ->with(Mockery::on(fn (array $payload): bool => $payload['sensor'] === 'humidity' && (float) $payload['value'] === 70.0));
    $this->app->instance(SmsService::class, $sms);

    $headers = ['X-Device-Token' => 'secret-device-token'];
    $basePayload = [
        'co2_raw' => 550,
        'light_level' => 330.0,
        'soil_moisture' => 100,
        'soil_status' => 'moist',
    ];

    // 1st transient DHT22 bit-shift drop (29.0/73.4 -> 14.5/36.7) -> no alert, no humidifier ON
    $this->postJson('/api/sensor-data', [...$basePayload, 'temperature' => 14.5, 'humidity' => 36.7], $headers)
        ->assertCreated()
        ->assertJsonPath('alerts_triggered', 0)
        ->assertJsonPath('commands_applied', 0);

    // Recovers to normal -> resets streak
    $this->postJson('/api/sensor-data', [...$basePayload, 'temperature' => 29.0, 'humidity' => 84.0], $headers)
        ->assertCreated()
        ->assertJsonPath('alerts_triggered', 0)
        ->assertJsonPath('commands_applied', 0);

    // 1st sustained low reading after recovery -> no alert yet
    $this->postJson('/api/sensor-data', [...$basePayload, 'temperature' => 20.5, 'humidity' => 72.0], $headers)
        ->assertCreated()
        ->assertJsonPath('alerts_triggered', 0)
        ->assertJsonPath('commands_applied', 0);

    // Seed 2nd consecutive low reading so the next POST is the 3rd consecutive low reading
    SensorReading::create(['temperature' => 20.0, 'humidity' => 71.0, 'recorded_at' => now()]);

    // 3rd consecutive low reading -> fires temp + humidity alerts and turns humidifier ON
    $this->postJson('/api/sensor-data', [...$basePayload, 'temperature' => 19.5, 'humidity' => 70.0], $headers)
        ->assertCreated()
        ->assertJsonPath('alerts_triggered', 2)
        ->assertJsonPath('commands_applied', 1);
});

test('humidifier does not turn on based on low humidity when there is no active growing cycle', function () {
    config(['services.device.token' => 'secret-device-token']);

    SensorReading::create(['humidity' => 68.0, 'recorded_at' => now()->subSeconds(20)]);
    SensorReading::create(['humidity' => 67.0, 'recorded_at' => now()->subSeconds(10)]);

    $firebase = Mockery::mock(FirebaseService::class);
    $firebase->shouldReceive('updateSensors')->once();
    $firebase->shouldReceive('getActuators')->once()->andReturn(['humidifier' => 'off']);
    $firebase->shouldNotReceive('setActuator');
    $this->app->instance(FirebaseService::class, $firebase);

    $sms = Mockery::mock(SmsService::class);
    $sms->shouldNotReceive('sendAlert');
    $this->app->instance(SmsService::class, $sms);

    $this->postJson('/api/sensor-data', [
        'temperature' => 27.0,
        'humidity' => 66.0,
        'co2_raw' => 600,
        'light_level' => 300.0,
        'soil_moisture' => 70,
        'soil_status' => 'moist',
    ], ['X-Device-Token' => 'secret-device-token'])
        ->assertCreated()
        ->assertJsonPath('alerts_triggered', 0)
        ->assertJsonPath('commands_applied', 0);

    expect(ActuatorLog::count())->toBe(0);
});

test('humidifier turns off automatically when no active growing cycle exists unless manual override is active', function () {
    config(['services.device.token' => 'secret-device-token']);

    Cache::put(ThresholdService::BOOST_UNTIL_KEY, now()->addMinutes(2)->getTimestamp(), now()->addMinutes(5));

    $firebase = Mockery::mock(FirebaseService::class);
    $firebase->shouldReceive('updateSensors')->twice();
    $firebase->shouldReceive('getActuators')->twice()->andReturn(['humidifier' => 'on']);
    $firebase->shouldReceive('setActuator')->once()->with('humidifier', 'off');
    $this->app->instance(FirebaseService::class, $firebase);

    $sms = Mockery::mock(SmsService::class);
    $sms->shouldNotReceive('sendAlert');
    $this->app->instance(SmsService::class, $sms);

    $payload = [
        'temperature' => 27.0,
        'humidity' => 70.0,
        'co2_raw' => 600,
        'light_level' => 300.0,
        'soil_moisture' => 70,
        'soil_status' => 'moist',
    ];
    $headers = ['X-Device-Token' => 'secret-device-token'];

    // Auto mode -> turns humidifier off and clears any active boost timer
    $this->postJson('/api/sensor-data', $payload, $headers)
        ->assertCreated()
        ->assertJsonPath('commands_applied', 1);

    expect(Cache::get(ThresholdService::BOOST_UNTIL_KEY))->toBeNull();
    $this->assertDatabaseHas('actuator_logs', [
        'actuator' => 'humidifier',
        'action' => 'off',
        'trigger' => 'automatic',
    ]);

    // Manual override enabled -> automation leaves humidifier alone
    Setting::set('override_humidifier', '1');

    $this->postJson('/api/sensor-data', $payload, $headers)
        ->assertCreated()
        ->assertJsonPath('commands_applied', 0);
});

test('low water tank sms alert is suppressed when no active growing cycle exists', function () {
    config(['services.device.token' => 'secret-device-token']);

    Setting::set('override_humidifier', '1');
    Setting::set(HumidifierMistService::REFILLED_AT_KEY, now()->subHours(8)->toIso8601String());
    ActuatorLog::create([
        'actuator' => 'humidifier',
        'action' => 'on',
        'trigger' => 'manual',
        'triggered_by' => 'Admin',
        'triggered_at' => now()->subHours(8),
    ]);

    $firebase = Mockery::mock(FirebaseService::class);
    $firebase->shouldReceive('updateSensors')->once();
    $firebase->shouldReceive('getActuators')->once()->andReturn(['humidifier' => 'on']);
    $firebase->shouldNotReceive('setActuator');
    $this->app->instance(FirebaseService::class, $firebase);

    $sms = Mockery::mock(SmsService::class);
    $sms->shouldNotReceive('sendAlert');
    $this->app->instance(SmsService::class, $sms);

    $this->postJson('/api/sensor-data', [
        'temperature' => 27.0,
        'humidity' => 84.0,
        'co2_raw' => 600,
        'light_level' => 300.0,
        'soil_moisture' => 70,
        'soil_status' => 'moist',
    ], ['X-Device-Token' => 'secret-device-token'])
        ->assertCreated()
        ->assertJsonPath('alerts_triggered', 0)
        ->assertJsonPath('commands_applied', 0);
});
