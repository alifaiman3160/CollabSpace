<?php

namespace Tests\Feature\Admin;

use App\Mail\AccountCreated;
use App\Models\User;
use App\Support\StudentEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A student's email is made from the matriculation number (App\Support\StudentEmail), unless the administrator
 * chooses "Another address" and types one. The number must be in the university's shape.
 * Lecturers and administrators still type their own address.
 */
class StudentEmailTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    }

    /** @param  array<string, mixed>  $fields */
    protected function createStudent(array $fields = []): TestResponse
    {
        return $this->actingAs($this->admin)->post(route('admin.users.store'), $fields + [
            'name' => 'AHMAD DANIAL BIN RAZAK',
            'role' => 'student',
            'matric_no' => 'CB23120',
        ]);
    }

    public function test_a_new_student_gets_the_address_made_from_the_matric_number(): void
    {
        $this->createStudent()->assertSessionHasNoErrors()->assertRedirect(route('admin.users'));

        $user = User::where('matric_no', 'CB23120')->sole();
        $this->assertSame('cb23120@adab.umpsa.edu.my', $user->email);
        Mail::assertSent(AccountCreated::class, fn ($mail) => $mail->hasTo('cb23120@adab.umpsa.edu.my'));
    }

    public function test_an_address_sent_without_choosing_another_is_ignored(): void
    {
        $this->createStudent(['email' => 'my.personal@gmail.com'])->assertSessionHasNoErrors();
        $this->createStudent(['matric_no' => 'CB23121', 'email_choice' => 'matric', 'email' => 'other.personal@gmail.com'])->assertSessionHasNoErrors();

        $this->assertSame('cb23120@adab.umpsa.edu.my', User::where('matric_no', 'CB23120')->sole()->email);
        $this->assertSame('cb23121@adab.umpsa.edu.my', User::where('matric_no', 'CB23121')->sole()->email);
        $this->assertDatabaseMissing('users', ['email' => 'my.personal@gmail.com']);
    }

    public function test_the_administrator_can_give_a_student_another_address(): void
    {
        $this->createStudent(['email_choice' => 'other', 'email' => ' Ahmad.Danial@Gmail.com '])
            ->assertSessionHasNoErrors();

        $user = User::where('matric_no', 'CB23120')->sole();
        $this->assertSame('ahmad.danial@gmail.com', $user->email);
        Mail::assertSent(AccountCreated::class, fn ($mail) => $mail->hasTo('ahmad.danial@gmail.com'));
    }

    public function test_another_address_must_be_given_and_valid_and_free(): void
    {
        $this->createStudent(['email_choice' => 'other', 'email' => ''])
            ->assertSessionHasErrors(['email' => "Type the student's email address, or use their university address."]);

        $this->createStudent(['email_choice' => 'other', 'email' => 'not-an-address'])->assertSessionHasErrors('email');

        User::factory()->lecturer()->create(['email' => 'taken@gmail.com']);
        $this->createStudent(['email_choice' => 'other', 'email' => 'taken@gmail.com'])->assertSessionHasErrors('email');

        $this->assertSame(0, User::where('role', 'student')->count());
    }

    public function test_a_student_with_another_address_keeps_it_when_saved(): void
    {
        $student = User::factory()->student()->create(['matric_no' => 'CB23120', 'email' => 'own.address@gmail.com']);

        // The form opens on "Another address" for them, with their address in it.
        $this->actingAs($this->admin)->get(route('admin.users.edit', $student))
            ->assertOk()
            ->assertSee("emailChoice: 'other'", false)
            ->assertSee('value="own.address@gmail.com"', false);

        $this->actingAs($this->admin)->put(route('admin.users.update', $student), [
            'name' => $student->name, 'role' => 'student', 'matric_no' => 'CB23120',
            'email_choice' => 'other', 'email' => 'own.address@gmail.com',
        ])->assertSessionHasNoErrors();

        $this->assertSame('own.address@gmail.com', $student->fresh()->email);
    }

    public function test_a_lower_case_matric_number_with_spaces_is_tidied(): void
    {
        $this->createStudent(['matric_no' => '  cb23120 '])->assertSessionHasNoErrors();

        $user = User::where('matric_no', 'CB23120')->sole();
        $this->assertSame('cb23120@adab.umpsa.edu.my', $user->email);
    }

    public function test_a_matric_number_in_the_wrong_shape_is_refused_and_nothing_is_created(): void
    {
        foreach (['A21EC0024', 'CB2312', 'CB231200', '1B23120', 'CB-23120'] as $bad) {
            $this->createStudent(['matric_no' => $bad])
                ->assertSessionHasErrors(['matric_no' => StudentEmail::formatMessage()])
                ->assertSessionDoesntHaveErrors('email');
        }

        $this->assertSame(0, User::where('role', 'student')->count());
    }

    public function test_a_missing_matric_number_shows_only_that_error(): void
    {
        $this->createStudent(['matric_no' => ''])
            ->assertSessionHasErrors('matric_no')
            ->assertSessionDoesntHaveErrors('email');
    }

    public function test_an_address_already_taken_is_explained_in_terms_of_the_matric_number(): void
    {
        // A lecturer who happens to own the address the number would make.
        User::factory()->lecturer()->create(['email' => 'cb23120@adab.umpsa.edu.my']);

        $this->createStudent()->assertSessionHasErrors([
            'email' => 'The email made from this matriculation number already belongs to another account. Use another address for this student, or check the number.',
        ]);
    }

    public function test_changing_the_matric_number_changes_the_address(): void
    {
        $student = User::factory()->student()->create(['matric_no' => 'CB23120', 'email' => 'old.personal@gmail.com']);

        $this->actingAs($this->admin)->put(route('admin.users.update', $student), [
            'name' => $student->name, 'role' => 'student', 'matric_no' => 'CB23121', 'email' => 'ignored@gmail.com',
        ])->assertSessionHasNoErrors();

        $fresh = $student->fresh();
        $this->assertSame('CB23121', $fresh->matric_no);
        $this->assertSame('cb23121@adab.umpsa.edu.my', $fresh->email);
    }

    public function test_choosing_the_university_address_moves_a_personal_one_onto_it(): void
    {
        $student = User::factory()->student()->create(['matric_no' => 'CB23120', 'email' => 'old.personal@gmail.com']);

        $this->actingAs($this->admin)->put(route('admin.users.update', $student), [
            'name' => $student->name, 'role' => 'student', 'matric_no' => 'CB23120', 'email_choice' => 'matric',
        ])->assertSessionHasNoErrors();

        $this->assertSame('cb23120@adab.umpsa.edu.my', $student->fresh()->email);
    }

    public function test_a_lecturer_still_types_their_address_and_it_is_required(): void
    {
        $this->actingAs($this->admin)->post(route('admin.users.store'), [
            'name' => 'Dr Aminah', 'role' => 'lecturer', 'email' => '',
        ])->assertSessionHasErrors('email');

        $this->actingAs($this->admin)->post(route('admin.users.store'), [
            'name' => 'Dr Aminah', 'role' => 'lecturer', 'email' => 'Aminah@UMPSA.edu.my',
        ])->assertSessionHasNoErrors();

        $lecturer = User::where('role', 'lecturer')->sole();
        $this->assertSame('aminah@umpsa.edu.my', $lecturer->email);
        $this->assertNull($lecturer->matric_no);
    }

    public function test_the_domain_comes_from_the_settings(): void
    {
        config(['collabspace.student_email_domain' => 'student.example.test']);

        $this->createStudent()->assertSessionHasNoErrors();

        $this->assertSame('cb23120@student.example.test', User::where('matric_no', 'CB23120')->sole()->email);
    }

    public function test_the_form_shows_the_address_instead_of_an_email_field_for_students(): void
    {
        $html = $this->actingAs($this->admin)->get(route('admin.users.create'))->assertOk()->getContent();

        $this->assertStringContainsString('data-student-email', $html);
        $this->assertStringContainsString('University address', $html);
        $this->assertStringContainsString('Another address', $html);
        $this->assertStringContainsString("emailChoice: 'matric'", $html);
        $this->assertStringContainsString('placeholder="CB23120"', $html);
        // The typed field is still there for lecturers and administrators, switched off for a student.
        $this->assertStringContainsString('data-email-field', $html);
    }

    public function test_the_helper_checks_the_shape_and_makes_the_address(): void
    {
        $this->assertTrue(StudentEmail::isValid('CB23120'));
        $this->assertTrue(StudentEmail::isValid(' rc26066 '));
        $this->assertFalse(StudentEmail::isValid('A21EC0024'));
        $this->assertFalse(StudentEmail::isValid(null));
        $this->assertFalse(StudentEmail::isValid(''));
        $this->assertSame('rc26066@adab.umpsa.edu.my', StudentEmail::for('RC26066'));
        $this->assertSame('CB23120', StudentEmail::normalise(' cb23120 '));
        $this->assertNull(StudentEmail::normalise('   '));
    }
}
