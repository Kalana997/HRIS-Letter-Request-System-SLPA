<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class LetterTemplate extends Model
{
    protected $connection = 'mongodb';

    protected $table = 'letter_templates';

    protected $fillable = [
        'template_code',
        'template_name',
        'letter_type',
        'language',
        'employee_category',
        'file_name',
        'file_path',
        'version',
        'is_active',
    ];

    protected $casts = [
        'version' => 'integer',
        'is_active' => 'boolean',
        'merge_bindings' => 'array',
        'recipients' => 'array',
        'recipient_override_allowed' => 'boolean',
    ];
}
