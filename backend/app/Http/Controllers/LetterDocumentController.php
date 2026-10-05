<?php

namespace App\Http\Controllers;

use App\Models\LetterDocument;
use App\Models\LetterRequest;
use App\Services\AuditService;
use App\Services\FinalLetterGenerationService;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LetterDocumentController extends Controller
{
    public function pdf(Request $request, string $requestId, string $documentId, FinalLetterGenerationService $generation): StreamedResponse
    {
        abort_unless(preg_match('/^[a-fA-F0-9]{24}$/', $requestId) && preg_match('/^[a-fA-F0-9]{24}$/', $documentId), 404);
        $row = LetterRequest::findOrFail(strtolower($requestId));
        $actor = $request->user();
        if ($actor->role === 'employee') {
            $employee = $actor->employee;
            abort_unless($employee && (string) $row->employee_id === (string) $employee->id, 404);
        }
        abort_unless($row->status === 'approved', 404);
        $document = LetterDocument::where('id', strtolower($documentId))->where('letter_request_id', $row->id)->where('status', 'ready')->firstOrFail();
        abort_unless(is_string($row->final_generation_id) && $document->generation_id === $row->final_generation_id, 404);
        try {
            $path = $generation->pdfPath($document);
        } catch (RuntimeException) {
            abort(404);
        }
        abort_unless($path !== null, 404);
        $stream = fopen($path, 'rb');
        abort_unless($stream !== false, 404);
        try {
            AuditService::log($request, 'PDF_DOWNLOADED', 'letter_request', $row->id, ['document_id' => (string) $document->id, 'template_code' => $document->template_code, 'actor_role' => $actor->role]);
        } catch (\Throwable $exception) {
            fclose($stream);
            throw $exception;
        }

        return response()->streamDownload(function () use ($stream) {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, basename($path), ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
