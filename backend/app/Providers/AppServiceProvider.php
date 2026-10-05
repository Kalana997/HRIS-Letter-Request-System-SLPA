<?php

namespace App\Providers;

use App\Models\PersonalAccessToken;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        foreach (['admin-password-forgot', 'admin-password-reset', 'employee-password-forgot', 'employee-password-reset'] as $name) {
            RateLimiter::for($name, function (Request $request) use ($name): array {
                $email = $request->input('email');
                $key = hash('sha256', is_string($email) ? mb_strtolower(trim($email)) : '');
                $response = fn () => response()->json(['message' => 'Please wait before trying this password reset request again.'], 429);

                return str_ends_with($name, '-forgot')
                    ? [Limit::perMinute(1)->by($name.':email:'.$key)->response($response),
                        Limit::perMinutes(15, 3)->by($name.':email-window:'.$key)->response($response),
                        Limit::perMinutes(15, 20)->by($name.':ip:'.$request->ip())->response($response)]
                    : [Limit::perMinute(10)->by($name.':email:'.$key)->response($response),
                        Limit::perMinute(20)->by($name.':ip:'.$request->ip())->response($response)];
            });
        }
        foreach (['login' => 5, 'otp-verify' => 10, 'otp-resend' => 5, 'verification-resend' => 3] as $name => $limit) {
            RateLimiter::for($name, function (Request $request) use ($name, $limit): array {
                $value = $request->input('employee_number', $request->input('emp_no', $request->input('email', $request->input('challenge_id', ''))));
                $identity = hash('sha256', is_string($value) ? mb_strtolower(trim($value)) : '');

                return [
                    Limit::perMinute($limit)->by($name.':'.$identity.'|'.$request->ip()),
                    Limit::perMinute(30)->by($name.':ip:'.$request->ip()),
                ];
            });
        }
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);
    }
}
