<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\User;
use App\Services\AuditService;
use App\Services\EmailVerificationService;
use App\Services\LoginChallengeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\Regex;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AuthController extends Controller
{
    public function login(Request $request, EmailVerificationService $verification, LoginChallengeService $challenges): JsonResponse
    {
        $data = $request->validate(['portal' => ['sometimes', Rule::in(['employee', 'admin'])]]);
        if (($data['portal'] ?? null) === 'employee' || $request->has('employee_number') || $request->has('emp_no')) {
            // Keep emp_no compatible with existing clients; never fall back to email or username.
            if (! $request->has('employee_number') && $request->has('emp_no')) {
                $request->merge(['employee_number' => $request->input('emp_no')]);
            }
            $credentials = $request->validate(['employee_number' => ['required', 'string', 'max:100'], 'password' => ['required', 'string', 'max:128']]);
            $employeeNumber = strtoupper(trim($credentials['employee_number']));
            $employee = Employee::where('emp_no', new Regex('^'.preg_quote($employeeNumber, '/').'$', 'i'))->first();
            $user = $employee ? User::whereIn('employee_id', [(string) $employee->id, new ObjectId((string) $employee->id)])->where('role', 'employee')->first() : null;
            if (! $user) {
                Hash::make('unmatched-login-password');
            }
            if (! $user || ! Hash::check($credentials['password'], $user->password)) {
                AuditService::log($request, 'LOGIN_FAILED');
                throw ValidationException::withMessages(['employee_number' => ['Invalid sign-in details.']]);
            }
        } else {
            $user = $verification->credentials($request);
            abort_unless($user->role === 'admin', 422, 'Please sign in with your Employee Number.');
        }
        abort_if(isset($data['portal']) && $data['portal'] !== $user->role, 403, 'This account does not have access to this portal.');

        $result = $user->role === 'employee'
            ? $challenges->issueToken($request, $user)
            : $challenges->create($request, $user);

        return response()->json($result)->header('Cache-Control', 'no-store');
    }

    public function verifyOtp(Request $request, LoginChallengeService $challenges): JsonResponse
    {
        try {
            $result = $challenges->verify($request);
        } catch (ValidationException|HttpException $exception) {
            AuditService::log($request, 'LOGIN_OTP_FAILED', 'user', $request->user()?->id);
            AuditService::log($request, 'OTP_FAILED', 'user', $request->user()?->id);
            throw $exception;
        }

        return response()->json($result)->header('Cache-Control', 'no-store');
    }

    public function resendOtp(Request $request, LoginChallengeService $challenges): JsonResponse
    {
        return response()->json($challenges->resend($request))->header('Cache-Control', 'no-store');
    }

    public function logout(Request $request): JsonResponse
    {
        AuditService::log($request, 'LOGOUT', 'user', $request->user()?->id);
        $request->attributes->get('api_token')?->delete();

        return response()->json(['message' => 'Logout successful.']);
    }
}
