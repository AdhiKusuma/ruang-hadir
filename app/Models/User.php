<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'employee_id',
        'name',
        'department',
        'branch',
        'office_id',
        'role',
        'password',
        'legacy_pin_hash',
        'active',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'legacy_pin_hash',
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
            'active' => 'boolean',
            'password' => 'hashed',
        ];
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isEmployee(): bool
    {
        return $this->role === 'employee';
    }

    public function attendanceRequests()
    {
        return $this->hasMany(AttendanceRequest::class, 'employee_id', 'employee_id');
    }

    public function assignedOffice()
    {
        return $this->belongsTo(Office::class, 'office_id');
    }

    public function allowedOffices()
    {
        return $this->belongsToMany(Office::class, 'employee_office_accesses');
    }

    public function passkeys()
    {
        return $this->hasMany(PasskeyCredential::class);
    }

    public function faceProfile()
    {
        return $this->hasOne(FaceProfile::class);
    }
}
