<?php

use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\User;
use Carbon\Carbon;
use Laravel\Sanctum\Sanctum;

/*
|--------------------------------------------------------------------------
| Queue Skip & Recall — doctor-owned reversible skip
|--------------------------------------------------------------------------
|
| Covers the reversible skip state on `appointments`:
|
|   Skip     in_progress (today, own queue) -> skipped + skipped_at
|            row/queue number/appointment/payment all preserved;
|            second skip and non-current rows are 422.
|   Recall   skipped -> arrived at the ORIGINAL queue position (same
|            row, no insert); non-skipped and repeated recalls are 422;
|            another patient's current turn is never overwritten.
|   Access   guest 401; patient / admin / unlinked doctor 403; a doctor
|            can never touch another doctor's queue (404).
|   Frozen   GET /api/queue/{doctor} keeps its exact
|            {current, waiting, finished} contract, and the appointment
|            index accepts the new `skipped` filter.
|
| All tests run against the isolated in-memory SQLite test database
| configured in phpunit.xml. Helpers carry the `qsr` prefix so they
| cannot collide with other feature files when the whole suite loads.
|
*/

function qsrLinkedDoctor(): array
{
    $doctor = Doctor::factory()->create();
    $user = User::factory()->doctor()->create();

    $doctor->user_id = $user->id;
    $doctor->save();

    return [$user->fresh(), $doctor->fresh()];
}

function qsrAdmin(): User
{
    return User::factory()->admin()->create();
}

function qsrAppointment(Doctor $doctor, array $overrides = []): Appointment
{
    return Appointment::factory()->create(array_merge([
        'doctor_id' => $doctor->id,
        'appointment_date' => Carbon::today()->toDateString(),
        'payment_status' => 'unpaid',
        'payment_method' => null,
        'paid_at' => null,
    ], $overrides));
}

/*
|--------------------------------------------------------------------------
| Skip
|--------------------------------------------------------------------------
*/

test('the linked doctor can skip the currently called patient and nothing else is lost', function () {
    [$doctorUser, $doctor] = qsrLinkedDoctor();

    $current = qsrAppointment($doctor, ['queue_number' => 3, 'status' => 'in_progress']);
    $next = qsrAppointment($doctor, ['queue_number' => 4, 'status' => 'arrived']);
    $future = qsrAppointment($doctor, [
        'queue_number' => 5,
        'status' => 'pending',
        'appointment_date' => Carbon::tomorrow()->toDateString(),
    ]);

    $patientId = $current->patient_id;
    $serviceId = $current->service_id;

    Sanctum::actingAs($doctorUser);

    $this->postJson("/api/doctor/queue/{$current->id}/skip")
        ->assertStatus(200)
        ->assertJsonStructure(['message', 'data' => ['id', 'status', 'queue_number', 'patient']])
        ->assertJsonPath('data.id', $current->id)
        ->assertJsonPath('data.status', 'skipped');

    // The ORIGINAL row survives with only status + skipped_at changed:
    // same queue number, same appointment, patient, service and payment.
    $current->refresh();

    expect($current->status)->toBe('skipped')
        ->and($current->skipped_at)->not->toBeNull()
        ->and($current->queue_number)->toBe(3)
        ->and($current->patient_id)->toBe($patientId)
        ->and($current->doctor_id)->toBe($doctor->id)
        ->and($current->service_id)->toBe($serviceId)
        ->and($current->payment_status)->toBe('unpaid')
        ->and($current->payment_method)->toBeNull()
        ->and(Appointment::where('doctor_id', $doctor->id)->count())->toBe(3);

    // The doctor's own queue: out of current, into the new skipped
    // bucket; tomorrow's appointment is not part of today's queue.
    $queue = $this->getJson('/api/doctor/queue')->assertStatus(200)->json();

    expect(array_keys($queue))->toBe(['current', 'waiting', 'finished', 'skipped'])
        ->and($queue['current'])->toBeNull()
        ->and(collect($queue['waiting'])->pluck('id')->all())->toBe([$next->id])
        ->and(collect($queue['skipped'])->pluck('id')->all())->toBe([$current->id])
        ->and(collect($queue['finished'])->pluck('id')->all())->toBe([])
        ->and(collect($queue['waiting'])->pluck('id')->all())->not->toContain($future->id)
        ->and(collect($queue['skipped'])->pluck('id')->all())->not->toContain($future->id);

    // Admin control center: frozen {current, waiting, finished} contract,
    // and the next eligible patient is still callable through the
    // EXISTING queue rules (first ARRIVED patient starts).
    Sanctum::actingAs(qsrAdmin());

    $adminQueue = $this->getJson("/api/queue/{$doctor->id}")->assertStatus(200)->json();

    expect(array_keys($adminQueue))->toBe(['current', 'waiting', 'finished'])
        ->and($adminQueue['current'])->toBeNull()
        ->and(collect($adminQueue['waiting'])->pluck('id')->all())->toBe([$next->id]);

    $this->patchJson("/api/appointments/{$next->id}/status", ['status' => 'in_progress'])
        ->assertStatus(200);

    expect($next->refresh()->status)->toBe('in_progress');
});

