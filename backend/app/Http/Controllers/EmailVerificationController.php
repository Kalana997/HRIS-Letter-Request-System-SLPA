<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuditService;
use App\Services\EmailVerificationService;
use App\Services\EmployeeAccountReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmailVerificationController extends Controller
{
    public function verify(Request $request, string $id, string $hash, EmployeeAccountReviewService $accounts): JsonResponse
    {
        abort_unless(preg_match('/^[a-f0-9]{24}$/', $id), 403, 'Invalid verification link.');
        $user = User::find($id);
        abort_unless($user && hash_equals(sha1($user->email), $hash), 403, 'Invalid verification link.');
        $changed = User::whereKey($user->id)->where('email', $user->email)->whereNull('email_verified_at')->update(['email_verified_at' => now()]);
        if ($changed === 1) {
            $request->setUserResolver(fn () => $user);
            AuditService::log($request, 'EMAIL_VERIFIED', 'user', $user->id);
        }
        if ($user->role === 'employee' && $user->approval_status === 'pending') {
            $accounts->notifyAdmins($user);
        }

        return response()->json(['message' => 'Your email has been verified for password recovery and email notifications.'])->header('Cache-Control', 'no-store');
    }

    public function resend(Request $request, EmailVerificationService $verification): JsonResponse
    {
        $user = $verification->credentials($request);
        $verification->send($user);

        return response()->json(['message' => 'If verification is required, a verification link has been sent.'])->header('Cache-Control', 'no-store');
    }
}
