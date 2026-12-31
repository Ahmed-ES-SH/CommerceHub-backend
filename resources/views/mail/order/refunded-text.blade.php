{!! __($headingKey, ['store' => $storeName]) !!}

{!! __('order_mail.refunded.intro', ['name' => $greetingName]) !!}

{!! __('order_mail.see_order') !!}: {!! $orderUrl !!}

{!! __('order_mail.refunded_in_full_line') !!}: {!! $amount !!}
{!! __('order_mail.sent_back_on', ['date' => $sentOn]) !!}

{!! __('order_mail.order_number') !!}: {!! $number !!}
{!! __('order_mail.ordered') !!}: {!! $orderedOn !!}
{!! $endedLabel !!}: {!! $endedOn !!}

{!! $reasonTitle !!}
{!! __($reasonKey, $reasonValues) !!}

{!! __('order_mail.what_next') !!}
{!! __('order_mail.bank') !!}
@isset($couponLine)
{!! __($couponLine[0], ['code' => $couponLine[1]]) !!}
@endisset

@include('mail.order.receipt-text')

@if ($canBuyAgain)
{!! __('order_mail.want_it') !!}
{!! __('order_mail.order_again_link', ['store' => $storeName]) !!} {!! $storeUrl !!}

@endif
{!! __('order_mail.reason') !!}
{!! __('order_mail.not_moved') !!}
{!! __('order_mail.my_orders') !!}: {!! $ordersUrl !!}
