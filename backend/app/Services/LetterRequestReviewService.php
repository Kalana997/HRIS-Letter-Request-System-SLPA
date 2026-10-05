<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\LetterRequest;
use App\Models\LetterTemplate;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Throwable;

class LetterRequestReviewService
{
    public function __construct(private TemplateMergeService $merge, private TemplateFieldDefinitionService $fields, private FinalLetterGenerationService $final, private PortalMailService $mail, private NotificationService $notifications) {}

    public function find(string $id): LetterRequest
    {
        abort_unless(preg_match('/^[a-fA-F0-9]{24}$/', $id), 404);

        return LetterRequest::with(['employee', 'reviewer'])->findOrFail(strtolower($id));
    }

    public function review(Request $request, string $id, bool $approve, ?string $reason = null): LetterRequest
    {
        $row = $this->find($id);
        abort_if($row->status !== 'pending', 409, 'Only pending letter requests can be reviewed.');
        $codes = $approve ? $this->validateApproval($row) : [];
        $fresh = $row->fresh();
        abort_unless($fresh && $fresh->status === 'pending' && $fresh->updated_at?->equalTo($row->updated_at), 409, 'The request changed during validation. Reload it before continuing.');
        $batch = $approve ? $this->final->generate($row) : null;
        $status = $approve ? 'approved' : 'rejected';
        $action = $approve ? 'APPROVED' : 'REJECTED';
        $reviewedAt = now();
        $adminId = $request->user()->id;
        $updates = [
            'status' => $status, 'reviewed_by' => $adminId, 'reviewed_at' => $reviewedAt,
            'rejection_reason' => $approve ? null : $reason,
        ];
        if ($batch !== null) {
            $updates['final_generation_id'] = $batch['generation_id'];
        }
        try {
            $changed = LetterRequest::where('id', $row->id)->where('status', 'pending')->where('updated_at', $row->updated_at)->update($updates);
        } catch (Throwable $exception) {
            if ($batch !== null) {
                try {
                    LetterRequest::where('id', $row->id)->where('status', 'approved')->where('final_generation_id', $batch['generation_id'])->update([
                        'status' => 'pending', 'reviewed_by' => $row->reviewed_by, 'reviewed_at' => $row->reviewed_at,
                        'rejection_reason' => $row->rejection_reason, 'final_generation_id' => $row->final_generation_id,
                    ]);
                    $this->final->discard($batch);
                } catch (Throwable $cleanupException) {
                    report($cleanupException);
                }
                report($exception);
                throw new HttpResponseException(response()->json(['message' => 'Final approval could not be saved.'], 503));
            }
            throw $exception;
        }
        if ($changed !== 1) {
            if ($batch !== null) {
                $this->final->discard($batch);
            }
            abort(409, 'The letter request changed during review. Reload it before continuing.');
        }
        $documents = [];
        $generationAudits = [];
        $deliveries = [];
        try {
            if ($batch !== null) {
                $documents = $this->final->persist($batch, $adminId);
                foreach ($documents as $document) {
                    foreach (['DOCX_GENERATED', 'PDF_GENERATED'] as $event) {
                        $generationAudits[] = AuditService::log($request, $event, 'letter_request', $row->id, ['tracking_id' => $row->tracking_id, 'template_code' => $document->template_code, 'document_id' => (string) $document->id]);
                    }
                }
            }
            AuditService::log($request, $action, 'letter_request', $row->id, $approve
                ? ['tracking_id' => $row->tracking_id, 'template_codes' => $codes]
                : ['tracking_id' => $row->tracking_id, 'rejection_reason' => $reason]);
            $generationAudits[] = AuditService::log($request, 'LETTER_REQUEST_'.strtoupper($status), 'letter_request', $row->id, ['tracking_id' => $row->tracking_id]);
            foreach (User::where('employee_id', $row->employee_id)->where('role', 'employee')->get() as $user) {
                $deliveries[] = $this->mail->record($user, 'letter:'.$row->id.':'.$status.':'.$user->id, 'letter_'.$status, ['tracking_id' => $row->tracking_id, 'reason' => $reason]);
                $this->notifications->letterReviewed($user, $row, $approve, $reason);
            }
        } catch (Throwable $exception) {
            /** Compensate for observed failures on standalone MongoDB without overwriting another review. */
            try {
                foreach ($deliveries as $delivery) {
                    $delivery->delete();
                }
                foreach ($generationAudits as $audit) {
                    $audit->delete();
                }
                if ($batch !== null) {
                    $this->final->discard($batch);
                }
                Notification::where('letter_request_id', $row->id)->where('type', 'letter_request_'.$status)->delete();
                AuditLog::where('entity_id', $row->id)->where('action', $action)->where('user_id', $adminId)->delete();
            } catch (Throwable $cleanupException) {
                report($cleanupException);
            } finally {
                try {
                    $rollback = LetterRequest::where('id', $row->id)->where('status', $status)->where('reviewed_by', $adminId)->where('reviewed_at', $reviewedAt);
                    if ($batch !== null) {
                        $rollback->where('final_generation_id', $batch['generation_id']);
                    }
                    $rollback->update([
                        'status' => 'pending', 'reviewed_by' => $row->reviewed_by, 'reviewed_at' => $row->reviewed_at, 'rejection_reason' => $row->rejection_reason,
                        ...($batch !== null ? ['final_generation_id' => $row->final_generation_id] : []),
                    ]);
                } catch (Throwable $rollbackException) {
                    report($rollbackException);
                }
            }
            if ($approve) {
                report($exception);
                throw new HttpResponseException(response()->json(['message' => 'The final letter could not be generated and approval did not complete.'], 500));
            }
            throw $exception;
        }

        foreach ($deliveries as $delivery) {
            $this->mail->deliver($delivery);
        }

        return $row->refresh()->setRelation('documents', collect($documents));
    }

