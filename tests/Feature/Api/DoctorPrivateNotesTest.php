<?php

use App\Exports\DailyRevenueExport;
use App\Exports\TodayAppointmentsExport;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\DoctorAuthorIdentity;
use App\Models\DoctorPrivateNote;
use App\Models\Patient;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

/*
|--------------------------------------------------------------------------
| Phase 2 — Doctor Private Notes
|--------------------------------------------------------------------------
|
| Covers doctor-only CRUD, ownership/IDOR, author derivation, retention
| after appointment/doctor deletion, and privacy isolation from every
| existing patient/admin/public response path.
|
| All tests use the isolated in-memory SQLite database configured in
| phpunit.xml. No persistent database, seeder or production service is
| touched. Helpers are `dpn`-prefixed to avoid collisions with other
| feature files.
|
*/

function dpnLinkedDoctor(): array
{
    $doctor = Doctor::factory()->create();
    $user = User::factory()->doctor()->create();

    $doctor->user_id = $user->id;
    $doctor->save();

    return [$user->fresh(), $doctor->fresh()];
}

function dpnAppointment(Doctor $doctor, array $overrides = []): Appointment
{
    $patient = Patient::factory()->create();
    $date = $overrides['appointment_date'] ?? now()->toDateString();

    $nextQueue = ((int) Appointment::query()
        ->where('doctor_id', $doctor->id)
        ->whereDate('appointment_date', $date)
        ->max('queue_number')) + 1;

    return Appointment::factory()->create(array_merge([
        'doctor_id' => $doctor->id,
        'patient_id' => $patient->id,
        'appointment_date' => $date,
        'queue_number' => $nextQueue,
        'status' => 'completed',
        'payment_status' => 'unpaid',
        'payment_method' => null,
        'paid_at' => null,
        'notes' => 'PUBLIC appointment note',
    ], $overrides));
}

function dpnMakeNote(Doctor $doctor, Appointment $appointment, string $content): DoctorPrivateNote
{
    // Mirror the API: every note is stamped with the author identity of
    // the (doctor, account) assignment it was written under. The identity
    // is the ownership scope an admin transfer moves.
    $identity = DoctorAuthorIdentity::query()->firstOrCreate([
        'doctor_id' => $doctor->id,
        'user_id' => $doctor->user_id,
    ]);

    $note = new DoctorPrivateNote();
    $note->author_identity_id = $identity->id;
    $note->doctor_id = $doctor->id;
    $note->doctor_name = $doctor->name;
    $note->appointment_id = $appointment->id;
    $note->appointment_date = $appointment->appointment_date?->toDateString();
    $note->appointment_queue_number = $appointment->queue_number;
    $note->content = $content;
    $note->save();

    return $note;
}

/*
|--------------------------------------------------------------------------
| Authorization and CRUD
|--------------------------------------------------------------------------
*/

test('a linked doctor can create multiple notes for their own appointment and list them', function () {
    [$user, $doctor] = dpnLinkedDoctor();
    $appointment = dpnAppointment($doctor);

    Sanctum::actingAs($user);

    $this->postJson("/api/doctor/appointments/{$appointment->id}/private-notes", [
        'content' => 'First private note',
    ])
        ->assertStatus(201)
        ->assertJsonPath('data.content', 'First private note')
        ->assertJsonPath('data.appointment_id', $appointment->id)
        ->assertJsonPath('data.doctor.id', $doctor->id);

    $this->postJson("/api/doctor/appointments/{$appointment->id}/private-notes", [
        'content' => 'Second private note',
    ])->assertStatus(201);

    $this->getJson("/api/doctor/appointments/{$appointment->id}/private-notes")
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonFragment(['content' => 'First private note'])
        ->assertJsonFragment(['content' => 'Second private note']);

    expect(DoctorPrivateNote::where('appointment_id', $appointment->id)->count())->toBe(2)
        ->and(DoctorPrivateNote::where('doctor_id', $doctor->id)->count())->toBe(2);
});

