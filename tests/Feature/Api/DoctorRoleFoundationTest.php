<?php

use App\Console\Commands\MakeDoctor;
use App\Models\Doctor;
use App\Models\Specialty;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

/*
|--------------------------------------------------------------------------
| Phase 1 — doctor role foundation
|--------------------------------------------------------------------------
|
| Covers the doctor account model, provisioning command, role separation,
| the linked-doctor authorization boundary, and the additive /api/user
| doctor payload. All tests use the isolated in-memory SQLite database
| configured in phpunit.xml — no persistent database is touched.
|
| Helper names carry the `drf` prefix so they cannot collide with helpers
| from other feature files when the whole suite loads.
|
*/

function drfUser(array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'email' => 'drf-' . uniqid() . '@gmail.com',
    ], $overrides));
}

function drfDoctor(array $overrides = []): Doctor
{
    return Doctor::factory()->create($overrides);
}

function drfLink(User $user, Doctor $doctor): void
{
    $doctor->user_id = $user->id;
    $doctor->save();
}

function drfRegisterDoctorRoute(): void
{
    Route::middleware(['auth:sanctum', 'doctor'])
        ->get('/api/_drf/doctor-only', fn () => response()->json(['ok' => true]));
}

function drfRegistrationPayload(string $email, string $phone, string $role): array
{
    return [
        'name' => 'Registration Actor',
        'email' => $email,
        'phone' => $phone,
        'password' => 'password123',
        'password_confirmation' => 'password123',
        'role' => $role,
    ];
}

test('the canonical role set is admin, doctor, patient and legacy user is a patient alias', function () {
    expect(User::roles())->toBe(['admin', 'doctor', 'patient'])
        ->and(User::factory()->make(['role' => 'admin'])->isAdmin())->toBeTrue()
        ->and(User::factory()->make(['role' => 'doctor'])->isDoctor())->toBeTrue()
        ->and(User::factory()->make(['role' => 'patient'])->isPatient())->toBeTrue()
        ->and(User::factory()->make(['role' => 'user'])->isPatient())->toBeTrue()
        ->and(User::factory()->make(['role' => 'user'])->isAdmin())->toBeFalse()
        ->and(User::factory()->make(['role' => 'user'])->isDoctor())->toBeFalse();
});

test('admin and patient authorization behavior is unchanged', function () {
    $admin = User::factory()->admin()->create();
    $patient = drfUser(['role' => 'patient']);

    Sanctum::actingAs($admin);
    $this->getJson('/api/dashboard')->assertOk();

    Sanctum::actingAs($patient);
    $this->getJson('/api/dashboard')->assertStatus(403);
});

test('registration can never create an admin or doctor account by submitting a role', function () {
    Notification::fake();

    $attempts = [
        ['admin', 'drf-admin-' . uniqid() . '@gmail.com', '019' . random_int(10000000, 99999999)],
        ['doctor', 'drf-doctor-' . uniqid() . '@gmail.com', '018' . random_int(10000000, 99999999)],
    ];

    foreach ($attempts as [$role, $email, $phone]) {
        $response = $this->postJson('/api/register', drfRegistrationPayload($email, $phone, $role))
            ->assertStatus(201);

        $user = User::where('email', $email)->firstOrFail();

        expect($user->role)->toBe(User::ROLE_PATIENT)
            ->and($user->isPatient())->toBeTrue()
            ->and($user->isAdmin())->toBeFalse()
            ->and($user->isDoctor())->toBeFalse()
            ->and($response->json('user.role'))->toBe(User::ROLE_PATIENT)
            ->and($response->json('user.doctor'))->toBeNull()
            ->and($response->json('user.password'))->toBeNull();
    }
});

test('a user and a doctor link to each other in both directions', function () {
    $user = drfUser(['role' => 'patient']);
    $doctor = drfDoctor();

    drfLink($user, $doctor);

    expect($doctor->fresh()->user->is($user))->toBeTrue()
        ->and($user->fresh()->doctor->is($doctor))->toBeTrue();
});

test('a user cannot be linked to two doctor records at the database level', function () {
    $user = drfUser(['role' => 'patient']);
    $first = drfDoctor();
    drfLink($user, $first);

    $second = drfDoctor();
    $second->user_id = $user->id;

    expect(fn () => $second->save())->toThrow(QueryException::class);

    expect($first->fresh()->user_id)->toBe($user->id)
        ->and(Doctor::where('user_id', $user->id)->count())->toBe(1);
});

