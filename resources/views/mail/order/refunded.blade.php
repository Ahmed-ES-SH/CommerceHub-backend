@extends('mail.transactional-layout')

@section('heading', __($headingKey, ['store' => $storeName]))
@section('preview', __('order_mail.refunded.preview', ['amount' => $amount]))
@section('label', $label)

@section('bands')
    @component('mail.partials.band', ['background' => '#2234c9', 'color' => '#ffffff', 'padding' => '32px 20px'])
        @include('mail.partials.title', ['title' => $page->line($headingKey, ['store' => $storeName])])
        <p style="margin: 0 0 16px; color: #ffffff;">{{ $page->line('order_mail.refunded.intro', ['name' => $greetingName]) }}</p>
        @include('mail.partials.button', ['url' => $orderUrl, 'text' => __('order_mail.see_order'), 'background' => '#ffc531', 'color' => '#1b1a3a'])
    @endcomponent

    @include('mail.partials.amount', ['title' => __('order_mail.refunded_in_full'), 'note' => __('order_mail.sent_back_on', ['date' => $sentOn])])

    @include('mail.partials.facts', ['facts' => [
        [__('order_mail.order_number'), $number],
        [__('order_mail.ordered'), $orderedOn],
        [$endedLabel, $endedOn],
    ]])

    @component('mail.partials.columns', ['background' => '#ffffff', 'firstWidth' => 320, 'secondWidth' => 320])
        @slot('first')
            @component('mail.partials.block', ['background' => '#ffffff'])
                @include('mail.partials.subtitle', ['title' => $reasonTitle])
                <p style="margin: 0; color: #1b1a3a;">{{ $page->line($reasonKey, $reasonValues) }}</p>
            @endcomponent
        @endslot
        @slot('second')
            @component('mail.partials.block', ['background' => '#ffffff'])
                @include('mail.partials.subtitle', ['title' => __('order_mail.what_next')])
                <p style="margin: 0; color: #1b1a3a;">{{ __('order_mail.bank') }}</p>
                @isset($couponLine)
                    <p style="margin: 12px 0 0; font-weight: bold; color: #1b1a3a; word-break: break-word; overflow-wrap: anywhere;">{{ $page->line($couponLine[0], ['code' => $couponLine[1]]) }}</p>
                @endisset
            @endcomponent
        @endslot
    @endcomponent

    @include('mail.partials.refund-receipt')

    @if ($canBuyAgain)
        @component('mail.partials.band', ['background' => '#dfe3ff'])
            @include('mail.partials.subtitle', ['title' => __('order_mail.want_it')])
            <p style="margin: 0 0 8px; color: #1b1a3a;">{{ $page->line('order_mail.order_again', ['store' => $storeName]) }}</p>
            @include('mail.partials.button', ['url' => $storeUrl, 'text' => __('order_mail.visit_store'), 'background' => '#dfe3ff', 'color' => '#1b1a3a', 'border' => '#1b1a3a'])
        @endcomponent
    @endif

    @include('mail.partials.footer', ['reason' => __('order_mail.reason'), 'notice' => __('order_mail.not_moved'), 'url' => $ordersUrl, 'link' => __('order_mail.my_orders')])
@endsection
