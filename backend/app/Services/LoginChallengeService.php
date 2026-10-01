<?php

namespace App\Services;

use App\Models\ApiToken;
use App\Models\LoginChallenge;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class LoginChallengeService
{
    public function __construct(private PortalMailService $mail) {}

    public function eligible(User $user): void
    {
        if ($user->role === 'employee') {
            abort_if($user->approval_status === 'rejected', 403, 'Your employee account request was rejected. Please check your application status.');
            abort_unless($user->hasApprovedAccount(), 403, 'Your employee account is awaiting Administrator approval.');
            abort_unless($user->is_active, 403, 'Your employee account is not active.');

            return;
        }
        if ($user->role === 'admin' && $user->email_verified_at === null) {
            abort(403, 'Please verify your email.');
        }
        if (! $user->hasApprovedAccount()) {
            abort(403, 'Your account is awaiting administrator approval.');
        }
        abort_unless($user->is_active, 403, 'Your account is inactive.');
    }

    public function create(Request $request, User $user): array
    {
        $this->eligible($user);
        $key = 'otp-generation:'.$user->id;
        abort_if(RateLimiter::tooManyAttempts($key, 1), 429, 'Please wait before requesting another verification code.');
        $reserved = User::whereKey($user->id)->where(function ($query) {
            $query->whereNull('otp_generation_at')->orWhere('otp_generation_at', '<=', now()->subMinute());
        })->update(['otp_generation_at' => now()]);
        abort_unless($reserved === 1, 429, 'Please wait before requesting another verification code.');
        RateLimiter::hit($key, 60);
        $request->setUserResolver(fn () => $user);
        AuditService::log($request, 'LOGIN_PASSWORD_VERIFIED', 'user', $user->id);
        $secret = bin2hex(random_bytes(32));
        $code = sprintf('%06d', random_int(0, 999999));
        LoginChallenge::where('user_id', (string) $user->id)->whereNull('consumed_at')->update(['consumed_at' => now(), 'otp_hash' => null]);
        $challenge = LoginChallenge::create([
            'challenge_hash' => hash('sha256', $secret), 'user_id' => (string) $user->id,
            'credential_version' => $this->version($user), 'otp_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(5), 'resend_at' => now()->addMinute(), 'attempts' => 0,
            'consumed_at' => null, 'delete_at' => now()->addDay(),
        ]);
        try {
            $this->mail->send($user, 'otp', ['name' => $user->employee?->full_name ?? 'there', 'code' => $code]);
            AuditService::log($request, 'LOGIN_OTP_SENT', 'user', $user->id);
        } catch (Throwable $exception) {
            $challenge->delete();
            throw $exception;
        }

        return $this->response($challenge, $secret, $user->email);
    }

    public function verify(Request $request): array
    {
        $data = $request->validate(['challenge_id' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'], 'otp' => ['required', 'string', 'regex:/^[0-9]{6}$/']]);
        $challenge = $this->find($data['challenge_id']);
        $user = $this->user($challenge);
        $request->setUserResolver(fn () => $user);
        $reserved = $this->pending($challenge)->where('attempts', '<', 5)->increment('attempts');
        if ($reserved !== 1) {
            $this->invalid($request, 'Verification is no longer available. Please sign in again.');
        }
        if (! Hash::check($data['otp'], $challenge->otp_hash)) {
            $exhausted = $challenge->fresh()->attempts >= 5;
            $this->invalid($request, $exhausted ? 'Too many verification attempts. Please sign in again.' : 'Invalid verification code.');
        }
        $consumed = $this->pending($challenge)->update(['consumed_at' => now(), 'otp_hash' => null]);
        if ($consumed !== 1) {
            $this->invalid($request, 'Verification is no longer available. Please sign in again.');
        }
        $user->refresh();
        $this->eligible($user);
        abort_unless(hash_equals($challenge->credential_version, $this->version($user)), 422, 'Account details changed. Please sign in again.');
        AuditService::log($request, 'LOGIN_OTP_VERIFIED', 'user', $user->id);

        return $this->issueToken($request, $user);
    }

    public function issueToken(Request $request, User $user): array
    {
        $this->eligible($user);
        $request->setUserResolver(fn () => $user);
        $plain = Str::random(64);
        $token = ApiToken::create(['user_id' => $user->id, 'name' => 'slpa-web', 'token_hash' => hash('sha256', $plain), 'expires_at' => now()->addHours(8), 'last_used_at' => null, 'password_reset_version' => $user->password_reset_version]);
        try {
            AuditService::log($request, 'TOKEN_ISSUED', 'user', $user->id, ['role' => $user->role]);
            $user->last_login_at = now();
            $user->save();
        } catch (Throwable $exception) {
            $token->delete();
            throw $exception;
        }

        return ['message' => 'Login successful.', 'token' => $plain, 'user' => $user->sessionData()];
    }

    public function resend(Request $request): array
    {
        $data = $request->validate(['challenge_id' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/']]);
        $challenge = $this->find($data['challenge_id'], true);
        $user = $this->user($challenge);
        abort_if($challenge->resend_at->isFuture(), 429, 'Please wait 60 seconds before requesting another code.');
        do {
            $code = sprintf('%06d', random_int(0, 999999));
        } while (Hash::check($code, $challenge->otp_hash));
        $hash = Hash::make($code);
        $changed = LoginChallenge::whereKey($challenge->id)->whereNull('consumed_at')->where('otp_hash', $challenge->otp_hash)
            ->where('attempts', '<', 5)->where('resend_at', '<=', now())->update([
                'otp_hash' => $hash, 'expires_at' => now()->addMinutes(5), 'resend_at' => now()->addMinute(),
            ]);
        abort_unless($changed === 1, 409, 'This verification changed. Please sign in again.');
        $request->setUserResolver(fn () => $user);
        try {
            $this->mail->send($user, 'otp', ['name' => $user->employee?->full_name ?? 'there', 'code' => $code]);
            AuditService::log($request, 'LOGIN_OTP_SENT', 'user', $user->id, ['resend' => true]);
        } catch (Throwable $exception) {
            LoginChallenge::whereKey($challenge->id)->where('otp_hash', $hash)->update(['consumed_at' => now(), 'otp_hash' => null]);
            throw $exception;
        }

        return $this->response($challenge->refresh(), $data['challenge_id'], $user->email);
    }

    private function find(string $secret, bool $resend = false): LoginChallenge
    {
        $challenge = LoginChallenge::where('challenge_hash', hash('sha256', $secret))->first();
        abort_unless($challenge && ! $challenge->consumed_at, 422, 'Verification is no longer available. Please sign in again.');
        abort_if($challenge->attempts >= 5, 422, 'Too many verification attempts. Please sign in again.');
        abort_if($challenge->created_at->addMinutes(15)->isPast(), 422, 'Verification expired. Please sign in again.');
        abort_if(! $resend && $challenge->expires_at->lessThanOrEqualTo(now()), 422, 'Verification code expired.');

        return $challenge;
    }

    private function user(LoginChallenge $challenge): User
    {
        $user = User::find($challenge->user_id);
        abort_unless($user, 422, 'Verification is no longer available. Please sign in again.');
        $this->eligible($user);
        abort_unless(hash_equals($challenge->credential_version, $this->version($user)), 422, 'Account details changed. Please sign in again.');

        return $user;
    }

    private function pending(LoginChallenge $challenge): Builder
    {
        return LoginChallenge::whereKey($challenge->id)->whereNull('consumed_at')->where('otp_hash', $challenge->otp_hash)->where('expires_at', '>', now());
    }

    private function version(User $user): string
    {
        return hash('sha256', $user->password.'|'.$user->email.'|'.$user->role);
    }

    private function response(LoginChallenge $challenge, string $secret, string $email): array
    {
        [$local, $domain] = explode('@', $email, 2);
        $masked = mb_substr($local, 0, min(2, mb_strlen($local))).'****@'.$domain;

        return ['masked_email' => $masked, 'message' => 'Verification code sent to your email.', 'challenge_id' => $secret,
            'expires_at' => $challenge->expires_at->toIso8601String(), 'resend_at' => $challenge->resend_at->toIso8601String()];
    }

    private function invalid(Request $request, string $message): never
    {
        throw ValidationException::withMessages(['otp' => [$message]]);
    }
}
