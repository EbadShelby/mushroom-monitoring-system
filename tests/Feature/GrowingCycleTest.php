<?php

use App\Models\ActuatorLog;
use App\Models\CameraSnapshot;
use App\Models\GrowingCycle;
use App\Models\MushroomMeasurement;
use App\Models\SensorReading;
use App\Models\Setting;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('authorized user can create growing cycle with single common substrate', function () {
    $user = User::factory()->create(['role' => 'faculty']);

    $response = $this->actingAs($user)->postJson('/api/cycles', [
        'name' => 'Batch 2026-Sawdust',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
    ]);

    $response->assertSuccessful();
    $response->assertJsonPath('success', true);
    $response->assertJsonPath('cycle.substrate_type', 'Sawdust');

    $this->assertDatabaseHas('growing_cycles', [
        'name' => 'Batch 2026-Sawdust',
        'substrate_type' => 'Sawdust',
    ]);
});

test('authorized user can create growing cycle with multiple common substrates', function () {
    $user = User::factory()->create(['role' => 'admin']);

    $response = $this->actingAs($user)->postJson('/api/cycles', [
        'name' => 'Batch 2026-Mixed',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'substrate_type' => 'Sawdust, Rice Straw, Corn Cobs',
        'start_date' => now()->toDateString(),
    ]);

    $response->assertSuccessful();
    $response->assertJsonPath('success', true);
    $response->assertJsonPath('cycle.substrate_type', 'Sawdust, Rice Straw, Corn Cobs');

    $this->assertDatabaseHas('growing_cycles', [
        'name' => 'Batch 2026-Mixed',
        'substrate_type' => 'Sawdust, Rice Straw, Corn Cobs',
    ]);
});

test('authorized user can create growing cycle with custom substrate', function () {
    $user = User::factory()->create(['role' => 'faculty']);

    $response = $this->actingAs($user)->postJson('/api/cycles', [
        'name' => 'Batch 2026-Custom',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'substrate_type' => 'Cotton Waste',
        'start_date' => now()->toDateString(),
    ]);

    $response->assertSuccessful();
    $this->assertDatabaseHas('growing_cycles', [
        'name' => 'Batch 2026-Custom',
        'substrate_type' => 'Cotton Waste',
    ]);
});

test('authorized user can create growing cycle with combined common and custom substrate', function () {
    $user = User::factory()->create(['role' => 'admin']);

    $response = $this->actingAs($user)->postJson('/api/cycles', [
        'name' => 'Batch 2026-Enriched',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'substrate_type' => 'Sawdust, Rice Bran (15%), Lime (1%)',
        'start_date' => now()->toDateString(),
    ]);

    $response->assertSuccessful();
    $this->assertDatabaseHas('growing_cycles', [
        'name' => 'Batch 2026-Enriched',
        'substrate_type' => 'Sawdust, Rice Bran (15%), Lime (1%)',
    ]);
});

test('substrate type is required when creating growing cycle', function () {
    $user = User::factory()->create(['role' => 'admin']);

    $response = $this->actingAs($user)->postJson('/api/cycles', [
        'name' => 'Batch 2026-NoSubstrate',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'substrate_type' => '',
        'start_date' => now()->toDateString(),
    ]);

    $response->assertStatus(422);
    $response->assertJsonValidationErrors('substrate_type');
});

test('student cannot create a growing cycle', function () {
    $student = User::factory()->create(['role' => 'student']);

    $response = $this->actingAs($student)->postJson('/api/cycles', [
        'name' => 'Batch Student',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
    ]);

    $response->assertStatus(403);
});

test('cannot create a new growing cycle while an active cycle exists', function () {
    $user = User::factory()->create(['role' => 'admin']);

    GrowingCycle::create([
        'name' => 'Active Batch',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
        'status' => 'active',
    ]);

    $response = $this->actingAs($user)->postJson('/api/cycles', [
        'name' => 'Second Batch',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
    ]);

    $response->assertStatus(422);
    $this->assertDatabaseMissing('growing_cycles', [
        'name' => 'Second Batch',
    ]);
});

