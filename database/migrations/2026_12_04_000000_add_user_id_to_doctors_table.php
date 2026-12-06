<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Link a Doctor directory record to an optional login account.
     *
     * The column is nullable (a doctor may exist without a login) and
     * unique (one account can act for at most one doctor, and one doctor
     * has at most one account). Deleting the user clears the link but
     * never deletes the doctor record.
     */
    public function up(): void
    {
        Schema::table('doctors', function (Blueprint $table) {
            $table->foreignId('user_id')
                ->nullable()
                ->unique()
                ->after('id')
                ->constrained('users')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migration.
     *
     * The statement ORDER differs per engine:
     *
     *  - SQLite cannot drop a foreign key by name, but Laravel's
     *    `dropForeign()` triggers its documented table-rebuild path, which
     *    recreates the table without that constraint. The unique index
     *    must be dropped BEFORE that rebuild so the rebuilt table does not
     *    recreate an index that still references user_id. The native
     *    DROP COLUMN then succeeds.
     *  - MySQL/MariaDB require the opposite: the foreign key owns an index
     *    on user_id, so it must be dropped before the unique index and the
     *    column.
     *
     * Each statement is a separate Schema::table() call so no engine sees
     * a mixed blueprint it cannot compile.
     */
    public function down(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'sqlite') {
            Schema::table('doctors', function (Blueprint $table) {
                $table->dropUnique(['user_id']);
            });

            // Triggers Laravel's SQLite table-rebuild path, removing the
            // foreign key that SQLite cannot drop by name.
            Schema::table('doctors', function (Blueprint $table) {
                $table->dropForeign(['user_id']);
            });
        } else {
            Schema::table('doctors', function (Blueprint $table) {
                $table->dropForeign(['user_id']);
            });

            Schema::table('doctors', function (Blueprint $table) {
                $table->dropUnique(['user_id']);
            });
        }

        Schema::table('doctors', function (Blueprint $table) {
            $table->dropColumn('user_id');
        });
    }
};
