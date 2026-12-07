<?php

namespace Tests\Feature\Auth;

use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Requests\Auth\LoginRequest;
use App\Mail\PasswordResetLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * S2 and R1 of the security audit: how many wrong sign-ins, from where, before a pause; and the reset-link form, which
 * is throttled and answers every address alike.
 */
class LoginLimitsTest extends TestCase
{
    use RefreshDatabase;

    protected function failFrom(string $ip, string $email)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/login', ['email' => $email, 'password' => 'wrong-password']);
    }

    protected function signInFrom(string $ip, User $user)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/login', ['email' => $user->email, 'password' => 'password']);
    }

    protected function assertPaused($response): void
    {
        $response->assertSessionHasErrors('email');
        $this->assertStringContainsString('Too many login attempts', session('errors')->first('email'));
        $this->assertGuest();
    }

    public function test_the_limits_are_the_ones_agreed(): void
    {
        $this->assertSame(['email_ip' => [10, 60], 'ip' => [20, 60], 'email' => [10, 60]], LoginRequest::LIMITS);
    }

    public function test_ten_wrong_passwords_mean_a_wait_of_one_minute_at_most(): void
    {
        $user = User::factory()->create(['must_change_password' => false]);

        foreach (range(1, 10) as $i) {
            $this->failFrom('203.0.113.7', $user->email);
        }

        $this->assertPaused($this->signInFrom('203.0.113.7', $user));
        preg_match('/try again in (\d+) seconds/', session('errors')->first('email'), $m);
        $this->assertLessThanOrEqual(60, (int) ($m[1] ?? 999));

        $this->travel(61)->seconds();

        $this->signInFrom('203.0.113.7', $user)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user);
    }

    public function test_one_address_spraying_many_accounts_is_paused_after_twenty_failures_a_minute(): void
    {
        $victim = User::factory()->create(['must_change_password' => false]);

        // Twenty wrong passwords for twenty different addresses, each well under its own limit.
        foreach (range(1, 20) as $i) {
            $this->failFrom('203.0.113.7', "guess{$i}@student.test");
        }

        // The twenty-first, even with the right password for a real account, is refused from that address...
        $this->assertPaused($this->signInFrom('203.0.113.7', $victim));

        // ...and only from that address.
        $this->signInFrom('198.51.100.9', $victim)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($victim);
    }

    public function test_one_account_tried_from_many_addresses_is_paused_after_ten_failures(): void
    {
        $user = User::factory()->create(['must_change_password' => false]);

        // Ten failures, each from a different machine, each under the per-address limits.
        foreach (range(1, 10) as $i) {
            $this->failFrom("203.0.113.{$i}", $user->email);
        }

        // A fresh machine with the right password is still paused: the account is being guessed.
        $this->assertPaused($this->signInFrom('198.51.100.50', $user));

        // It is a pause, not a lockout: after the one-minute window the owner gets in.
        $this->travel(61)->seconds();

        $this->signInFrom('198.51.100.50', $user)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user);
    }

    public function test_ten_per_account_and_address_then_a_pause(): void
    {
        $user = User::factory()->create(['must_change_password' => false]);

        foreach (range(1, 10) as $i) {
            $this->failFrom('203.0.113.7', $user->email);
        }

        $this->assertPaused($this->signInFrom('203.0.113.7', $user));
    }

    public function test_a_successful_sign_in_clears_the_account_count_but_not_the_address_count(): void
    {
        $user = User::factory()->create(['must_change_password' => false]);

        foreach (range(1, 4) as $i) {
            $this->failFrom('203.0.113.7', $user->email);
        }

        $this->signInFrom('203.0.113.7', $user)->assertSessionHasNoErrors();
        $this->post('/logout');

        // The account's own count starts again...
        foreach (range(1, 4) as $i) {
            $this->failFrom('203.0.113.7', $user->email);
        }
        $this->signInFrom('203.0.113.7', $user)->assertSessionHasNoErrors();
        $this->post('/logout');

        // ...while the address keeps counting its failures (8 so far): 12 more reach 20, then it pauses.
        foreach (range(1, 12) as $i) {
            $this->failFrom('203.0.113.7', "other{$i}@student.test");
        }

        $this->assertPaused($this->signInFrom('203.0.113.7', $user));
    }

    public function test_a_correct_password_does_not_count_against_anyone(): void
    {
        $user = User::factory()->create(['must_change_password' => false]);

        // A busy campus address: many people signing in correctly is never a reason to pause it.
        foreach (range(1, 25) as $i) {
            $this->signInFrom('203.0.113.7', $user)->assertSessionHasNoErrors();
            $this->post('/logout');
        }

        $this->signInFrom('203.0.113.7', $user)->assertSessionHasNoErrors();
    }

    /*
    | The reset-link form (R1)
    */

    public function test_the_reset_form_answers_a_real_and_an_unknown_address_alike(): void
    {
        Mail::fake();
        $user = User::factory()->create();

        $real = $this->from(route('password.request'))->post('/forgot-password', ['email' => $user->email]);
        $realStatus = session('status');

        $unknown = $this->from(route('password.request'))->post('/forgot-password', ['email' => 'nobody@student.test']);
        $unknownStatus = session('status');

        $real->assertRedirect(route('password.request'))->assertSessionHasNoErrors();
        $unknown->assertRedirect(route('password.request'))->assertSessionHasNoErrors();
        $this->assertSame(PasswordResetLinkController::SENT, $realStatus);
        $this->assertSame($realStatus, $unknownStatus);

        // Only the real one gets a mail.
        Mail::assertSent(PasswordResetLink::class, 1);
    }

    public function test_asking_again_within_the_minute_gets_the_same_answer_too(): void
    {
        Mail::fake();
        $user = User::factory()->create();

        $this->post('/forgot-password', ['email' => $user->email]);

        // The broker refuses a second token within 60 seconds; saying so would reveal the account exists.
        $this->post('/forgot-password', ['email' => $user->email])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', PasswordResetLinkController::SENT);

        Mail::assertSent(PasswordResetLink::class, 1);
    }

    public function test_the_reset_form_is_throttled_to_six_a_minute(): void
    {
        Mail::fake();

        foreach (range(1, 6) as $i) {
            $this->post('/forgot-password', ['email' => "someone{$i}@student.test"])->assertRedirect();
        }

        $this->post('/forgot-password', ['email' => 'someone7@student.test'])->assertStatus(429);

        $this->travel(61)->seconds();

        $this->post('/forgot-password', ['email' => 'someone8@student.test'])->assertRedirect();
    }
}
