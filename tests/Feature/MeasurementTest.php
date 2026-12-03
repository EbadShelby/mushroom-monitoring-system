<?php

use App\Models\GrowingCycle;
use App\Models\MushroomMeasurement;
use App\Models\User;

test('faculty or admin can log a measurement without weight or flush number', function () {
    $user = User::factory()->create(['role' => 'faculty']);
    $cycle = GrowingCycle::create([
        'name' => 'Cycle 1',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
        'status' => 'active',
    ]);

    $response = $this->actingAs($user)->postJson('/api/measurements', [
        'growing_cycle_id' => $cycle->id,
        'observed_date' => now()->toDateString(),
        'fruiting_body_count' => 14,
        'bags_harvested' => 1,
        'height_cm' => 6.5,
        'width_cm' => 4.8,
        'cap_diameter_cm' => 5.2,
        'notes' => 'Healthy pins',
    ]);

    $response->assertSuccessful()->assertJsonPath('success', true);

    $measurement = MushroomMeasurement::first();
    expect($measurement)->not->toBeNull()
        ->and($measurement->fruiting_body_count)->toBe(14)
        ->and($measurement->bags_harvested)->toBe(1)
        ->and((float) $measurement->height_cm)->toBe(6.5)
        ->and((float) $measurement->width_cm)->toBe(4.8)
        ->and((float) $measurement->cap_diameter_cm)->toBe(5.2);
});

test('faculty or admin can edit an existing harvest measurement', function () {
    $faculty = User::factory()->create(['role' => 'faculty']);
    $student = User::factory()->create(['role' => 'student']);
    $cycle = GrowingCycle::create([
        'name' => 'Editable Cycle',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'fruiting_bags' => [['variety' => 'Gray Oyster Mushroom', 'count' => 10]],
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
        'status' => 'active',
    ]);

    $measurement = MushroomMeasurement::create([
        'growing_cycle_id' => $cycle->id,
        'user_id' => $faculty->id,
        'observed_date' => '2026-12-01',
        'fruiting_body_count' => 10,
        'bags_harvested' => 1,
        'height_cm' => 6.0,
        'width_cm' => 4.0,
        'cap_diameter_cm' => 5.0,
        'notes' => 'Bag #1 early harvest',
    ]);

    $this->actingAs($student)
        ->putJson("/api/measurements/{$measurement->id}", [
            'observed_date' => '2026-12-02',
            'bags_harvested' => 2,
        ])
        ->assertForbidden();

    $this->actingAs($faculty)
        ->putJson("/api/measurements/{$measurement->id}", [
            'observed_date' => '2026-12-02',
            'flush_number' => 2,
            'fruiting_body_count' => 16,
            'bags_harvested' => 2,
            'height_cm' => 7.4,
            'width_cm' => 5.1,
            'cap_diameter_cm' => 6.2,
            'notes' => 'Bags #1-2 updated',
        ])
        ->assertSuccessful()
        ->assertJsonPath('success', true)
        ->assertJsonPath('measurement.flush_number', 2)
        ->assertJsonPath('measurement.bags_harvested', 2);

    $measurement->refresh();
    expect($measurement->observed_date)->toBe('2026-12-02')
        ->and($measurement->flush_number)->toBe(2)
        ->and($measurement->fruiting_body_count)->toBe(16)
        ->and($measurement->bags_harvested)->toBe(2)
        ->and((float) $measurement->height_cm)->toBe(7.4)
        ->and((float) $measurement->width_cm)->toBe(5.1)
        ->and((float) $measurement->cap_diameter_cm)->toBe(6.2)
        ->and($measurement->notes)->toBe('Bags #1-2 updated');
});

test('faculty can log a second flush harvest measurement', function () {
    $faculty = User::factory()->create(['role' => 'faculty']);
    $cycle = GrowingCycle::create([
        'name' => 'Multi-Flush Cycle',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'fruiting_bags' => [['variety' => 'Gray Oyster Mushroom', 'count' => 10]],
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
        'status' => 'active',
    ]);

    $this->actingAs($faculty)
        ->postJson('/api/measurements', [
            'growing_cycle_id' => $cycle->id,
            'observed_date' => now()->toDateString(),
            'flush_number' => 2,
            'bags_harvested' => 1,
            'fruiting_body_count' => 9,
            'height_cm' => 7.0,
            'width_cm' => 4.2,
            'cap_diameter_cm' => 5.5,
            'pin_measurements' => [
                ['height_cm' => 6.2, 'width_cm' => 1.1, 'cap_diameter_cm' => 5.0],
                ['height_cm' => 7.8, 'width_cm' => 1.4, 'cap_diameter_cm' => 6.0],
            ],
            'notes' => 'Bag #1 second flush',
        ])
        ->assertSuccessful()
        ->assertJsonPath('measurement.flush_number', 2)
        ->assertJsonPath('measurement.bags_harvested', 1)
        ->assertJsonCount(2, 'measurement.pin_measurements')
        ->assertJsonPath('measurement.pin_measurements.1.cap_diameter_cm', 6);

    $measurement = MushroomMeasurement::latest('id')->first();

    $this->actingAs($faculty)
        ->putJson("/api/measurements/{$measurement->id}", [
            'observed_date' => now()->toDateString(),
            'flush_number' => 2,
            'height_cm' => 7.2,
            'width_cm' => 1.3,
            'cap_diameter_cm' => 6.2,
            'pin_measurements' => [
                ['height_cm' => 6.2, 'width_cm' => 1.1, 'cap_diameter_cm' => 5.0],
                ['height_cm' => 8.2, 'width_cm' => 1.5, 'cap_diameter_cm' => 7.4],
            ],
        ])
        ->assertSuccessful()
        ->assertJsonPath('measurement.pin_measurements.1.cap_diameter_cm', 7.4);

    expect($measurement->fresh()->pin_measurements)->toHaveCount(2)
        ->and($measurement->fresh()->pin_measurements[1]['cap_diameter_cm'])->toBe(7.4);
});

test('measurement width_cm cannot be negative', function () {
    $user = User::factory()->create(['role' => 'faculty']);
    $cycle = GrowingCycle::create([
        'name' => 'Cycle Validation',
        'mushroom_variety' => 'Gray Oyster Mushroom',
        'substrate_type' => 'Sawdust',
        'start_date' => now()->toDateString(),
        'status' => 'active',
    ]);

    $this->actingAs($user)
        ->postJson('/api/measurements', [
            'growing_cycle_id' => $cycle->id,
            'observed_date' => now()->toDateString(),
            'width_cm' => -1.5,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('width_cm');
});

test('legacy measurements url redirects to growing cycles', function () {
    $user = User::factory()->create(['role' => 'faculty']);

    $this->actingAs($user)
        ->get('/measurements')
        ->assertRedirect('/cycles');
});
