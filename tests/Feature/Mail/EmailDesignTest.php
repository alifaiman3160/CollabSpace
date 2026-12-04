<?php

namespace Tests\Feature\Mail;

use App\Console\Commands\PreviewMail;
use App\Mail\AccountCreated;
use App\Mail\PasswordResetLink;
use App\Mail\TemporaryPasswordIssued;
use App\Models\User;
use App\Support\MailUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The CollabSpace email design: links on APP_URL, the hosted logo, the details that must survive the redesign, a
 * plain-text version with full addresses, and the house style of no colons in the wording.
 */
class EmailDesignTest extends TestCase
{
    use RefreshDatabase;

    protected const APP_URL = 'https://collabspace.example.test';

    protected User $student;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => self::APP_URL]);

        $this->student = User::factory()->student()->create([
            'name' => 'Nurul Izzah Hamzah',
            'email' => 'nurul.izzah@student.collabspace.test',
            'matric_no' => 'A21EC0024',
        ]);
    }

    /** @return array<string, Mailable> */
    protected function emails(): array
    {
        return [
            'account created' => new AccountCreated($this->student, 'Kx7m-Qp4v-3Rna', 'Alif Aiman'),
            'temporary password' => new TemporaryPasswordIssued($this->student, 'Mb6r-Yc3e-Jq9x', 'Alif Aiman'),
            'reset link' => new PasswordResetLink($this->student, MailUrl::route('password.reset', ['token' => 'abc', 'email' => $this->student->email]), 60),
        ];
    }

    /** The words a reader sees: no head, styles, comments or tags, entities decoded, addresses removed. */
    protected function readableText(string $html): string
    {
        $html = preg_replace('#<head\b.*?</head>#is', '', $html);
        $html = preg_replace('#<!--.*?-->#s', '', $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);

        return $this->withoutAddresses($text);
    }

    protected function withoutAddresses(string $text): string
    {
        return preg_replace('#https?://\S+#', '', $text);
    }

    public function test_every_link_and_image_is_on_app_url(): void
    {
        foreach ($this->emails() as $name => $mail) {
            [$html] = PreviewMail::render($mail);

            preg_match_all('/\b(?:href|src)="([^"]+)"/', $html, $m);
            $this->assertNotEmpty($m[1], "{$name} has no links.");

            foreach ($m[1] as $url) {
                $this->assertStringStartsWith(self::APP_URL.'/', html_entity_decode($url).'/', "{$name} links off APP_URL: {$url}");
            }
        }
    }

    public function test_links_use_app_url_even_when_the_site_was_opened_by_its_ip_address(): void
    {
        Mail::fake();
        $admin = User::factory()->admin()->create(['must_change_password' => false]);

        // The administrator reached the site by its bare IP; the email must still point at the configured address.
        $this->actingAs($admin)->post('http://52.175.50.12/admin/users', [
            'name' => 'Dr Tan', 'email' => 'tan@collabspace.test', 'role' => 'lecturer',
        ])->assertSessionHasNoErrors();

        Mail::assertSent(AccountCreated::class, function (AccountCreated $mail) {
            [$html, $text] = PreviewMail::render($mail);

            return ! str_contains($html.$text, '52.175.50.12')
                && str_contains($html, 'href="'.self::APP_URL.'/login"')
                && str_contains($text, self::APP_URL.'/login');
        });

        $this->post('http://52.175.50.12/logout');
        $this->app['auth']->forgetGuards();

        Mail::assertNotSent(PasswordResetLink::class);
        $this->post('http://52.175.50.12/forgot-password', ['email' => $this->student->email]);

        Mail::assertSent(PasswordResetLink::class, fn (PasswordResetLink $mail) => str_starts_with($mail->resetUrl, self::APP_URL.'/reset-password/'));
    }

    public function test_the_logo_is_hosted_on_app_url_with_alt_text_and_exists(): void
    {
        $this->assertFileExists(public_path('images/email-logo.png'));
        [$width, $height] = getimagesize(public_path('images/email-logo.png'));
        $this->assertSame([144, 144], [$width, $height], 'Three times the 48 px it is shown at.');

        foreach ($this->emails() as $name => $mail) {
            [$html] = PreviewMail::render($mail);

            $this->assertMatchesRegularExpression(
                '#<img src="'.preg_quote(self::APP_URL, '#').'/images/email-logo\.png" width="48" height="48" alt="CollabSpace"#',
                $html,
                "{$name} has no hosted logo.",
            );
        }
    }

    public function test_the_account_email_keeps_its_details_and_new_wording(): void
    {
        [$html, $text] = PreviewMail::render($this->emails()['account created']);

        foreach ([$html, $text] as $version) {
            $this->assertStringContainsString('Kx7m-Qp4v-3Rna', $version);
            $this->assertStringContainsString('Student', $version);
            $this->assertStringContainsString('A21EC0024', $version);
            $this->assertStringContainsString('nurul.izzah@student.collabspace.test', $version);
            $this->assertStringContainsString('What happens first', str_replace('WHAT HAPPENS FIRST', 'What happens first', $version));
            $this->assertStringContainsString(
                'Alif Aiman has created a CollabSpace account for you. CollabSpace is where your group coursework lives, with the shared task board, documents, group chat, and the contribution record your lecturer sees.',
                html_entity_decode($version, ENT_QUOTES),
            );
        }

        $this->assertStringContainsString('New account', $html);
        $this->assertStringContainsString('Your account is ready', $html);
        $this->assertStringContainsString('Group coursework, in one place', $html);
        // The temporary password sits in a monospace chip.
        $this->assertMatchesRegularExpression('/<span style="[^"]*monospace[^"]*">Kx7m-Qp4v-3Rna<\/span>/', $html);
    }

    public function test_the_footer_has_the_fallback_address_the_notice_and_the_home_link(): void
    {
        foreach ($this->emails() as $name => $mail) {
            [$html, $text] = PreviewMail::render($mail);

            $this->assertStringContainsString('If the button does not work, copy the address below into your browser.', $html, $name);
            $this->assertStringContainsString('This message was sent automatically by CollabSpace. Please do not reply.', $html, $name);
            $this->assertStringContainsString('This message was sent automatically by CollabSpace. Please do not reply.', $text, $name);
            $this->assertMatchesRegularExpression('#&copy; \d{4} <a href="'.preg_quote(self::APP_URL, '#').'"#', $html, $name);
        }
    }

    public function test_the_plain_text_versions_carry_the_full_addresses(): void
    {
        $expected = [
            'account created' => self::APP_URL.'/login',
            'temporary password' => self::APP_URL.'/login',
            'reset link' => self::APP_URL.'/reset-password/abc?email=nurul.izzah%40student.collabspace.test',
        ];

        foreach ($this->emails() as $name => $mail) {
            [, $text] = PreviewMail::render($mail);

            $this->assertStringContainsString($expected[$name], $text, $name);
            $this->assertStringNotContainsString('<', $text, "{$name}'s text version contains markup.");
            $this->assertStringNotContainsString('&amp;', $text, "{$name}'s text version contains HTML entities.");
        }
    }

    public function test_no_colons_in_the_wording_or_the_subjects(): void
    {
        foreach ($this->emails() as $name => $mail) {
            [$html, $text] = PreviewMail::render($mail);

            $this->assertStringNotContainsString(':', $this->readableText($html), "{$name} (HTML) has a colon in its wording.");
            $this->assertStringNotContainsString(':', $this->withoutAddresses($text), "{$name} (text) has a colon in its wording.");
            $this->assertStringNotContainsString(':', $mail->envelope()->subject, "{$name} has a colon in its subject.");
        }
    }

    public function test_the_html_is_safe_for_mail_clients(): void
    {
        foreach ($this->emails() as $name => $mail) {
            [$html] = PreviewMail::render($mail);

            $this->assertStringNotContainsStringIgnoringCase('<script', $html, $name);
            $this->assertStringNotContainsStringIgnoringCase('background-image', $html, $name);
            $this->assertStringNotContainsString('class="', preg_replace('/class="cs-[a-z-]+"/', '', $html), "{$name} relies on a class that is not one of the layout's own phone rules.");
            $this->assertStringContainsString('max-width: 560px', $html, $name);
            $this->assertStringContainsString('<meta name="viewport"', $html, $name);
        }
    }

    public function test_the_preview_command_writes_files_and_sends_nothing(): void
    {
        Mail::fake();
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'collabspace-mail-preview-test-'.uniqid();

        $this->artisan('mail:preview', ['--path' => $dir])->assertSuccessful();

        foreach (['account-created-student', 'account-created-lecturer', 'temporary-password', 'reset-password'] as $file) {
            $this->assertFileExists("{$dir}/{$file}.html");
            $this->assertFileExists("{$dir}/{$file}.txt");
        }

        Mail::assertNothingSent();
        $this->assertDatabaseCount('users', 1);

        array_map('unlink', glob("{$dir}/*"));
        rmdir($dir);
    }

    public function test_the_preview_command_refuses_to_run_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->artisan('mail:preview')->assertFailed();
    }
}
