{{-- Receipt rows: each label at the start of its line and its amount at the end. An amount never wraps, so a long code in a label breaks instead. --}}
<table role="presentation" dir="{{ $page->direction }}" width="100%" cellpadding="0" cellspacing="0">
    @foreach ($rows as $row)
        <tr>
            <td dir="{{ $page->direction }}" align="{{ $page->start }}" bgcolor="#ffffff" style="padding: 4px 0; padding-{{ $page->end }}: 12px; background-color: #ffffff; color: #5a5878; word-break: break-word; overflow-wrap: anywhere;">{{ $row[2] ?? $row[0] }}</td>
            <td dir="{{ $page->direction }}" align="{{ $page->end }}" bgcolor="#ffffff" style="padding: 4px 0; background-color: #ffffff; color: #1b1a3a; font-weight: bold; white-space: nowrap;"><span dir="{{ \App\Mail\Support\MailPage::directionOf($row[1]) }}">{{ $row[1] }}</span></td>
        </tr>
    @endforeach
</table>
<table role="presentation" dir="{{ $page->direction }}" width="100%" cellpadding="0" cellspacing="0" style="margin: 12px 0 0; border-top: 2px solid #1b1a3a;">
    <tr>
        <td dir="{{ $page->direction }}" align="{{ $page->start }}" bgcolor="#ffffff" style="padding: 12px 0 0; padding-{{ $page->end }}: 12px; background-color: #ffffff; color: #1b1a3a; font-weight: bold;">{{ $totalLabel }}</td>
        <td dir="{{ $page->direction }}" align="{{ $page->end }}" bgcolor="#ffffff" style="padding: 12px 0 0; background-color: #ffffff; color: #1b1a3a; font-size: 32px; font-weight: bold; white-space: nowrap;"><span dir="ltr">{{ $total }}</span></td>
    </tr>
</table>