test('can create a new growing cycle when previous cycles are completed or archived', function () {
    $user = User::factory()->create(['role' => 'faculty']);

    GrowingCycle::create([
        'name' => 'Completed Batch',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->subDays(10)->toDateString(),
        'end_date' => now()->subDay()->toDateString(),
        'status' => 'completed',
    ]);

    GrowingCycle::create([
        'name' => 'Archived Batch',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->subDays(5)->toDateString(),
        'status' => 'archived',
    ]);

    $response = $this->actingAs($user)->postJson('/api/cycles', [
        'name' => 'New Active Batch',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
    ]);

    $response->assertSuccessful();
    $this->assertDatabaseHas('growing_cycles', [
        'name' => 'New Active Batch',
        'status' => 'active',
    ]);
});

test('cannot reactivate a cycle while another cycle is active', function () {
    $user = User::factory()->create(['role' => 'admin']);

    GrowingCycle::create([
        'name' => 'Active Batch',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
        'status' => 'active',
    ]);

    $completed = GrowingCycle::create([
        'name' => 'Completed Batch',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->subDays(10)->toDateString(),
        'status' => 'completed',
    ]);

    $response = $this->actingAs($user)->putJson("/api/cycles/{$completed->id}", [
        'status' => 'active',
    ]);

    $response->assertStatus(422);
    expect($completed->fresh()->status)->toBe('completed');
});

test('growing cycle dayCount starts at day 1 and increments daily', function () {
    $todayCycle = GrowingCycle::create([
        'name' => 'Today Cycle',
        'mushroom_variety' => 'Oyster',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
        'status' => 'active',
    ]);

    $yesterdayCycle = GrowingCycle::create([
        'name' => 'Yesterday Cycle',
        'mushroom_variety' => 'Oyster',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->subDay()->toDateString(),
        'status' => 'completed',
        'end_date' => now()->toDateString(),
    ]);

    $futureCycle = GrowingCycle::create([
        'name' => 'Future Cycle',
        'mushroom_variety' => 'Oyster',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->addDay()->toDateString(),
        'status' => 'completed',
    ]);

    expect($todayCycle->dayCount())->toBe(1)
        ->and($yesterdayCycle->dayCount())->toBe(2)
        ->and($futureCycle->dayCount())->toBe(1);
});

test('authorized user can create growing cycle with multiple fruiting bag types and counts', function () {
    $user = User::factory()->create(['role' => 'faculty']);

    $response = $this->actingAs($user)->postJson('/api/cycles', [
        'name' => 'Batch 2026-Mixed-Bags',
        'fruiting_bags' => [
            ['variety' => 'Gray Oyster Mushroom', 'count' => 10],
            ['variety' => 'White Oyster Mushroom', 'count' => 1],
        ],
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
    ]);

    $response->assertSuccessful()
        ->assertJsonPath('cycle.mushroom_variety', '10× Gray Oyster Mushroom, 1× White Oyster Mushroom')
        ->assertJsonPath('cycle.fruiting_bags.0.count', 10)
        ->assertJsonPath('cycle.fruiting_bags.1.count', 1);

    $cycle = GrowingCycle::first();
    expect($cycle->fruiting_bags)->toHaveCount(2);
});

test('authorized user can rename a growing cycle and update fruiting bags', function () {
    $user = User::factory()->create(['role' => 'faculty']);

    $cycle = GrowingCycle::create([
        'name' => 'Gray Oyster Batch 1',
        'mushroom_variety' => '10× Gray Oyster Mushroom',
        'fruiting_bags' => [['variety' => 'Gray Oyster Mushroom', 'count' => 10]],
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
        'status' => 'active',
    ]);

    $response = $this->actingAs($user)->putJson("/api/cycles/{$cycle->id}", [
        'name' => 'White Oyster Batch 1',
        'fruiting_bags' => [
            ['variety' => 'White Oyster Mushroom', 'count' => 10],
        ],
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
    ]);

    $response->assertSuccessful()
        ->assertJsonPath('cycle.name', 'White Oyster Batch 1')
        ->assertJsonPath('cycle.mushroom_variety', '10× White Oyster Mushroom');

    $cycle->refresh();
    expect($cycle->name)->toBe('White Oyster Batch 1')
        ->and($cycle->mushroom_variety)->toBe('10× White Oyster Mushroom')
        ->and($cycle->fruiting_bags)->toBe([['variety' => 'White Oyster Mushroom', 'count' => 10]]);
});

