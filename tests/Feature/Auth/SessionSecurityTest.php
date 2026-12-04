<?php

namespace Tests\Feature\Auth;

use App\Mail\AccountCreated;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsFormationCohort;
use Tests\TestCase;

/**
 * A password change ends every other sign-in (S1 of the security audit), on pages and on Livewire actions alike, while
 * the session that made the change carries on. And the Livewire endpoint now runs the page's own role, forced
 * password change and deactivation checks.
 *
 * "Another device" is a request whose session still holds the hash of the old password, which is exactly what a
 * browser that signed in before the change sends (see AuthenticateSession, which stores that hash in every session).
 */
class SessionSecurityTest extends TestCase
{
    use BuildsFormationCohort;
    use RefreshDatabase;

    protected User $student;

    protected Group $group;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->buildCohort();
        $this->student = $this->cohort[0];
        $this->group = $this->makeGroup('Group A', [$this->cohort[0], $this->cohort[1]]);
    }

    /** What a browser signed in before the change still carries. */
    protected function oldDevice(User $user, string $oldHash): static
    {
        return $this->actingAs($user)->withSession(['password_hash_web' => Auth::guard('web')->hashPasswordForCookie($oldHash)]);
    }

    protected function signOutOfTests(): void
    {
        Auth::guard('web')->logout();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }

    /*
    | Own change, on the account page
    */

    public function test_changing_your_own_password_signs_out_other_devices_and_keeps_this_one(): void
    {
        $oldHash = $this->student->password;
        $oldRemember = $this->student->remember_token;

        $response = $this->actingAs($this->student)->put(route('account.password'), [
            'current_password' => 'password',
            'password' => 'a-new-password-1',
            'password_confirmation' => 'a-new-password-1',
        ]);

        $response->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Your password has been changed. You have been signed out on other devices.');

        $fresh = $this->student->fresh();

        // This session now carries the new password's hash, so it stays signed in.
        $this->assertSame(Auth::guard('web')->hashPasswordForCookie($fresh->password), session('password_hash_web'));
        $this->actingAs($fresh)->get(route('account'))->assertOk();

        // No "Remember me" cookie from before the change works any more.
        $this->assertNotSame($oldRemember, $fresh->remember_token);

        // A browser signed in before the change is signed out on its next request.
        $this->signOutOfTests();
        $this->oldDevice($fresh, $oldHash)->get(route('account'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_the_forced_change_from_a_temporary_password_keeps_this_session_and_ends_others(): void
    {
        $this->student->forceFill(['must_change_password' => true])->save();
        $oldHash = $this->student->password;

        $this->actingAs($this->student)->put(route('password.change.update'), [
            'current_password' => 'password',
            'password' => 'a-new-password-1',
            'password_confirmation' => 'a-new-password-1',
        ])->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));

        $fresh = $this->student->fresh();
        $this->assertFalse($fresh->must_change_password);
        $this->assertSame(Auth::guard('web')->hashPasswordForCookie($fresh->password), session('password_hash_web'));
        $this->actingAs($fresh)->get(route('student.dashboard'))->assertOk();

        $this->signOutOfTests();
        $this->oldDevice($fresh, $oldHash)->get(route('student.dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    /*
    | Someone else's reset: the administrator, or the emailed link
    */

    public function test_an_administrators_reset_signs_the_user_out_everywhere_but_not_the_administrator(): void
    {
        Mail::fake();
        $admin = User::factory()->admin()->create(['must_change_password' => false]);
        $oldHash = $this->student->password;
        $oldRemember = $this->student->remember_token;

        $this->actingAs($admin)->put(route('admin.users.password', $this->student))->assertSessionHasNoErrors();

        // The administrator carries on.
        $this->actingAs($admin)->get(route('admin.users'))->assertOk();

        $fresh = $this->student->fresh();
        $this->assertTrue($fresh->must_change_password);
        $this->assertNotSame($oldRemember, $fresh->remember_token);

        $this->signOutOfTests();
        $this->oldDevice($fresh, $oldHash)->get(route('student.dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_reset_from_the_emailed_link_signs_out_every_session(): void
    {
        $oldHash = $this->student->password;
        $oldRemember = $this->student->remember_token;
        $token = Password::broker()->createToken($this->student);

        $this->post(route('password.store'), [
            'token' => $token,
            'email' => $this->student->email,
            'password' => 'a-new-password-1',
            'password_confirmation' => 'a-new-password-1',
        ])->assertSessionHasNoErrors()->assertRedirect(route('login'));

        $fresh = $this->student->fresh();
        $this->assertNotSame($oldRemember, $fresh->remember_token);

        $this->oldDevice($fresh, $oldHash)->get(route('student.dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    /*
    | The sessions table, which is where sessions live on the server
    */

    public function test_with_database_sessions_the_other_rows_are_deleted_and_this_one_is_kept(): void
    {
        config(['session.driver' => 'database']);
        $other = $this->cohort[1];

        DB::table('sessions')->insert([
            ['id' => 'laptop-session', 'user_id' => $this->student->id, 'ip_address' => null, 'user_agent' => null, 'payload' => '', 'last_activity' => time()],
            ['id' => 'phone-session', 'user_id' => $this->student->id, 'ip_address' => null, 'user_agent' => null, 'payload' => '', 'last_activity' => time()],
            ['id' => 'classmate-session', 'user_id' => $other->id, 'ip_address' => null, 'user_agent' => null, 'payload' => '', 'last_activity' => time()],
        ]);

        $this->actingAs($this->student)->put(route('account.password'), [
            'current_password' => 'password',
            'password' => 'a-new-password-1',
            'password_confirmation' => 'a-new-password-1',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('sessions', ['id' => 'laptop-session']);
        $this->assertDatabaseMissing('sessions', ['id' => 'phone-session']);
        // Somebody else's session is untouched.
        $this->assertDatabaseHas('sessions', ['id' => 'classmate-session']);
        // The session that made the change was written back, still signed in as the student.
        $this->assertSame(1, DB::table('sessions')->where('user_id', $this->student->id)->count());
    }

    public function test_with_database_sessions_an_administrators_reset_deletes_every_row_of_that_user(): void
    {
        Mail::fake();
        config(['session.driver' => 'database']);
        $admin = User::factory()->admin()->create(['must_change_password' => false]);

        DB::table('sessions')->insert([
            ['id' => 'student-session', 'user_id' => $this->student->id, 'ip_address' => null, 'user_agent' => null, 'payload' => '', 'last_activity' => time()],
        ]);

        $this->actingAs($admin)->put(route('admin.users.password', $this->student))->assertSessionHasNoErrors();

        $this->assertSame(0, DB::table('sessions')->where('user_id', $this->student->id)->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $admin->id)->count());
    }

    /*
    | Livewire actions (/livewire/update)
    */

    /** The task board's snapshot, as the browser holds it after loading the page. */
    protected function boardSnapshot(User $as): string
    {
        $html = $this->actingAs($as)->get(route('student.board.show', $this->group))->assertOk()->getContent();

        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);

        foreach ($matches[1] as $encoded) {
            $snapshot = html_entity_decode($encoded, ENT_QUOTES);

            if ((json_decode($snapshot, true)['memo']['name'] ?? null) === 'task-board') {
                return $snapshot;
            }
        }

        $this->fail('The board page carries no task-board snapshot.');
    }

    /**
     * One Livewire action, sent the way livewire.js sends it: a JSON body with Content-type and X-Livewire, and no
     * Accept: application/json (postJson would add one, which the browser never sends).
     */
    protected function livewireCall(string $snapshot, string $method)
    {
        $body = json_encode([
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => new \stdClass,
                'calls' => [['method' => $method, 'params' => [], 'metadata' => new \stdClass]],
            ]],
        ]);

        return $this->call('POST', app('livewire')->getUpdateUri(), [], $this->prepareCookiesForRequest(), [], $this->transformHeadersToServerVars([
            'Content-Type' => 'application/json',
            'X-Livewire' => '1',
        ]), $body);
    }

    public function test_a_livewire_action_still_works_for_a_normal_session(): void
    {
        $snapshot = $this->boardSnapshot($this->student);

        $this->livewireCall($snapshot, 'toggleForm')->assertOk();
        $this->assertAuthenticatedAs($this->student);
    }

    public function test_a_livewire_action_from_a_session_older_than_the_password_is_signed_out(): void
    {
        $snapshot = $this->boardSnapshot($this->student);
        $oldHash = $this->student->password;

        // The password is changed on another device.
        $this->student->forceFill(['password' => Hash::make('changed-elsewhere-1')])->save();

        $this->signOutOfTests();
        $this->oldDevice($this->student->fresh(), $oldHash);

        // Livewire follows the redirect, so the tab lands on the sign-in page.
        $this->livewireCall($snapshot, 'toggleForm')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_livewire_action_waits_for_a_forced_password_change(): void
    {
        $snapshot = $this->boardSnapshot($this->student);

        // The administrator issued a temporary password while the tab was open (same password hash here, so only
        // the forced-change check is being tested).
        $this->student->forceFill(['must_change_password' => true])->save();

        $this->livewireCall($snapshot, 'toggleForm')->assertRedirect(route('password.change'));
    }

    public function test_a_livewire_action_from_a_deactivated_account_is_signed_out(): void
    {
        $snapshot = $this->boardSnapshot($this->student);

        $this->student->forceFill(['is_active' => false])->save();

        $this->livewireCall($snapshot, 'toggleForm')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_livewire_snapshot_from_a_student_page_cannot_be_used_by_another_role(): void
    {
        $snapshot = $this->boardSnapshot($this->student);

        $this->signOutOfTests();
        $this->actingAs($this->lecturer);

        // The page's own role:student check runs again for the action.
        $this->livewireCall($snapshot, 'toggleForm')->assertForbidden();
    }

    /*
    | A brand new account is not affected
    */

    public function test_a_new_account_signs_in_with_its_temporary_password_and_must_change_it(): void
    {
        Mail::fake();
        $admin = User::factory()->admin()->create(['must_change_password' => false]);

        $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Nurul Izzah Hamzah',
            'email' => 'nurul.izzah@student.collabspace.test',
            'role' => 'student',
            'matric_no' => 'A21EC0024',
        ])->assertSessionHasNoErrors();

        $temporary = null;
        Mail::assertSent(AccountCreated::class, function (AccountCreated $mail) use (&$temporary) {
            $temporary = $mail->temporaryPassword;

            return true;
        });

        $this->signOutOfTests();

        // Signing in with the temporary password works, and lands on the forced change.
        $this->post('/login', ['email' => 'nurul.izzah@student.collabspace.test', 'password' => $temporary])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('dashboard', absolute: false));

        $user = User::where('email', 'nurul.izzah@student.collabspace.test')->first();
        $this->assertAuthenticatedAs($user);
        $this->get(route('student.dashboard'))->assertRedirect(route('password.change'));

        // Changing it lets them in, in the same session.
        $this->put(route('password.change.update'), [
            'current_password' => $temporary,
            'password' => 'my-own-password-1',
            'password_confirmation' => 'my-own-password-1',
        ])->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));

        $this->assertFalse($user->fresh()->must_change_password);
        $this->get(route('student.dashboard'))->assertOk();
    }
}
