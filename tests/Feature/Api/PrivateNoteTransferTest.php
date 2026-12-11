<?php

use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\DoctorAuthorIdentity;
use App\Models\DoctorPrivateNote;
use App\Models\DoctorPrivateNoteTransfer;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

/*
|--------------------------------------------------------------------------
| Phase 2 — explicit admin transfer of private-note ownership
|--------------------------------------------------------------------------
|
| Covers the three admin endpoints, the confirmation/reason contract, the
| identifier-only audit trail, the immutable author identity lifecycle
| (app:doctor provisioning, relink never inherits) and the portability of
| the transfers migration.
|
| All tests use the isolated in-memory SQLite database configured in
| phpunit.xml. Helpers carry the `pnt` prefix so they cannot collide with
| other feature files when the whole suite loads.
|
*/

function pntLinkedDoctor(): array
{
    $doctor = Doctor::factory()->create();
    $user = User::factory()->doctor()->create();

    $doctor->user_id = $user->id;
    $doctor->save();

    return [$user->fresh(), $doctor->fresh()];
}

function pntAppointment(Doctor $doctor): Appointment
{
    $patient = Patient::factory()->create();
    $date = now()->toDateString();

    $nextQueue = ((int) Appointment::query()
        ->where('doctor_id', $doctor->id)
        ->whereDate('appointment_date', $date)
        ->max('queue_number')) + 1;

    return Appointment::factory()->create([
        'doctor_id' => $doctor->id,
        'patient_id' => $patient->id,
        'appointment_date' => $date,
        'queue_number' => $nextQueue,
        'status' => 'completed',
        'payment_status' => 'unpaid',
        'payment_method' => null,
        'paid_at' => null,
        'notes' => 'PUBLIC appointment note',
    ]);
}

/**
 * A note exactly as the API writes it: stamped with the author identity
 * of the (doctor, account) assignment it was written under.
 */
