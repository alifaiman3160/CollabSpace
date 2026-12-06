<?php

namespace App\Support\ClassList;

use App\Models\Enrolment;
use App\Models\Section;
use App\Models\Subject;
use App\Models\User;
use App\Support\Sections\Enrolments;
use App\Support\StudentEmail;

/**
 * What confirming a class list would do, row by row. Nothing is written here: the review screen shows it, and the
 * confirm action runs it again on the same rows and refuses while any row still has a problem.
 *
 * A row is one of:
 *  - new        no account has this matric number: an account is made and enrolled;
 *  - account    a student account has it: that account is enrolled (its name and email are left as they are);
 *
 * A new account's email is the one made from the matriculation number, unless the administrator typed another for
 * that row (its 'email' field); left blank, the university address is used.
 *  - enrolled   that account is already in this section of the subject: nothing changes;
 *  - skipped    the list gives a withdraw date: left out;
 *  - removed    the administrator took it out on the review screen;
 *  - problem    something must be fixed, or the row removed, before the import can go ahead.
 */
class ClassListReview
{
    public const MAX_ROWS = 400;

    public const NAME_MAX = 255;

    /**
     * @param  array<string, array{matric: string, name: string, section: string, email?: string, withdrawn: bool, removed: bool}>  $rows
     * @return array{rows: array<string, array<string, mixed>>, counts: array<string, int>, new_sections: list<string>, can_confirm: bool}
     */
    public function build(Subject $subject, array $rows): array
    {
        $live = array_filter($rows, fn ($row) => ! $row['removed'] && ! $row['withdrawn']);
        $matrics = array_values(array_filter(array_map(fn ($row) => StudentEmail::normalise($row['matric']), $live)));

        $byMatric = User::query()->whereIn('matric_no', $matrics)->get()->keyBy(fn ($u) => strtoupper((string) $u->matric_no));

        // The address each new account would get: only rows with no account yet are given one.
        $newEmails = [];
        foreach ($live as $key => $row) {
            $matric = StudentEmail::normalise($row['matric']) ?? '';

            if (! $byMatric->has($matric)) {
                $newEmails[$key] = $this->emailFor($matric, $row['email'] ?? '');
            }
        }
        $emails = array_values(array_filter($newEmails));
        $byEmail = User::query()->whereIn('email', $emails)->get()->keyBy('email');

        $enrolled = Enrolment::query()
            ->where('subject_id', $subject->getKey())
            ->whereIn('user_id', $byMatric->pluck('id'))
            ->with('section:id,name')
            ->get()
            ->keyBy('user_id');

        $sections = Section::query()->where('subject_id', $subject->getKey())->pluck('name')
            ->mapWithKeys(fn ($name) => [mb_strtolower($name) => $name]);

        $seen = array_count_values($matrics);
        $seenEmails = array_count_values($emails);
        $out = [];
        $newSections = [];
        $counts = ['new' => 0, 'account' => 0, 'enrolled' => 0, 'skipped' => 0, 'removed' => 0, 'problem' => 0];

        foreach ($rows as $key => $row) {
            $matric = StudentEmail::normalise($row['matric']) ?? '';
            $name = $this->cleanName($row['name']);
            $section = Enrolments::clean($row['section']);
            $user = $byMatric->get($matric);
            $typed = strtolower(trim((string) ($row['email'] ?? '')));
            $email = $user === null ? $this->emailFor($matric, $typed) : null;

            [$status, $problems] = match (true) {
                $row['removed'] => ['removed', []],
                $row['withdrawn'] => ['skipped', []],
                default => $this->check($matric, $name, $section, $user, $byEmail, $enrolled, $seen),
            };

            if ($status !== 'removed' && $status !== 'skipped' && $user === null) {
                $emailProblems = $this->checkEmail($matric, $typed, $email, $byEmail, $seenEmails);

                if ($emailProblems !== []) {
                    [$status, $problems] = ['problem', [...$problems, ...$emailProblems]];
                }
            }

            if (in_array($status, ['new', 'account'], true) && ! $sections->has(mb_strtolower($section))) {
                $newSections[mb_strtolower($section)] = $section;
            }

            $counts[$status]++;

            $out[$key] = [
                'matric' => $matric,
                'name' => $name,
                'section' => $section,
                'withdrawn' => $row['withdrawn'],
                'removed' => $row['removed'],
                'status' => $status,
                'problems' => $problems,
                // The address a new account gets, and what the administrator typed (blank: the university one).
                'email' => $email,
                'email_typed' => $typed,
                'university_email' => StudentEmail::isValid($matric) ? StudentEmail::for($matric) : null,
                'account_name' => $user?->name,
                'account_email' => $user?->email,
                'account_id' => $user?->getKey(),
            ];
        }

        $newSections = array_values($newSections);
        sort($newSections, SORT_NATURAL | SORT_FLAG_CASE);

        return [
            'rows' => $out,
            'counts' => $counts,
            'new_sections' => $newSections,
            'can_confirm' => $counts['problem'] === 0 && $counts['new'] + $counts['account'] > 0,
        ];
    }

