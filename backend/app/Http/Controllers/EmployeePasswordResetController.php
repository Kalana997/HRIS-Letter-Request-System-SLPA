<?php

namespace App\Http\Controllers;

use App\Services\EmployeePasswordResetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmployeePasswordResetController extends Controller
{
    public function requestLink(Request $request, EmployeePasswordResetService $resets): JsonResponse
    {
        $resets->requestLink($request);

        return response()->json(['message' => EmployeePasswordResetService::REQUEST_MESSAGE])->header('Cache-Control', 'no-store, private');
    }

    public function reset(Request $request, EmployeePasswordResetService $resets): JsonResponse
    {
        $resets->reset($request);

        return response()->json(['message' => EmployeePasswordResetService::SUCCESS_MESSAGE])->header('Cache-Control', 'no-store, private');
    }
}
