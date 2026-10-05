<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\LetterPreviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LetterPreviewController extends Controller
{
    public function store(Request $request, string $id, LetterPreviewService $previews): JsonResponse
    {
        if ($request->all() !== []) {
            throw ValidationException::withMessages(['preview' => ['Preview uses stored request data only; no input fields may be supplied.']]);
        }

        return response()->json(['data' => $previews->generate($request, $id)]);
    }

    public function download(string $id, string $previewId, LetterPreviewService $previews): StreamedResponse
    {
        return $previews->download($id, $previewId);
    }
}
