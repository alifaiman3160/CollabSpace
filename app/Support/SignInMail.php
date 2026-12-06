<?php

namespace App\Support;

use App\Mail\AccountCreated;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

/**
 * Emails one student their sign-in details, right now: a new temporary password, saved on the account and sent to
 * its address in the "account is ready" email.
 *
 * Sent while the administrator waits, a few students per request (SignInEmailController::BATCH), so nothing depends
 * on a queue worker or a cron entry on the server. The password exists only in this request and in the email.
 */
final class SignInMail
{
    /** Whether this account may be sent one: an active student who has never set their own password. */
    public static function canSend(User $user): bool
    {
        return $user->isStudent() && $user->is_active && $user->must_change_password;
    }

    /**
     * @throws \Throwable when the mail server refuses: the account then has a password nobody knows, which is no
     *                    worse than before, and it can simply be sent again.
     */
    public static function send(User $user, ?string $sentBy): void
    {
        $temporary = TemporaryPassword::generate();

        $user->forceFill(['password' => $temporary, 'must_change_password' => true])->save();

        Mail::to($user->email)->send(new AccountCreated($user, $temporary, $sentBy));
    }
}
