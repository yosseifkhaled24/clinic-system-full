<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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

    /**
     * The admin who executed the transfer. Nullable lookup only — the
     * column is a plain integer so the audit survives account deletion.
     */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_user_id');
    }

    /**
     * The assignment the notes were owned by before the transfer.
     */
    public function sourceIdentity(): BelongsTo
    {
        return $this->belongsTo(DoctorAuthorIdentity::class, 'source_author_identity_id');
    }

    /**
     * The assignment that owns the notes after the transfer.
     */
    public function destinationIdentity(): BelongsTo
    {
        return $this->belongsTo(DoctorAuthorIdentity::class, 'destination_author_identity_id');
    }
}
