{{-- Plain-text version of emails/account-created. Values are written raw ({!! !!}): this is not HTML, so escaping would print &amp; for "&". --}}
@php($app = config('app.name'))
YOUR ACCOUNT IS READY

Hello {!! $user->name !!},

{!! $createdBy ?: 'An administrator' !!} has created a {!! $app !!} account for you. {!! $app !!} is where your group coursework lives, with the shared task board, documents, group chat, and the contribution record your lecturer sees.

YOUR SIGN-IN DETAILS

Email                 {!! $user->email !!}
Temporary password    {!! $temporaryPassword !!}
Role                  {!! $roleLabel !!}
@if ($user->matric_no)
Matriculation number  {!! $user->matric_no !!}
@endif

Sign in to {!! $app !!}
{!! $loginUrl !!}

WHAT HAPPENS FIRST

The password above is temporary. The first time you sign in, {!! $app !!} will ask you to replace it before you can reach anything else, so please sign in soon and choose your own.
@if ($user->role === 'student')

You will not see a task board straight away. Your lecturer assigns you to a group for each subject, and your workspace appears once that happens. There is nothing you need to do about that.
@endif

If you were not expecting this email, please tell your faculty administrator and do not sign in.

Thanks,
{!! $app !!}

--
This message was sent automatically by {!! $app !!}. Please do not reply.
{!! \App\Support\MailUrl::base() !!}
