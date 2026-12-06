<?php

namespace App\Http\Requests\Admin;

use App\Support\Sections\EnrolmentRules;
use App\Support\StudentEmail;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            // A student's address is made from the matriculation number unless the administrator typed another
            // (prepareForValidation). Made from the number, it is only absent when the number is: that error is shown.
            'email' => [$this->isStudent() && ! $this->typesOwnEmail() ? 'nullable' : 'required', 'string', 'lowercase', 'email', 'max:255', Rule::unique('users', 'email')],
            'role' => ['required', Rule::in(['admin', 'lecturer', 'student'])],
            // Only students carry a matriculation number, in the university's shape, and it must be unique.
            'matric_no' => [
                Rule::requiredIf(fn () => $this->isStudent()),
                'nullable', 'string', 'max:20', 'regex:'.StudentEmail::PATTERN, Rule::unique('users', 'matric_no'),
            ],

            // Typed in by the administrator, never read from anywhere. Two
            // decimal places at most and inside 0 to 4: a figure outside that
            // range is a typo, and a typo here silently skews every group the
            // balancer builds from it.
            'cgpa' => ['nullable', 'numeric', 'between:0,4', 'decimal:0,2'],

            // The subjects and sections a student is enrolled in (students only).
            ...EnrolmentRules::rules(),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return EnrolmentRules::messages() + [
            'matric_no.required' => 'A student account needs a matriculation number.',
            'matric_no.unique' => 'That matriculation number already belongs to another account.',
            'matric_no.regex' => StudentEmail::formatMessage(),
            'cgpa.between' => 'A CGPA runs from 0.00 to 4.00.',
            'cgpa.decimal' => 'Give the CGPA to at most two decimal places, for example 3.47.',
            'cgpa.numeric' => 'The CGPA must be a number, for example 3.47.',
        ] + ($this->isStudent() && ! $this->typesOwnEmail()
            ? ['email.unique' => 'The email made from this matriculation number already belongs to another account. Use another address for this student, or check the number.']
            : ($this->isStudent() ? ['email.required' => "Type the student's email address, or use their university address."] : []));
    }

    protected function isStudent(): bool
    {
        return $this->input('role') === 'student';
    }

    /** A student whose address the administrator typed, instead of the one made from the matriculation number. */
    protected function typesOwnEmail(): bool
    {
        return $this->isStudent() && $this->input('email_choice') === StudentEmail::CHOICE_OTHER;
    }

    protected function prepareForValidation(): void
    {
        $matric = $this->isStudent() ? StudentEmail::normalise(is_string($this->matric_no) ? $this->matric_no : null) : null;

        $this->merge([
            // A student's address is the one made from the matriculation number, whatever was sent; nothing when the
            // number is missing or in the wrong shape, so only the number's own error shows.
            'email' => $this->isStudent()
                ? StudentEmail::resolve($matric, $this->typesOwnEmail() ? StudentEmail::CHOICE_OTHER : StudentEmail::CHOICE_MATRIC, $this->email)
                : (is_string($this->email) ? strtolower(trim($this->email)) : $this->email),
            // A non-student never keeps a matric number, even if one was typed
            // before the role was switched.
            'matric_no' => $matric,
            // Only students carry a CGPA, and an emptied field means none rather
            // than zero — a blank must never be stored as 0.00, which would read
            // as the lowest possible ability.
            'cgpa' => $this->input('role') === 'student' && filled($this->cgpa)
                ? str_replace(',', '.', trim((string) $this->cgpa))
                : null,
        ]);

        EnrolmentRules::prepare($this);
    }
}
