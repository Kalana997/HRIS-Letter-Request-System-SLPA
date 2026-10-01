<?php

namespace App\Services;

use App\Models\User;

class EmployeePasswordResetService extends PasswordResetService
{
    public const REQUEST_MESSAGE = 'If an Employee account exists for this email, a password reset link has been sent.';

    protected const ROLE = 'employee';

    protected const LABEL = 'Employee';

    protected const AUDIT_PREFIX = 'EMPLOYEE';

    protected function eligible(User $user): bool
    {
        return true;
    }
}
