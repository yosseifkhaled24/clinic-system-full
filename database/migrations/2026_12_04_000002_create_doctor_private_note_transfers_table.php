<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Minimal, append-only audit trail for explicit admin transfers of
     * historical private-note ownership.
     *
     * Deliberately stores identifiers only — never note content. The columns
     * are plain unsigned integers (not foreign keys) so the audit record
     * survives later deletion of an admin account, identity or note.
     */
    public function up(): void
    {
        Schema::create('doctor_private_note_transfers', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('admin_user_id');
            $table->unsignedBigInteger('source_author_identity_id');
            $table->unsignedBigInteger('destination_author_identity_id');
            $table->json('note_ids');
            $table->unsignedInteger('note_count');
            $table->text('reason');

            $table->timestamps();

            $table->index('admin_user_id');
            $table->index('source_author_identity_id');
            $table->index('destination_author_identity_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('doctor_private_note_transfers');
    }
};
