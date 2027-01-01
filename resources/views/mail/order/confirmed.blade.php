@extends('mail.transactional-layout')

@section('heading', __('order_mail.confirmed.heading'))
@section('preview', __('order_mail.confirmed.preview', ['store' => $storeName, 'amount' => $total]))
@section('label', __('order_mail.label_confirmation'))

@section('bands')
    @component('mail.partials.band', ['background' => '#2234c9', 'color' => '#ffffff', 'padding' => '32px 20px'])
        @include('mail.partials.title', ['title' => __('order_mail.confirmed.heading')])
        <p style="margin: 0 0 16px; color: #ffffff;">{{ $page->line('order_mail.confirmed.intro', ['name' => $greetingName, 'store' => $storeName]) }}</p>
        @if ($isDemoStore)
            <p style="margin: 0 0 16px; color: #ffffff; font-weight: bold;">{{ __('order_mail.confirmed.demo_store') }}</p>
        @endif
        @include('mail.partials.button', ['url' => $orderUrl, 'text' => __('order_mail.see_order'), 'background' => '#ffc531', 'color' => '#1b1a3a'])
    @endcomponent

    @include('mail.partials.facts', ['facts' => [
        [__('order_mail.order_number'), $number],
        [__('order_mail.date'), $date],
        [__('order_mail.payment'), __('order_mail.paid')],
    ]])

    @component('mail.partials.window', ['colors' => $storeColors, 'name' => $storeName, 'font' => $storeFont])
        @slot('action')
            <div style="float: {{ $page->end }};">
                @include('mail.partials.button', ['url' => $storeUrl, 'text' => __('order_mail.visit_store'), 'background' => $storeColors->fill, 'color' => $storeColors->onFill, 'border' => $storeColors->onFill, 'wide' => false])
            </div>
        @endslot
        @include('mail.partials.items')
    @endcomponent

    {{-- Both halves reach the bottom of the row: the dark one stretches to a taller receipt, and the row's white is under a shorter one. --}}
    @push('wide-styles')
        <style>
            @media only screen and (min-width: 640px) {
                .columns { display: flex; flex-wrap: wrap; }
                .column-end { background-color: #1b1a3a; }
            }
        </style>
    @endpush
    @component('mail.partials.columns', ['background' => '#ffffff', 'firstWidth' => 340, 'secondWidth' => 300])
        @slot('first')
            @component('mail.partials.block', ['background' => '#ffffff'])
                @include('mail.partials.subtitle', ['title' => __('order_mail.what_you_paid')])
                @include('mail.partials.rows', ['rows' => [[__('order_mail.subtotal'), $subtotal], ...$adjustments], 'totalLabel' => __('order_mail.total')])
            @endcomponent
        @endslot
        @slot('second')
            @component('mail.partials.block', ['background' => '#1b1a3a', 'color' => '#ffffff'])
                @include('mail.partials.subtitle', ['title' => __('order_mail.shipping_to'), 'color' => '#ffffff'])
                @foreach ($addressLines as $addressLine)
                    <span dir="{{ \App\Mail\Support\MailPage::directionOf($addressLine) }}" style="font-weight: bold;">{{ $addressLine }}</span><br>
                @endforeach
            @endcomponent
        @endslot
    @endcomponent

    @component('mail.partials.band', ['background' => '#dfe3ff'])
        @include('mail.partials.subtitle', ['title' => __('order_mail.what_next')])
        @include('mail.partials.steps', ['steps' => array_map(fn (string $step): array => [
            'title' => $page->line("order_mail.confirmed.steps.{$step}.title", ['store' => $storeName]),
            'text' => __("order_mail.confirmed.steps.{$step}.text"),
        ], ['pack', 'ship', 'follow'])])
    @endcomponent

    @component('mail.partials.band', ['background' => '#ffffff'])
        @include('mail.partials.subtitle', ['title' => __('order_mail.confirmed.changed_mind')])
        <p style="margin: 0; color: #1b1a3a;">{{ $page->line('order_mail.confirmed.cancel', ['amount' => $total, 'store' => $storeName]) }}</p>
    @endcomponent

    @include('mail.partials.footer', ['reason' => __('order_mail.reason'), 'notice' => __('order_mail.not_charged'), 'url' => $ordersUrl, 'link' => __('order_mail.my_orders')])
@endsection
