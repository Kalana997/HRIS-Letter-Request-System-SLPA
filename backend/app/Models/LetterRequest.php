<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class LetterRequest extends Model
{
    protected $connection = 'mongodb';

    protected $table = 'letter_requests';

    protected $fillable = [
        'tracking_id',
        'employee_id',
        'requested_letters',
        'request_data',
        'recipient_selections',
        'status',
        'submitted_at',
        'reviewed_by',
        'reviewed_at',
        'rejection_reason',
        'final_generation_id',
    ];

    protected $casts = [
        'requested_letters' => 'array',
        'request_data' => 'array',
        'recipient_selections' => 'array',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    public function employee()
    {
        return $this->belongsTo(Employee::class, 'employee_id', 'id');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by', 'id');
    }
}
