{{-- The order's lines, each with the store's initials where its photo would be: smaller from the fourth on. --}}
@foreach ($lines as $line)
<table role="presentation" dir="{{ $page->direction }}" width="100%" cellpadding="0" cellspacing="0" style="margin: 0 0 8px;">
<tr>
<td valign="top" bgcolor="#ffffff" style="padding: 10px; background-color: #ffffff; color: #1b1a3a;">@include('mail.partials.square', ['size' => $loop->iteration < 4 ? 112 : 96, 'class' => $loop->iteration < 4 ? 'square' : null, 'background' => $storeColors->tint, 'color' => $storeColors->text])</td>
<td width="100%" dir="{{ $page->direction }}" align="{{ $page->start }}" bgcolor="#ffffff" style="padding: 10px; background-color: #ffffff; color: #1b1a3a;">
<span dir="{{ \App\Mail\Support\MailPage::directionOf($line['name']) }}" style="font-weight: bold;">{{ $line['name'] }}</span>
@if (filled($line['variant']))<br><span dir="{{ \App\Mail\Support\MailPage::directionOf($line['variant']) }}" style="font-size: 15px; color: #5a5878;">{{ $line['variant'] }}</span>@endif
<br><span dir="ltr" style="font-size: 15px; color: #5a5878;">{{ $line['quantity'] }} × {{ $line['price'] }}</span>
<br><span dir="ltr" style="font-size: 22px; font-weight: bold;">{{ $line['total'] }}</span>
</td>
</tr>
</table>
@endforeach
