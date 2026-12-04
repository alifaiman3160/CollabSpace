{{-- Plain-text version of emails/temporary-password. Values are written raw: this is not HTML. --}}
@php($app = config('app.name'))
YOUR PASSWORD HAS BEEN RESET

Hello {!! $user->name !!},

{!! $issuedBy ?: 'An administrator' !!} has issued you a new temporary password for {!! $app !!}. Your previous password stopped working the moment this was done.

YOUR TEMPORARY PASSWORD

Email                 {!! $user->email !!}
Temporary password    {!! $temporaryPassword !!}

Sign in to {!! $app !!}
{!! $loginUrl !!}

The password above is temporary. {!! $app !!} will ask you to replace it the first time you sign in with it, before you can reach anything else, so please do that soon and choose your own.

If you did not ask for this, tell your faculty administrator now. Somebody has reset your account without your knowledge.

Thanks,
{!! $app !!}

--
This message was sent automatically by {!! $app !!}. Please do not reply.
{!! \App\Support\MailUrl::base() !!}
