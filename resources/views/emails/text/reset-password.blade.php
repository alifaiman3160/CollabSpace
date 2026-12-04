{{-- Plain-text version of emails/reset-password. Values are written raw: this is not HTML. --}}
@php($app = config('app.name'))
RESET YOUR PASSWORD

Hello {!! $user->name !!},

Someone asked to reset the password on your {!! $app !!} account ({!! $user->email !!}). If that was you, open the address below to choose a new one.

Choose a new password
{!! $resetUrl !!}

This link expires in {!! $expiresInMinutes !!} minutes and works once. After that, ask for another from the sign-in screen.

If it was not you, nothing has changed and you do not need to do anything. Your current password still works, and nobody can use this link without opening this email. If these keep arriving, tell your faculty administrator.

Thanks,
{!! $app !!}

--
This message was sent automatically by {!! $app !!}. Please do not reply.
{!! \App\Support\MailUrl::base() !!}
