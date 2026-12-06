<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Doctor-only private notes attached to an appointment.
     *
     * Author identity is intentionally separate from the Doctor directory
     * record:
     *
     *  - `doctor_author_identities` represents ONE Doctor-account assignment.
     *    Provisioning a new login for the same Doctor record creates a NEW
     *    identity. Deleting the account clears identity.user_id but keeps the
     *    identity (and its notes) intact.
     *  - `doctor_private_notes.author_identity_id` is the ownership scope. It
     *    is never derived from client input and is only changed by the
     *    explicit admin transfer operation.
     *
     * Retention is deliberately NOT cascading:
     *  - deleting an appointment NULLs appointment_id but keeps the note and
     *    its immutable visit snapshot (appointment_date + queue number);
     *  - deleting the Doctor directory record NULLs doctor_id but keeps the
     *    note, its author identity and its author-name snapshot. Notes are
     *    never reassigned to another doctor automatically.
     *
     * No patient personal data is copied into this table: the visit is
     * identified by the original date and queue number only.
     */
    public function up(): void
    {
        // One row per Doctor-account assignment. Never deleted or reused:
        // a relink produces a brand-new identity so old notes cannot be
        // inherited implicitly.
        Schema::create('doctor_author_identities', function (Blueprint $table) {
            $table->id();

            // Nullable so deleting the Doctor directory record archives the
            // identity instead of destroying note history.
            $table->foreignId('doctor_id')
                ->nullable()
                ->constrained('doctors')
                ->nullOnDelete();

            // Nullable so deleting the login account archives the identity
            // instead of transferring ownership to a future account.
            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();

            // A live assignment is unique. NULLs are allowed to repeat so
            // archived identities for deleted accounts/directories survive.
            $table->unique(['doctor_id', 'user_id']);
            $table->index('doctor_id');
            $table->index('user_id');
        });

        Schema::create('doctor_private_notes', function (Blueprint $table) {
            $table->id();

            // Stable ownership/author identity. Nullable only for legacy or
            // archived rows; such notes are never readable through the API.
            $table->foreignId('author_identity_id')
                ->nullable()
                ->constrained('doctor_author_identities')
                ->nullOnDelete();

            // Author directory record. Nullable so deleting a doctor never
            // destroys or transfers their notes.
            $table->foreignId('doctor_id')
                ->nullable()
                ->constrained('doctors')
                ->nullOnDelete();

            // Immutable author snapshot for retained notes.
            $table->string('doctor_name');

            // The visit the note belongs to. Nullable so appointment deletion
            // retains the note.
            $table->foreignId('appointment_id')
                ->nullable()
                ->constrained('appointments')
                ->nullOnDelete();

            // Minimum immutable visit context retained after deletion. This
            // is intentionally not patient PII.
            $table->date('appointment_date');
            $table->unsignedInteger('appointment_queue_number')->nullable();

            $table->text('content');

            $table->timestamps();

            $table->index(['author_identity_id', 'appointment_id']);
            $table->index('appointment_id');
            $table->index('doctor_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('doctor_private_notes');
        Schema::dropIfExists('doctor_author_identities');
    }
};
