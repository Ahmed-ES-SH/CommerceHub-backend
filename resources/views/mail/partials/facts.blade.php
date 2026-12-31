{{-- Three facts side by side, which become three rows on a narrow screen. --}}
<tr>
    <td colspan="2" class="pad" dir="{{ $page->direction }}" align="{{ $page->start }}" bgcolor="#dfe3ff" style="padding: 16px 20px; background-color: #dfe3ff; color: #1b1a3a; font-size: 0;">
        @foreach ($facts as [$factLabel, $factValue])
            <div class="fact" style="display: inline-block; overflow: hidden; width: 100%; max-width: 192px; vertical-align: top; font-size: 17px;">
                <span class="fact-label" style="display: block; font-size: 14px; color: #5a5878;">{{ $factLabel }}</span>
                <span class="fact-value" dir="{{ \App\Mail\Support\MailPage::directionOf($factValue) }}" style="display: block; font-size: 19px; font-weight: bold; color: #1b1a3a;">{{ $factValue }}</span>
            </div>
        @endforeach
    </td>
</tr>