test('client supplied doctor_id and author_id cannot change note ownership', function () {
    [$user, $doctor] = dpnLinkedDoctor();
    [$otherUser, $otherDoctor] = dpnLinkedDoctor();
    $appointment = dpnAppointment($doctor);

    Sanctum::actingAs($user);

    $response = $this->postJson("/api/doctor/appointments/{$appointment->id}/private-notes", [
        'content' => 'Owned by the authenticated doctor',
        'doctor_id' => $otherDoctor->id,
        'author_id' => $otherDoctor->id,
        'appointment_id' => 999999,
    ])->assertStatus(201);

    $noteId = $response->json('data.id');

    expect(DoctorPrivateNote::findOrFail($noteId)->doctor_id)->toBe($doctor->id)
        ->and(DoctorPrivateNote::findOrFail($noteId)->appointment_id)->toBe($appointment->id);

    $this->patchJson("/api/doctor/private-notes/{$noteId}", [
        'content' => 'Updated content',
        'doctor_id' => $otherDoctor->id,
        'author_id' => $otherDoctor->id,
    ])->assertOk();

    expect(DoctorPrivateNote::findOrFail($noteId)->doctor_id)->toBe($doctor->id)
        ->and(DoctorPrivateNote::findOrFail($noteId)->content)->toBe('Updated content');
});

test('the author can update and delete their own note', function () {
    [$user, $doctor] = dpnLinkedDoctor();
    $appointment = dpnAppointment($doctor);
    $note = dpnMakeNote($doctor, $appointment, 'Original content');

    Sanctum::actingAs($user);

    $this->patchJson("/api/doctor/private-notes/{$note->id}", [
        'content' => 'Updated content',
    ])
        ->assertOk()
        ->assertJsonPath('data.content', 'Updated content');

    expect($note->fresh()->content)->toBe('Updated content');

    $this->deleteJson("/api/doctor/private-notes/{$note->id}")->assertStatus(204);

    $this->assertDatabaseMissing('doctor_private_notes', ['id' => $note->id]);
});

test('empty, whitespace-only, invalid or oversized content is rejected', function () {
    [$user, $doctor] = dpnLinkedDoctor();
    $appointment = dpnAppointment($doctor);

    Sanctum::actingAs($user);

    $invalidPayloads = [
        [],
        ['content' => ''],
        ['content' => '     '],
        ['content' => ['not-a-string']],
        ['content' => str_repeat('a', 5001)],
    ];

    foreach ($invalidPayloads as $payload) {
        $this->postJson("/api/doctor/appointments/{$appointment->id}/private-notes", $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['content']);
    }

    expect(DoctorPrivateNote::count())->toBe(0);
});

test('doctor cannot create or list notes for another doctor appointment', function () {
    [$user] = dpnLinkedDoctor();
    [, $otherDoctor] = dpnLinkedDoctor();
    $otherAppointment = dpnAppointment($otherDoctor);

    Sanctum::actingAs($user);

    $this->postJson("/api/doctor/appointments/{$otherAppointment->id}/private-notes", [
        'content' => 'Should never be created',
    ])->assertStatus(404);

    $this->getJson("/api/doctor/appointments/{$otherAppointment->id}/private-notes")
        ->assertStatus(404);

    expect(DoctorPrivateNote::count())->toBe(0);
});

test('doctor cannot read, update or delete another doctor note (IDOR)', function () {
    [$user] = dpnLinkedDoctor();
    [, $otherDoctor] = dpnLinkedDoctor();
    $otherAppointment = dpnAppointment($otherDoctor);
    $otherNote = dpnMakeNote($otherDoctor, $otherAppointment, 'OTHER DOCTOR SECRET');

    Sanctum::actingAs($user);

    $this->getJson("/api/doctor/private-notes/{$otherNote->id}")
        ->assertStatus(404)
        ->assertDontSee('OTHER DOCTOR SECRET');

    $this->patchJson("/api/doctor/private-notes/{$otherNote->id}", [
        'content' => 'Hijacked content',
    ])->assertStatus(404);

    $this->deleteJson("/api/doctor/private-notes/{$otherNote->id}")->assertStatus(404);

    expect($otherNote->fresh()->content)->toBe('OTHER DOCTOR SECRET');
});