test('a second skip of the same patient is rejected and changes nothing', function () {
    [$doctorUser, $doctor] = qsrLinkedDoctor();

    $current = qsrAppointment($doctor, ['queue_number' => 1, 'status' => 'in_progress']);

    Sanctum::actingAs($doctorUser);

    $this->postJson("/api/doctor/queue/{$current->id}/skip")->assertStatus(200);

    $skippedAt = $current->refresh()->skipped_at->toDateTimeString();

    $this->postJson("/api/doctor/queue/{$current->id}/skip")
        ->assertStatus(422)
        ->assertJsonPath('message', 'This patient is already skipped.');

    $current->refresh();

    expect($current->status)->toBe('skipped')
        ->and($current->skipped_at->toDateTimeString())->toBe($skippedAt)
        ->and(Appointment::where('doctor_id', $doctor->id)->count())->toBe(1);
});

test('only the currently called patient can be skipped', function () {
    [$doctorUser, $doctor] = qsrLinkedDoctor();

    $pending = qsrAppointment($doctor, ['queue_number' => 1, 'status' => 'pending']);
    $arrived = qsrAppointment($doctor, ['queue_number' => 2, 'status' => 'arrived']);
    $completed = qsrAppointment($doctor, ['queue_number' => 3, 'status' => 'completed']);

    Sanctum::actingAs($doctorUser);

    foreach ([$pending, $arrived, $completed] as $row) {
        $this->postJson("/api/doctor/queue/{$row->id}/skip")->assertStatus(422);
    }

    expect($pending->refresh()->status)->toBe('pending')
        ->and($arrived->refresh()->status)->toBe('arrived')
        ->and($completed->refresh()->status)->toBe('completed')
        ->and($pending->skipped_at)->toBeNull()
        ->and($arrived->skipped_at)->toBeNull()
        ->and($completed->skipped_at)->toBeNull();
});

test('skip only applies to today\'s queue', function () {
    [$doctorUser, $doctor] = qsrLinkedDoctor();

    $yesterday = qsrAppointment($doctor, [
        'queue_number' => 1,
        'status' => 'in_progress',
        'appointment_date' => Carbon::yesterday()->toDateString(),
    ]);

    Sanctum::actingAs($doctorUser);

    $this->postJson("/api/doctor/queue/{$yesterday->id}/skip")
        ->assertStatus(422)
        ->assertJsonPath('message', 'Only today\'s queue can be skipped.');

    expect($yesterday->refresh()->status)->toBe('in_progress')
        ->and($yesterday->skipped_at)->toBeNull();
});

