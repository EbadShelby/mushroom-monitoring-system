<?php

use App\Models\ActuatorLog;
use App\Services\FirebaseService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'services.device.token' => 'secret-device-token',
        'services.firebase.database_url' => 'https://example-rtdb.firebaseio.com',
        'services.firebase.service_account_path' => null,
    ]);
});

test('actuator-commands keeps relays on via mysql actuator_logs when firebase times out', function () {
    ActuatorLog::create([
        'actuator' => 'led',
        'action' => 'on',
        'trigger' => 'automatic',
        'triggered_by' => 'System',
        'triggered_at' => now()->subMinutes(10),
    ]);

    ActuatorLog::create([
        'actuator' => 'humidifier',
        'action' => 'on',
        'trigger' => 'automatic',
        'triggered_by' => 'System',
        'triggered_at' => now()->subMinute(),
    ]);

    Http::fake(fn () => throw new ConnectionException('cURL error 28: Connection timed out after 3001 ms'));

    $this->getJson('/api/actuator-commands', ['X-Device-Token' => 'secret-device-token'])
        ->assertOk()
        ->assertJson([
            'humidifier' => 'on',
            'led' => 'on',
        ]);
});

test('setActuator caches desired state locally and re-syncs to firebase after an earlier write failure', function () {
    $attempts = 0;

    Http::fake(function ($request) use (&$attempts) {
        $attempts++;

        if ($attempts === 1) {
            throw new ConnectionException('cURL error 28: Connection timed out');
        }

        return Http::response(['led' => 'on'], 200);
    });

    $firebase = app(FirebaseService::class);
    $firebase->setActuator('led', 'on');

    // Immediately served from fresh local cache with no extra HTTP call
    expect($firebase->getActuators())->toMatchArray(['led' => 'on'])
        ->and($attempts)->toBe(1);

    // Expire fresh cache: because the initial PUT failed, Laravel pushes its authoritative state to Firebase
    Cache::forget(FirebaseService::ACTUATORS_FRESH_CACHE_KEY);

    expect($firebase->getActuators())->toMatchArray(['led' => 'on'])
        ->and($attempts)->toBe(2)
        ->and(Cache::get(FirebaseService::ACTUATORS_DIRTY_CACHE_KEY))->toBeNull();
});

test('getActuators serves repeated ESP32 polls from fresh cache without hammering firebase', function () {
    Http::fake([
        'https://example-rtdb.firebaseio.com/actuators.json' => Http::response([
            'humidifier' => 'on',
            'led' => 'on',
        ], 200),
    ]);

    $this->getJson('/api/actuator-commands', ['X-Device-Token' => 'secret-device-token'])
        ->assertOk()
        ->assertJson(['humidifier' => 'on', 'led' => 'on']);

    $this->getJson('/api/actuator-commands', ['X-Device-Token' => 'secret-device-token'])
        ->assertOk()
        ->assertJson(['humidifier' => 'on', 'led' => 'on']);

    Http::assertSentCount(1);
});