test('breach summary counts at most one breach per rolling 15-minute cooldown per sensor', function () {
    $cycle = GrowingCycle::create([
        'name' => 'Breach Cooldown Test',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
        'status' => 'active',
    ]);

    $base = now()->startOfMinute();

    // Breach #1 at 00:00 (3 consecutive low readings), still out of range at 00:05 and 00:14 -> stays 1 breach
    foreach ([0, 10, 20] as $sec) {
        SensorReading::create([
            'growing_cycle_id' => $cycle->id,
            'temperature' => 28.0,
            'humidity' => 65.0,
            'co2_raw' => 600,
            'light_level' => 300,
            'soil_moisture' => 65,
            'soil_status' => 'moist',
            'recorded_at' => $base->copy()->addSeconds($sec),
        ]);
    }

    foreach ([5, 14] as $min) {
        SensorReading::create([
            'growing_cycle_id' => $cycle->id,
            'temperature' => 28.0,
            'humidity' => 65.0,
            'co2_raw' => 600,
            'light_level' => 300,
            'soil_moisture' => 65,
            'soil_status' => 'moist',
            'recorded_at' => $base->copy()->addMinutes($min),
        ]);
    }

    // Still out of range at 00:15 (15 mins after 00:00) -> counts as breach #2
    // (+1 sustained soil breach across 3 consecutive dry readings)
    foreach ([0, 10, 20] as $sec) {
        SensorReading::create([
            'growing_cycle_id' => $cycle->id,
            'temperature' => 28.0,
            'humidity' => 68.0,
            'co2_raw' => 600,
            'light_level' => 300,
            'soil_moisture' => 55,
            'soil_status' => 'dry',
            'recorded_at' => $base->copy()->addMinutes(15)->addSeconds($sec),
        ]);
    }

    $summary = $cycle->breachSummary();

    expect($summary['humidity'])->toBe(2)
        ->and($summary['soil_moisture'])->toBe(1)
        ->and($summary['temperature'])->toBe(0)
        ->and($summary['total_readings'])->toBe(8);
});

test('breach summary ignores high humidity within 3 minutes after humidifier shuts off', function () {
    $cycle = GrowingCycle::create([
        'name' => 'Settling Mist Test',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
        'status' => 'active',
    ]);

    $offAt = now()->startOfMinute();

    ActuatorLog::create([
        'actuator' => 'humidifier',
        'action' => 'off',
        'trigger' => 'automatic',
        'triggered_by' => 'system',
        'triggered_at' => $offAt,
    ]);

    // 1 minute after humidifier OFF -> residual mist settling, should NOT count
    foreach ([0, 10, 20] as $sec) {
        SensorReading::create([
            'growing_cycle_id' => $cycle->id,
            'temperature' => 28.0,
            'humidity' => 96.5,
            'co2_raw' => 600,
            'light_level' => 300,
            'soil_moisture' => 50,
            'soil_status' => 'moist',
            'recorded_at' => $offAt->copy()->addMinute()->addSeconds($sec),
        ]);
    }

    // 5 minutes after humidifier OFF -> past 3-minute grace window, SHOULD count
    foreach ([0, 10, 20] as $sec) {
        SensorReading::create([
            'growing_cycle_id' => $cycle->id,
            'temperature' => 28.0,
            'humidity' => 96.5,
            'co2_raw' => 600,
            'light_level' => 300,
            'soil_moisture' => 50,
            'soil_status' => 'moist',
            'recorded_at' => $offAt->copy()->addMinutes(5)->addSeconds($sec),
        ]);
    }

    $summary = $cycle->breachSummary();

    expect($summary['humidity'])->toBe(1)
        ->and($summary['total_readings'])->toBe(6);
});

