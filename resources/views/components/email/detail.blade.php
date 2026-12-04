@props(['label', 'mono' => false, 'last' => false])
{{--
    One row of the details box: the label on the left (no colon), the value on the right. A monospace value (the
    temporary password) sits in a white chip with a fine border, so it is easy to read and to select whole. On phones
    the label sits above the value (see .cs-detail-* in the layout).
--}}
@php
    $rule = $last ? '' : 'border-bottom: 1px solid #d0d0df;';
@endphp
<tr>
<td class="cs-detail-label" width="38%" valign="middle"
    style="padding: 11px 0; {{ $rule }} font-size: 13px; line-height: 1.4; font-weight: 600; color: #75757f;">{{ $label }}</td>
<td class="cs-detail-value" valign="middle"
    style="padding: 11px 0 11px 12px; {{ $rule }} font-size: 14px; line-height: 1.4; font-weight: 600; color: #111114; word-break: break-word;">
@if ($mono)
<span style="display: inline-block; padding: 5px 10px; background-color: #ffffff; border: 1px solid #d0d0df; border-radius: 10px; font-family: 'SFMono-Regular', Menlo, Consolas, 'Liberation Mono', 'Courier New', monospace; font-size: 15px; font-weight: 700; letter-spacing: 0.5px; color: #111114;">{{ $slot }}</span>
@else
{{ $slot }}
@endif
</td>
</tr>
