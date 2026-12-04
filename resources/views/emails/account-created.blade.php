@php
    $app = config('app.name');
    $p = 'margin: 0 0 14px;';
@endphp
<x-email.layout title="Your account is ready" pill="New account" :action-url="$loginUrl"
                :preheader="'Your '.$app.' account is ready. Sign in with the temporary password inside.'">
<p style="{{ $p }}">Hello {{ $user->name }},</p>

<p style="{{ $p }}">{{ $createdBy ?: 'An administrator' }} has created a {{ $app }} account for you. {{ $app }} is where your group coursework lives, with the shared task board, documents, group chat, and the contribution record your lecturer sees.</p>

<x-email.details heading="Your sign-in details">
<x-email.detail label="Email">{{ $user->email }}</x-email.detail>
<x-email.detail label="Temporary password" mono>{{ $temporaryPassword }}</x-email.detail>
<x-email.detail label="Role" :last="! $user->matric_no">{{ $roleLabel }}</x-email.detail>
@if ($user->matric_no)
<x-email.detail label="Matriculation number" last>{{ $user->matric_no }}</x-email.detail>
@endif
</x-email.details>

<x-email.button :url="$loginUrl">Sign in to {{ $app }}</x-email.button>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 28px 0 22px;">
<tr><td style="border-top: 1px solid #d0d0df; font-size: 0; line-height: 0;">&nbsp;</td></tr>
</table>

<h2 style="margin: 0 0 10px; font-size: 17px; line-height: 1.3; font-weight: 800; letter-spacing: -0.2px; color: #111114;">What happens first</h2>

<p style="{{ $p }}">The password above is temporary. The first time you sign in, {{ $app }} will ask you to replace it before you can reach anything else, so please sign in soon and choose your own.</p>

@if ($user->role === 'student')
<p style="{{ $p }}">You will not see a task board straight away. Your lecturer assigns you to a group for each subject, and your workspace appears once that happens. There is nothing you need to do about that.</p>
@endif

<p style="{{ $p }} color: #75757f;">If you were not expecting this email, please tell your faculty administrator and do not sign in.</p>

<p style="margin: 22px 0 0;">Thanks,<br>{{ $app }}</p>
</x-email.layout>
