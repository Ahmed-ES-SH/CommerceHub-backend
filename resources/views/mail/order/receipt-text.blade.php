{!! $page->locale === 'en' ? mb_strtoupper($storeName) : $storeName !!}
@foreach ($lines as $line)
{!! __('order_mail.line', ['quantity' => $line['quantity'], 'item' => $line['item'], 'total' => $line['total']]) !!}
@endforeach
@foreach ($adjustments as [$rowLabel, $rowValue])
{!! $rowLabel !!}: {!! $rowValue !!}
@endforeach
{!! $totalLabel !!}: {!! $amount !!}
