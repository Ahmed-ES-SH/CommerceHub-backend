{{-- A full-width colored row of the frame. --}}
@php($page = \App\Mail\Support\MailPage::current())
<tr>
    <td colspan="2" class="pad" dir="{{ $page->direction }}" align="{{ $page->start }}" bgcolor="{{ $background }}" style="padding: {{ $padding ?? '24px 20px' }}; background-color: {{ $background }}; color: {{ $color ?? '#1b1a3a' }};">
        {{ $slot }}
    </td>
</tr>
