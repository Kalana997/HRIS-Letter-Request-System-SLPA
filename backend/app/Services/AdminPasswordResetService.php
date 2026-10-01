<?php

namespace App\Services;

class AdminPasswordResetService extends PasswordResetService
{
    public const REQUEST_MESSAGE = 'If an Administrator account exists for this email, a password reset link has been sent.';
}