test('completing a growing cycle can optionally record harvest measurements in one step', function () {
    $user = User::factory()->create(['role' => 'faculty']);

    $cycle = GrowingCycle::create([
        'name' => 'Harvest Finish Batch',
        'mushroom_variety' => 'White Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->subDays(12)->toDateString(),
        'status' => 'active',
    ]);

    $this->actingAs($user)
        ->postJson("/api/cycles/{$cycle->id}/end", [
            'fruiting_body_count' => 135,
            'bags_harvested' => 9,
            'height_cm' => 8.4,
            'width_cm' => 5.3,
            'cap_diameter_cm' => 6.1,
            'harvest_notes' => 'Clean first harvest',
        ])
        ->assertSuccessful()
        ->assertJsonPath('cycle.status', 'completed');

    $measurement = MushroomMeasurement::where('growing_cycle_id', $cycle->id)->first();
    expect($measurement)->not->toBeNull()
        ->and($measurement->fruiting_body_count)->toBe(135)
        ->and($measurement->bags_harvested)->toBe(9)
        ->and((float) $measurement->height_cm)->toBe(8.4)
        ->and((float) $measurement->width_cm)->toBe(5.3)
        ->and((float) $measurement->cap_diameter_cm)->toBe(6.1)
        ->and($measurement->notes)->toBe('Clean first harvest');
});

test('completing a growing cycle with only width_cm still creates a harvest measurement', function () {
    $user = User::factory()->create(['role' => 'faculty']);

    $cycle = GrowingCycle::create([
        'name' => 'Width Only Harvest Batch',
        'mushroom_variety' => 'White Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->subDays(12)->toDateString(),
        'status' => 'active',
    ]);

    $this->actingAs($user)
        ->postJson("/api/cycles/{$cycle->id}/end", [
            'width_cm' => 4.7,
        ])
        ->assertSuccessful()
        ->assertJsonPath('cycle.status', 'completed');

    $measurement = MushroomMeasurement::where('growing_cycle_id', $cycle->id)->first();
    expect($measurement)->not->toBeNull()
        ->and((float) $measurement->width_cm)->toBe(4.7);
});

test('completing a growing cycle without harvest fields still completes cleanly', function () {
    $user = User::factory()->create(['role' => 'admin']);

    $cycle = GrowingCycle::create([
        'name' => 'No Harvest Yet',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->subDays(10)->toDateString(),
        'status' => 'active',
    ]);

    $this->actingAs($user)
        ->postJson("/api/cycles/{$cycle->id}/end")
        ->assertSuccessful()
        ->assertJsonPath('cycle.status', 'completed');

    expect(MushroomMeasurement::where('growing_cycle_id', $cycle->id)->count())->toBe(0);
});

