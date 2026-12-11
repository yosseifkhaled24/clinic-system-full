<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Appointment extends Model
{
    use HasFactory;

 protected $fillable = [
    'patient_id',
    'user_id',
    'doctor_id',
    'service_id',

    'appointment_date',
    'queue_number',

    'service_price',
    'payment_status',
    'payment_method',
    'paid_at',

    'status',
    'skipped_at',
    'notes',
    'needs_investigation',
];

    protected $casts = [
    'appointment_date' => 'date',
    'paid_at' => 'datetime',
    'skipped_at' => 'datetime',
    'service_price' => 'decimal:2',
    'needs_investigation' => 'boolean',
];

    /**
     * Statuses that still hold daily capacity or block a same-day rebooking.
     * Cancelled and no-show appointments release their slot (D1) but their
     * queue numbers are never recycled. A SKIPPED row (Queue Skip &
     * Recall) still occupies the slot: the patient left the current turn
     * but remains recallable into today's queue, so the booking must not
     * be reissued underneath them.
     */
    public const ACTIVE_STATUSES = ['pending', 'arrived', 'in_progress', 'completed', 'skipped'];

    /**
     * SEC-06: the ONLY statuses that may enter online checkout (approved
     * eligible set: pending / arrived / in_progress). Cancelled and
     * no-show bookings must never collect money, and completed visits
     * are settled through the admin cash flow — not a new Stripe session.
     */
    public const PAYABLE_STATUSES = ['pending', 'arrived', 'in_progress'];

    public function scopeActive($query)
    {
        return $query->whereIn('status', self::ACTIVE_STATUSES);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }

    public function doctor()
    {
        return $this->belongsTo(Doctor::class);
    }

    public function service()
    {
        return $this->belongsTo(Service::class);
    }

    public function review()
    {
        return $this->hasOne(Review::class);
    }
}