<?php

namespace App\Services;

use App\Models\LetterDocument;
use Illuminate\Support\Collection;
use RuntimeException;

class LetterDocumentMetadataService
{
    public function __construct(private FinalLetterGenerationService $generation) {}

    /** @return array<string, list<array{id: string, template_code: string, template_name: string, format_available: list<string>}>> */
    public function forRequests(Collection $requests): array
    {
        $approved = $requests->filter(fn ($row) => $row->status === 'approved' && is_string($row->final_generation_id) && $row->final_generation_id !== '')->keyBy('id');
        if ($approved->isEmpty()) {
            return [];
        }
        $result = [];
        foreach (LetterDocument::whereIn('letter_request_id', $approved->keys()->all())->where('status', 'ready')->orderBy('id')->get() as $document) {
            $row = $approved->get((string) $document->letter_request_id);
            if (! $row || $document->generation_id !== $row->final_generation_id) {
                continue;
            }
            try {
                if ($this->generation->pdfPath($document) === null) {
                    continue;
                }
            } catch (RuntimeException) {
                continue;
            }
            $result[(string) $row->id][] = [
                'id' => (string) $document->id, 'template_code' => $document->template_code,
                'template_name' => $document->template_name, 'format_available' => ['pdf'],
            ];
        }

        return $result;
    }
}
