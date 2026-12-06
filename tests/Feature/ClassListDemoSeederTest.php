<?php

namespace Tests\Feature;

use App\Models\Enrolment;
use App\Models\Subject;
use App\Models\User;
use Database\Seeders\ClassListDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\MakesClassListPdfs;
use Tests\TestCase;

/** The local-only seeder that enrols a class-list PDF's students, with invented names and no email. */
class ClassListDemoSeederTest extends TestCase
{
    use MakesClassListPdfs;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        putenv('CLASSLIST_PDF');
        $this->deleteClassListPdfs();
        parent::tearDown();
    }

    public function test_it_enrols_the_students_by_lab_group_without_sending_mail_and_can_run_twice(): void
    {
        Mail::fake();
        putenv('CLASSLIST_PDF='.$this->classListPdf([
            '03A' => [['ZZ26001', 'MADE UP ONE'], ['ZZ26002', 'MADE UP TWO'], ['ZZ26009', 'MADE UP GONE', '01/10/2026']],
            '03B' => [['ZZ26003', 'MADE UP THREE']],
        ]));

        $this->seed(ClassListDemoSeeder::class);
        $this->seed(ClassListDemoSeeder::class);

        $subject = Subject::where('code', 'DRC1123')->firstOrFail();
        $this->assertSame(ClassListDemoSeeder::LECTURER_EMAIL, $subject->lecturer->email);
        $this->assertSame(3, User::where('role', 'student')->count());   // the withdrawn one is left out
        $this->assertSame(3, Enrolment::where('subject_id', $subject->id)->count());

        $one = User::where('matric_no', 'ZZ26001')->firstOrFail();
        $this->assertSame('zz26001@student.test', $one->email);
        $this->assertFalse((bool) $one->must_change_password);
        $this->assertSame('03A', Enrolment::where('user_id', $one->id)->first()->section->name);
        $this->assertSame('03B', Enrolment::where('user_id', User::where('matric_no', 'ZZ26003')->value('id'))->first()->section->name);

        Mail::assertNothingSent();
    }

    public function test_it_refuses_without_a_pdf(): void
    {
        putenv('CLASSLIST_PDF');

        $this->expectException(\RuntimeException::class);
        $this->seed(ClassListDemoSeeder::class);
    }
}