test('app:doctor has no password option and requires an explicit existing doctor record', function () {
    $command = new MakeDoctor();

    expect($command->getDefinition()->hasArgument('email'))->toBeTrue()
        ->and($command->getDefinition()->hasOption('doctor'))->toBeTrue()
        ->and($command->getDefinition()->hasOption('password'))->toBeFalse();

    $this->artisan('app:doctor', ['email' => 'not-an-email', '--doctor' => 1])
        ->assertExitCode(1);

    $this->artisan('app:doctor', ['email' => 'drf-missing-' . uniqid() . '@gmail.com'])
        ->assertExitCode(1);

    $this->artisan('app:doctor', ['email' => 'drf-missing-' . uniqid() . '@gmail.com', '--doctor' => 999999])
        ->assertExitCode(1);
});

test('app:doctor creates an unverified doctor account from a hidden password prompt, links it, and sends the verification notification', function () {
    Notification::fake();

    $doctor = drfDoctor();
    $email = 'drf-new-doctor-' . uniqid() . '@gmail.com';

    $this->artisan('app:doctor', [
        'email' => $email,
        '--doctor' => $doctor->id,
        '--name' => 'Doctor Login',
    ])
        ->expectsQuestion('Doctor password (minimum 8 characters)', 'a-very-private-pass')
        ->assertExitCode(0);

    $user = User::where('email', $email)->firstOrFail();

    expect($user->role)->toBe(User::ROLE_DOCTOR)
        ->and($user->isDoctor())->toBeTrue()
        ->and($user->name)->toBe('Doctor Login')
        ->and($user->email_verified_at)->toBeNull()
        ->and(Hash::check('a-very-private-pass', $user->password))->toBeTrue()
        ->and($doctor->fresh()->user_id)->toBe($user->id)
        ->and($user->fresh()->doctor->is($doctor))->toBeTrue();

    Notification::assertSentTo($user, VerifyEmail::class);
});

test('an unverified provisioned doctor cannot log in', function () {
    Notification::fake();

    $doctor = drfDoctor();
    $email = 'drf-unverified-doctor-' . uniqid() . '@gmail.com';

    $this->artisan('app:doctor', [
        'email' => $email,
        '--doctor' => $doctor->id,
    ])
        ->expectsQuestion('Doctor password (minimum 8 characters)', 'a-very-private-pass')
        ->assertExitCode(0);

    $this->postJson('/api/login', [
        'email' => $email,
        'password' => 'a-very-private-pass',
    ])
        ->assertStatus(403)
        ->assertJsonPath('code', 'email_not_verified');

    expect(User::where('email', $email)->firstOrFail()->tokens()->count())->toBe(0);
});

test('app:doctor refuses an existing patient account without changing its role, password, or link', function () {
    $doctor = drfDoctor();
    $user = drfUser(['role' => 'patient']);
    $passwordBefore = $user->password;

    $this->artisan('app:doctor', [
        'email' => $user->email,
        '--doctor' => $doctor->id,
    ])->assertExitCode(1);

    $fresh = $user->fresh();

    expect($fresh->role)->toBe(User::ROLE_PATIENT)
        ->and($fresh->password)->toBe($passwordBefore)
        ->and($fresh->doctor)->toBeNull()
        ->and($doctor->fresh()->user_id)->toBeNull()
        ->and(User::where('email', $user->email)->count())->toBe(1);
});

test('app:doctor normalizes email casing and cannot bypass the existing-account check', function () {
    $doctor = drfDoctor();
    $existing = drfUser([
        'role' => User::ROLE_PATIENT,
        'email' => 'Drf.MixedCase-' . uniqid() . '@Gmail.Com',
    ]);
    $originalEmail = $existing->email;

    $variants = [
        strtoupper($originalEmail),
        strtolower($originalEmail),
        '  ' . strtoupper($originalEmail) . '  ',
    ];

    foreach ($variants as $variant) {
        $this->artisan('app:doctor', [
            'email' => $variant,
            '--doctor' => $doctor->id,
        ])->assertExitCode(1);
    }

    expect($existing->fresh()->role)->toBe(User::ROLE_PATIENT)
        ->and($existing->fresh()->email)->toBe($originalEmail)
        ->and($doctor->fresh()->user_id)->toBeNull()
        ->and(User::count())->toBe(1);
});