test('a doctor cannot skip or recall another doctor\'s queue', function () {
    [$doctorUser, $doctor] = qsrLinkedDoctor();
    [, $otherDoctor] = qsrLinkedDoctor();

    $foreign = qsrAppointment($otherDoctor, ['queue_number' => 1, 'status' => 'in_progress']);
    $foreignSkipped = qsrAppointment($otherDoctor, ['queue_number' => 2, 'status' => 'skipped']);

    Sanctum::actingAs($doctorUser);

    // Cross-doctor access is 404, so the endpoint never reveals whether
    // the appointment exists.
    $this->postJson("/api/doctor/queue/{$foreign->id}/skip")->assertStatus(404);
    $this->postJson("/api/doctor/queue/{$foreignSkipped->id}/recall")->assertStatus(404);

    expect($foreign->refresh()->status)->toBe('in_progress')
        ->and($foreign->refresh()->skipped_at)->toBeNull()
        ->and($foreignSkipped->refresh()->status)->toBe('skipped');

    // And the foreign rows never leak into this doctor's own queue.
    $queue = $this->getJson('/api/doctor/queue')->assertStatus(200)->json();

    $visibleIds = array_merge(
        [$queue['current']['id'] ?? null],
        collect($queue['waiting'])->pluck('id')->all(),
        collect($queue['finished'])->pluck('id')->all(),
        collect($queue['skipped'])->pluck('id')->all(),
    );

    expect($visibleIds)->not->toContain($foreign->id)
        ->and($visibleIds)->not->toContain($foreignSkipped->id);
});

/*
|--------------------------------------------------------------------------
| Recall
|--------------------------------------------------------------------------
*/

test('the linked doctor can recall a skipped patient back to their original position', function () {
    [$doctorUser, $doctor] = qsrLinkedDoctor();

    $other = qsrAppointment($doctor, ['queue_number' => 1, 'status' => 'in_progress']);
    $skipped = qsrAppointment($doctor, [
        'queue_number' => 2,
        'status' => 'skipped',
        'skipped_at' => now(),
    ]);
    $waiting = qsrAppointment($doctor, ['queue_number' => 3, 'status' => 'arrived']);

    Sanctum::actingAs($doctorUser);

    $this->postJson("/api/doctor/queue/{$skipped->id}/recall")
        ->assertStatus(200)
        ->assertJsonPath('data.id', $skipped->id)
        ->assertJsonPath('data.status', 'arrived')
        ->assertJsonPath('data.queue_number', 2);

    // SAME row restored — original queue number and appointment
    // relationship preserved, no duplicate, timestamp cleared.
    $skipped->refresh();

    expect($skipped->status)->toBe('arrived')
        ->and($skipped->skipped_at)->toBeNull()
        ->and($skipped->queue_number)->toBe(2)
        ->and($skipped->patient_id)->not->toBeNull()
        ->and(Appointment::where('doctor_id', $doctor->id)->count())->toBe(3);

    // Recalled patient rejoins `waiting` at the original queue-number
    // position; the OTHER patient's current turn is never overwritten.
    $queue = $this->getJson('/api/doctor/queue')->assertStatus(200)->json();

    expect($queue['current']['id'])->toBe($other->id)
        ->and(collect($queue['waiting'])->pluck('id')->all())->toBe([$skipped->id, $waiting->id])
        ->and(collect($queue['skipped'])->pluck('id')->all())->toBe([]);
});

test('recalling a patient that is not skipped is rejected', function () {
    [$doctorUser, $doctor] = qsrLinkedDoctor();

    $arrived = qsrAppointment($doctor, ['queue_number' => 1, 'status' => 'arrived']);
    $current = qsrAppointment($doctor, ['queue_number' => 2, 'status' => 'in_progress']);

    Sanctum::actingAs($doctorUser);

    $this->postJson("/api/doctor/queue/{$arrived->id}/recall")
        ->assertStatus(422)
        ->assertJsonPath('message', 'Only a skipped patient can be recalled.');

    $this->postJson("/api/doctor/queue/{$current->id}/recall")->assertStatus(422);

    expect($arrived->refresh()->status)->toBe('arrived')
        ->and($current->refresh()->status)->toBe('in_progress');
});

