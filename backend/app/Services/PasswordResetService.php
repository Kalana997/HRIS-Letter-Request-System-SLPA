<?php

namespace App\Services;

use App\Models\ApiToken;
use App\Models\LoginChallenge;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use MongoDB\BSON\Regex;
use Throwable;

use function Illuminate\Support\defer;

abstract class PasswordResetService
{
    protected const ROLE = 'admin';

    protected const LABEL = 'Administrator';

    protected const AUDIT_PREFIX = 'ADMIN';

    public const SUCCESS_MESSAGE = 'Your SLPA Login Password has been reset successfully. Please sign in again.';

    public function __construct(private PortalMailService $mail) {}

    public function requestLink(Request $request): void
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:254']]);
        $user = $this->account($data['email']);
        if (! $user) {
            return;
        }
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $changed = User::whereKey($user->id)->where('password', $user->getRawOriginal('password'))
            ->where('role', static::ROLE)->where('email', $user->email)
            ->where('is_active', $user->is_active)->where('approval_status', $user->approval_status)
            ->where(function ($query) {
                $query->whereNull('password_reset_sent_at')->orWhere('password_reset_sent_at', '<=', now()->subMinute());
            })->update(['password_reset_hash' => $hash, 'password_reset_expires_at' => now()->addMinutes(15), 'password_reset_sent_at' => now()]);
        if ($changed !== 1) {
            return;
        }
        AuditService::log($request, static::AUDIT_PREFIX.'_PASSWORD_RESET_REQUESTED', 'user', $user->id);
        $url = rtrim(config('portal.frontend_url'), '/').'/'.static::ROLE.'/reset-password#'.http_build_query(['token' => $token, 'email' => $user->email]);
        defer(function () use ($user, $hash, $url): void {
            try {
                $current = User::whereKey($user->id)->where('role', static::ROLE)
                    ->where('password_reset_hash', $hash)->where('password_reset_expires_at', '>', now())->first();
                if ($current && $this->eligible($current)) {
                    $this->mail->send($current, static::ROLE.'_password_reset', ['name' => static::LABEL, 'url' => $url]);
                }
            } catch (Throwable $exception) {
                User::whereKey($user->id)->where('password_reset_hash', $hash)->update(['password_reset_hash' => null, 'password_reset_expires_at' => null]);
                Log::warning(static::LABEL.' password reset email delivery failed.', ['exception_class' => $exception::class]);
            }
        });
    }

    public function reset(Request $request): void
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:254'],
            'reset_token' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'password' => ['required', 'string', 'min:12', 'max:128', 'confirmed'],
        ]);
        $user = $this->account($data['email']);
        $hash = hash('sha256', $data['reset_token']);
        if (! $user || ! is_string($user->password_reset_hash) || ! hash_equals($user->password_reset_hash, $hash)
            || ! $user->password_reset_expires_at || $user->password_reset_expires_at->isPast()) {
            $this->invalid();
        }
        $changed = User::whereKey($user->id)->where('role', static::ROLE)
            ->where('email', $user->email)->where('is_active', $user->is_active)->where('approval_status', $user->approval_status)
            ->where('password', $user->getRawOriginal('password'))->where('password_reset_hash', $hash)
            ->where('password_reset_expires_at', '>', now())->update([
                'password' => Hash::make($data['password']), 'password_reset_version' => bin2hex(random_bytes(32)),
                'password_reset_hash' => null, 'password_reset_expires_at' => null, 'password_reset_sent_at' => null,
                'otp_generation_at' => null,
            ]);
        if ($changed !== 1) {
            $this->invalid();
        }
        ApiToken::where('user_id', (string) $user->id)->delete();
        LoginChallenge::where('user_id', (string) $user->id)->whereNull('consumed_at')->update(['consumed_at' => now(), 'otp_hash' => null]);
        RateLimiter::clear('otp-generation:'.$user->id);
        $request->setUserResolver(fn () => $user);
        AuditService::log($request, static::AUDIT_PREFIX.'_PASSWORD_RESET_COMPLETED', 'user', $user->id);
    }

    private function account(string $email): ?User
    {
        $user = User::where('role', static::ROLE)
            ->where('email', new Regex('^'.preg_quote(mb_strtolower(trim($email)), '/').'$', 'i'))->first();

        return $user && $this->eligible($user) ? $user : null;
    }

    protected function eligible(User $user): bool
    {
        return $user->is_active && $user->hasApprovedAccount();
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['reset_token' => ['This password reset link is invalid or has expired. Request a new link.']]);
    }
}
