<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A stable author identity for ONE Doctor-account assignment.
 *
 * A Doctor directory record can outlive several login accounts. Each time a
 * new account is linked, a new identity is created, so historical notes stay
 * owned by the identity that existed when they were written. Account or
 * directory deletion archives the identity (user_id / doctor_id become null)
 * but never deletes it and never moves its notes.
 */
class DoctorAuthorIdentity extends Model
{
    protected $table = 'doctor_author_identities';

    protected $fillable = [
        'doctor_id',
        'user_id',
    ];

    /**
     * The Doctor directory record this assignment belonged to. Null when the
     * directory record was deleted.
     */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    /**
     * The login account this assignment belonged to. Null when the account
     * was deleted. Null identities are archived and never match a live user.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function notes(): HasMany
    {
        return $this->hasMany(DoctorPrivateNote::class, 'author_identity_id');
    }
}
