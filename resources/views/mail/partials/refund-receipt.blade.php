{{-- The refunded order in the store's window: its lines, then what was added up to the amount. --}}
@component('mail.partials.window', ['colors' => $storeColors, 'name' => $storeName, 'font' => $storeFont])
    @include('mail.partials.items')
    <table role="presentation" dir="{{ $page->direction }}" width="100%" cellpadding="0" cellspacing="0">
        <tr>
            <td dir="{{ $page->direction }}" align="{{ $page->start }}" bgcolor="#ffffff" style="padding: 16px; background-color: #ffffff; color: #1b1a3a;">
                @include('mail.partials.rows', ['rows' => $adjustments, 'total' => $amount])
            </td>
        </tr>
    </table>
@endcomponent
