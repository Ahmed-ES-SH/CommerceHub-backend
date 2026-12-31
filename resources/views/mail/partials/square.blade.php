{{-- The store's initials on a square, where a photo or a logo would be. --}}
<table role="presentation" class="{{ $class ?? '' }}" width="{{ $size }}" cellpadding="0" cellspacing="0" style="width: {{ $size }}px; height: {{ $size }}px;">
    <tr>
        <td class="{{ $class ?? '' }}" dir="{{ \App\Mail\Support\MailPage::directionOf($storeInitials) }}" width="{{ $size }}" height="{{ $size }}" align="center" valign="middle" bgcolor="{{ $background }}" style="height: {{ $size }}px; background-color: {{ $background }}; color: {{ $color }}; font-family: {!! $storeFont !!}; font-size: 32px; font-weight: bold; border-radius: 14px;">{{ $storeInitials }}</td>
    </tr>
</table>
