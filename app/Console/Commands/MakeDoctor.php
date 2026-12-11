<?php

namespace App\Console\Commands;

use App\Models\Doctor;
use App\Models\DoctorAuthorIdentity;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

/**
 * Provision an INDEPENDENT doctor login for an EXISTING Doctor directory
 * record.
 *
 * The command is deliberately create-only:
 *  - the link is never inferred from a matching name or e-mail address;
 *    the operator must name both the new account e-mail and the Doctor
 *    record id;
 *  - an e-mail that already belongs to ANY account (patient, legacy user,
 *    doctor or admin) is rejected. No existing account is promoted,
 *    converted, re-roled or linked, so a patient identity can never be
 *    turned into a doctor identity by accident. The supplied address is
 *    trimmed and lowercased, and the duplicate lookup is case-insensitive,
 *    so casing/whitespace variants cannot bypass the check;
 *  - the Doctor row is linked with a quiet save so the unrelated
 *    specialty-synchronization hook does not run during provisioning;
 *  - the password is read through a HIDDEN prompt and never written to
 *    stdout, argv, the log or any file (there is deliberately no
 *    --password option);
 *  - `role` is not mass assignable, so it is assigned with a direct
 *    property write;
 *  - the account is created UNVERIFIED. The existing Laravel
 *    verification notification is sent through the same mechanism the
 *    registration flow uses; the doctor cannot log in until the signed
 *    link has been used. A mail failure leaves the account unverified
 *    and prints an operational recovery instruction;
 *  - the Doctor record must not already be linked, and the unique
 *    doctors.user_id index remains the final concurrency guard;
 *  - a NEW DoctorAuthorIdentity is created for this assignment. Re-linking
 *    the same directory record after an account deletion therefore produces
 *    a different identity, so historical private notes are never inherited
 *    implicitly. No note ownership is transferred here.
 */
class MakeDoctor extends Command
{
    protected $signature = 'app:doctor
        {email : E-mail address for the new independent doctor account}
        {--doctor= : ID of the existing Doctor directory record to link}
        {--name= : Display name for the new account (defaults to the Doctor record name)}
        {--phone= : Phone number for the new account (defaults to the Doctor record phone)}';

    protected $description = 'Create an independent doctor account linked to an existing Doctor record (the password is prompted for and never printed). The account must verify its e-mail before it can log in.';

    public function handle(): int
    {
        // Normalize once: every lookup, duplicate check and stored value
        // below uses this exact trimmed, lowercase form. Existing user rows
        // are never rewritten.
        $email = strtolower(trim((string) $this->argument('email')));

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('A valid e-mail address is required.');

            return self::FAILURE;
        }

        $doctorOption = $this->option('doctor');
        $doctorId = $doctorOption === null ? false : filter_var($doctorOption, FILTER_VALIDATE_INT);

        if ($doctorId === false || $doctorId < 1) {
            $this->error('The --doctor=<id> option is required and must be a positive Doctor record id.');

            return self::FAILURE;
        }

        $doctor = Doctor::find($doctorId);

        if ($doctor === null) {
            $this->error("Doctor record {$doctorId} was not found.");

            return self::FAILURE;
        }

        // Create-only: an already-linked Doctor record is a conflict that
        // requires an explicit operator decision, never a silent relink.
        if ($doctor->user_id !== null) {
            $this->error("Doctor record {$doctor->id} is already linked to an account. Resolve the existing link manually before provisioning a new account.");

            return self::FAILURE;
        }

        // Create-only: never promote, convert or re-role an existing
        // account (patient, legacy 'user', doctor or admin). The lookup is
        // case-insensitive so an uppercase/lowercase variant of an existing
        // address is still detected on every database driver.
        if ($this->existingAccountQuery($email)->exists()) {
            $this->error("An account with the e-mail {$email} already exists. app:doctor creates independent doctor accounts only and never promotes or changes an existing account. Choose a different e-mail address.");

            return self::FAILURE;
        }

        $password = (string) $this->secret('Doctor password (minimum 8 characters)');

        if (mb_strlen($password) < 8) {
            $this->error('The password must be at least 8 characters. Nothing was created.');

            return self::FAILURE;
        }

