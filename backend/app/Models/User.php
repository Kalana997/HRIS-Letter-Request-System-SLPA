<?php

namespace App\Models;

use Illuminate\Notifications\Notifiable;
use MongoDB\Laravel\Auth\User as Authenticatable;

class User extends Authenticatable
{
    use Notifiable;

    protected $connection = 'mongodb';

    protected $table = 'users';

    protected $fillable = [
        'name',
        'employee_id',
        'username',
        'email',
        'password',
        'role',
        'is_active',
        'last_login_at',
        'approval_status',
        'reviewed_by',
        'reviewed_at',
        'rejection_reason',
        'account_revision',
        'email_verified_at',
        'verification_sent_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'otp_generation_at',
        'verification_sent_at',
        'password_reset_hash',
        'password_reset_expires_at',
        'password_reset_sent_at',
        'password_reset_version',
    ];

    protected $casts = [
        'password' => 'hashed',
        'is_active' => 'boolean',
        'last_login_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'account_revision' => 'integer',
        'allowed_template_ids' => 'array',
        'email_verified_at' => 'datetime',
        'verification_sent_at' => 'datetime',
        'password_reset_expires_at' => 'datetime',
        'password_reset_sent_at' => 'datetime',
    ];

    public function employee()
    {
        return $this->belongsTo(Employee::class, 'employee_id', 'id');
    }

    public function hasApprovedAccount(): bool
    {
        return ($this->role === 'admin' && in_array($this->approval_status, [null, 'approved'], true))
            || ($this->role === 'employee' && $this->approval_status === 'approved');
    }

    public function setEmailAttribute(mixed $value): void
    {
        $this->attributes['email'] = is_string($value) ? mb_strtolower(trim($value)) : $value;
    }

    public function canSignIn(): bool
    {
        return $this->is_active && $this->hasApprovedAccount()
            && ($this->role === 'employee' || $this->email_verified_at !== null);
    }

    public function sessionData(): array
    {
        return [
            ...$this->only(['id', 'username', 'email', 'role']),
            ...($this->role === 'employee' ? ['employee' => $this->employee?->only(['emp_no', 'full_name'])] : []),
        ];
    }
}
