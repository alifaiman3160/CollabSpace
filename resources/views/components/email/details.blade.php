@props(['heading' => null])
{{-- The grey box that holds sign-in details: surface.muted, 14 px corners, one row per <x-email.detail>. --}}
@if ($heading)
<p style="margin: 22px 0 8px; font-size: 13px; line-height: 1.4; font-weight: 700; color: #111114;">{{ $heading }}</p>
@endif
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
       style="background-color: #f2f2f5; border-radius: 14px; {{ $heading ? '' : 'margin-top: 22px;' }}">
<tr>
<td style="padding: 8px 18px;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
{{ $slot }}
</table>
</td>
</tr>
</table>
