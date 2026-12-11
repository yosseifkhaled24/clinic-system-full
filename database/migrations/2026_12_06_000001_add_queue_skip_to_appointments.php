<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Queue Skip & Recall — two additive changes to `appointments`:
     *
     *  1. `skipped_at` (nullable timestamp): when the doctor skipped the
     *     patient. NULL for every existing row, NULL again after a
     *     recall — so it records the CURRENT skip cycle without touching
     *     any historical row.
     *  2. `skipped` added to the `status` enum: the reversible doctor
     *     skip state, deliberately distinct from `no_show` (the
     *     permanent reception skip that is never reinserted).
     *
     * SAFETY / DEPLOY NOTES
     * ---------------------
     * - Forward-only widening, same pattern as the D2 payment_method
     *   widening: every existing value keeps its meaning, no row is
     *   rewritten, backfilled, or deleted.
     * - On SQLite the enum is a CHECK constraint; Laravel's native
     *   change() regenerates it. On MySQL it is a real ENUM and change()
     *   issues a MODIFY COLUMN. Neither touches other columns. The
     *   column add and the enum change are two separate Schema::table
     *   calls so SQLite's table rebuild for the CHECK constraint sees
     *   the already-added `skipped_at` column.
     * - The guarded down() refuses to roll back while any live row still
     *   uses `skipped`, rather than silently truncating it.
     */
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->timestamp('skipped_at')->nullable();
        });

        Schema::table('appointments', function (Blueprint $table) {
            $table->enum('status', [
                'pending',
                'arrived',
                'in_progress',
                'completed',
                'cancelled',
                'no_show',
                'skipped',
            ])->default('pending')->change();
        });
    }

    /**
     * Roll back to the original six-value enum, but only when no live row
     * actually uses `skipped`. If any does, throw loudly instead of
     * truncating / invalidating data.
     */
    public function down(): void
    {
        $outOfScope = DB::table('appointments')
            ->where('status', 'skipped')
            ->exists();

        if ($outOfScope) {
            throw new RuntimeException(
                'Cannot roll back the queue-skip migration: appointments rows already '
                . 'use the skipped status. Narrowing the enum would truncate or '
                . 'invalidate them. Keep the widened enum, or migrate those rows first.'
            );
        }

        Schema::table('appointments', function (Blueprint $table) {
            $table->enum('status', [
                'pending',
                'arrived',
                'in_progress',
                'completed',
                'cancelled',
                'no_show',
            ])->default('pending')->change();
        });

        Schema::table('appointments', function (Blueprint $table) {
            $table->dropColumn('skipped_at');
        });
    }
};
