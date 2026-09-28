<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class ApiToken extends Model
{
    protected $connection = 'mongodb';

    protected $table = 'api_tokens';

    protected $fillable = [
        'user_id',
        'name',
        'token_hash',
        'last_used_at',
        'expires_at',
        'password_reset_version',
    ];

    protected $hidden = [
        'token_hash',
        'password_reset_version',
    ];

    protected $casts = [
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }
}
