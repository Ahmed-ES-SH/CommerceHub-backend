{{-- The store's window: its name on its color, the content on its tint inside a frame of that color, and a dark sill. --}}
@php($page = \App\Mail\Support\MailPage::current())
<tr>
    <td colspan="2" class="pad" dir="{{ $page->direction }}" align="{{ $page->start }}" bgcolor="{{ $colors->fill }}" style="padding: 16px 20px; background-color: {{ $colors->fill }}; color: {{ $colors->onFill }};">
        <div style="float: {{ $page->start }};">
            <h2 dir="{{ \App\Mail\Support\MailPage::directionOf($name) }}" style="margin: 8px 0; font-family: {!! $font !!}; font-size: 34px; line-height: 1.25; color: {{ $colors->onFill }};">{{ $name }}</h2>
        </div>
        {{ $action ?? '' }}
    </td>
</tr>
<tr>
    <td colspan="2" dir="{{ $page->direction }}" align="{{ $page->start }}" bgcolor="{{ $colors->tint }}" style="padding: 16px; border-left: 12px solid {{ $colors->fill }}; border-right: 12px solid {{ $colors->fill }}; background-color: {{ $colors->tint }}; color: {{ $colors->text }};">
        {{ $slot }}
    </td>
</tr>
<tr>
    <td colspan="2" height="12" bgcolor="#1b1a3a" style="height: 12px; background-color: #1b1a3a; color: #1b1a3a; font-size: 0; line-height: 0;">&nbsp;</td>
</tr>