function pntNote(Doctor $doctor, Appointment $appointment, string $content): DoctorPrivateNote
{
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
| Migration portability (the older-PC partial-failure recovery path)
|--------------------------------------------------------------------------
*/

test('the transfers migration exposes one column-matched index per audit column and re-running it is a no-op', function () {
    $columns = [
        'admin_user_id',
        'source_author_identity_id',
        'destination_author_identity_id',
    ];

    expect(Schema::hasTable('doctor_private_note_transfers'))->toBeTrue();

    foreach ($columns as $column) {
        // Matched BY COLUMNS (not by name), so an index created earlier
        // under a long default name is recognised on any driver.
        expect(Schema::hasIndex('doctor_private_note_transfers', [$column]))->toBeTrue();
    }

    // The recovery path: running the migration again on a database that
    // already has the table must add nothing and must not crash on
    // SQLite (no information_schema) or duplicate an index on MySQL.
    $migration = require database_path('migrations/2026_12_04_000002_create_doctor_private_note_transfers_table.php');
    $migration->up();
    $migration->up();

    $indexes = Schema::getIndexes('doctor_private_note_transfers');

    foreach ($columns as $column) {
        $matching = array_values(array_filter(
            $indexes,
            fn (array $index) => $index['columns'] === [$column]
        ));

        expect($matching)->toHaveCount(1)
            ->and(Schema::hasIndex('doctor_private_note_transfers', [$column]))->toBeTrue();
    }
});

test('the transfers migration recreates the full table with its indexes from scratch', function () {
    foreach (['admin_user_id', 'note_ids', 'note_count', 'reason', 'created_at'] as $column) {
        expect(Schema::hasColumn('doctor_private_note_transfers', $column))->toBeTrue();
    }

    $migration = require database_path('migrations/2026_12_04_000002_create_doctor_private_note_transfers_table.php');

    $migration->down();
    expect(Schema::hasTable('doctor_private_note_transfers'))->toBeFalse();

    $migration->up();
    expect(Schema::hasTable('doctor_private_note_transfers'))->toBeTrue();

    foreach (['admin_user_id', 'source_author_identity_id', 'destination_author_identity_id'] as $column) {
        expect(Schema::hasIndex('doctor_private_note_transfers', [$column]))->toBeTrue();
    }
});

/*
|--------------------------------------------------------------------------
| Author identity lifecycle
|--------------------------------------------------------------------------
*/

test('app:doctor provisions the author identity for the new assignment', function () {
    \Illuminate\Support\Facades\Notification::fake();

    $doctor = Doctor::factory()->create();
    $email = 'pnt-provision-' . uniqid() . '@gmail.com';

    $this->artisan('app:doctor', [
        'email' => $email,
        '--doctor' => $doctor->id,
    ])
        ->expectsQuestion('Doctor password (minimum 8 characters)', 'a-very-private-pass')
        ->assertExitCode(0);

    $user = User::where('email', $email)->firstOrFail();

    $identity = DoctorAuthorIdentity::query()
        ->where('doctor_id', $doctor->id)
        ->where('user_id', $user->id)
        ->first();

    expect($identity)->not->toBeNull()
        ->and(DoctorAuthorIdentity::query()->where('doctor_id', $doctor->id)->count())->toBe(1);
});

test('a re-linked account never inherits historical notes: the new assignment gets a new identity', function () {
    [$user, $doctor] = pntLinkedDoctor();
    $appointment = pntAppointment($doctor);
    $note = pntNote($doctor, $appointment, 'FIRST-ACCOUNT-SECRET');

    // Departure: deleting the account archives the identity (user_id
    // nulled) and clears the link, but moves nothing.
    $user->delete();

    expect($note->fresh()->author_identity_id)->not->toBeNull()
        ->and($doctor->fresh()->user_id)->toBeNull();

    // A new login is linked to the SAME directory record later.
    [$newUser] = pntLinkedDoctor2($doctor);

    Sanctum::actingAs($newUser);

    // The new assignment sees nothing of the old one...
    $this->getJson('/api/doctor/private-notes')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/doctor/private-notes/{$note->id}")
        ->assertStatus(404)
        ->assertDontSee('FIRST-ACCOUNT-SECRET');

    // ...until it writes its own note under its own identity.
    $this->postJson("/api/doctor/appointments/{$appointment->id}/private-notes", [
        'content' => 'NEW-ACCOUNT-NOTE',
    ])->assertStatus(201);

    expect(DoctorAuthorIdentity::query()->where('doctor_id', $doctor->id)->count())->toBe(2);

    $this->getJson('/api/doctor/private-notes')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.content', 'NEW-ACCOUNT-NOTE')
        ->assertDontSee('FIRST-ACCOUNT-SECRET');
});

/**
 * Link an extra account to an EXISTING doctor record (pntLinkedDoctor
 * always creates a fresh record).
 */
function pntLinkedDoctor2(Doctor $doctor): array
{
    $user = User::factory()->doctor()->create();

    $doctor->user_id = $user->id;
    $doctor->save();

    return [$user->fresh(), $doctor->fresh()];
}

/*
|--------------------------------------------------------------------------
| Authorization
|--------------------------------------------------------------------------
*/

test('every transfer endpoint is admin-only: guests 401, patient/doctor 403, admin passes the gate', function () {
    [$doctorUser, $doctor] = pntLinkedDoctor();
    $admin = User::factory()->admin()->create();

    $summary = "/api/doctors/{$doctor->id}/private-note-summary";

    // Guests.
    $this->getJson('/api/private-note-transfers')->assertStatus(401);
    $this->postJson('/api/private-note-transfers', [])->assertStatus(401);
    $this->getJson($summary)->assertStatus(401);

    // Patient.
    Sanctum::actingAs(User::factory()->patient()->create());
    $this->getJson('/api/private-note-transfers')->assertStatus(403);
    $this->postJson('/api/private-note-transfers', [])->assertStatus(403);
    $this->getJson($summary)->assertStatus(403);

    // Linked doctor — private notes are theirs to manage, transfers are not.
    Sanctum::actingAs($doctorUser);
    $this->getJson('/api/private-note-transfers')->assertStatus(403);
    $this->postJson('/api/private-note-transfers', [])->assertStatus(403);
    $this->getJson($summary)->assertStatus(403);

    // Unlinked doctor.
    Sanctum::actingAs(User::factory()->doctor()->create());
    $this->getJson('/api/private-note-transfers')->assertStatus(403);
    $this->postJson('/api/private-note-transfers', [])->assertStatus(403);
    $this->getJson($summary)->assertStatus(403);

    // Admin reaches validation/200 instead of 403/401.
    Sanctum::actingAs($admin);
    $this->postJson('/api/private-note-transfers', [])->assertStatus(422);
    $this->getJson('/api/private-note-transfers')->assertOk();
    $this->getJson($summary)->assertOk();
});

/*
|--------------------------------------------------------------------------
| The transfer itself
|--------------------------------------------------------------------------
*/

test('an admin transfer moves ownership, keeps the original author, writes the audit trail and never exposes content', function () {
    [, $sourceDoctor] = pntLinkedDoctor();
    [$destinationUser, $destinationDoctor] = pntLinkedDoctor();
    $admin = User::factory()->admin()->create();

    $appointment = pntAppointment($sourceDoctor);
    $secretA = 'HISTORICAL-SECRET-A-' . uniqid();
    $secretB = 'HISTORICAL-SECRET-B-' . uniqid();
    $noteA = pntNote($sourceDoctor, $appointment, $secretA);
    $noteB = pntNote($sourceDoctor, $appointment, $secretB);

    // The doctor departs: account deleted, identity archived, notes stay.
    DoctorAuthorIdentity::query()->where('doctor_id', $sourceDoctor->id)->first()->user->delete();

    $sourceIdentity = DoctorAuthorIdentity::query()->where('doctor_id', $sourceDoctor->id)->first();

    expect($sourceIdentity->user_id)->toBeNull();

    Sanctum::actingAs($admin);

    // The confirmation aid shows a COUNT only — never content.
    $this->getJson("/api/doctors/{$sourceDoctor->id}/private-note-summary")
        ->assertOk()
        ->assertJsonPath('data.doctor_id', $sourceDoctor->id)
        ->assertJsonPath('data.doctor_name', $sourceDoctor->name)
        ->assertJsonPath('data.note_count', 2)
        ->assertDontSee($secretA)
        ->assertDontSee($secretB);

    $reason = 'Doctor left the clinic; historical notes handed to the replacement.';

    $this->postJson('/api/private-note-transfers', [
        'source_doctor_id' => $sourceDoctor->id,
        'destination_doctor_id' => $destinationDoctor->id,
        'reason' => $reason,
        'confirmed' => true,
    ])
        ->assertStatus(201)
        ->assertJsonPath('data.note_count', 2)
        ->assertJsonPath('data.source.id', $sourceDoctor->id)
        ->assertJsonPath('data.destination.id', $destinationDoctor->id)
        ->assertJsonPath('data.reason', $reason)
        ->assertDontSee($secretA)
        ->assertDontSee($secretB);

    // Ownership moved; the ORIGINAL author record and name snapshot did
    // not — they keep identifying who wrote each note.
    foreach ([$noteA, $noteB] as $note) {
        $fresh = $note->fresh();

        expect($fresh->author_identity_id)->not->toBe($sourceIdentity->id)
            ->and($fresh->author_identity_id)->not->toBeNull()
            ->and($fresh->doctor_id)->toBe($sourceDoctor->id)
            ->and($fresh->doctor_name)->toBe($sourceDoctor->name);
    }

    // Audit: identifiers and reason only — structurally no content.
    $this->assertDatabaseCount('doctor_private_note_transfers', 1);

    $audit = DoctorPrivateNoteTransfer::query()->firstOrFail();

    expect($audit->admin_user_id)->toBe($admin->id)
        ->and($audit->source_author_identity_id)->toBe($sourceIdentity->id)
        ->and($audit->destination_author_identity_id)
        ->toBe($noteA->fresh()->author_identity_id)
        ->and($audit->note_count)->toBe(2)
        ->and($audit->reason)->toBe($reason);

    expect(array_keys($audit->getAttributes()))->not->toContain('content');

    expect($audit->note_ids)->toEqualCanonicalizing([$noteA->id, $noteB->id]);

    // The destination doctor owns and can read both notes now.
    Sanctum::actingAs($destinationUser);

    $this->getJson('/api/doctor/private-notes')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonFragment(['content' => $secretA])
        ->assertJsonFragment(['content' => $secretB]);

    // The audit list is admin-only, newest first, identifiers + reason.
    Sanctum::actingAs($admin);

    $this->getJson('/api/private-note-transfers')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $audit->id)
        ->assertJsonPath('data.0.reason', $reason)
        ->assertJsonPath('data.0.note_count', 2)
        ->assertJsonPath('data.0.admin.id', $admin->id)
        ->assertJsonPath('data.0.source_doctor.id', $sourceDoctor->id)
        ->assertJsonPath('data.0.source_doctor.name', $sourceDoctor->name)
        ->assertJsonPath('data.0.destination_doctor.id', $destinationDoctor->id)
        ->assertJsonPath('data.0.destination_doctor.name', $destinationDoctor->name)
        ->assertJsonPath('data.0.note_ids.0', $audit->note_ids[0])
        ->assertDontSee($secretA)
        ->assertDontSee($secretB);
});

