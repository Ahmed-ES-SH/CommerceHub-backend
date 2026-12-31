{{-- Two blocks side by side that stack on a narrow screen, also without media queries. Outlook for Windows ignores max-width, so it gets a table of its own. --}}
@php($page = \App\Mail\Support\MailPage::current())
<tr>
    <td colspan="2" dir="{{ $page->direction }}" align="{{ $page->start }}" bgcolor="{{ $background }}" style="padding: 0; background-color: {{ $background }}; color: #1b1a3a; font-size: 0;">
        <div class="columns">
        <!--[if mso]><table role="presentation" dir="{{ $page->direction }}" width="640" cellpadding="0" cellspacing="0"><tr><td width="{{ $firstWidth }}" valign="top"><![endif]-->
        <div class="column" style="display: inline-block; width: 100%; max-width: {{ $firstWidth }}px; vertical-align: top;">{{ $first }}</div><!--[if mso]></td><td width="{{ $secondWidth }}" valign="top"><![endif]--><div class="column column-end" style="display: inline-block; width: 100%; max-width: {{ $secondWidth }}px; vertical-align: top;">{{ $second }}</div>
        <!--[if mso]></td></tr></table><![endif]-->
        </div>
    </td>
</tr>
