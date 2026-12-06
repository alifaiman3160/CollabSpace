<?php

namespace Tests\Feature\Account;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * S4 of the security audit: a new email address needs the current password, because reset links go to it. A name
 * change, or saving the same address, does not.
 */
class EmailChangeTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        // A lecturer: only lecturers and administrators type their own address. A student's is made from the
        // matriculation number and cannot be changed (AccountAndScreensTest).
        $this->user = User::factory()->lecturer()->create([
            'email' => 'alif@student.collabspace.test',
            'must_change_password' => false,
        ]);
    }

    public function test_a_new_address_without_the_password_is_refused(): void
    {
        $this->actingAs($this->user)
            ->from(route('account'))
            ->patch(route('account.update'), ['name' => $this->user->name, 'email' => 'taken.over@example.test'])
            ->assertRedirect(route('account'))
            ->assertSessionHasErrors(['email_current_password' => 'Enter your current password to change your email address.']);

        $this->assertSame('alif@student.collabspace.test', $this->user->fresh()->email);
    }

    public function test_a_new_address_with_a_wrong_password_is_refused(): void
    {
        $this->actingAs($this->user)
            ->patch(route('account.update'), [
                'name' => $this->user->name,
                'email' => 'taken.over@example.test',
                'email_current_password' => 'not-the-password',
            ])
            ->assertSessionHasErrors(['email_current_password' => 'That is not your current password.']);

        $this->assertSame('alif@student.collabspace.test', $this->user->fresh()->email);
    }

    public function test_a_new_address_with_the_password_is_saved(): void
    {
        $this->actingAs($this->user)
            ->patch(route('account.update'), [
                'name' => $this->user->name,
                'email' => 'alif.new@student.collabspace.test',
                'email_current_password' => 'password',
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Your details have been updated.');

        $this->assertSame('alif.new@student.collabspace.test', $this->user->fresh()->email);
    }

    public function test_the_same_address_needs_no_password(): void
    {
        $this->actingAs($this->user)
            ->patch(route('account.update'), ['name' => 'Alif A. Jaafar', 'email' => 'alif@student.collabspace.test'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Alif A. Jaafar', $this->user->fresh()->name);
    }

    public function test_the_error_shows_under_the_email_form_only(): void
    {
        $this->actingAs($this->user)
            ->from(route('account'))
            ->patch(route('account.update'), ['name' => $this->user->name, 'email' => 'taken.over@example.test']);

        $html = $this->actingAs($this->user)->get(route('account'))->assertOk()->getContent();

        // The field is on the page, shown because of the error, under its own name: the password form's own
        // current_password field is not marked wrong.
        $this->assertStringContainsString('name="email_current_password"', $html);
        $this->assertSame(1, substr_count($html, 'Enter your current password to change your email address.'));
        $this->assertStringContainsString('Needed to change your email address', $html);
    }

    public function test_the_password_field_is_hidden_until_the_address_changes(): void
    {
        $html = $this->actingAs($this->user)->get(route('account'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/data-email-password[^>]*x-show="email.trim\(\) !== original"[^>]*x-cloak/s', $html);
    }
}
