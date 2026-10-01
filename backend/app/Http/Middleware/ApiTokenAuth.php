<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ApiTokenAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $plainTextToken = $request->bearerToken();

        if (! $plainTextToken) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $apiToken = ApiToken::where(
            'token_hash',
            hash('sha256', $plainTextToken)
        )->first();

        if (! $apiToken) {
            return response()->json([
                'message' => 'Invalid token.',
            ], 401);
        }

        if ($apiToken->expires_at && $apiToken->expires_at->isPast()) {
            $apiToken->delete();

            return response()->json([
                'message' => 'Token expired.',
            ], 401);
        }

        $user = $apiToken->user;

        if (! $user || ! $user->canSignIn()) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if ($user->password_reset_version !== null && ! hash_equals((string) $user->password_reset_version, (string) $apiToken->password_reset_version)) {
            $apiToken->delete();

            return response()->json(['message' => 'Your session has expired. Please sign in again.'], 401);
        }

        $apiToken->last_used_at = now();
        $apiToken->save();

        $request->setUserResolver(function () use ($user) {
            return $user;
        });

        $request->attributes->set('api_token', $apiToken);

        return $next($request);
    }
}
