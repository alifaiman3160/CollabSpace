<?php

namespace Tests\Feature\Admin;

use App\Mail\AccountCreated;
use App\Models\Enrolment;
use App\Models\Section;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Sign-in emails for a class: sent only when the administrator presses the button on the subject page, only to the
 * students of that subject who have not signed in yet, with the password made when the email goes out.
 * Mail is faked throughout: nothing leaves the test.
 */
class SignInEmailTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Subject $subject;

    protected Section $section;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->admin = User::factory()->admin()->create(['must_change_password' => false, 'name' => 'Admin Person']);
        $lecturer = User::factory()->lecturer()->create();
        $this->subject = Subject::create(['lecturer_id' => $lecturer->id, 'code' => 'DRC1123', 'name' => 'Database Systems', 'group_size' => 4]);
        $this->section = Section::create(['subject_id' => $this->subject->id, 'name' => '03A']);
    }

    protected function enrolled(array $attributes = [], ?Subject $subject = null): User
    {
        $subject ??= $this->subject;
        $section = $subject->is($this->subject) ? $this->section : Section::create(['subject_id' => $subject->id, 'name' => '1A']);
        $student = User::factory()->student()->create($attributes + ['must_change_password' => true]);
        Enrolment::create(['user_id' => $student->id, 'subject_id' => $subject->id, 'section_id' => $section->id]);

        return $student;
    }

    /** Posts the ticked students; by default every student account there is, to show the server keeps only the right ones. */
    protected function send(?array $ids = null)
    {
        return $this->actingAs($this->admin)->post(route('admin.subjects.signin-emails', $this->subject), [
            'students' => $ids ?? User::where('role', 'student')->pluck('id')->all(),
        ]);
    }

    public function test_the_preview_lists_who_would_get_one_and_shows_the_email_without_sending(): void
    {
        $this->enrolled(['name' => 'AHMAD DANIAL BIN RAZAK', 'matric_no' => 'CB24011', 'email' => 'cb24011@adab.umpsa.edu.my']);
        $this->enrolled(['name' => 'SITI MARIAM BINTI ABDUL LATIF', 'matric_no' => 'CB24048', 'email' => 'siti.mariam@gmail.com']);
        $this->enrolled(['name' => 'ALREADY SIGNED IN', 'must_change_password' => false]);

        $this->actingAs($this->admin)->get(route('admin.subjects.signin-emails.preview', $this->subject))
            ->assertOk()
            ->assertSee('AHMAD DANIAL BIN RAZAK')
            ->assertSee('cb24011@adab.umpsa.edu.my')
            ->assertSee('University address')
            ->assertSee('siti.mariam@gmail.com')
            ->assertSee('Another address')
            ->assertDontSee('ALREADY SIGNED IN')
            ->assertSee('Students who have already signed in are not listed: 1 in this subject.')
            ->assertSee('Your CollabSpace account is ready')
            ->assertSee('••••••••••••')
            ->assertSee('Send to 2 students');

        Mail::assertNothingSent();
    }

    public function test_only_the_ticked_students_get_an_email(): void
    {
        $ticked = $this->enrolled();
        $unticked = $this->enrolled();

        $this->send([$ticked->id])->assertRedirect(route('admin.subjects.edit', $this->subject));

        Mail::assertSent(AccountCreated::class, 1);
        Mail::assertSent(AccountCreated::class, fn ($m) => $m->user->is($ticked));
        Mail::assertNotSent(AccountCreated::class, fn ($m) => $m->user->is($unticked));
        $this->assertTrue($unticked->fresh()->must_change_password);
    }

    public function test_the_preview_is_closed_when_nobody_is_waiting(): void
    {
        $this->enrolled(['must_change_password' => false]);

        $this->actingAs($this->admin)->get(route('admin.subjects.signin-emails.preview', $this->subject))
            ->assertRedirect(route('admin.subjects.edit', $this->subject))
            ->assertSessionHasErrors('status');
    }

    public function test_the_subject_page_counts_who_has_not_signed_in_and_offers_the_button(): void
    {
        $this->enrolled();
        $this->enrolled();
        $this->enrolled(['must_change_password' => false]);

        $this->actingAs($this->admin)->get(route('admin.subjects.edit', $this->subject))
            ->assertOk()
            ->assertSee('2 of 3 enrolled students have not signed in yet.')
            ->assertSee('Students who have already signed in are never emailed.')
            ->assertSee('Send sign-in emails')
            ->assertSee(route('admin.subjects.signin-emails.preview', $this->subject), false);

        Mail::assertNothingSent();
    }

    public function test_no_button_when_everyone_has_signed_in(): void
    {
        $this->enrolled(['must_change_password' => false]);

        $this->actingAs($this->admin)->get(route('admin.subjects.edit', $this->subject))
            ->assertSee('has signed in. There is nobody to send to.')
            ->assertDontSee('data-send-signin', false);
    }

    public function test_only_this_subjects_students_who_have_not_signed_in_get_an_email(): void
    {
        $waiting = $this->enrolled(['email' => 'cb24011@adab.umpsa.edu.my', 'matric_no' => 'CB24011']);
        $signedIn = $this->enrolled(['must_change_password' => false]);
        $inactive = $this->enrolled(['is_active' => false]);
        $other = Subject::create(['lecturer_id' => $this->subject->lecturer_id, 'code' => 'BCS3323', 'name' => 'Software Engineering', 'group_size' => 4]);
        $elsewhere = $this->enrolled([], $other);
        $signedInPassword = $signedIn->password;

        $this->send()->assertSessionHas('status', 'Sign-in details sent to 1 student of DRC1123.');

        Mail::assertSent(AccountCreated::class, 1);
        Mail::assertSent(AccountCreated::class, function (AccountCreated $mail) use ($waiting) {
            return $mail->hasTo('cb24011@adab.umpsa.edu.my')
                && $mail->user->is($waiting)
                && $mail->createdBy === 'Admin Person'
                // The password in the email is the one the account now has.
                && Hash::check($mail->temporaryPassword, $waiting->fresh()->password);
        });

        $this->assertTrue($waiting->fresh()->must_change_password);
        $this->assertSame($signedInPassword, $signedIn->fresh()->password);
        Mail::assertNotSent(AccountCreated::class, fn ($m) => $m->user->is($inactive) || $m->user->is($elsewhere));
    }

    public function test_the_preview_sends_a_few_at_a_time_and_reports_each_one(): void
    {
        $one = $this->enrolled();
        $two = $this->enrolled();
        $signedIn = $this->enrolled(['must_change_password' => false]);
        $stranger = User::factory()->student()->create(['must_change_password' => true]);   // not in this subject

        $this->actingAs($this->admin)
            ->postJson(route('admin.subjects.signin-emails', $this->subject), ['students' => [$one->id, $two->id, $signedIn->id, $stranger->id]])
            ->assertOk()
            ->assertExactJson(['results' => [
                ['id' => $one->id, 'status' => 'sent'],
                ['id' => $two->id, 'status' => 'sent'],
                ['id' => $signedIn->id, 'status' => 'skipped'],
                ['id' => $stranger->id, 'status' => 'skipped'],
            ]]);

        // Sent at once: no queue in between.
        Mail::assertSent(AccountCreated::class, 2);
        $this->assertSame(0, \DB::table('jobs')->count());
        Mail::assertNotSent(AccountCreated::class, fn ($m) => $m->user->is($signedIn) || $m->user->is($stranger));
    }

    public function test_a_batch_is_kept_small(): void
    {
        $ids = collect(range(1, 6))->map(fn () => $this->enrolled()->id)->all();

        $this->actingAs($this->admin)
            ->postJson(route('admin.subjects.signin-emails', $this->subject), ['students' => $ids])
            ->assertStatus(422);

        Mail::assertNothingSent();
    }

    public function test_an_email_the_mail_server_refuses_is_reported_and_can_be_sent_again(): void
    {
        $student = $this->enrolled();
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('Connection refused'));

        $this->actingAs($this->admin)
            ->postJson(route('admin.subjects.signin-emails', $this->subject), ['students' => [$student->id]])
            ->assertOk()
            ->assertExactJson(['results' => [['id' => $student->id, 'status' => 'failed']]]);

        // Still waiting, so it is listed again and can be sent.
        $this->assertTrue($student->fresh()->must_change_password);
        $this->actingAs($this->admin)->get(route('admin.subjects.signin-emails.preview', $this->subject))
            ->assertOk()->assertSee($student->name);
    }

    public function test_the_page_sends_from_the_browser_and_shows_progress(): void
    {
        $this->enrolled();

        $this->actingAs($this->admin)->get(route('admin.subjects.signin-emails.preview', $this->subject))
            ->assertOk()
            ->assertSee('x-on:submit.prevent="start()"', false)
            ->assertSee('data-send-progress', false)
            ->assertSee('sent straight away while this page stays open');
    }

    public function test_nothing_to_send_is_reported(): void
    {
        $signedIn = $this->enrolled(['must_change_password' => false]);
        $this->enrolled();

        $this->send([$signedIn->id])->assertSessionHasErrors('status');
        $this->send([])->assertSessionHasErrors('status');
        Mail::assertNothingSent();
    }

    public function test_only_the_administrator_can_send(): void
    {
        $this->enrolled();

        foreach ([User::factory()->lecturer()->create(['must_change_password' => false]), User::factory()->student()->create(['must_change_password' => false])] as $user) {
            $this->actingAs($user)->post(route('admin.subjects.signin-emails', $this->subject))->assertForbidden();
        }

        Mail::assertNothingSent();
    }

    public function test_nothing_is_left_on_a_queue_or_the_scheduler(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'queue:work'));

        $this->assertCount(0, $events);
    }
}
