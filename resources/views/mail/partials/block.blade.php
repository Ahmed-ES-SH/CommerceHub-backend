{{-- One of the two blocks of partials/columns. --}}
@php($page = \App\Mail\Support\MailPage::current())
<table role="presentation" dir="{{ $page->direction }}" width="100%" cellpadding="0" cellspacing="0">
    <tr>
        <td class="pad" dir="{{ $page->direction }}" align="{{ $page->start }}" bgcolor="{{ $background }}" style="padding: 24px 20px; background-color: {{ $background }}; color: {{ $color ?? '#1b1a3a' }}; font-size: 17px; line-height: {{ $page->lineHeight }};">
            {{ $slot }}
        </td>
    </tr>
</table>
