@php
    $app = config('app.name');
    $p = 'margin: 0 0 14px;';
@endphp
<x-email.layout title="Your password has been reset" pill="Password reset" :action-url="$loginUrl"
                :preheader="'You have a new temporary password for '.$app.'. Sign in soon and choose your own.'">
<p style="{{ $p }}">Hello {{ $user->name }},</p>

<p style="{{ $p }}">{{ $issuedBy ?: 'An administrator' }} has issued you a new temporary password for {{ $app }}. Your previous password stopped working the moment this was done.</p>

<x-email.details heading="Your temporary password">
<x-email.detail label="Email">{{ $user->email }}</x-email.detail>
<x-email.detail label="Temporary password" mono last>{{ $temporaryPassword }}</x-email.detail>
</x-email.details>

<x-email.button :url="$loginUrl">Sign in to {{ $app }}</x-email.button>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 28px 0 22px;">
<tr><td style="border-top: 1px solid #d0d0df; font-size: 0; line-height: 0;">&nbsp;</td></tr>
</table>

<p style="{{ $p }}">The password above is temporary. {{ $app }} will ask you to replace it the first time you sign in with it, before you can reach anything else, so please do that soon and choose your own.</p>

<p style="{{ $p }}"><strong>If you did not ask for this</strong>, tell your faculty administrator now. Somebody has reset your account without your knowledge.</p>

<p style="margin: 22px 0 0;">Thanks,<br>{{ $app }}</p>
</x-email.layout>
