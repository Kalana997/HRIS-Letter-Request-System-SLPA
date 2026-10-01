<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use MongoDB\BSON\Regex;
use Symfony\Component\HttpKernel\Exception\HttpException;

class EmailVerificationService
{
    public function __construct(private PortalMailService $mail) {}

    public function credentials(Request $request): User
    {
        $request->merge(['email' => is_string($request->input('email')) ? mb_strtolower(trim($request->input('email'))) : $request->input('email')]);
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:254'], 'password' => ['required', 'string', 'max:128']]);
        $user = User::where('email', new Regex('^'.preg_quote($data['email'], '/').'$', 'i'))->first();
        if (! $user) {
            Hash::make('unmatched-login-password');
        }
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            AuditService::log($request, 'LOGIN_FAILED');
            throw ValidationException::withMessages(['email' => ['Invalid email or password.']]);
        }

        return $user;
    }

    public function send(User $user): bool
    {
        if ($user->email_verified_at !== null) {
            return false;
        }
        $sentAt = now();
        $locked = User::whereKey($user->id)->whereNull('email_verified_at')
            ->where(function ($query) {
                $query->whereNull('verification_sent_at')->orWhere('verification_sent_at', '<=', now()->subMinute());
            })
            ->update(['verification_sent_at' => $sentAt]);
        if ($locked !== 1) {
            abort(429, 'Please wait 60 seconds before requesting another verification email.');
        }
        $url = URL::temporarySignedRoute('email.verify', now()->addHour(), ['id' => (string) $user->id, 'hash' => sha1($user->email)], absolute: false);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $link = rtrim(config('portal.frontend_url'), '/').'/verify-email?'.http_build_query([
            'id' => (string) $user->id, 'hash' => sha1($user->email), ...$query,
        ]);
        try {
            $this->mail->send($user, 'verify', ['name' => $user->employee?->full_name ?? 'there', 'url' => $link, 'ownership_only' => $user->role === 'employee']);
        } catch (HttpException $exception) {
            User::whereKey($user->id)->where('verification_sent_at', $sentAt)->update(['verification_sent_at' => null]);
            throw $exception;
        }

        return true;
    }
}