test('authenticated user can compare growing cycles by averages, breaches, and harvest results', function () {
    $student = User::factory()->create(['role' => 'student']);

    $cycleA = GrowingCycle::create([
        'name' => 'Batch Alpha',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'fruiting_bags' => [['variety' => 'Gray Oyster Mushroom', 'count' => 10]],
        'substrate_type' => 'Sawdust',
        'start_date' => '2026-10-01',
        'end_date' => '2026-10-05',
        'status' => 'completed',
    ]);

    $cycleB = GrowingCycle::create([
        'name' => 'Batch Beta',
        'mushroom_variety' => 'White Oyster Mushroom',
        'substrate_type' => 'Rice Straw',
        'start_date' => '2026-10-10',
        'end_date' => '2026-10-14',
        'status' => 'completed',
    ]);

    SensorReading::create([
        'growing_cycle_id' => $cycleA->id,
        'temperature' => 28.0,
        'humidity' => 84.0,
        'co2_raw' => 650,
        'light_level' => 300,
        'soil_moisture' => 68,
        'soil_status' => 'moist',
        'recorded_at' => '2026-10-02 10:00:00',
    ]);

    foreach (['2026-10-11 10:00:00', '2026-10-11 10:00:10', '2026-10-11 10:00:20'] as $recordedAt) {
        SensorReading::create([
            'growing_cycle_id' => $cycleB->id,
            'temperature' => 34.0,
            'humidity' => 70.0,
            'co2_raw' => 800,
            'light_level' => 280,
            'soil_moisture' => 62,
            'soil_status' => 'moist',
            'recorded_at' => $recordedAt,
        ]);
    }

    MushroomMeasurement::create([
        'growing_cycle_id' => $cycleA->id,
        'user_id' => $student->id,
        'observed_date' => '2026-10-03',
        'flush_number' => 1,
        'height_cm' => 6.0,
        'width_cm' => 4.0,
        'cap_diameter_cm' => 5.0,
        'fruiting_body_count' => 10,
        'bags_harvested' => 1,
    ]);

    MushroomMeasurement::create([
        'growing_cycle_id' => $cycleA->id,
        'user_id' => $student->id,
        'observed_date' => '2026-10-05',
        'flush_number' => 2,
        'height_cm' => 10.0,
        'width_cm' => 6.0,
        'cap_diameter_cm' => 7.0,
        'fruiting_body_count' => 90,
        'bags_harvested' => 2,
    ]);

    $this->actingAs($student)
        ->getJson('/api/cycles/compare?ids[]='.$cycleA->id.'&ids[]='.$cycleB->id)
        ->assertSuccessful()
        ->assertJsonCount(2, 'cycles')
        ->assertJsonPath('cycles.0.name', 'Batch Alpha')
        ->assertJsonPath('cycles.0.averages.temperature', 28)
        ->assertJsonPath('cycles.0.averages.humidity', 84)
        ->assertJsonPath('cycles.0.breaches.total', 0)
        ->assertJsonPath('cycles.0.harvest.total_fruiting_bodies', 100)
        ->assertJsonPath('cycles.0.harvest.total_bags_harvested', 3)
        ->assertJsonPath('cycles.0.harvest.total_bags', 10)
        ->assertJsonPath('cycles.0.harvest.flush_progress', [
            ['flush_number' => 1, 'bags_harvested' => 1],
            ['flush_number' => 2, 'bags_harvested' => 2],
        ])
        ->assertJsonPath('cycles.0.harvest.avg_height_cm', 9.6)
        ->assertJsonPath('cycles.0.harvest.avg_width_cm', 5.8)
        ->assertJsonPath('cycles.0.harvest.avg_cap_diameter_cm', 6.8)
        ->assertJsonPath('cycles.1.name', 'Batch Beta')
        ->assertJsonPath('cycles.1.breaches.temperature', 1)
        ->assertJsonPath('cycles.1.breaches.humidity', 1)
        ->assertJsonPath('cycles.1.breaches.total', 2)
        ->assertJsonPath('cycles.1.harvest.records_count', 0)
        ->assertJsonPath('cycles.1.harvest.total_bags_harvested', null)
        ->assertJsonPath('cycles.1.harvest.flush_progress', [])
        ->assertJsonPath('cycles.1.harvest.avg_width_cm', null);
});

test('cycle compare requires at least two distinct valid cycle ids', function () {
    $user = User::factory()->create(['role' => 'admin']);

    $cycle = GrowingCycle::create([
        'name' => 'Single Cycle',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => '2026-10-01',
        'status' => 'active',
    ]);

    $this->actingAs($user)
        ->getJson('/api/cycles/compare?ids[]='.$cycle->id)
        ->assertStatus(422)
        ->assertJsonValidationErrors('ids');
});

test('breach summary and dashboard respect custom environmental thresholds saved in settings', function () {
    $user = User::factory()->create(['role' => 'admin']);

    Setting::set('threshold_temp_min', '27');
    Setting::set('threshold_temp_max', '31');
    Setting::set('threshold_co2_max', '900');

    $cycle = GrowingCycle::create([
        'name' => 'Custom Threshold Cycle',
        'mushroom_variety' => 'Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
        'status' => 'active',
    ]);

    $now = now();

    foreach ([20, 10, 0] as $secondsAgo) {
        SensorReading::create([
            'growing_cycle_id' => $cycle->id,
            'temperature' => 25.5, // normal under 24-32 default, breach under custom 27-31
            'humidity' => 84.0,
            'co2_raw' => 950,      // normal under 1000 default, breach under custom 900
            'light_level' => 300,
            'soil_moisture' => 65,
            'soil_status' => 'moist',
            'recorded_at' => $now->copy()->subSeconds($secondsAgo),
        ]);
    }

    $summary = $cycle->breachSummary();

    expect($summary['temperature'])->toBe(1)
        ->and($summary['co2'])->toBe(1)
        ->and($summary['humidity'])->toBe(0);

    $this->actingAs($user)
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('thresholds.temp_min', 27)
            ->where('thresholds.temp_max', 31)
            ->where('thresholds.co2_max', 900));
});

