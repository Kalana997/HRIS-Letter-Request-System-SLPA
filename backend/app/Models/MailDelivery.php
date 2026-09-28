<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class MailDelivery extends Model
{
    protected $connection = 'mongodb';

    protected $table = 'mail_deliveries';

    protected $fillable = ['delivery_key', 'user_id', 'kind', 'details', 'sent_at', 'retry_at', 'attempts', 'lease_until'];

    protected $hidden = ['details'];

    protected $casts = ['details' => 'array', 'sent_at' => 'datetime', 'retry_at' => 'datetime', 'lease_until' => 'datetime', 'attempts' => 'integer'];
}
