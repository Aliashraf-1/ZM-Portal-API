<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = ['name', 'email', 'password', 'role', 'selected_role_id'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function trainingProgress()
    {
        return $this->hasMany(TrainingProgress::class);
    }

    public function applications()
    {
        return $this->hasMany(PortalApplication::class);
    }

    /**
     * The role the learner picked after login. Access to modules/sections is filtered by it.
     */
    public function selectedRole()
    {
        return $this->belongsTo(TrainingRole::class, 'selected_role_id');
    }

    /**
     * All roles available to this learner. A user may be granted multiple roles; they pick one
     * at login. Admins bypass role filtering entirely.
     */
    public function roles()
    {
        return $this->belongsToMany(TrainingRole::class, 'training_role_user', 'user_id', 'role_id')
            ->withTimestamps();
    }
}
