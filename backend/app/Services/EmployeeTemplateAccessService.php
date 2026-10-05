<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LetterTemplate;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class EmployeeTemplateAccessService
{
    private ?array $catalogue = null;

    public function suggestedIds(User $user): array
    {
        $employee = $user->employee;
        if (! $employee || ! in_array($employee->requested_letter_variant, ['Age55', 'Age60', 'Probation'], true) ||
            ! in_array($employee->preferred_letter_language, ['English', 'Sinhala', 'Both'], true)) {
            return [];
        }
        $englishGroup = strtolower((string) $employee->employee_category) === 'executive' ? 'EN-EXEC' : 'EN-GEN';
        $groups = match ($employee->preferred_letter_language) {
            'Sinhala' => ['SI'],
            'Both' => [$englishGroup, 'SI'],
            default => [$englishGroup],
        };
        $codes = array_map(fn (string $group): string => $group.'-'.strtoupper($employee->requested_letter_variant), $groups);
        $this->catalogue ??= LetterTemplate::where('is_active', true)->get()->all();

        return array_values(array_map(fn (LetterTemplate $template): string => (string) $template->id,
            array_filter($this->catalogue, fn (LetterTemplate $template): bool => in_array($template->template_code, $codes, true) && self::compatible($template, $employee))));
    }

    public static function compatible(LetterTemplate $template, Employee $employee): bool
    {
        $category = strtolower(trim((string) $employee->employee_category));

        return $category !== '' && ($template->employee_category === '*' || strtolower((string) $template->employee_category) === $category);
    }

    public function eligible(User $user): Builder
    {
        $category = strtolower(trim((string) $user->employee?->employee_category));

        return LetterTemplate::query()->where('is_active', true)
            ->whereIn('employee_category', array_values(array_unique([$category, ucfirst($category), '*'])));
    }

    public function available(User $user): Builder
    {
        return $this->eligible($user)->whereIn('id', $user->allowed_template_ids ?? []);
    }

    public function validatedIds(Request $request, User $user): array
    {
        $data = $request->validate([
            'template_ids' => ['present', 'array', 'max:100'],
            'template_ids.*' => ['required', 'string', 'distinct:ignore_case', 'regex:/^[a-fA-F0-9]{24}$/'],
        ]);
        $ids = array_map('strtolower', array_values($data['template_ids']));
        if (count($ids) !== $this->eligible($user)->whereIn('id', $ids)->count()) {
            throw ValidationException::withMessages(['template_ids' => ['Choose active templates compatible with this employee category.']]);
        }

        return $ids;
    }
}
