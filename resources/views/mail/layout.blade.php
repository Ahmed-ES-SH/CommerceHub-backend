{{--
    The frame of every email (frontend build notes 23 and 24). Mail apps need tables, inline styles and both colors on every cell.
    Sections: heading (the document title), preview, label (the end of the top bar) and bands (table rows of two columns).
    A layout that widens on large screens also fills styles, outlook_open and outlook_close, and a part whose
    wide size depends on its content pushes it to wide-styles.
--}}
@php($page = \App\Mail\Support\MailPage::current())
<!DOCTYPE html>
<html lang="{{ $page->locale }}" dir="{{ $page->direction }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <title>@yield('heading')</title>
    @yield('styles')
    @stack('wide-styles')
</head>
<body style="margin: 0; padding: 0; background-color: #eef0f5;">
<div style="display: none; max-height: 0; overflow: hidden;">@yield('preview')</div>
<table role="presentation" dir="{{ $page->direction }}" width="100%" cellpadding="0" cellspacing="0" style="background-color: #eef0f5;">
    <tr>
        <td align="center" bgcolor="#eef0f5" style="background-color: #eef0f5; color: #1b1a3a;">
            @yield('outlook_open')
            <table role="presentation" dir="{{ $page->direction }}" width="100%" cellpadding="0" cellspacing="0" style="max-width: 640px; font-family: {!! $page->textFont !!}; font-size: 17px; line-height: {{ $page->lineHeight }};">
                <tr>
                    <td dir="{{ $page->direction }}" align="{{ $page->start }}" style="padding: 16px 20px; background-color: #1a2aa8; color: #ffffff; font-weight: bold;">CommerceHub</td>
                    <td dir="{{ $page->direction }}" align="{{ $page->end }}" style="padding: 16px 20px; background-color: #1a2aa8; color: #ffffff;">@yield('label')</td>
                </tr>
                @yield('bands')
            </table>
            @yield('outlook_close')
        </td>
    </tr>
</table>
</body>
</html>