test('breach summary ignores transient CO2 and soil spikes and only counts sustained breaches', function () {
    $cycle = GrowingCycle::create([
        'name' => 'Spike Filtering Cycle',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
        'status' => 'active',
    ]);

    $base = now()->startOfMinute();

    // Transient 1-reading DHT22 half-value drop (14.5°C / 36.7%), 3k CO2 spike, and 0% soil glitch -> ignored
    SensorReading::create([
        'growing_cycle_id' => $cycle->id,
        'temperature' => 14.5,
        'humidity' => 36.7,
        'co2_raw' => 3100,
        'soil_moisture' => 0,
        'recorded_at' => $base->copy()->addSeconds(0),
    ]);
    SensorReading::create([
        'growing_cycle_id' => $cycle->id,
        'temperature' => 28.0,
        'humidity' => 85.0,
        'co2_raw' => 540,
        'soil_moisture' => 68,
        'recorded_at' => $base->copy()->addSeconds(10),
    ]);

    // 2 consecutive spikes followed by recovery -> still ignored
    SensorReading::create([
        'growing_cycle_id' => $cycle->id,
        'temperature' => 14.5,
        'humidity' => 36.7,
        'co2_raw' => 3050,
        'soil_moisture' => 68,
        'recorded_at' => $base->copy()->addSeconds(20),
    ]);
    SensorReading::create([
        'growing_cycle_id' => $cycle->id,
        'temperature' => 14.5,
        'humidity' => 36.7,
        'co2_raw' => 3020,
        'soil_moisture' => 68,
        'recorded_at' => $base->copy()->addSeconds(30),
    ]);
    SensorReading::create([
        'growing_cycle_id' => $cycle->id,
        'temperature' => 28.0,
        'humidity' => 85.0,
        'co2_raw' => 560,
        'soil_moisture' => 68,
        'recorded_at' => $base->copy()->addSeconds(40),
    ]);

    // Stale out-of-range readings separated by >5 minutes -> not consecutive
    SensorReading::create([
        'growing_cycle_id' => $cycle->id,
        'temperature' => 14.5,
        'humidity' => 36.7,
        'co2_raw' => 1400,
        'soil_moisture' => 68,
        'recorded_at' => $base->copy()->addMinutes(2),
    ]);
    SensorReading::create([
        'growing_cycle_id' => $cycle->id,
        'temperature' => 14.5,
        'humidity' => 36.7,
        'co2_raw' => 1400,
        'soil_moisture' => 68,
        'recorded_at' => $base->copy()->addMinutes(8),
    ]);
    SensorReading::create([
        'growing_cycle_id' => $cycle->id,
        'temperature' => 14.5,
        'humidity' => 36.7,
        'co2_raw' => 1400,
        'soil_moisture' => 68,
        'recorded_at' => $base->copy()->addMinutes(14),
    ]);

    expect($cycle->breachSummary()['temperature'])->toBe(0)
        ->and($cycle->breachSummary()['humidity'])->toBe(0)
        ->and($cycle->breachSummary()['co2'])->toBe(0)
        ->and($cycle->breachSummary()['soil_moisture'])->toBe(0);

    // Sustained 3+ consecutive out-of-range readings within 5 minutes -> 1 breach each
    foreach ([0, 10, 20, 30] as $sec) {
        SensorReading::create([
            'growing_cycle_id' => $cycle->id,
            'temperature' => 19.5,
            'humidity' => 68.0,
            'co2_raw' => 1350,
            'soil_moisture' => 52,
            'recorded_at' => $base->copy()->addMinutes(20)->addSeconds($sec),
        ]);
    }

    $summary = $cycle->breachSummary();

    expect($summary['temperature'])->toBe(1)
        ->and($summary['humidity'])->toBe(1)
        ->and($summary['co2'])->toBe(1)
        ->and($summary['soil_moisture'])->toBe(1);
});

