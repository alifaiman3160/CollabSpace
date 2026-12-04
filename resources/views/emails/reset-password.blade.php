@php
    $app = config('app.name');
    $p = 'margin: 0 0 14px;';
@endphp
<x-email.layout title="Reset your password" pill="Password reset" :action-url="$resetUrl"
                :preheader="'Choose a new '.$app.' password. The link expires in '.$expiresInMinutes.' minutes.'">
<p style="{{ $p }}">Hello {{ $user->name }},</p>

<p style="{{ $p }}">Someone asked to reset the password on your {{ $app }} account ({{ $user->email }}). If that was you, use the button below to choose a new one.</p>

<x-email.button :url="$resetUrl">Choose a new password</x-email.button>

<p style="margin: 18px 0 14px; color: #75757f;">This link expires in {{ $expiresInMinutes }} minutes and works once. After that, ask for another from the sign-in screen.</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 24px 0 22px;">
<tr><td style="border-top: 1px solid #d0d0df; font-size: 0; line-height: 0;">&nbsp;</td></tr>
</table>

<p style="{{ $p }}"><strong>If it was not you</strong>, nothing has changed and you do not need to do anything. Your current password still works, and nobody can use this link without opening this email. If these keep arriving, tell your faculty administrator.</p>

<p style="margin: 22px 0 0;">Thanks,<br>{{ $app }}</p>
</x-email.layout>
