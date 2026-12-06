<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Append-only audit record for an explicit admin transfer.
 *
 * Identifier-only by design: note content must never be copied into the
 * audit trail or returned by the transfer API.
 */
class DoctorPrivateNoteTransfer extends Model
{
    protected $table = 'doctor_private_note_transfers';

    protected $fillable = [
        'admin_user_id',
        'source_author_identity_id',
        'destination_author_identity_id',
        'note_ids',
        'note_count',
        'reason',
    ];

    protected $casts = [
        'note_ids' => 'array',
        'note_count' => 'integer',
    ];
}
