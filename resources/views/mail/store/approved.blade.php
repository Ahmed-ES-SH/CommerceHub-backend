@extends('mail.transactional-layout')

@section('heading', __('store_mail.approved.heading'))
@section('preview', $preview)
@section('label', __('store_mail.approved.label'))

@section('bands')
    @component('mail.partials.band', ['background' => '#2234c9', 'color' => '#ffffff', 'padding' => '32px 20px'])
        @include('mail.partials.title', ['title' => __('store_mail.approved.heading')])
        <p style="margin: 0 0 16px; color: #ffffff;">{{ $page->line('store_mail.approved.intro', ['name' => $greetingName, 'store' => $storeName]) }}</p>
        @include('mail.partials.button', ['url' => $overviewUrl, 'text' => __('store_mail.approved.open_dashboard'), 'background' => '#ffc531', 'color' => '#1b1a3a'])
    @endcomponent

    @component('mail.partials.window', ['colors' => $storeColors, 'name' => $storeName, 'font' => $storeFont])
        @unless ($hasProducts)
            @include('mail.partials.square', ['size' => 160, 'background' => $storeColors->fill, 'color' => $storeColors->onFill])
            <p style="margin: 12px 0; color: {{ $storeColors->text }};">{{ __('store_mail.approved.window_empty') }}</p>
        @endunless
        @if (filled($description))
            <p dir="{{ \App\Mail\Support\MailPage::directionOf($description) }}" style="margin: 0 0 12px; font-size: 20px; font-weight: bold; color: {{ $storeColors->text }};">{!! nl2br(e($description)) !!}</p>
        @endif
        <p style="margin: 0; font-weight: bold; color: #1b1a3a;"><span dir="ltr">{{ $webAddress }}</span></p>
        @include('mail.partials.button', ['url' => $storeUrl, 'text' => __('store_mail.view_store'), 'background' => $storeColors->tint, 'color' => '#1b1a3a', 'border' => '#1b1a3a'])
    @endcomponent

    @component('mail.partials.band', ['background' => '#dfe3ff'])
        @include('mail.partials.subtitle', ['title' => $stepsTitle])
        @include('mail.partials.steps')
    @endcomponent

    @component('mail.partials.band', ['background' => '#1b1a3a', 'color' => '#ffffff', 'padding' => '24px 20px 0'])
        @include('mail.partials.subtitle', ['title' => __('store_mail.approved.paid_title'), 'color' => '#ffffff'])
    @endcomponent
    @component('mail.partials.columns', ['background' => '#1b1a3a', 'firstWidth' => 320, 'secondWidth' => 320])
        @slot('first')
            @component('mail.partials.block', ['background' => '#1b1a3a', 'color' => '#e4e5f2'])
                <span dir="ltr" style="display: inline-block; font-family: {!! $page->headingFont !!}; font-size: 56px; line-height: 1.25; font-weight: bold; color: #ffc531;">{{ $fee }}</span><br>
                {{ __('store_mail.approved.fee') }}
            @endcomponent
        @endslot
        @slot('second')
            @component('mail.partials.block', ['background' => '#1b1a3a', 'color' => '#e4e5f2'])
                <span dir="{{ \App\Mail\Support\MailPage::directionOf($holdDays) }}" style="display: inline-block; font-family: {!! $page->headingFont !!}; font-size: 56px; line-height: 1.25; font-weight: bold; color: #ffc531;">{{ $holdDays }}</span><br>
                {{ __('store_mail.approved.hold') }}
            @endcomponent
        @endslot
    @endcomponent

    @component('mail.partials.band', ['background' => '#ffffff'])
        @include('mail.partials.subtitle', ['title' => __('store_mail.approved.no_setup_title')])
        <p style="margin: 0; color: #1b1a3a;">{{ __('store_mail.approved.no_setup') }}</p>
    @endcomponent

    @include('mail.partials.footer', ['reason' => __('store_mail.approved.reason'), 'notice' => __('store_mail.not_moved'), 'url' => $overviewUrl, 'link' => __('store_mail.my_dashboard')])
@endsection
