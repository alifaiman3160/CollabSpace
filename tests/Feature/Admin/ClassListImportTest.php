<?php

namespace Tests\Feature\Admin;

use App\Models\Enrolment;
use App\Models\Section;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MakesClassListPdfs;
use Tests\TestCase;

/**
 * Importing a class from the class list PDF: upload, review with corrections, confirm. Nothing is written before the
 * confirm, and no email is ever sent by any of it. Invented names only.
 */
class ClassListImportTest extends TestCase
{
    use MakesClassListPdfs, RefreshDatabase;

    protected User $admin;

    protected Subject $subject;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
        $lecturer = User::factory()->lecturer()->create();
        $this->subject = Subject::create(['lecturer_id' => $lecturer->id, 'code' => 'DRC1123', 'name' => 'Database Systems', 'group_size' => 4]);
        Section::create(['subject_id' => $this->subject->id, 'name' => '03A']);
    }

    protected function tearDown(): void
    {
        $this->deleteClassListPdfs();

        parent::tearDown();
    }

    /** @return array<string, list<array{0: string, 1: string, 2?: string}>> */
    protected function labGroups(): array
    {
        return [
            '03A' => [
                ['CB24011', 'AHMAD DANIAL BIN RAZAK'],
                ['CB24027', 'SITI MARIAM BINTI ABDUL LATIF'],
                ['CB24035', 'LIM WEI JIE', '01-DEC-26'],
            ],
            '03B' => [
                ['CB24081', 'TAN JIA HUI'],
            ],
        ];
    }

    protected function upload(?array $groups = null, string $code = 'DRC1123'): TestResponse
    {
        $path = $this->classListPdf($groups ?? $this->labGroups(), $code);

        return $this->actingAs($this->admin)->post(route('admin.subjects.import.store', $this->subject), [
            'file' => new UploadedFile($path, 'List Nama - DRC1123.pdf', 'application/pdf', null, true),
        ]);
    }

    protected function token(TestResponse $response): string
    {
        $response->assertRedirect();
        preg_match('#/import/([A-Za-z0-9]+)$#', $response->headers->get('Location'), $m);
        $this->assertNotEmpty($m[1] ?? null, 'The upload did not lead to a review.');

        return $m[1];
    }

    /** @return array<string, string> key of each row by matric, as the review screen numbers them */
    protected function keys(): array
    {
        return ['CB24011' => 'r0', 'CB24027' => 'r1', 'CB24035' => 'r2', 'CB24081' => 'r3'];
    }

    protected function confirm(string $token, array $data = []): TestResponse
    {
        return $this->actingAs($this->admin)->post(route('admin.subjects.import.confirm', [$this->subject, $token]), $data);
    }

    protected function assertNoEmail(): void
    {
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_the_subject_page_offers_the_import(): void
    {
        $this->actingAs($this->admin)->get(route('admin.subjects.edit', $this->subject))
            ->assertOk()
            ->assertSee(route('admin.subjects.import', $this->subject), false)
            ->assertSee('Import students');

        $this->get(route('admin.subjects.import', $this->subject))->assertOk()->assertSee('Upload the class list');
    }

    public function test_reading_the_list_saves_nothing_and_shows_every_student(): void
    {
        $users = User::count();
        $token = $this->token($this->upload());

        $this->assertSame($users, User::count());
        $this->assertSame(0, Enrolment::count());
        $this->assertSame(['03A'], Section::pluck('name')->all());

        $this->get(route('admin.subjects.import.review', [$this->subject, $token]))
            ->assertOk()
            ->assertSee('Nothing has been saved.')
            ->assertSee('AHMAD DANIAL BIN RAZAK')
            ->assertSee('cb24011@adab.umpsa.edu.my')
            ->assertSee('Skipped · withdrawn')
            ->assertSee('read 4 students in 2 lab groups')
            ->assertSee('03B')
            ->assertDontSee('DR ADVISOR NAME')
            ->assertDontSee('@example.test')
            ->assertDontSee('0123456789');
    }

    public function test_confirming_makes_the_accounts_enrols_them_and_sends_no_email(): void
    {
        $token = $this->token($this->upload());

        $this->confirm($token)
            ->assertRedirect(route('admin.subjects.edit', $this->subject))
            ->assertSessionHas('status', fn ($s) => str_contains($s, '3 new accounts') && str_contains($s, 'No email has been sent'));

        $ahmad = User::where('matric_no', 'CB24011')->firstOrFail();
        $this->assertSame('student', $ahmad->role);
        $this->assertSame('cb24011@adab.umpsa.edu.my', $ahmad->email);
        $this->assertSame('AHMAD DANIAL BIN RAZAK', $ahmad->name);
        $this->assertTrue($ahmad->must_change_password);
        $this->assertTrue($ahmad->is_active);

        // The withdrawn student is left out.
        $this->assertNull(User::where('matric_no', 'CB24035')->first());

        // 03B did not exist: it was added on confirm.
        $this->assertSame(['03A', '03B'], Section::where('subject_id', $this->subject->id)->orderBy('name')->pluck('name')->all());
        $this->assertSame('03B', Enrolment::where('user_id', User::where('matric_no', 'CB24081')->value('id'))->first()->section->name);
        $this->assertSame(3, Enrolment::where('subject_id', $this->subject->id)->count());

        $this->assertNoEmail();

        // The draft is gone.
        $this->get(route('admin.subjects.import.review', [$this->subject, $token]))->assertRedirect(route('admin.subjects.import', $this->subject));
    }

    public function test_corrections_on_the_review_screen_are_what_gets_saved(): void
    {
        $token = $this->token($this->upload(['03A' => [['CB2401', 'AHMAD DANIAL BIN RAZAK'], ['CB24027', 'SITI MARIAM BINTI ABDUL LATIF']]]));

        $this->get(route('admin.subjects.import.review', [$this->subject, $token]))
            ->assertSee('2 letters and 5 digits');

        // A wrong matric number blocks the import, and nothing is written.
        $this->confirm($token)->assertSessionHasErrors('status');
        $this->assertSame(0, Enrolment::count());

        $this->actingAs($this->admin)->post(route('admin.subjects.import.update', [$this->subject, $token]), [
            'rows' => [
                'r0' => ['matric' => ' cb24019 ', 'name' => 'AHMAD DANIAL BIN RAZAK', 'section' => '03A', 'removed' => '0'],
                'r1' => ['matric' => 'CB24027', 'name' => 'SITI MARIAM BT ABDUL LATIF', 'section' => '03c', 'removed' => '0'],
            ],
        ])->assertRedirect(route('admin.subjects.import.review', [$this->subject, $token]));

        $this->assertSame(0, User::where('role', 'student')->count());

        $this->confirm($token)->assertRedirect(route('admin.subjects.edit', $this->subject));

        $this->assertSame('cb24019@adab.umpsa.edu.my', User::where('matric_no', 'CB24019')->value('email'));
        $this->assertSame('SITI MARIAM BT ABDUL LATIF', User::where('matric_no', 'CB24027')->value('name'));
        $this->assertTrue(Section::where('subject_id', $this->subject->id)->where('name', '03c')->exists());
        $this->assertNoEmail();
    }

    public function test_a_new_student_can_be_given_another_address_on_the_review_screen(): void
    {
        $token = $this->token($this->upload());

        $this->confirm($token, ['rows' => [
            'r0' => ['email' => ' Ahmad.Danial@Gmail.com '],
            'r1' => ['email' => ''],
        ]])->assertRedirect(route('admin.subjects.edit', $this->subject));

        $this->assertSame('ahmad.danial@gmail.com', User::where('matric_no', 'CB24011')->value('email'));
        $this->assertSame('cb24027@adab.umpsa.edu.my', User::where('matric_no', 'CB24027')->value('email'));
        $this->assertNoEmail();
    }

    public function test_the_email_box_is_filled_in_and_follows_a_corrected_number(): void
    {
        $token = $this->token($this->upload());

        $this->get(route('admin.subjects.import.review', [$this->subject, $token]))
            ->assertSee('name="rows[r0][email]" type="text" inputmode="email" value="cb24011@adab.umpsa.edu.my"', false);

        // The box comes back with the address it was filled with, and the number corrected.
        $this->confirm($token, ['rows' => [
            'r0' => ['matric' => 'CB24012', 'email' => 'cb24011@adab.umpsa.edu.my'],
        ]])->assertRedirect(route('admin.subjects.edit', $this->subject));

        $this->assertSame('cb24012@adab.umpsa.edu.my', User::where('matric_no', 'CB24012')->value('email'));
        $this->assertNull(User::where('email', 'cb24011@adab.umpsa.edu.my')->first());
    }

    public function test_a_wrong_or_taken_typed_address_must_be_fixed(): void
    {
        User::factory()->lecturer()->create(['email' => 'taken@gmail.com', 'name' => 'Somebody Else']);
        $token = $this->token($this->upload());

        $this->actingAs($this->admin)->post(route('admin.subjects.import.update', [$this->subject, $token]), ['rows' => [
            'r0' => ['email' => 'not an address'],
            'r1' => ['email' => 'taken@gmail.com'],
            'r3' => ['email' => 'Shared@Gmail.com'],
        ]]);
        $this->get(route('admin.subjects.import.review', [$this->subject, $token]))
            ->assertSee('is not an email address')
            ->assertSee('already belongs to Somebody Else');

        $this->confirm($token)->assertSessionHasErrors('status');
        $this->assertSame(0, Enrolment::count());

        // Two students given the same address.
        $this->confirm($token, ['rows' => [
            'r0' => ['email' => 'shared@gmail.com'],
            'r1' => ['email' => ''],
        ]])->assertSessionHasErrors('status');
        $this->get(route('admin.subjects.import.review', [$this->subject, $token]))->assertSee('more than one student');

        $this->assertSame(0, Enrolment::count());
    }

    public function test_an_existing_account_keeps_its_own_address(): void
    {
        $known = User::factory()->student()->create(['matric_no' => 'CB24011', 'email' => 'own@gmail.com']);
        $token = $this->token($this->upload());

        $this->confirm($token, ['rows' => ['r0' => ['email' => 'ignored@gmail.com']]])->assertRedirect();

        $this->assertSame('own@gmail.com', $known->fresh()->email);
        $this->assertDatabaseMissing('users', ['email' => 'ignored@gmail.com']);
    }

    public function test_a_row_left_out_is_not_imported(): void
    {
        $token = $this->token($this->upload(['03A' => [['CB2401', 'AHMAD DANIAL BIN RAZAK'], ['CB24027', 'SITI MARIAM BINTI ABDUL LATIF']]]));

        $this->confirm($token, ['rows' => ['r0' => ['removed' => '1']]])
            ->assertRedirect(route('admin.subjects.edit', $this->subject));

        $this->assertSame(['CB24027'], User::where('role', 'student')->pluck('matric_no')->all());
    }

    public function test_an_existing_student_is_enrolled_and_keeps_their_account_and_other_subjects(): void
    {
        $other = Subject::create(['lecturer_id' => $this->subject->lecturer_id, 'code' => 'BCS3323', 'name' => 'Software Engineering', 'group_size' => 4]);
        $otherSection = Section::create(['subject_id' => $other->id, 'name' => '1A']);
        $known = User::factory()->student()->create(['matric_no' => 'CB24011', 'name' => 'Ahmad Danial', 'email' => 'cb24011@adab.umpsa.edu.my']);
        Enrolment::create(['user_id' => $known->id, 'subject_id' => $other->id, 'section_id' => $otherSection->id]);

        $token = $this->token($this->upload());
        $this->get(route('admin.subjects.import.review', [$this->subject, $token]))->assertSee('Has an account');

        $this->confirm($token)->assertSessionHas('status', fn ($s) => str_contains($s, '1 existing account enrolled'));

        $known->refresh();
        $this->assertSame('Ahmad Danial', $known->name);
        $this->assertSame(1, User::where('matric_no', 'CB24011')->count());
        $this->assertEqualsCanonicalizing([$other->id, $this->subject->id], $known->enrolments()->pluck('subject_id')->all());
        $this->assertNoEmail();
    }

    public function test_a_student_already_in_another_section_must_be_sorted_out_first(): void
    {
        $sectionB = Section::create(['subject_id' => $this->subject->id, 'name' => '03B']);
        $known = User::factory()->student()->create(['matric_no' => 'CB24011']);
        Enrolment::create(['user_id' => $known->id, 'subject_id' => $this->subject->id, 'section_id' => $sectionB->id]);

        $token = $this->token($this->upload());

        $this->get(route('admin.subjects.import.review', [$this->subject, $token]))
            ->assertSee('Already enrolled in section 03B');
        $this->confirm($token)->assertSessionHasErrors('status');

        $this->assertSame(1, Enrolment::count());
    }

    public function test_a_student_already_in_the_same_section_is_left_as_they_are(): void
    {
        $known = User::factory()->student()->create(['matric_no' => 'CB24011']);
        Enrolment::create(['user_id' => $known->id, 'subject_id' => $this->subject->id, 'section_id' => Section::first()->id]);

        $token = $this->token($this->upload());
        $this->get(route('admin.subjects.import.review', [$this->subject, $token]))->assertSee('Already enrolled');

        $this->confirm($token)->assertRedirect(route('admin.subjects.edit', $this->subject));
        $this->assertSame(1, Enrolment::where('user_id', $known->id)->count());
    }

    public function test_a_matric_number_of_a_staff_account_or_a_taken_address_is_a_problem(): void
    {
        User::factory()->lecturer()->create(['matric_no' => 'CB24011']);
        User::factory()->student()->create(['matric_no' => 'CB99999', 'email' => 'cb24027@adab.umpsa.edu.my', 'name' => 'Somebody Else']);

        $token = $this->token($this->upload());

        $this->get(route('admin.subjects.import.review', [$this->subject, $token]))
            ->assertSee('belongs to a lecturer account')
            ->assertSee('already belongs to Somebody Else');

        $this->confirm($token)->assertSessionHasErrors('status');
        $this->assertSame(0, Enrolment::count());
    }

    public function test_the_same_matric_number_twice_is_a_problem(): void
    {
        $token = $this->token($this->upload(['03A' => [['CB24011', 'AHMAD DANIAL BIN RAZAK'], ['CB24011', 'AHMAD DANIAL BIN RAZAK']]]));

        $this->get(route('admin.subjects.import.review', [$this->subject, $token]))->assertSee('appears more than once');

        $this->confirm($token, ['rows' => ['r1' => ['removed' => '1']]])->assertRedirect(route('admin.subjects.edit', $this->subject));
        $this->assertSame(1, User::where('matric_no', 'CB24011')->count());
    }

    public function test_a_list_for_another_subject_needs_a_deliberate_tick(): void
    {
        $token = $this->token($this->upload(code: 'BCS3323'));

        $this->get(route('admin.subjects.import.review', [$this->subject, $token]))->assertSee('This PDF is for BCS3323, not DRC1123.');

        $this->confirm($token)->assertSessionHasErrors('confirm_subject');
        $this->assertSame(0, Enrolment::count());

        $this->confirm($token, ['confirm_subject' => '1'])->assertRedirect(route('admin.subjects.edit', $this->subject));
        $this->assertSame(3, Enrolment::count());
    }

    public function test_discarding_saves_nothing(): void
    {
        $token = $this->token($this->upload());

        $this->delete(route('admin.subjects.import.discard', [$this->subject, $token]))
            ->assertRedirect(route('admin.subjects.edit', $this->subject));

        $this->assertSame(0, User::where('role', 'student')->count());
        $this->confirm($token)->assertRedirect(route('admin.subjects.import', $this->subject));
        $this->assertSame(0, User::where('role', 'student')->count());
    }

    public function test_a_draft_cannot_be_used_for_another_subject(): void
    {
        $token = $this->token($this->upload());
        $other = Subject::create(['lecturer_id' => $this->subject->lecturer_id, 'code' => 'BCS3323', 'name' => 'Software Engineering', 'group_size' => 4]);

        $this->actingAs($this->admin)->post(route('admin.subjects.import.confirm', [$other, $token]))
            ->assertRedirect(route('admin.subjects.import', $other));
        $this->assertSame(0, User::where('role', 'student')->count());
    }

    public function test_a_file_that_is_not_a_class_list_pdf_is_refused(): void
    {
        $this->actingAs($this->admin)->post(route('admin.subjects.import.store', $this->subject), [
            'file' => UploadedFile::fake()->createWithContent('list.csv', "Student Id,Student Name\nCB24011,AHMAD"),
        ])->assertSessionHasErrors('file');

        $this->actingAs($this->admin)->post(route('admin.subjects.import.store', $this->subject), [
            'file' => UploadedFile::fake()->createWithContent('list.pdf', 'not really a pdf'),
        ])->assertSessionHasErrors('file');
    }

    public function test_only_the_administrator_can_import(): void
    {
        $lecturer = User::factory()->lecturer()->create(['must_change_password' => false]);
        $student = User::factory()->student()->create(['must_change_password' => false]);

        foreach ([$lecturer, $student] as $user) {
            $this->actingAs($user)->get(route('admin.subjects.import', $this->subject))->assertForbidden();
            $this->actingAs($user)->post(route('admin.subjects.import.store', $this->subject))->assertForbidden();
        }
    }
}
