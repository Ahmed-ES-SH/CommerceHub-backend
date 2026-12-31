{{-- A link inside a colored cell, 48px tall with its border. Unless told otherwise it takes the full width on a narrow screen. --}}
<table role="presentation" @if ($wide ?? true) class="button" width="100%" @endif cellpadding="0" cellspacing="0" style="margin: 8px 0 0;">
    <tr>
        <td align="center" bgcolor="{{ $background }}" style="background-color: {{ $background }}; color: {{ $color }}; border: 2px solid {{ $border ?? $background }}; border-radius: 999px;">
            <a href="{{ $url }}" style="display: block; padding: 0 28px; line-height: 44px; color: {{ $color }}; font-weight: bold; text-decoration: none;">{{ $text }}</a>
        </td>
    </tr>
</table>