    /** @return list<string> */
    private function validateApproval(LetterRequest $row): array
    {
        $employee = $row->employee;
        $letters = $row->requested_letters ?? [];
        $issues = [];
        $missing = [];
        $codes = [];
        $selectedTemplates = [];
        if (! $employee || ! is_string($employee->employee_category) || trim($employee->employee_category) === '') {
            $this->approvalError(['employee' => ['A valid employee record and category are required.']], []);
        }
        if ($letters === []) {
            $this->approvalError(['requested_letters' => ['No templates are selected.']], []);
        }
        foreach ($letters as $index => $letter) {
            $templateId = is_array($letter) ? ($letter['template_id'] ?? null) : null;
            if (! is_string($templateId) || ! preg_match('/^[a-fA-F0-9]{24}$/', $templateId)) {
                $issues['requested_letters.'.$index] = ['The selected letter has no valid template ID.'];

                continue;
            }
            $template = LetterTemplate::find(strtolower($templateId));
            if (! $template || ! $template->is_active || ! EmployeeTemplateAccessService::compatible($template, $employee) ||
                ($letter['version'] ?? null) !== $template->version || ($letter['template_code'] ?? null) !== $template->template_code) {
                $issues['requested_letters.'.$index] = ['The selected template is unavailable, unauthorized, or has changed version.'];

                continue;
            }
            $path = $this->templatePath($template->file_path);
            if ($path === null) {
                $issues['requested_letters.'.$index] = ['The real DOCX template file is unavailable.'];

                continue;
            }
            try {
                $validation = $this->merge->validate($path, $employee, $this->fields->mergeValues($template, $row->request_data ?? [], $employee, $row));
            } catch (Throwable $exception) {
                report($exception);
                $issues['requested_letters.'.$index] = ['The DOCX template could not be validated.'];

                continue;
            }
            if ($validation['missing_placeholders'] !== []) {
                $missing[$template->template_code] = $validation['missing_placeholders'];
            }
            $codes[] = $template->template_code;
            $selectedTemplates[] = $template;
        }
        if ($issues === []) {
            $this->fields->validateRequestData($selectedTemplates, $employee, $row->request_data ?? [], $row);
        }
        if ($issues !== [] || $missing !== []) {
            $this->approvalError($issues, $missing);
        }

        return array_values(array_unique($codes));
    }

    private function templatePath(mixed $path): ?string
    {
        if (! is_string($path) || $path === '') {
            return null;
        }
        $path = str_replace('\\', '/', $path);
        if (str_starts_with($path, '/') || str_contains($path, ':') || in_array('..', explode('/', $path), true) || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'docx') {
            return null;
        }
        $root = strtolower(str_replace('\\', '/', realpath(base_path()))).'/';
        foreach ([base_path($path), storage_path('app/'.$path)] as $candidate) {
            $resolved = realpath($candidate);
            if ($resolved !== false && is_file($resolved) && str_starts_with(strtolower(str_replace('\\', '/', $resolved)), $root)) {
                return $resolved;
            }
        }

        return null;
    }

    private function approvalError(array $issues, array $missing): never
    {
        throw new HttpResponseException(response()->json([
            'message' => 'The letter request cannot be approved until template and required data issues are resolved.',
            'errors' => $issues,
            'missing_placeholders' => array_values(array_unique(array_merge([], ...array_values($missing)))),
            'template_missing_placeholders' => $missing,
        ], 422));
    }
}
