{!! __('order_mail.confirmed.heading') !!}

{!! __('order_mail.confirmed.intro', ['name' => $greetingName, 'store' => $storeName]) !!}
@if ($isDemoStore)

{!! __('order_mail.confirmed.demo_store') !!}
@endif

{!! __('order_mail.see_order') !!}: {!! $orderUrl !!}

{!! __('order_mail.order_number') !!}: {!! $number !!}
{!! __('order_mail.date') !!}: {!! $date !!}
{!! __('order_mail.payment') !!}: {!! __('order_mail.paid') !!}

{!! $page->locale === 'en' ? mb_strtoupper($storeName) : $storeName !!}
@foreach ($lines as $line)
{!! __('order_mail.line_with_price', ['quantity' => $line['quantity'], 'item' => $line['item'], 'price' => $line['price'], 'total' => $line['total']]) !!}
@endforeach

{!! __('order_mail.subtotal') !!}: {!! $subtotal !!}
@foreach ($adjustments as [$rowLabel, $rowValue])
{!! $rowLabel !!}: {!! $rowValue !!}
@endforeach
{!! __('order_mail.total') !!}: {!! $total !!}

{!! __('order_mail.shipping_to') !!}
@foreach ($addressLines as $addressLine)
{!! $addressLine !!}
@endforeach

{!! __('order_mail.what_next') !!}
@foreach (['pack', 'ship', 'follow'] as $step)
{!! $loop->iteration !!}. {!! __("order_mail.confirmed.steps.{$step}.line", ['store' => $storeName]) !!}
@endforeach

{!! __('order_mail.confirmed.changed_mind') !!}
{!! __('order_mail.confirmed.cancel', ['amount' => $total, 'store' => $storeName]) !!}

{!! __('order_mail.reason') !!}
{!! __('order_mail.not_charged') !!}
{!! __('order_mail.my_orders') !!}: {!! $ordersUrl !!}
