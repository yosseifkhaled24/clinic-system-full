<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A private clinical note authored by one Doctor directory record.
 *
 * The table is intentionally independent of `appointments.notes`:
 * appointment notes are part of the general appointment payload, whereas
 * these notes are doctor-private and are never serialized by any
 * appointment/patient/queue/export path.
 *
 * Only `content` is mass assignable. Author and visit context are always
 * derived server-side, so a client can never change ownership.
 */
class DoctorPrivateNote extends Model
{
    protected $table = 'doctor_private_notes';

    protected $fillable = [
        'content',
    ];

    protected $casts = [
        'appointment_date' => 'date',
    ];

    /**
     * The immutable author/ownership identity of the account assignment that
     * created the note. Changed ONLY by the explicit admin transfer
     * operation; account relinking never touches it.
     */
    public function authorIdentity(): BelongsTo
    {
        return $this->belongsTo(DoctorAuthorIdentity::class, 'author_identity_id');
    }

    /**
     * The author. May be null only when the Doctor directory record itself
     * was deleted; the immutable doctor_name snapshot keeps the note
     * attributable and it is never reassigned.
     */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    /**
     * The original visit. Null after the appointment is deleted; the
     * appointment_date / appointment_queue_number snapshots remain.
     */
    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }
}
