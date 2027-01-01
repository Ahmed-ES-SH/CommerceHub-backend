{{-- The dark footer of the order and store emails. --}}
<tr>
    <td colspan="2" class="pad" dir="{{ $page->direction }}" align="{{ $page->start }}" bgcolor="#1b1a3a" style="padding: 24px 20px; background-color: #1b1a3a; color: #c9cbe0; font-size: 15px;">
        <p style="margin: 0 0 12px; font-weight: bold; color: #ffffff;">CommerceHub</p>
        <p style="margin: 0 0 6px; color: #c9cbe0;">{{ $reason }}</p>
        <p style="margin: 0 0 12px; color: #c9cbe0;">{{ $notice }}</p>
        <a href="{{ $url }}" style="font-weight: bold; color: #ffffff; text-decoration: underline;">{{ $link }}</a>
    </td>
</tr>
