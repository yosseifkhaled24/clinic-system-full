<?php

namespace App\Models;


// SEC-03: the MustVerifyEmail contract is implemented EXPLICITLY so the
// verification flow no longer depends on the trait silently inherited
// from Illuminate\Foundation\Auth\User. Registration never issues a
// token until the address is confirmed.
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Laravel\Sanctum\HasApiTokens;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements MustVerifyEmail
{
    public const ROLE_ADMIN = 'admin';

    public const ROLE_DOCTOR = 'doctor';

    public const ROLE_PATIENT = 'patient';

    /**
     * Accounts created before the canonical patient role was introduced
     * were stored as 'user'. They remain valid patient accounts.
     */
    public const ROLE_LEGACY_USER = 'user';

    /** @use HasFactory<UserFactory> */
   use HasApiTokens, HasFactory, Notifiable;    

    /**
     * The attributes that are mass assignable.
     *
     * SEC-10: `role` is intentionally NOT mass assignable. Role assignment
     * happens only through explicit server-side code (registration pins
     * 'user'; administrators are provisioned solely by `php artisan
     * app:admin`), so no request payload — registration, profile
     * update, or any future form request that accidentally spreads
     * validated data — can escalate a role.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'phone',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * The canonical application roles. 'user' is intentionally not part
     * of this list; it is only accepted as a legacy patient value.
     *
     * @return list<string>
     */
    public static function roles(): array
    {
        return [
            self::ROLE_ADMIN,
            self::ROLE_DOCTOR,
            self::ROLE_PATIENT,
        ];
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    public function isDoctor(): bool
    {
        return $this->role === self::ROLE_DOCTOR;
    }

    public function isPatient(): bool
    {
        return $this->role === self::ROLE_PATIENT
            || $this->role === self::ROLE_LEGACY_USER;
    }

    public function hasRole(string ...$roles): bool
    {
        return in_array($this->role, $roles, true);
    }

    /**
     * A doctor account is only usable for doctor-scoped endpoints once it
     * is linked to a Doctor directory record.
     */
    public function hasLinkedDoctor(): bool
    {
        return $this->isDoctor() && $this->doctor()->exists();
    }

    public function appointments()
    {
        return $this->hasMany(Appointment::class);
    }
    
    public function reviews()
    {
     return $this->hasMany(Review::class);
    }
    public function patient()
    {
     return $this->hasOne(Patient::class);
    }

    /**
     * The Doctor directory record this account may act as. The unique
     * doctors.user_id index guarantees at most one record per account.
     */
    public function doctor(): HasOne
    {
        return $this->hasOne(Doctor::class);
    }

}