test('after a transfer the source loses access immediately and the destination gains full manage rights', function () {
    [$sourceUser, $sourceDoctor] = pntLinkedDoctor();
    [$destinationUser, $destinationDoctor] = pntLinkedDoctor();
    $admin = User::factory()->admin()->create();

    $appointment = pntAppointment($sourceDoctor);
    $secret = 'STILL-LINKED-SECRET-' . uniqid();
    $note = pntNote($sourceDoctor, $appointment, $secret);

    Sanctum::actingAs($admin);

    $this->postJson('/api/private-note-transfers', [
        'source_doctor_id' => $sourceDoctor->id,
        'destination_doctor_id' => $destinationDoctor->id,
        'reason' => 'Successor takeover of the full historical case load.',
        'confirmed' => true,
    ])->assertStatus(201)->assertJsonPath('data.note_count', 1);

    // The source — still a live account — can no longer see or touch it.
    Sanctum::actingAs($sourceUser);

    $this->getJson('/api/doctor/private-notes')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/doctor/appointments/{$appointment->id}/private-notes")
        ->assertOk()
        ->assertJsonCount(0, 'data');
    $this->getJson("/api/doctor/private-notes/{$note->id}")
        ->assertStatus(404)
        ->assertDontSee($secret);
    $this->patchJson("/api/doctor/private-notes/{$note->id}", ['content' => 'hijacked'])
        ->assertStatus(404);
    $this->deleteJson("/api/doctor/private-notes/{$note->id}")->assertStatus(404);

    expect($note->fresh()->content)->toBe($secret);

    // The destination can read, edit and delete it — but the foreign
    // appointment route stays a 404 (it belongs to the source doctor's
    // directory record; the flat own-notes list is the read path).
    Sanctum::actingAs($destinationUser);

    $this->getJson("/api/doctor/appointments/{$appointment->id}/private-notes")->assertStatus(404);

    $this->getJson("/api/doctor/private-notes/{$note->id}")
        ->assertOk()
        ->assertJsonPath('data.content', $secret);

    $this->patchJson("/api/doctor/private-notes/{$note->id}", [
        'content' => 'Edited by the successor',
    ])->assertOk()->assertJsonPath('data.content', 'Edited by the successor');

    expect($note->fresh()->content)->toBe('Edited by the successor');

    $this->deleteJson("/api/doctor/private-notes/{$note->id}")->assertStatus(204);

    $this->assertDatabaseMissing('doctor_private_notes', ['id' => $note->id]);
});

