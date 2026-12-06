<?php

namespace Database\Seeders;

use App\Models\Enrolment;
use App\Models\Section;
use App\Models\Subject;
use App\Models\User;
use App\Support\ClassList\ClassListPdfReader;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * For trying the group import locally: enrols the students of a real class-list PDF in a subject, without emailing
 * anybody.
 *
 * The PDF is read when the seeder runs, from the path in the CLASSLIST_PDF environment variable, so no student's
 * name or number is ever written into this repository. Never run on the server.
 *
 *     PowerShell:  $env:CLASSLIST_PDF = "C:\path\to\List Nama - DRC1123.pdf"; php artisan db:seed --class=ClassListDemoSeeder
 *
 * - Students get the address <matric>@student.test, which cannot reach a real inbox, and the password "password",
 *   already set (no "set your password" screen, no email).
 * - Mail is switched to the array driver for the run, so nothing could be sent even by accident.
 * - Run it again safely: existing students (by matric number) are reused and only their enrolment is set.
 * - The subject is the PDF's subject code (DRC1123 if the PDF has none); if it does not exist yet it is created for
 *   the lecturer demo.lecturer@collabspace.test (password "password").
 */
class ClassListDemoSeeder extends Seeder
{
    public const LECTURER_EMAIL = 'demo.lecturer@collabspace.test';

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('ClassListDemoSeeder is for a local copy only.');
        }

        config(['mail.default' => 'array']);

        $path = (string) getenv('CLASSLIST_PDF');

        if ($path === '' || ! is_file($path)) {
            throw new RuntimeException('Set CLASSLIST_PDF to the class-list PDF first, for example: $env:CLASSLIST_PDF = "C:\\path\\to\\list.pdf"');
        }

        $read = app(ClassListPdfReader::class)->read($path);
        $rows = array_values(array_filter($read['rows'], fn ($r) => ! $r['withdrawn'] && $r['section']));
        $code = $read['subject_code'] ?: 'DRC1123';

        DB::transaction(function () use ($rows, $code) {
            $subject = Subject::firstWhere('code', $code) ?? Subject::create([
                'lecturer_id' => $this->lecturer()->id,
                'code' => $code,
                'name' => $code === 'DRC1123' ? 'DATABASE SYSTEMS' : $code,
                'group_size' => 4,
            ]);

            $created = 0;

            foreach ($rows as $row) {
                $section = Section::firstOrCreate(['subject_id' => $subject->id, 'name' => $row['section']]);

                $student = User::firstWhere('matric_no', $row['matric']);

                if ($student === null) {
                    $student = User::create([
                        'name' => $row['name'],
                        'email' => strtolower($row['matric']).'@student.test',
                        'password' => 'password',
                        'role' => 'student',
                        'matric_no' => $row['matric'],
                        'must_change_password' => false,
                        'is_active' => true,
                        'email_verified_at' => now(),
                    ]);
                    $created++;
                }

                Enrolment::updateOrCreate(
                    ['user_id' => $student->id, 'subject_id' => $subject->id],
                    ['section_id' => $section->id],
                );
            }

            $lecturer = $subject->lecturer;
            $this->command?->info(count($rows)." students enrolled in {$subject->code} ({$created} new). No email was sent.");
            $this->command?->info("Sign in as the lecturer {$lecturer?->email}".($lecturer?->email === self::LECTURER_EMAIL ? ' / password' : '').'.');
        });
    }

    protected function lecturer(): User
    {
        return User::firstWhere('email', self::LECTURER_EMAIL) ?? User::create([
            'name' => 'Demo Lecturer',
            'email' => self::LECTURER_EMAIL,
            'password' => 'password',
            'role' => 'lecturer',
            'must_change_password' => false,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
    }
}
