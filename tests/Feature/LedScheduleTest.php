<?php

use App\Models\ActuatorLog;
use App\Models\GrowingCycle;
use App\Models\Setting;
use App\Services\FirebaseService;

function seedActiveLedCycle(): GrowingCycle
{
    return GrowingCycle::create([
        'name' => 'LED Schedule Test Cycle',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
        'status' => 'active',
    ]);
}

test('led schedule turns light on during daytime window when a growing cycle is active', function () {
    $this->travelTo(now()->setTime(10, 0));
    seedActiveLedCycle();

    $firebase = Mockery::mock(FirebaseService::class);
    $firebase->shouldReceive('getActuators')->once()->andReturn(['led' => 'off']);
    $firebase->shouldReceive('setActuator')->once()->with('led', 'on');
    $this->app->instance(FirebaseService::class, $firebase);

    $this->artisan('led:schedule')->assertSuccessful();

    $this->assertDatabaseHas('actuator_logs', [
        'actuator' => 'led',
        'action' => 'on',
        'trigger' => 'automatic',
        'triggered_by' => 'system',
    ]);
});

test('led schedule turns light off outside daytime window when a growing cycle is active', function () {
    $this->travelTo(now()->setTime(20, 0));
    seedActiveLedCycle();

    $firebase = Mockery::mock(FirebaseService::class);
    $firebase->shouldReceive('getActuators')->once()->andReturn(['led' => 'on']);
    $firebase->shouldReceive('setActuator')->once()->with('led', 'off');
    $this->app->instance(FirebaseService::class, $firebase);

    $this->artisan('led:schedule')->assertSuccessful();

    $this->assertDatabaseHas('actuator_logs', [
        'actuator' => 'led',
        'action' => 'off',
        'trigger' => 'automatic',
        'triggered_by' => 'system',
    ]);
});

test('led schedule does not turn light on during daytime when there is no active growing cycle', function () {
    $this->travelTo(now()->setTime(10, 0));

    GrowingCycle::create([
        'name' => 'Completed Cycle',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->subWeek()->toDateString(),
        'end_date' => now()->subDay()->toDateString(),
        'status' => 'completed',
    ]);

    $firebase = Mockery::mock(FirebaseService::class);
    $firebase->shouldReceive('getActuators')->once()->andReturn(['led' => 'off']);
    $firebase->shouldNotReceive('setActuator');
    $this->app->instance(FirebaseService::class, $firebase);

    $this->artisan('led:schedule')->assertSuccessful();

    expect(ActuatorLog::count())->toBe(0);
});

test('led schedule turns light off during daytime when no active growing cycle remains', function () {
    $this->travelTo(now()->setTime(10, 0));

    $firebase = Mockery::mock(FirebaseService::class);
    $firebase->shouldReceive('getActuators')->once()->andReturn(['led' => 'on']);
    $firebase->shouldReceive('setActuator')->once()->with('led', 'off');
    $this->app->instance(FirebaseService::class, $firebase);

    $this->artisan('led:schedule')->assertSuccessful();

    $this->assertDatabaseHas('actuator_logs', [
        'actuator' => 'led',
        'action' => 'off',
        'trigger' => 'automatic',
        'triggered_by' => 'system',
    ]);
});

test('led schedule respects manual override even when there is no active growing cycle', function () {
    $this->travelTo(now()->setTime(10, 0));
    Setting::set('override_led', '1');

    $firebase = Mockery::mock(FirebaseService::class);
    $firebase->shouldNotReceive('getActuators');
    $firebase->shouldNotReceive('setActuator');
    $this->app->instance(FirebaseService::class, $firebase);

    $this->artisan('led:schedule')->assertSuccessful();

    expect(ActuatorLog::count())->toBe(0);
});