/*
|--------------------------------------------------------------------------
| Confirmation, reason and validation — nothing moves on any refusal
|--------------------------------------------------------------------------
*/

test('the transfer is refused without confirmation or a meaningful reason, and with invalid doctors — nothing ever moves', function () {
    [$sourceUser, $sourceDoctor] = pntLinkedDoctor();
    [, $linkedDestination] = pntLinkedDoctor();
    $admin = User::factory()->admin()->create();

    $appointment = pntAppointment($sourceDoctor);
    $secret = 'REFUSAL-UNCHANGED-' . uniqid();
    $note = pntNote($sourceDoctor, $appointment, $secret);
    $sourceIdentity = $note->author_identity_id;

    $emptyDoctor = Doctor::factory()->create();
    $unlinkedDoctor = Doctor::factory()->create();

    Sanctum::actingAs($admin);

    $base = [
        'source_doctor_id' => $sourceDoctor->id,
        'destination_doctor_id' => $linkedDestination->id,
        'reason' => 'A perfectly reasonable transfer reason.',
    ];

    // array_merge (not `+`): `+` keeps the LEFT value for duplicate keys,
    // which would silently discard the override under test.
    $refusals = [
        'missing confirmation' => $base,
        'confirmation false' => array_merge($base, ['confirmed' => false]),
        'missing reason' => [
            'source_doctor_id' => $sourceDoctor->id,
            'destination_doctor_id' => $linkedDestination->id,
            'confirmed' => true,
        ],
        'short reason' => array_merge($base, ['confirmed' => true, 'reason' => 'too short']),
        'whitespace reason' => array_merge($base, ['confirmed' => true, 'reason' => str_repeat(' ', 12)]),
        'same doctor' => array_merge($base, ['confirmed' => true, 'destination_doctor_id' => $sourceDoctor->id]),
        'unknown source' => array_merge($base, ['confirmed' => true, 'source_doctor_id' => 999999]),
        'unknown destination' => array_merge($base, ['confirmed' => true, 'destination_doctor_id' => 999998]),
        'source without notes' => array_merge($base, ['confirmed' => true, 'source_doctor_id' => $emptyDoctor->id]),
        'unlinked destination' => array_merge($base, ['confirmed' => true, 'destination_doctor_id' => $unlinkedDoctor->id]),
    ];

    foreach ($refusals as $label => $payload) {
        $response = $this->postJson('/api/private-note-transfers', $payload);

        $this->assertSame(422, $response->status(), "refusal case [{$label}] should be 422");
    }

    // Zero transfers, zero ownership movement, zero side effects.
    expect(DoctorPrivateNoteTransfer::count())->toBe(0)
        ->and($note->fresh()->author_identity_id)->toBe($sourceIdentity)
        ->and($note->fresh()->content)->toBe($secret)
        ->and($linkedDestination->fresh()->user_id)->not->toBeNull();

    // The source still owns and reads the note after every refusal.
    Sanctum::actingAs($sourceUser);

    $this->getJson('/api/doctor/private-notes')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.content', $secret);
});

