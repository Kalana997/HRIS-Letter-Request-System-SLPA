<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class Employee extends Model
{
    protected $connection = 'mongodb';

    protected $collection = 'employees';

    protected $fillable = [
        'emp_no',
        'gender',
        'service_no',
        'full_name',
        'designation',
        'employee_category',
        'requested_letter_variant',
        'preferred_letter_language',
        'salary_scale',
        'division',
        'appointment_date',
        'retirement_date',
        'hr_active',
        'payroll_active',
        'nic',
        'full_name_si',
        'designation_si',
        'english_pronoun',
        'sinhala_honorific',
        'executive_grade',
        'epf_no',
        'profile_photo_path',
    ];

    protected $casts = [
        'appointment_date' => 'date',
        'retirement_date' => 'date',
        'hr_active' => 'boolean',
        'payroll_active' => 'boolean',
    ];
}
