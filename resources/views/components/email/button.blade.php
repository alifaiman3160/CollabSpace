@props(['url'])
{{--
    The primary button, as in the app (<x-button>): solid ink, white bold text, a full pill. The colour sits on the
    cell as well as the link, so Outlook on Windows (which ignores padding and radius on links) still shows a solid,
    clickable block. On phones it stretches to the card's width (see .cs-button in the layout).
--}}
<table role="presentation" cellpadding="0" cellspacing="0" border="0" class="cs-button" style="margin: 26px 0 4px;">
<tr>
<td align="center" bgcolor="#111114" style="background-color: #111114; border-radius: 999px;">
<a href="{{ $url }}" target="_blank" rel="noopener"
   style="display: inline-block; padding: 14px 28px; border-radius: 999px; background-color: #111114; color: #ffffff; font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, 'Segoe UI', Helvetica, Arial, sans-serif; font-size: 15px; line-height: 1.2; font-weight: 700; text-decoration: none; text-align: center;">{{ $slot }}</a>
</td>
</tr>
</table>
