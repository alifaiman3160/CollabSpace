<?php

namespace App\Console\Commands;

use App\Mail\AccountCreated;
use App\Mail\PasswordResetLink;
use App\Mail\TemporaryPasswordIssued;
use App\Models\User;
use App\Support\MailUrl;
use Illuminate\Console\Command;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\File;

/**
 * Renders every CollabSpace email to HTML and plain-text files, to open in a browser. Nothing is sent and nothing is
 * written to the database: the people in them are made up and never saved.
 *
 *     php artisan mail:preview                      # into the system temp folder (outside the repository)
 *     php artisan mail:preview --path=C:/somewhere  # anywhere else
 *
 * The logo is shown from public/images on this computer, so the preview works without the site running; the emails
 * themselves load it from APP_URL. Refused in production, where there is nothing to preview against.
 */
class PreviewMail extends Command
{
    protected $signature = 'mail:preview {--path= : Folder to write the previews to (default: the system temp folder)}';

    protected $description = 'Render every email to HTML and text files to look at, without sending anything';

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('mail:preview is for development. It does not run with APP_ENV=production.');

            return self::FAILURE;
        }

        $dir = rtrim((string) ($this->option('path') ?: sys_get_temp_dir().DIRECTORY_SEPARATOR.'collabspace-mail-previews'), '/\\');
        File::ensureDirectoryExists($dir);

        $student = $this->person('Nurul Izzah Hamzah', 'nurul.izzah@student.example.test', 'student', 'A21EC0024');
        $lecturer = $this->person('Dr Tan Mei Ling', 'tan.meiling@example.test', 'lecturer');

        $emails = [
            'account-created-student' => new AccountCreated($student, 'Kx7m-Qp4v-3Rna', 'Alif Aiman'),
            'account-created-lecturer' => new AccountCreated($lecturer, 'Pw4n-Hs8d-Tz2k', null),
            'temporary-password' => new TemporaryPasswordIssued($student, 'Mb6r-Yc3e-Jq9x', 'Alif Aiman'),
            'reset-password' => new PasswordResetLink(
                $student,
                MailUrl::route('password.reset', ['token' => str_repeat('0', 64), 'email' => $student->email]),
                (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60),
            ),
        ];

        $logo = 'file:///'.str_replace('\\', '/', public_path('images/email-logo.png'));
        $rows = [];

        foreach ($emails as $name => $mail) {
            [$html, $text] = $this->render($mail);

            File::put("{$dir}/{$name}.html", str_replace(MailUrl::asset('images/email-logo.png'), $logo, $html));
            File::put("{$dir}/{$name}.txt", $text);

            $rows[] = [$name, $mail->envelope()->subject];
        }

        $this->table(['File (.html and .txt)', 'Subject'], $rows);
        $this->info("Written to {$dir}");
        $this->line('Open any .html file in a browser. Narrow the window to about 375 px to see the phone layout.');

        return self::SUCCESS;
    }

    protected function person(string $name, string $email, string $role, ?string $matric = null): User
    {
        return (new User)->forceFill(['id' => 0, 'name' => $name, 'email' => $email, 'role' => $role, 'matric_no' => $matric]);
    }

    /** @return array{0: string, 1: string} the HTML and plain-text bodies, exactly as they would be sent */
    public static function render(Mailable $mail): array
    {
        $method = new \ReflectionMethod($mail, 'renderForAssertions');

        return $method->invoke($mail);
    }
}