test('app:doctor stores the supplied email normalized to lowercase', function () {
    Notification::fake();

    $doctor = drfDoctor();
    $rawEmail = 'Drf.NewDoctor-' . uniqid() . '@Gmail.Com';
    $normalizedEmail = strtolower($rawEmail);

    $this->artisan('app:doctor', [
        'email' => $rawEmail,
        '--doctor' => $doctor->id,
    ])
        ->expectsQuestion('Doctor password (minimum 8 characters)', 'a-very-private-pass')
        ->assertExitCode(0);

    expect(User::where('email', $normalizedEmail)->exists())->toBeTrue()
        ->and(User::where('email', $rawEmail)->exists())->toBeFalse()
        ->and($doctor->fresh()->user_id)->not->toBeNull();
});

test('app:doctor links a doctor without triggering specialty synchronization side effects', function () {
    Notification::fake();

    // Simulate a legacy doctor row whose specialty string exists but whose
    // specialty_id link was never healed. Inserting through the query
    // builder deliberately bypasses the Doctor::saving() hook so the row
    // stays unhealed until the provisioning command touches it.
    $doctorId = DB::table('doctors')->insertGetId([
        'name' => 'Legacy Unlinked Specialty Doctor',
        'specialty' => 'Cardiology',
        'specialty_id' => null,
        'email' => 'drf-legacy-' . uniqid() . '@gmail.com',
        'phone' => '01100000000',
        'bio' => null,
        'allow_reviews' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $specialtyCountBefore = Specialty::count();

    $this->artisan('app:doctor', [
        'email' => 'drf-quiet-link-' . uniqid() . '@gmail.com',
        '--doctor' => $doctorId,
    ])
        ->expectsQuestion('Doctor password (minimum 8 characters)', 'a-very-private-pass')
        ->assertExitCode(0);

    $linked = Doctor::findOrFail($doctorId);

    expect($linked->user_id)->not->toBeNull()
        ->and($linked->specialty_id)->toBeNull()
        ->and($linked->specialty)->toBe('Cardiology')
        ->and(Specialty::count())->toBe($specialtyCountBefore)
        ->and(Specialty::whereRaw('LOWER(name) = ?', ['cardiology'])->exists())->toBeFalse();
});

test('app:doctor refuses an existing legacy user account without changing its role', function () {
    $doctor = drfDoctor();
    $user = drfUser(['role' => User::ROLE_LEGACY_USER]);

    $this->artisan('app:doctor', [
        'email' => $user->email,
        '--doctor' => $doctor->id,
    ])->assertExitCode(1);

    expect($user->fresh()->role)->toBe(User::ROLE_LEGACY_USER)
        ->and($user->fresh()->isPatient())->toBeTrue()
        ->and($doctor->fresh()->user_id)->toBeNull();
});

test('app:doctor refuses an account with an unknown role without changing it', function () {
    $doctor = drfDoctor();
    $user = drfUser(['role' => 'auditor']);

    $this->artisan('app:doctor', [
        'email' => $user->email,
        '--doctor' => $doctor->id,
    ])->assertExitCode(1);

    expect($user->fresh()->role)->toBe('auditor')
        ->and($doctor->fresh()->user_id)->toBeNull();
});

test('app:doctor refuses a doctor record that is already linked to another account', function () {
    $owner = drfUser(['role' => 'patient']);
    $doctor = drfDoctor();
    drfLink($owner, $doctor);

    $other = drfUser(['role' => 'patient']);

    $this->artisan('app:doctor', [
        'email' => $other->email,
        '--doctor' => $doctor->id,
    ])->assertExitCode(1);

    expect($doctor->fresh()->user_id)->toBe($owner->id)
        ->and($other->fresh()->role)->toBe(User::ROLE_PATIENT)
        ->and($other->fresh()->doctor)->toBeNull();
});

test('app:doctor refuses an account that is already linked to another doctor record', function () {
    $user = drfUser(['role' => 'patient']);
    $first = drfDoctor();
    drfLink($user, $first);

    $second = drfDoctor();

    $this->artisan('app:doctor', [
        'email' => $user->email,
        '--doctor' => $second->id,
    ])->assertExitCode(1);

    expect($first->fresh()->user_id)->toBe($user->id)
        ->and($second->fresh()->user_id)->toBeNull()
        ->and($user->fresh()->role)->toBe(User::ROLE_PATIENT);
});

test('app:doctor refuses an existing administrator without changing its role', function () {
    $admin = User::factory()->admin()->create([
        'email' => 'drf-admin-' . uniqid() . '@gmail.com',
    ]);
    $doctor = drfDoctor();

    $this->artisan('app:doctor', [
        'email' => $admin->email,
        '--doctor' => $doctor->id,
    ])->assertExitCode(1);

    expect($admin->fresh()->role)->toBe(User::ROLE_ADMIN)
        ->and($doctor->fresh()->user_id)->toBeNull();
});

test('app:doctor refuses a short password and creates nothing', function () {
    $doctor = drfDoctor();
    $email = 'drf-short-' . uniqid() . '@gmail.com';

    $this->artisan('app:doctor', [
        'email' => $email,
        '--doctor' => $doctor->id,
    ])
        ->expectsQuestion('Doctor password (minimum 8 characters)', 'short')
        ->assertExitCode(1);

    expect(User::where('email', $email)->exists())->toBeFalse()
        ->and($doctor->fresh()->user_id)->toBeNull();
});

test('a doctor account never passes admin-only authorization', function () {
    $user = drfUser(['role' => 'doctor']);
    $doctor = drfDoctor();
    drfLink($user, $doctor);

    Sanctum::actingAs($user);

    $this->getJson('/api/dashboard')->assertStatus(403);
    $this->getJson('/api/queue')->assertStatus(403);
    $this->getJson('/api/patients')->assertStatus(403);
    $this->patchJson("/api/doctors/{$doctor->id}", ['name' => 'Nope'])->assertStatus(403);
});

test('doctor-scoped routes reject patients, admins, and unlinked doctor accounts', function () {
    drfRegisterDoctorRoute();

    $patient = drfUser(['role' => 'patient']);
    Sanctum::actingAs($patient);
    $this->getJson('/api/_drf/doctor-only')->assertStatus(403);

    $admin = User::factory()->admin()->create();
    Sanctum::actingAs($admin);
    $this->getJson('/api/_drf/doctor-only')->assertStatus(403);

    $unlinked = drfUser(['role' => 'doctor']);
    Sanctum::actingAs($unlinked);
    $this->getJson('/api/_drf/doctor-only')->assertStatus(403);

    $linked = drfUser(['role' => 'doctor']);
    drfLink($linked, drfDoctor());
    Sanctum::actingAs($linked);
    $this->getJson('/api/_drf/doctor-only')->assertOk()->assertJsonPath('ok', true);
});

test('GET /api/user exposes the linked doctor only for doctor accounts', function () {
    $doctor = drfDoctor();
    $doctorUser = drfUser(['role' => 'doctor']);
    drfLink($doctorUser, $doctor);

    Sanctum::actingAs($doctorUser);
    $this->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('role', User::ROLE_DOCTOR)
        ->assertJsonPath('doctor.id', $doctor->id)
        ->assertJsonPath('doctor.name', $doctor->name)
        ->assertJsonMissingPath('password')
        ->assertJsonMissingPath('doctor.user_id');

    $patient = drfUser(['role' => 'patient']);
    Sanctum::actingAs($patient);
    $this->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('role', User::ROLE_PATIENT)
        ->assertJsonMissingPath('doctor');

    $admin = User::factory()->admin()->create();
    Sanctum::actingAs($admin);
    $this->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('role', User::ROLE_ADMIN)
        ->assertJsonMissingPath('doctor');
});

test('an unlinked doctor account still loads /api/user with a null doctor', function () {
    $user = drfUser(['role' => 'doctor', 'email' => 'drf-unlinked-' . uniqid() . '@gmail.com']);

    Sanctum::actingAs($user);

    $this->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('role', User::ROLE_DOCTOR)
        ->assertJsonPath('doctor', null);
});

test('deleting a user clears the link but never deletes the doctor record', function () {
    $user = drfUser(['role' => 'doctor']);
    $doctor = drfDoctor();
    drfLink($user, $doctor);

    $user->delete();

    $this->assertDatabaseHas('doctors', [
        'id' => $doctor->id,
        'user_id' => null,
    ]);
});

test('public doctor endpoints never expose the account link', function () {
    $user = drfUser(['role' => 'doctor']);
    $doctor = drfDoctor();
    drfLink($user, $doctor);

    $this->getJson("/api/doctors/{$doctor->id}")
        ->assertOk()
        ->assertJsonMissingPath('data.user_id');

    $this->getJson('/api/doctors')
        ->assertOk()
        ->assertJsonMissingPath('data.0.user_id');
});

test('app:admin refuses to promote an account linked to a doctor record', function () {
    $doctor = drfDoctor();
    $user = drfUser(['role' => User::ROLE_DOCTOR]);
    drfLink($user, $doctor);

    $this->artisan('app:admin', ['email' => $user->email])->assertExitCode(1);

    expect($user->fresh()->role)->toBe(User::ROLE_DOCTOR)
        ->and($doctor->fresh()->user_id)->toBe($user->id);
});

test('app:admin still promotes an eligible unlinked account', function () {
    $user = drfUser(['role' => User::ROLE_PATIENT]);
    $passwordBefore = $user->password;

    $this->artisan('app:admin', ['email' => $user->email])->assertExitCode(0);

    expect($user->fresh()->role)->toBe(User::ROLE_ADMIN)
        ->and($user->fresh()->password)->toBe($passwordBefore);
});

test('doctor payloads are additive and unchanged across login, GET /api/user and profile update', function () {
    $doctor = drfDoctor();
    $user = drfUser([
        'role' => User::ROLE_DOCTOR,
        'email_verified_at' => now(),
    ]);
    drfLink($user, $doctor);

    $login = $this->postJson('/api/login', [
        'email' => $user->email,
        'password' => 'password',
    ])->assertOk()
        ->assertJsonPath('user.role', User::ROLE_DOCTOR)
        ->assertJsonPath('user.doctor.id', $doctor->id)
        ->assertJsonMissingPath('user.password')
        ->assertJsonMissingPath('user.doctor.user_id');

    expect($login->json('token'))->toBeString()->not->toBeEmpty();

    Sanctum::actingAs($user->fresh());

    $this->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('role', User::ROLE_DOCTOR)
        ->assertJsonPath('doctor.id', $doctor->id)
        ->assertJsonMissingPath('password')
        ->assertJsonMissingPath('doctor.user_id');

    $this->patchJson('/api/user', ['name' => 'Renamed Doctor'])
        ->assertOk()
        ->assertJsonPath('name', 'Renamed Doctor')
        ->assertJsonPath('role', User::ROLE_DOCTOR)
        ->assertJsonPath('doctor.id', $doctor->id)
        ->assertJsonMissingPath('password')
        ->assertJsonMissingPath('doctor.user_id');
});

test('the doctor user_id link cannot be mass-assigned through the admin doctor endpoints', function () {
    $admin = User::factory()->admin()->create();
    $linkedUser = drfUser(['role' => User::ROLE_DOCTOR]);
    $otherUser = drfUser(['role' => User::ROLE_PATIENT]);
    $doctor = drfDoctor();
    drfLink($linkedUser, $doctor);

    Sanctum::actingAs($admin);

    $this->postJson('/api/doctors', [
        'name' => 'Injected Doctor',
        'specialty_id' => $doctor->specialty_id,
        'email' => 'drf-injected-' . uniqid() . '@gmail.com',
        'phone' => '01000000000',
        'user_id' => $otherUser->id,
    ])->assertCreated()
        ->assertJsonMissingPath('data.user_id');

    expect(Doctor::where('name', 'Injected Doctor')->firstOrFail()->user_id)->toBeNull();

    $this->patchJson("/api/doctors/{$doctor->id}", [
        'specialty_id' => $doctor->specialty_id,
        'user_id' => $otherUser->id,
    ])->assertOk()
        ->assertJsonMissingPath('data.user_id');

    expect($doctor->fresh()->user_id)->toBe($linkedUser->id);
});

test('the doctor user link migration rolls back and re-applies on isolated SQLite', function () {
    expect(Schema::hasColumn('doctors', 'user_id'))->toBeTrue();

    $migration = require database_path('migrations/2026_12_04_000000_add_user_id_to_doctors_table.php');

    $migration->down();

    expect(Schema::hasColumn('doctors', 'user_id'))->toBeFalse();

    $migration->up();

    expect(Schema::hasColumn('doctors', 'user_id'))->toBeTrue();

    // The unique link must be enforced again after re-applying the migration.
    $user = drfUser(['role' => User::ROLE_DOCTOR]);
    $first = drfDoctor();
    drfLink($user, $first);

    $second = drfDoctor();
    $second->user_id = $user->id;

    expect(fn () => $second->save())->toThrow(QueryException::class);
});