    public function cleanName(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }

    /** A new account's address: the typed one when there is one, otherwise the one made from the number. */
    protected function emailFor(string $matric, string $typed): ?string
    {
        $typed = strtolower(trim($typed));

        if ($typed !== '') {
            return $typed;
        }

        return StudentEmail::isValid($matric) ? StudentEmail::for($matric) : null;
    }

    /**
     * Problems with the address a new account would get.
     *
     * @return list<string>
     */
    protected function checkEmail(string $matric, string $typed, ?string $email, $byEmail, array $seenEmails): array
    {
        if ($email === null) {
            return [];   // No valid number and nothing typed: the number's own problem is already shown.
        }

        if ($typed !== '' && (mb_strlen($typed) > 255 || filter_var($typed, FILTER_VALIDATE_EMAIL) === false)) {
            return ['"'.$typed.'" is not an email address. Correct it, or clear it to use the university address.'];
        }

        $clash = $byEmail->get($email);

        if ($clash !== null) {
            return ['The address '.$email.' already belongs to '.$clash->name.'. Give this student another address.'];
        }

        if (($seenEmails[$email] ?? 0) > 1) {
            return ['The address '.$email.' is given to more than one student in this list.'];
        }

        return [];
    }

    /**
     * @return array{0: string, 1: list<string>}
     */
    protected function check(string $matric, string $name, string $section, ?User $user, $byEmail, $enrolled, array $seen): array
    {
        $problems = [];

        if ($matric === '') {
            $problems[] = 'The matriculation number is missing.';
        } elseif (! StudentEmail::isValid($matric)) {
            $problems[] = StudentEmail::formatMessage();
        } elseif (($seen[$matric] ?? 0) > 1) {
            $problems[] = 'This matriculation number appears more than once in the list. Remove the extra row.';
        }

        if ($name === '') {
            $problems[] = 'The name is missing.';
        } elseif (mb_strlen($name) > self::NAME_MAX) {
            $problems[] = 'The name is longer than '.self::NAME_MAX.' characters.';
        }

        if ($section === '') {
            $problems[] = 'The section is missing.';
        } elseif (mb_strlen($section) > Enrolments::NAME_MAX) {
            $problems[] = 'A section name is at most '.Enrolments::NAME_MAX.' characters.';
        }

        if ($user !== null && ! $user->isStudent()) {
            $problems[] = 'This matriculation number belongs to a '.$user->role.' account, not a student.';
        } elseif ($user !== null && ! $user->is_active) {
            $problems[] = 'This student\'s account is deactivated. Reactivate it under User accounts first, or remove the row.';
        }

        $current = $user !== null ? $enrolled->get($user->getKey()) : null;

        if ($current !== null && $section !== '' && mb_strtolower((string) $current->section?->name) !== mb_strtolower($section)) {
            $problems[] = 'Already enrolled in section '.$current->section?->name.' of this subject. Set the section to '
                .$current->section?->name.', or change it under User accounts.';
        }

        if ($problems !== []) {
            return ['problem', $problems];
        }

        if ($current !== null) {
            return ['enrolled', []];
        }

        return [$user === null ? 'new' : 'account', []];
    }
}
