<?php

use App\Http\Middleware\ApiTokenAuth;
use App\Http\Middleware\RoleMiddleware;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'auth.token' => ApiTokenAuth::class,
            'role' => RoleMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['password', 'password_confirmation', 'otp', 'challenge_id', 'reset_token']);
        $exceptions->respond(function (Response $response) {
            $payload = json_decode($response->getContent(), true);
            if (request()->is('api/*') && $response->getStatusCode() >= 500 && is_array($payload) && (isset($payload['exception']) || isset($payload['trace']))) {
                return response()->json(['message' => 'The service is temporarily unavailable. Please try again later.'], $response->getStatusCode());
            }

            return $response;
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
