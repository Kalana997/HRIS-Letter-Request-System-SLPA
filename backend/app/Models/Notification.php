<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class Notification extends Model
{
    protected $connection = 'mongodb';

    protected $table = 'notifications';

    protected $fillable = [
        'user_id',
        'event_key',
        'letter_request_id',
        'account_user_id',
        'account_revision',
        'type',
        'title',
        'message',
        'is_read',
        'read_at',
    ];

    protected $casts = [
        'user_id' => 'string',
        'letter_request_id' => 'string',
        'account_user_id' => 'string',
        'is_read' => 'boolean',
        'read_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public function letterRequest()
    {
        return $this->belongsTo(LetterRequest::class, 'letter_request_id', 'id');
    }
}