/*
|--------------------------------------------------------------------------
| Legacy rows without an identity stay out of every read and transfer
|--------------------------------------------------------------------------
*/

test('a note without an author identity is never readable and never transfers', function () {
    [$sourceUser, $sourceDoctor] = pntLinkedDoctor();
    [, $destinationDoctor] = pntLinkedDoctor();
    $admin = User::factory()->admin()->create();

    $appointment = pntAppointment($sourceDoctor);

    // Legacy row from before identities existed: doctor_id set,
    // author_identity_id NULL (the schema documents such rows as
    // never readable through the API).
    $legacy = new DoctorPrivateNote();
    $legacy->doctor_id = $sourceDoctor->id;
    $legacy->doctor_name = $sourceDoctor->name;
    $legacy->appointment_id = $appointment->id;
    $legacy->appointment_date = $appointment->appointment_date?->toDateString();
    $legacy->appointment_queue_number = $appointment->queue_number;
    $legacy->content = 'LEGACY-UNOWNED-SECRET';
    $legacy->save();

    expect($legacy->author_identity_id)->toBeNull();

    Sanctum::actingAs($sourceUser);

    $this->getJson('/api/doctor/private-notes')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/doctor/private-notes/{$legacy->id}")
        ->assertStatus(404)
        ->assertDontSee('LEGACY-UNOWNED-SECRET');

    // The summary counts owned notes only, and an ownership-less source
    // has nothing to transfer.
    Sanctum::actingAs($admin);

    $this->getJson("/api/doctors/{$sourceDoctor->id}/private-note-summary")
        ->assertOk()
        ->assertJsonPath('data.note_count', 0)
        ->assertDontSee('LEGACY-UNOWNED-SECRET');

    $this->postJson('/api/private-note-transfers', [
        'source_doctor_id' => $sourceDoctor->id,
        'destination_doctor_id' => $destinationDoctor->id,
        'reason' => 'Attempting to sweep up historical clinical notes.',
        'confirmed' => true,
    ])->assertStatus(422);

    expect($legacy->fresh()->author_identity_id)->toBeNull()
        ->and(DoctorPrivateNoteTransfer::count())->toBe(0);
});