test('a repeated recall cannot create a duplicate queue entry', function () {
    [$doctorUser, $doctor] = qsrLinkedDoctor();

    $skipped = qsrAppointment($doctor, [
        'queue_number' => 7,
        'status' => 'skipped',
        'skipped_at' => now(),
    ]);

    Sanctum::actingAs($doctorUser);

    $this->postJson("/api/doctor/queue/{$skipped->id}/recall")->assertStatus(200);

    $this->postJson("/api/doctor/queue/{$skipped->id}/recall")
        ->assertStatus(422)
        ->assertJsonPath('message', 'Only a skipped patient can be recalled.');

    $skipped->refresh();

    expect($skipped->status)->toBe('arrived')
        ->and($skipped->queue_number)->toBe(7)
        ->and(Appointment::where('doctor_id', $doctor->id)->count())->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Authorization
|--------------------------------------------------------------------------
*/

test('skip and recall require an authenticated, linked doctor account', function () {
    [$doctorUser, $doctor] = qsrLinkedDoctor();

    $current = qsrAppointment($doctor, ['queue_number' => 1, 'status' => 'in_progress']);
    $skipped = qsrAppointment($doctor, [
        'queue_number' => 2,
        'status' => 'skipped',
        'skipped_at' => now(),
    ]);

    // Guests are rejected before anything else.
    $this->getJson('/api/doctor/queue')->assertStatus(401);
    $this->postJson("/api/doctor/queue/{$current->id}/skip")->assertStatus(401);
    $this->postJson("/api/doctor/queue/{$skipped->id}/recall")->assertStatus(401);

    $actors = [
        'patient' => User::factory()->patient()->create(),
        'admin' => User::factory()->admin()->create(),
        'unlinked doctor' => User::factory()->doctor()->create(),
    ];

    foreach ($actors as $label => $actor) {
        Sanctum::actingAs($actor);

        $this->getJson('/api/doctor/queue')->assertStatus(403);
        $this->postJson("/api/doctor/queue/{$current->id}/skip")->assertStatus(403);
        $this->postJson("/api/doctor/queue/{$skipped->id}/recall")->assertStatus(403);
    }

    // None of the refused actors moved any state.
    expect($current->refresh()->status)->toBe('in_progress')
        ->and($current->skipped_at)->toBeNull()
        ->and($skipped->refresh()->status)->toBe('skipped')
        ->and($skipped->skipped_at)->not->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Regression — preservation, cleanup and existing contracts
|--------------------------------------------------------------------------
*/

test('an expired skipped appointment is retained by the end-of-day cleanup', function () {
    [, $doctor] = qsrLinkedDoctor();

    $skipped = qsrAppointment($doctor, [
        'queue_number' => 1,
        'status' => 'skipped',
        'skipped_at' => now(),
        'appointment_date' => Carbon::yesterday()->toDateString(),
    ]);

    $this->artisan('appointments:end-of-day')->assertExitCode(0);

    // The queue record is preserved: never deleted, never rewritten into
    // no_show/completed by the cleanup.
    expect(Appointment::whereKey($skipped->id)->exists())->toBeTrue()
        ->and($skipped->refresh()->status)->toBe('skipped');
});

test('the appointment index accepts the new skipped status filter', function () {
    [, $doctor] = qsrLinkedDoctor();

    $skipped = qsrAppointment($doctor, ['queue_number' => 1, 'status' => 'skipped']);
    qsrAppointment($doctor, ['queue_number' => 2, 'status' => 'arrived']);

    Sanctum::actingAs(qsrAdmin());

    $this->getJson('/api/appointments?status=skipped')
        ->assertStatus(200)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $skipped->id)
        ->assertJsonPath('total', 1);
});

test('the generic update keeps an already-skipped row intact but never transitions into skipped', function () {
    [, $doctor] = qsrLinkedDoctor();

    $skipped = qsrAppointment($doctor, ['queue_number' => 1, 'status' => 'skipped']);
    $arrived = qsrAppointment($doctor, ['queue_number' => 2, 'status' => 'arrived']);

    Sanctum::actingAs(qsrAdmin());

    // An admin edit (notes) may KEEP the skipped value on a row that is
    // already skipped — the edit itself succeeds.
    $this->patchJson("/api/appointments/{$skipped->id}", [
        'status' => 'skipped',
        'notes' => 'Edited while skipped.',
    ])->assertStatus(200);

    expect($skipped->refresh()->status)->toBe('skipped');

    // But the generic update may never MOVE another row into skipped:
    // that transition belongs exclusively to the doctor's Skip action.
    $this->patchJson("/api/appointments/{$arrived->id}", [
        'status' => 'skipped',
    ])->assertStatus(422);

    expect($arrived->refresh()->status)->toBe('arrived');
});
