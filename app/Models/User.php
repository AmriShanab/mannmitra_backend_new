<?php

// app/Models/User.php
namespace App\Models;

// ... other imports
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        // Add these lines below:
        'anonymous_id',
        'role',
        'language',
        'fcmToken',
        'last_active_at',
        'is_paid',
        'phone',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'id', // Good practice to hide the internal auto-increment ID
        // The device token also identifies the anonymous user at /sessions/start, so treat it as a secret.
        'fcmToken',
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
            'last_active_at' => 'datetime', // Cast this too
        ];
    }

    public function sessions()
    {
        return $this->hasMany(Session::class);
    }

    public function moodEntries()
    {
        return $this->hasMany(MoodEntry::class);
    }

    public function appointments()
    {
        return $this->hasMany(Appointment::class);
    }

    public function crisisAlerts()
    {
        return $this->hasManyThrough(CrisisAlert::class, Session::class, 'user_id', 'session_id');
    }
}
