{{-- Numbered steps, each number on a dark square beside its text. --}}
@foreach ($steps as $step)
    <table role="presentation" dir="{{ $page->direction }}" width="100%" cellpadding="0" cellspacing="0" style="margin: 16px 0 0;">
        <tr>
            <td valign="top" bgcolor="#dfe3ff" style="background-color: #dfe3ff; color: #1b1a3a;">
                <table role="presentation" width="48" cellpadding="0" cellspacing="0">
                    <tr>
                        <td width="48" height="48" align="center" bgcolor="#1b1a3a" style="height: 48px; background-color: #1b1a3a; color: #ffffff; font-size: 24px; font-weight: bold; border-radius: 8px;">{{ $loop->iteration }}</td>
                    </tr>
                </table>
            </td>
            <td width="100%" dir="{{ $page->direction }}" align="{{ $page->start }}" bgcolor="#dfe3ff" style="padding-{{ $page->start }}: 16px; background-color: #dfe3ff; color: #1b1a3a;">
                <strong>{{ $step['title'] }}</strong><br>
                <span style="font-size: 15px;">{{ $step['text'] }}</span>
                @isset($step['url'])
                    <br><a href="{{ $step['url'] }}" style="font-size: 15px; font-weight: bold; color: #2234c9;">{{ $step['link'] }}</a>
                @endisset
            </td>
        </tr>
    </table>
@endforeach
