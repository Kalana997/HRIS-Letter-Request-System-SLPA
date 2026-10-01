<?php

namespace App\Http\Controllers;

use App\Services\AdminPasswordResetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminPasswordResetController extends Controller
{
    public function requestLink(Request $request, AdminPasswordResetService $resets): JsonResponse
    {
        $resets->requestLink($request);

        return response()->json(['message' => AdminPasswordResetService::REQUEST_MESSAGE])->header('Cache-Control', 'no-store, private');
    }

    public function reset(Request $request, AdminPasswordResetService $resets): JsonResponse
    {
        $resets->reset($request);

        return response()->json(['message' => AdminPasswordResetService::SUCCESS_MESSAGE])->header('Cache-Control', 'no-store, private');
    }
}
