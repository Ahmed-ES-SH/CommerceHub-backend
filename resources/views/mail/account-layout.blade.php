{{-- The frame of the account emails (frontend build notes 23 and 24). Mail apps need tables, inline styles and both colors on every cell. --}}
@php
    $isArabic = app()->getLocale() === 'ar';
    $direction = $isArabic ? 'rtl' : 'ltr';
    $start = $isArabic ? 'right' : 'left';
    $end = $isArabic ? 'left' : 'right';
    $textFont = $isArabic ? "'Readex Pro', Tahoma, Arial, sans-serif" : "'Familjen Grotesk', Arial, sans-serif";
    $headingFont = $isArabic ? 'Lalezar, Tahoma, Arial, sans-serif' : "Anybody, 'Arial Black', Arial, sans-serif";
    $lineHeight = $isArabic ? '1.75' : '1.5';
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ $direction }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <title>@yield('heading')</title>
</head>
<body style="margin: 0; padding: 0; background-color: #eef0f5;">
<div style="display: none; max-height: 0; overflow: hidden;">@yield('preview')</div>
<table role="presentation" dir="{{ $direction }}" width="100%" cellpadding="0" cellspacing="0" style="background-color: #eef0f5;">
    <tr>
        <td align="center">
            <table role="presentation" dir="{{ $direction }}" width="100%" cellpadding="0" cellspacing="0" style="max-width: 640px; font-family: {!! $textFont !!}; font-size: 17px; line-height: {{ $lineHeight }};">
                <tr>
                    <td dir="{{ $direction }}" align="{{ $start }}" style="padding: 16px 20px; background-color: #1a2aa8; color: #ffffff; font-weight: bold;">CommerceHub</td>
                    <td dir="{{ $direction }}" align="{{ $end }}" style="padding: 16px 20px; background-color: #1a2aa8; color: #ffffff;">{{ __('mail.account') }}</td>
                </tr>
                <tr>
                    <td colspan="2" dir="{{ $direction }}" align="{{ $start }}" style="padding: 32px 20px; background-color: #2234c9; color: #ffffff;">
                        <h1 style="margin: 0 0 16px; font-family: {!! $headingFont !!}; font-size: 34px; line-height: 1.25; color: #ffffff;">@yield('heading')</h1>
                        @yield('intro')
                    </td>
                </tr>
                <tr>
                    <td colspan="2" dir="{{ $direction }}" align="{{ $start }}" style="padding: 24px 20px; background-color: #dfe3ff; color: #1b1a3a;">
                        @yield('facts')
                    </td>
                </tr>
                <tr>
                    <td colspan="2" dir="{{ $direction }}" align="{{ $start }}" style="padding: 24px 20px; background-color: #eef0f5; color: #1b1a3a; font-size: 14px;">
                        @yield('reason')<br>{{ __('mail.portfolio_notice') }}
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
