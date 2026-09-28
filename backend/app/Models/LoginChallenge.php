<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class LoginChallenge extends Model
{
    protected $connection = 'mongodb';

    protected $table = 'login_challenges';

    protected $fillable = ['challenge_hash', 'user_id', 'credential_version', 'otp_hash', 'expires_at', 'resend_at', 'attempts', 'consumed_at', 'delete_at'];

    protected $hidden = ['otp_hash', 'challenge_hash', 'credential_version'];

    protected $casts = ['expires_at' => 'datetime', 'resend_at' => 'datetime', 'consumed_at' => 'datetime', 'delete_at' => 'datetime', 'attempts' => 'integer'];
}
