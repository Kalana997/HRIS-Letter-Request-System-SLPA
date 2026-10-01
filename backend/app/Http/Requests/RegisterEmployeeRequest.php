<?php

namespace App\Http\Requests;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RegisterEmployeeRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        self::normalizeInput($this);
    }

    public static function normalizeInput(Request $request): void
    {
        $values = [];
        foreach (['email', 'service_no', 'emp_no', 'full_name', 'full_name_si', 'designation', 'designation_si', 'executive_grade'] as $field) {
            $value = $request->input($field);
            if (! is_string($value)) {
                continue;
            }
            $value = preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $value);
            if ($field === 'email') {
                $value = mb_strtolower($value);
            } elseif (in_array($field, ['service_no', 'emp_no'], true)) {
                $value = strtoupper($value);
            } elseif (in_array($field, ['full_name', 'full_name_si', 'designation', 'designation_si', 'executive_grade'], true)) {
                $value = preg_replace('/[ \t]+/u', ' ', $value);
            }
            $values[$field] = $value;
        }
        $request->merge($values);
    }

    public static function rejectUnknownFields(Request $request): void
    {
        $allowed = [...array_keys((new self)->rules()), 'password_confirmation', ...($request->is('api/employee/application/resubmit') ? ['application_email'] : [])];
        $unknown = array_diff(array_keys($request->all()), $allowed);
        if ($unknown !== []) {
            throw ValidationException::withMessages(
                array_fill_keys($unknown, ['This field is not accepted.'])
            );
        }
    }

    public function after(): array
    {
        return [fn () => self::rejectUnknownFields($this)];
    }

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return $this->registrationRules();
    }

    public function registrationRules(?User $user = null, ?Employee $employee = null, mixed $serviceNo = null): array
    {
        $uniqueUser = fn (string $field) => Rule::unique('mongodb.users', $field)->ignore($user?->id, '_id');
        $uniqueEmployee = fn (string $field) => Rule::unique('mongodb.employees', $field)->ignore($employee?->id, '_id');
        $serviceRules = ['required', 'string', 'min:2', 'max:20', 'regex:/\A[A-Z][A-Z0-9]*(?:-[A-Z0-9]+)*\z/', $uniqueEmployee('service_no')];
        if ($employee && is_string($serviceNo) && $serviceNo === strtoupper(trim((string) $employee->service_no))) {
            $serviceRules = ['required', 'string', 'max:100', $uniqueEmployee('service_no')];
        }

        return [
            'username' => ['sometimes', 'string', 'min:3', 'max:100', 'regex:/\A[a-zA-Z0-9_.-]+\z/', $uniqueUser('username')],
            'email' => ['required', 'string', 'email', 'max:254', $uniqueUser('email')],
            'password' => ['required', 'string', 'min:12', 'max:128', 'confirmed'],
            'full_name' => ['required', 'string', 'max:255', 'regex:~\A(?=.*[A-Za-z])[A-Za-z \'\x{2019}.\-]+\z~u'],
            'full_name_si' => ['required', 'string', 'max:255', 'regex:~\A(?=[\s\S]*\p{L})(?![\s\S]*\p{N})[\p{Sinhala}\x{200C}\x{200D} \'\x{2019}.\-]+\z~u'],
            'designation' => ['required', 'string', 'max:255', 'regex:~\A(?=.*[A-Za-z])[A-Za-z \'&/().,\-]+\z~u'],
            'designation_si' => ['required', 'string', 'max:255', 'regex:~\A(?=[\s\S]*\p{L})(?![\s\S]*\p{N})[\p{Sinhala}\x{200C}\x{200D} \'/(),.\-]+\z~u'],
            'service_no' => $serviceRules,
            'requested_letter_variant' => ['nullable', 'required_with:preferred_letter_language', Rule::in(['Age55', 'Age60', 'Probation'])],
            'preferred_letter_language' => ['nullable', 'required_with:requested_letter_variant', Rule::in(['English', 'Sinhala', 'Both'])],
            'employee_category' => ['required', Rule::in(['labor', 'non-labor', 'executive'])],
            'appointment_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'retirement_date' => ['required', 'date_format:Y-m-d', 'after:appointment_date'],
            'gender' => ['required', Rule::in(['male', 'female'])],
            'executive_grade' => ['exclude_unless:employee_category,executive', 'required', 'string', 'max:100'],
            'emp_no' => ['required', 'string', 'regex:/\A[A-Za-z0-9]{5,6}\z/', $uniqueEmployee('emp_no')],
            'profile_photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'extensions:jpg,jpeg,png,webp', 'max:2048', 'dimensions:max_width=4096,max_height=4096'],
            'role' => ['prohibited'],
            'is_active' => ['prohibited'],
            'approval_status' => ['prohibited'],
            'employee_id' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'gender.required' => 'Please select Male or Female.',
            'gender.in' => 'Gender must be Male or Female.',
            'emp_no.required' => 'Employee number is required.',
            'emp_no.regex' => 'Employee number must contain 5 to 6 letters or digits only.',
            'emp_no.unique' => 'An employee or application already exists with this employee number.',
            'email.unique' => 'An account or application already exists with this email address.',
            'service_no.unique' => 'An employee or application already exists with this service number.',
            'service_no.regex' => 'Service number must start with a capital English letter and contain only letters, numbers and hyphens.',
            'service_no.min' => 'Service number must start with a capital English letter and contain only letters, numbers and hyphens.',
            'designation.regex' => 'Position in English must contain English letters and valid title punctuation only.',
            'designation_si.regex' => 'Position in Sinhala must contain Sinhala characters only.',
            'full_name.regex' => 'Full name in English must contain English letters and name punctuation only.',
            'full_name_si.regex' => 'Full name in Sinhala must contain Sinhala characters and name punctuation only.',
            'retirement_date.after' => 'Retirement date must be later than the appointment date.',
        ];
    }
}
