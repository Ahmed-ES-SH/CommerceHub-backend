@extends('mail.transactional-layout')

@section('heading', __('order_mail.delayed.heading'))
@section('preview', __('order_mail.delayed.preview', ['amount' => $amount]))
@section('label', $label)

@section('bands')
    @component('mail.partials.band', ['background' => '#2234c9', 'color' => '#ffffff', 'padding' => '32px 20px'])
        @include('mail.partials.title', ['title' => __('order_mail.delayed.heading')])
        <p style="margin: 0 0 16px; color: #ffffff;">{{ $page->line($textKey, ['amount' => $amount]) }}</p>
        @include('mail.partials.button', ['url' => $orderUrl, 'text' => __('order_mail.see_order'), 'background' => '#ffc531', 'color' => '#1b1a3a'])
    @endcomponent

    @include('mail.partials.amount', ['title' => __('order_mail.still_owed')])

    @include('mail.partials.facts', ['facts' => [
        [__('order_mail.order_number'), $number],
        [__('order_mail.ordered'), $orderedOn],
        [$endedLabel, $endedOn],
    ]])

    @include('mail.partials.refund-receipt')

    @include('mail.partials.footer', ['reason' => __('order_mail.reason'), 'notice' => __('order_mail.not_moved'), 'url' => $ordersUrl, 'link' => __('order_mail.my_orders')])
@endsection
