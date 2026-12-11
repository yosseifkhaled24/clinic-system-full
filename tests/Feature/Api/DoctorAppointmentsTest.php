<?php

use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

/*
|--------------------------------------------------------------------------
| Doctor role — clinical appointment visibility
|--------------------------------------------------------------------------
|
| Locks the role-scoped appointment index and the treating-doctor show
| rule:
|
|  - a LINKED doctor's index is their clinical schedule (doctor_id
|    scope), never the patient-style user_id list;
|  - an UNLINKED doctor role keeps the patient fallback until a Doctor
|    record is linked;
|  - show() opens for the treating doctor and still refuses every other
|    doctor (foreign, unlinked) with the unchanged 403 contract;
|  - owner/admin behavior is untouched.
|
| All tests use the isolated in-memory SQLite database configured in
| phpunit.xml. Helpers carry the `dap` prefix so they cannot collide
| with other feature files when the whole suite loads.
|
*/

function dapLinkedDoctor(): array
{
    $doctor = Doctor::factory()->create();
    $user = User::factory()->doctor()->create();

    $doctor->user_id = $user->id;
    $doctor->save();

    return [$user->fresh(), $doctor->fresh()];
}

function dapAppointment(Doctor $doctor, array $overrides = []): Appointment
{
    return Appointment::factory()->create(array_merge([
        'doctor_id' => $doctor->id,
        'status' => 'pending',
        'payment_status' => 'unpaid',
        'payment_method' => null,
        'paid_at' => null,
    ], $overrides));
}

test("a linked doctor's index is their clinical schedule, not their own patient bookings", function () {
    [$doctorUser, $doctor] = dapLinkedDoctor();
    [, $otherDoctor] = dapLinkedDoctor();

    // What the doctor TREATS — the only row the index may return.
    $clinical = dapAppointment($doctor);

    // Another doctor's appointment: invisible.
    dapAppointment($otherDoctor);

    // A booking this doctor made through the public form as a patient
    // (user_id = their account, doctor_id = someone else): the clinical
    // index deliberately does not mix patient bookings into the schedule.
    dapAppointment($otherDoctor, ['user_id' => $doctorUser->id]);

    Sanctum::actingAs($doctorUser);

    $this->getJson('/api/appointments')
        ->assertStatus(200)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $clinical->id)
        ->assertJsonPath('data.0.doctor.id', $doctor->id)
        ->assertJsonPath('total', 1)
        // Pagination envelope of the existing contract is preserved.
        ->assertJsonStructure([
            'data' => [['id', 'doctor', 'patient', 'status', 'queue_number', 'appointment_date']],
            'current_page',
            'per_page',
            'total',
            'last_page',
        ]);

    // The admin view is unchanged: every appointment, all roles.
    Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

    $this->getJson('/api/appointments')
        ->assertStatus(200)
        ->assertJsonCount(3, 'data');
});

test('an unlinked doctor account keeps the patient-style index until a Doctor record is linked', function () {
    $user = User::factory()->doctor()->create();

    $patient = Patient::factory()->create(['user_id' => $user->id]);
    $own = Appointment::factory()->create([
        'patient_id' => $patient->id,
        'user_id' => $user->id,
        'status' => 'pending',
        'payment_status' => 'unpaid',
        'payment_method' => null,
        'paid_at' => null,
    ]);

    // An unrelated clinical appointment must not leak in: with no link
    // there is no Doctor record to scope by, so the user_id fallback
    // applies exactly as it does for a patient.
    dapAppointment(Doctor::factory()->create());

    Sanctum::actingAs($user);

    $this->getJson('/api/appointments')
        ->assertStatus(200)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $own->id);
});

test('show opens for the treating doctor and stays 403 for every other doctor', function () {
    [$doctorUser, $doctor] = dapLinkedDoctor();
    [$otherUser, $otherDoctor] = dapLinkedDoctor();

    $clinical = dapAppointment($doctor);
    $foreign = dapAppointment($otherDoctor);

    // The treating doctor gets the full shape (patient contact included —
    // the same fields the appointment payload has always carried).
    Sanctum::actingAs($doctorUser);

    $this->getJson("/api/appointments/{$clinical->id}")
        ->assertStatus(200)
        ->assertJsonPath('id', $clinical->id)
        ->assertJsonPath('doctor.id', $doctor->id)
        ->assertJsonStructure([
            'id',
            'doctor' => ['id', 'name', 'specialty'],
            'service' => ['id', 'name', 'price'],
            'patient' => ['id', 'name', 'phone', 'email'],
            'payment' => ['status', 'method', 'paid_at'],
            'queue_number',
            'appointment_date',
            'status',
        ]);

    // A different linked doctor is refused with the unchanged contract.
    $this->getJson("/api/appointments/{$foreign->id}")
        ->assertStatus(403)
        ->assertJsonPath('message', 'Forbidden');

    // The other doctor cannot open this one's appointment either.
    Sanctum::actingAs($otherUser);

    $this->getJson("/api/appointments/{$clinical->id}")->assertStatus(403);

    // An unlinked doctor role has no clinical access at all.
    Sanctum::actingAs(User::factory()->doctor()->create());

    $this->getJson("/api/appointments/{$clinical->id}")->assertStatus(403);
});

test('the booking owner keeps access to their own appointment even when another doctor treats it', function () {
    [$doctorUser, $doctor] = dapLinkedDoctor();

    $patientUser = User::factory()->create(['role' => 'patient']);
    $patient = Patient::factory()->create(['user_id' => $patientUser->id]);
    $booked = dapAppointment($doctor, [
        'patient_id' => $patient->id,
        'user_id' => $patientUser->id,
    ]);

    // Owner: unchanged 200.
    Sanctum::actingAs($patientUser);
    $this->getJson("/api/appointments/{$booked->id}")
        ->assertStatus(200)
        ->assertJsonPath('id', $booked->id);

    // Treating doctor: 200 (the new rule).
    Sanctum::actingAs($doctorUser);
    $this->getJson("/api/appointments/{$booked->id}")
        ->assertStatus(200)
        ->assertJsonPath('id', $booked->id);

    // A doctor who neither booked nor treats it: still 403.
    Sanctum::actingAs(User::factory()->doctor()->create());
    $this->getJson("/api/appointments/{$booked->id}")->assertStatus(403);
});
