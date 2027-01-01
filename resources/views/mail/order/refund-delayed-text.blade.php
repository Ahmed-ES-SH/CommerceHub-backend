{!! __('order_mail.delayed.heading') !!}

{!! __($textKey, ['amount' => $amount]) !!}

{!! __('order_mail.see_order') !!}: {!! $orderUrl !!}

{!! __('order_mail.still_owed') !!}: {!! $amount !!}

{!! __('order_mail.order_number') !!}: {!! $number !!}
{!! __('order_mail.ordered') !!}: {!! $orderedOn !!}
{!! $endedLabel !!}: {!! $endedOn !!}

@include('mail.order.receipt-text')

{!! __('order_mail.reason') !!}
{!! __('order_mail.not_moved') !!}
{!! __('order_mail.my_orders') !!}: {!! $ordersUrl !!}
