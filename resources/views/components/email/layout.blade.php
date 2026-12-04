@props([
    'title',                 // the heading in the card, and the document title
    'preheader' => '',       // the preview line inbox lists show after the subject
    'pill' => null,          // a small label above the heading, e.g. "New account"
    'actionUrl' => null,     // repeated in the footer for when the button does not work
])
@use('App\Support\MailUrl')
@php
    /*
    | The CollabSpace email frame: soft grey page, white card, the app's own colours.
    |
    | Every colour is a token from tailwind.config.js written out as hex, because mail clients support neither CSS
    | variables nor classes:
    |   #f7f7fa surface.soft (page)       #ffffff surface (card, chip)      #111114 ink (text, button)
    |   #75757f ink-400 (secondary text)  #d0d0df surface.line (borders)    #f2f2f5 surface.muted (details box)
    |   #4a5bd0 periwinkle.link (links, pill text)   #e7ebfc periwinkle.soft (pill)   #c3cff9 periwinkle (logo bar)
    | Radii follow the app too: 20 px card (between card 18 and panel 24), 14 px boxes, 999 px pills and buttons.
    |
    | Layout is tables, styles are inline, there are no
    | scripts and no background images. Widths are capped at 560 px for the card inside a 600 px frame; Outlook on
    | Windows, which ignores max-width, gets a fixed-width table through the [if mso] comments.
    |
    | No dark-mode styles: the app itself has no dark theme, so there are no dark tokens to use, and inventing some
    | would not match it. color-scheme is declared light; clients that force a dark view still show the logo, which is
    | a dark tile with light bars, and the black button.
    */
    $font = "'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, 'Segoe UI', Helvetica, Arial, sans-serif";
    $home = MailUrl::base();
@endphp
<!DOCTYPE html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml" xmlns:o="urn:schemas-microsoft-com:office:office">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<meta name="x-apple-disable-message-reformatting">
<meta name="format-detection" content="telephone=no, date=no, address=no, email=no">
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<title>{{ $title }}</title>
<!--[if mso]>
<noscript><xml><o:OfficeDocumentSettings><o:PixelsPerInch>96</o:PixelsPerInch></o:OfficeDocumentSettings></xml></noscript>
<style>table, td, a, span, p, h1, h2 { font-family: Segoe UI, Arial, sans-serif !important; }</style>
<![endif]-->
<style>
    /* Phones: a little less padding so the text keeps its size and the button its full width. */
    @media only screen and (max-width: 600px) {
        .cs-frame { padding: 24px 12px !important; }
        .cs-card { padding: 28px 22px !important; border-radius: 18px !important; }
        .cs-title { font-size: 24px !important; }
        .cs-button { width: 100% !important; }
        .cs-button a { display: block !important; }
        .cs-detail-label, .cs-detail-value { display: block !important; width: 100% !important; padding-left: 0 !important; }
        .cs-detail-label { padding-bottom: 4px !important; border-bottom: 0 !important; }
        .cs-detail-value { padding-top: 0 !important; }
    }
    a[x-apple-data-detectors] { color: inherit !important; text-decoration: none !important; }
</style>
</head>
<body style="margin: 0; padding: 0; width: 100%; background-color: #f7f7fa; -webkit-text-size-adjust: 100%; -ms-text-size-adjust: 100%;">
@if ($preheader !== '')
<div style="display: none; max-height: 0; overflow: hidden; mso-hide: all; font-size: 1px; line-height: 1px; color: #f7f7fa; opacity: 0;">{{ $preheader }}&#8199;&#65279;&#847;&#8199;&#65279;&#847;&#8199;&#65279;&#847;&#8199;&#65279;&#847;</div>
@endif
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #f7f7fa;">
<tr>
<td align="center" class="cs-frame" style="padding: 40px 16px;">
<!--[if mso]><table role="presentation" width="560" cellpadding="0" cellspacing="0" border="0" align="center"><tr><td><![endif]-->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width: 560px; margin: 0 auto;">

{{-- Header: the mark, the name, the tagline. The name is text, so it reads even where images are blocked. --}}
<tr>
<td align="center" style="padding: 0 0 24px;">
<a href="{{ $home }}" style="text-decoration: none;">
<img src="{{ MailUrl::asset('images/email-logo.png') }}" width="48" height="48" alt="CollabSpace"
     style="display: block; width: 48px; height: 48px; border: 0; outline: none; text-decoration: none; margin: 0 auto;">
</a>
<p style="margin: 12px 0 0; font-family: {{ $font }}; font-size: 22px; line-height: 1.2; font-weight: 800; letter-spacing: -0.5px; color: #111114;">CollabSpace</p>
<p style="margin: 4px 0 0; font-family: {{ $font }}; font-size: 13px; line-height: 1.4; font-weight: 600; color: #75757f;">Group coursework, in one place</p>
</td>
</tr>

{{-- The card. --}}
<tr>
<td class="cs-card" style="background-color: #ffffff; border: 1px solid #d0d0df; border-radius: 20px; padding: 36px 36px 32px; font-family: {{ $font }}; font-size: 15px; line-height: 1.6; color: #111114;">
@if ($pill)
<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin: 0 0 14px;">
<tr>
<td style="background-color: #e7ebfc; border-radius: 999px; padding: 4px 12px; font-family: {{ $font }}; font-size: 12px; line-height: 1.35; font-weight: 700; color: #4a5bd0;">{{ $pill }}</td>
</tr>
</table>
@endif
<h1 class="cs-title" style="margin: 0 0 18px; font-family: {{ $font }}; font-size: 26px; line-height: 1.2; font-weight: 800; letter-spacing: -0.6px; color: #111114;">{{ $title }}</h1>
{{ $slot }}
</td>
</tr>

{{-- Footer. --}}
<tr>
<td align="center" style="padding: 28px 12px 0; font-family: {{ $font }}; font-size: 12.5px; line-height: 1.6; color: #75757f;">
@if ($actionUrl)
<p style="margin: 0;">If the button does not work, copy the address below into your browser.</p>
<p style="margin: 4px 0 0; word-break: break-all;"><a href="{{ $actionUrl }}" style="color: #4a5bd0; text-decoration: underline;">{{ $actionUrl }}</a></p>
@endif
<p style="margin: {{ $actionUrl ? '18px' : '0' }} 0 0;">This message was sent automatically by CollabSpace. Please do not reply.</p>
<p style="margin: 6px 0 0;">&copy; {{ now()->year }} <a href="{{ $home }}" style="color: #4a5bd0; text-decoration: none; font-weight: 600;">CollabSpace</a></p>
</td>
</tr>

</table>
<!--[if mso]></td></tr></table><![endif]-->
</td>
</tr>
</table>
</body>
</html>