test('authenticated user can download a growing cycle pdf report', function () {
    $user = User::factory()->create(['role' => 'faculty']);

    $cycle = GrowingCycle::create([
        'name' => 'PDF Report Batch',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => '2026-11-01',
        'status' => 'active',
    ]);

    foreach ([0, 10, 20] as $sec) {
        SensorReading::create([
            'growing_cycle_id' => $cycle->id,
            'temperature' => 33.0,
            'humidity' => 84.0,
            'co2_raw' => 650,
            'light_level' => 300,
            'soil_moisture' => 65,
            'soil_status' => 'moist',
            'recorded_at' => "2026-11-02 10:00:{$sec}",
        ]);
    }

    MushroomMeasurement::create([
        'growing_cycle_id' => $cycle->id,
        'user_id' => $user->id,
        'observed_date' => '2026-11-05',
        'flush_number' => 1,
        'bags_harvested' => 1,
        'fruiting_body_count' => 2,
        'height_cm' => 6.0,
        'width_cm' => 1.2,
        'cap_diameter_cm' => 6.5,
        'pin_measurements' => [
            ['height_cm' => 5.5, 'width_cm' => 1.0, 'cap_diameter_cm' => 5.8],
            ['height_cm' => 6.5, 'width_cm' => 1.4, 'cap_diameter_cm' => 7.2],
        ],
    ]);

    $response = $this->actingAs($user)->get(route('reports.show', $cycle));

    $response->assertSuccessful()
        ->assertHeader('content-type', 'application/pdf');

    expect($response->getContent())->toStartWith('%PDF-');
});

test('growing cycle detail orders snapshots newest first matching growth camera view', function () {
    $user = User::factory()->create(['role' => 'faculty']);

    $cycle = GrowingCycle::create([
        'name' => 'Snapshot Order Batch',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => '2026-12-01',
        'status' => 'active',
    ]);

    $first = CameraSnapshot::create([
        'growing_cycle_id' => $cycle->id,
        'file_path' => 'snapshots/first.jpg',
        'file_name' => 'first.jpg',
        'flush_number' => 1,
        'captured_date' => '2026-12-02',
    ]);

    $second = CameraSnapshot::create([
        'growing_cycle_id' => $cycle->id,
        'file_path' => 'snapshots/second.jpg',
        'file_name' => 'second.jpg',
        'flush_number' => 1,
        'captured_date' => '2026-12-02',
    ]);

    $third = CameraSnapshot::create([
        'growing_cycle_id' => $cycle->id,
        'file_path' => 'snapshots/third.jpg',
        'file_name' => 'third.jpg',
        'flush_number' => 1,
        'captured_date' => '2026-12-03',
    ]);

    $this->actingAs($user)
        ->get(route('cycles.show', $cycle))
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page
            ->component('cycles/Show')
            ->loadDeferredProps(fn (Assert $reload) => $reload
                ->where('snapshots.0.id', $third->id)
                ->where('snapshots.1.id', $second->id)
                ->where('snapshots.2.id', $first->id)
            )
        );
});

test('can reactivate a completed cycle and clear end date when no other cycle is active', function () {
    $user = User::factory()->create(['role' => 'faculty']);

    $completed = GrowingCycle::create([
        'name' => 'Accidentally Completed',
        'mushroom_variety' => 'White Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->subDays(10)->toDateString(),
        'end_date' => now()->toDateString(),
        'status' => 'completed',
    ]);

    $this->actingAs($user)
        ->putJson("/api/cycles/{$completed->id}", [
            'status' => 'active',
        ])
        ->assertSuccessful()
        ->assertJsonPath('cycle.status', 'active')
        ->assertJsonPath('cycle.end_date', null);

    expect($completed->fresh()->status)->toBe('active')
        ->and($completed->fresh()->end_date)->toBeNull();
});