test('admin, patient and unlinked doctor accounts are rejected by every private note endpoint', function () {
    [, $doctor] = dpnLinkedDoctor();
    $appointment = dpnAppointment($doctor);
    $note = dpnMakeNote($doctor, $appointment, 'Existing secret');

    $actors = [
        'admin' => User::factory()->admin()->create(),
        'patient' => User::factory()->patient()->create(),
        'unlinked doctor' => User::factory()->doctor()->create(),
    ];

    foreach ($actors as $actor) {
        Sanctum::actingAs($actor);

        $this->getJson("/api/doctor/appointments/{$appointment->id}/private-notes")->assertStatus(403);
        $this->postJson("/api/doctor/appointments/{$appointment->id}/private-notes", ['content' => 'x'])->assertStatus(403);
        $this->getJson('/api/doctor/private-notes')->assertStatus(403);
        $this->getJson("/api/doctor/private-notes/{$note->id}")->assertStatus(403);
        $this->patchJson("/api/doctor/private-notes/{$note->id}", ['content' => 'x'])->assertStatus(403);
        $this->deleteJson("/api/doctor/private-notes/{$note->id}")->assertStatus(403);
    }

    expect($note->fresh())->not->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Retention
|--------------------------------------------------------------------------
*/

test('deleting an appointment retains its notes with immutable visit context', function () {
    [$user, $doctor] = dpnLinkedDoctor();
    $otherUser = dpnLinkedDoctor()[0];
    $appointment = dpnAppointment($doctor, [
        'appointment_date' => '2026-01-15',
        'queue_number' => 7,
    ]);
    $note = dpnMakeNote($doctor, $appointment, 'Retained after appointment deletion');

    $appointment->delete();

    $retained = $note->fresh();

    expect($retained)->not->toBeNull()
        ->and($retained->appointment_id)->toBeNull()
        ->and($retained->appointment_date?->toDateString())->toBe('2026-01-15')
        ->and($retained->appointment_queue_number)->toBe(7)
        ->and($retained->doctor_id)->toBe($doctor->id)
        ->and($retained->doctor_name)->toBe($doctor->name);

    // The original doctor can still read it through the flat own-notes path.
    Sanctum::actingAs($user);
    $this->getJson("/api/doctor/private-notes/{$retained->id}")
        ->assertOk()
        ->assertJsonPath('data.content', 'Retained after appointment deletion')
        ->assertJsonPath('data.appointment_id', null)
        ->assertJsonPath('data.appointment_date', '2026-01-15');

    // Another doctor cannot.
    Sanctum::actingAs($otherUser);
    $this->getJson("/api/doctor/private-notes/{$retained->id}")->assertStatus(404);
    $this->getJson('/api/doctor/private-notes')->assertOk()->assertJsonCount(0, 'data');
});

test('deleting or unlinking a doctor account never transfers notes to another doctor', function () {
    [$user, $doctor] = dpnLinkedDoctor();
    $appointment = dpnAppointment($doctor);
    $note = dpnMakeNote($doctor, $appointment, 'Author-retained note');

    $user->delete();

    expect($note->fresh())->not->toBeNull()
        ->and($note->fresh()->doctor_id)->toBe($doctor->id)
        ->and($doctor->fresh()->user_id)->toBeNull();

    [$otherUser] = dpnLinkedDoctor();
    Sanctum::actingAs($otherUser);
    $this->getJson("/api/doctor/private-notes/{$note->id}")->assertStatus(404);
    $this->getJson('/api/doctor/private-notes')->assertOk()->assertJsonCount(0, 'data');
});

test('deleting the doctor directory record retains the note and its author snapshot', function () {
    [$user, $doctor] = dpnLinkedDoctor();
    $appointment = dpnAppointment($doctor);
    $note = dpnMakeNote($doctor, $appointment, 'Doctor-deletion retention');
    $doctorName = $doctor->name;

    $doctor->delete();

    $retained = $note->fresh();

    expect($retained)->not->toBeNull()
        ->and($retained->doctor_id)->toBeNull()
        ->and($retained->doctor_name)->toBe($doctorName)
        ->and($retained->appointment_id)->toBeNull();

    [$otherUser] = dpnLinkedDoctor();
    Sanctum::actingAs($otherUser);
    $this->getJson("/api/doctor/private-notes/{$retained->id}")->assertStatus(404);
    $this->getJson('/api/doctor/private-notes')->assertOk()->assertJsonCount(0, 'data');
});

/*
|--------------------------------------------------------------------------
| Privacy regression — note content must not leak through existing APIs
|--------------------------------------------------------------------------
*/

test('private note content never appears in patient, admin, queue, dashboard, public or export responses', function () {
    [$doctorUser, $doctor] = dpnLinkedDoctor();
    $appointment = dpnAppointment($doctor);
    $patient = $appointment->patient;
    $patientUser = User::findOrFail($patient->user_id);
    $secret = 'TOP-SECRET-PRIVATE-NOTE-' . uniqid();

    dpnMakeNote($doctor, $appointment, $secret);

    // The general appointment payload still carries the PUBLIC appointment
    // note, never the private one.
    Sanctum::actingAs($patientUser);
    $this->getJson("/api/appointments/{$appointment->id}")
        ->assertOk()
        ->assertDontSee($secret);
    $this->getJson("/api/patients/{$patient->id}/history")
        ->assertOk()
        ->assertDontSee($secret);

    $admin = User::factory()->admin()->create();
    Sanctum::actingAs($admin);

    $this->getJson("/api/appointments/{$appointment->id}")->assertOk()->assertDontSee($secret);
    $this->getJson('/api/appointments?per_page=50')->assertOk()->assertDontSee($secret);
    $this->getJson("/api/queue/{$doctor->id}")->assertOk()->assertDontSee($secret);
    $this->getJson('/api/queue')->assertOk()->assertDontSee($secret);
    $this->getJson('/api/dashboard')->assertOk()->assertDontSee($secret);
    $this->getJson('/api/appointments/recent?after_id=0')->assertOk()->assertDontSee($secret);
    $this->getJson("/api/doctors/{$doctor->id}")->assertOk()->assertDontSee($secret);
    $this->getJson("/api/doctors/{$doctor->id}/availability")->assertOk()->assertDontSee($secret);

    $this->getJson('/api/reviews')->assertOk()->assertDontSee($secret);
    $this->getJson('/api/services')->assertOk()->assertDontSee($secret);
    $this->getJson('/api/specialties')->assertOk()->assertDontSee($secret);

    // Model serialization and the export mappers are explicit too.
    $appointment->refresh()->load(['doctor', 'patient', 'service']);

    expect($appointment->toArray())->not->toHaveKey('doctor_private_notes')
        ->and($appointment->notes)->not->toContain($secret)
        ->and($patient->toArray())->not->toHaveKey('doctor_private_notes');

    $appointmentRow = (new TodayAppointmentsExport())->map($appointment);
    $revenueRow = (new DailyRevenueExport('2026-01-01'))->map($appointment);

    expect(implode(' | ', array_map(fn ($value) => (string) $value, $appointmentRow)))->not->toContain($secret)
        ->and(implode(' | ', array_map(fn ($value) => (string) $value, $revenueRow)))->not->toContain($secret);
});