        try {
            $result = DB::transaction(function () use ($email, $doctorId, $password): array {
                $doctor = Doctor::query()->lockForUpdate()->find($doctorId);

                if ($doctor === null) {
                    return ['error' => "Doctor record {$doctorId} was not found."];
                }

                if ($doctor->user_id !== null) {
                    return ['error' => "Doctor record {$doctor->id} is already linked to an account. Resolve the existing link manually before provisioning a new account."];
                }

                if ($this->existingAccountQuery($email)->lockForUpdate()->exists()) {
                    return ['error' => "An account with the e-mail {$email} already exists. app:doctor never promotes or changes an existing account."];
                }

                $user = new User([
                    'name' => (string) ($this->option('name') ?: $doctor->name),
                    'email' => $email,
                    'phone' => $this->option('phone') ?: $doctor->phone,
                    'password' => Hash::make($password),
                ]);

                // Deliberately NOT set: the login flow rejects unverified
                // addresses, and the existing verification notification is
                // the only supported way to complete verification.
                $user->email_verified_at = null;

                // SEC-10: `role` is not mass assignable — direct write only.
                $user->role = User::ROLE_DOCTOR;
                $user->save();

                // Link ONLY user_id without firing the Doctor::saving()
                // specialty synchronization/healing hook. saveQuietly()
                // still runs through the normal UPDATE (so the unique
                // doctors.user_id index and the surrounding transaction
                // remain the concurrency guards); it only suppresses model
                // events for this single save.
                $doctor->user_id = $user->id;
                $doctor->saveQuietly();

                // ONE identity per assignment: this is the immutable
                // ownership scope historical private notes are tied to.
                // Re-linking the same directory record later produces a
                // different identity, so old notes are never inherited
                // implicitly and no note ownership moves here.
                DoctorAuthorIdentity::create([
                    'doctor_id' => $doctor->id,
                    'user_id' => $user->id,
                ]);

                return ['user' => $user];
            });
        } catch (UniqueConstraintViolationException) {
            $this->error('The account or doctor record was linked concurrently. Nothing was changed.');

            return self::FAILURE;
        }

        if (isset($result['error'])) {
            $this->error($result['error']);

            return self::FAILURE;
        }

        /** @var User $user */
        $user = $result['user'];

        // Keep the outer, pre-transaction Doctor instance in sync with the
        // quiet link above (refresh() reads only; it fires no save events).
        $doctor->refresh();

        // Send the EXISTING Laravel verification notification (the same
        // mechanism registration uses). This never marks the account
        // verified; only the signed link can do that.
        if ($this->sendVerificationNotification($user)) {
            $this->info("Doctor account created for {$email} and linked to doctor record {$user->doctor()->value('id')}. The account is UNVERIFIED: a verification e-mail was sent and the doctor must click the link before logging in. The password was entered privately and is not shown again.");

            return self::SUCCESS;
        }

        $this->warn("Doctor account created for {$email} and linked to doctor record {$doctor->id}, but the verification e-mail could NOT be sent. The account is UNVERIFIED and cannot log in yet. Configure mail, then ask the doctor to request verification from the login page (POST /api/email/verification-notification with their e-mail and password). The password was entered privately and is not shown again.");

        return self::SUCCESS;
    }

    /**
     * Case-insensitive lookup for any existing account with the already
     * normalized (trimmed + lowercase) address.
     *
     * LOWER(email) is used instead of a plain equality so the check behaves
     * identically on SQLite (case-sensitive by default) and on MySQL /
     * PostgreSQL, and casing variants can never slip past the create-only
     * guard even if an older row was stored with mixed case.
     */
    private function existingAccountQuery(string $email): Builder
    {
        return User::query()->whereRaw('LOWER(email) = ?', [$email]);
    }

    /**
     * Fire the existing verification notification without letting a mail
     * failure roll back a valid account. Logs only the user id and the
     * failure reason — never credentials, tokens or verification links.
     */
    private function sendVerificationNotification(User $user): bool
    {
        try {
            $user->sendEmailVerificationNotification();

            return true;
        } catch (\Throwable $e) {
            Log::error('Doctor verification notification failed.', [
                'user_id' => $user->id,
                'exception' => $e::class . ': ' . $e->getMessage(),
            ]);

            return false;
        }
    }
}
