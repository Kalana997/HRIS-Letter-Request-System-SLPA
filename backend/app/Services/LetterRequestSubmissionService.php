<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LetterRequest;
use App\Models\Notification;
use Illuminate\Http\Request;
use MongoDB\Driver\Exception\RuntimeException as MongoException;
use RuntimeException;
use Throwable;

class LetterRequestSubmissionService
{
    public function __construct(private LetterRequestTrackingService $tracking, private NotificationService $notifications) {}

    /**
     * @param  list<array<string, mixed>>  $letters
     * @param  array<string|int, mixed>  $requestData
     */
    public function submit(Request $request, Employee $employee, array $letters, array $requestData, array $recipientSelections = []): LetterRequest
    {
        $submittedAt = now();
        $letterRequest = null;
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $trackingId = $this->tracking->next((int) $submittedAt->format('Y'));
            try {
                $letterRequest = LetterRequest::create([
                    'tracking_id' => $trackingId,
                    'employee_id' => $employee->id,
                    'requested_letters' => $letters,
                    'request_data' => $requestData,
                    'recipient_selections' => $recipientSelections,
                    'status' => 'pending',
                    'submitted_at' => $submittedAt,
                    'reviewed_by' => null,
                    'reviewed_at' => null,
                    'rejection_reason' => null,
                ]);
                break;
            } catch (MongoException $exception) {
                if ($exception->getCode() !== 11000 || ! LetterRequest::where('tracking_id', $trackingId)->exists() || $attempt === 4) {
                    throw $exception;
                }
            }
        }
        if (! $letterRequest) {
            throw new RuntimeException('Unable to create a letter request.');
        }
        try {
            AuditService::log($request, 'REQUEST_CREATED', 'letter_request', $letterRequest->id, [
                'tracking_id' => $letterRequest->tracking_id,
                'template_codes' => array_column($letters, 'template_code'),
                'template_count' => count($letters),
            ]);
            AuditService::log($request, 'LETTER_REQUEST_CREATED', 'letter_request', $letterRequest->id, ['tracking_id' => $letterRequest->tracking_id]);
            $this->notifications->letterSubmitted($letterRequest, $employee);
        } catch (Throwable $exception) {
            /** Standalone MongoDB has no multi-document transactions: undo this submission on a write failure. */
            try {
                Notification::where('letter_request_id', $letterRequest->id)->where('type', 'letter_request_created')->delete();
                AuditLog::where('entity_id', $letterRequest->id)->whereIn('action', ['REQUEST_CREATED', 'LETTER_REQUEST_CREATED'])->delete();
                $letterRequest->delete();
            } catch (Throwable $cleanupException) {
                report($cleanupException);
            }
            throw $exception;
        }

        return $letterRequest;
    }
}
