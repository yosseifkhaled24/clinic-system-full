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
     *
     * INDEX NAMES — why they are explicit and short
     * --------------------------------------------
     * MySQL caps identifier names at 64 characters. The auto-generated name
     * for the destination index
     * (`doctor_private_note_transfers_destination_author_identity_id_index`)
     * is 66 characters, so the original run created the table plus the first
     * two indexes and then FAILED on the third. This version therefore:
     *
     *  - creates the table when it is missing (fresh databases) with the
     *    three explicitly shortened `dpnt_*` indexes inline;
     *  - is safe on the partially-migrated database left behind by that
     *    failure: for each column it checks `Schema::hasIndex()` BY COLUMNS
     *    (not by name), so an index already created under the old long
     *    default name is recognised and never duplicated;
     *  - uses only the driver-aware Schema API — no `information_schema`
     *    or other engine-specific SQL — so it also runs on the in-memory
     *    SQLite used by the test suite.
     */
    public function up(): void
    {
        $table = 'doctor_private_note_transfers';

        $indexes = [
            'admin_user_id' => 'dpnt_admin_idx',
            'source_author_identity_id' => 'dpnt_source_author_idx',
            'destination_author_identity_id' => 'dpnt_dest_author_idx',
        ];

        if (! Schema::hasTable($table)) {
            Schema::create($table, function (Blueprint $t) use ($indexes) {
                $t->id();
                $t->unsignedBigInteger('admin_user_id');
                $t->unsignedBigInteger('source_author_identity_id');
                $t->unsignedBigInteger('destination_author_identity_id');
                $t->json('note_ids');
                $t->unsignedInteger('note_count');
                $t->text('reason');
                $t->timestamps();

                foreach ($indexes as $column => $indexName) {
                    $t->index($column, $indexName);
                }
            });

            return;
        }

        // Table already exists: either this migration previously failed
        // after creating it, or it was created by an earlier version.
        // Add only the indexes that are genuinely missing.
        foreach ($indexes as $column => $indexName) {
            if (Schema::hasIndex($table, [$column])) {
                continue;
            }

            Schema::table($table, function (Blueprint $t) use ($column, $indexName) {
                $t->index($column, $indexName);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('doctor_private_note_transfers');
    }
};
