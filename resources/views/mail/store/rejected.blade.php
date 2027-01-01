@extends('mail.transactional-layout')

@section('heading', __('store_mail.rejected.heading'))
@section('preview', __('store_mail.rejected.preview'))
@section('label', __('store_mail.rejected.label'))

@section('bands')
    @component('mail.partials.band', ['background' => '#2234c9', 'color' => '#ffffff', 'padding' => '32px 20px'])
        @include('mail.partials.title', ['title' => __('store_mail.rejected.heading')])
        <p style="margin: 0; color: #ffffff;">{{ $page->line('store_mail.rejected.intro', ['name' => $greetingName, 'store' => $storeName]) }}</p>
    @endcomponent

    @component('mail.partials.band', ['background' => '#ffffff'])
        <table role="presentation" dir="{{ $page->direction }}" width="100%" cellpadding="0" cellspacing="0" style="margin: 0 0 12px;">
            <tr>
                <td dir="{{ $page->direction }}" align="{{ $page->start }}" bgcolor="#ffffff" style="padding: 20px; border: 2px solid #b42318; border-radius: 14px; background-color: #ffffff; color: #1b1a3a;">
                    <p style="margin: 0 0 8px; font-weight: bold; color: #b42318;">{{ __('store_mail.rejected.reason_title') }}</p>
                    @php($reasonDirection = \App\Mail\Support\MailPage::directionOf($reason))
                    <p dir="{{ $reasonDirection }}" style="text-align: {{ $reasonDirection === 'rtl' ? 'right' : 'left' }}; margin: 0 0 8px; font-size: 22px; font-weight: bold; overflow-wrap: anywhere; color: #1b1a3a;">{!! nl2br(e($reason)) !!}</p>
                    <p style="margin: 0; font-size: 14px; color: #5a5878;">{{ __('store_mail.rejected.reviewed_on', ['date' => $reviewedOn]) }}</p>
                </td>
            </tr>
        </table>
        @include('mail.partials.button', ['url' => $resendUrl, 'text' => __('store_mail.rejected.resend'), 'background' => '#ffc531', 'color' => '#1b1a3a'])
    @endcomponent

    @component('mail.partials.window', ['colors' => $storeColors, 'name' => $storeName, 'font' => $storeFont])
        @slot('action')
            <div style="float: {{ $page->end }}; padding-top: 16px; font-size: 14px;">{{ __('store_mail.rejected.sent_title') }}</div>
        @endslot
        <div class="column" style="display: inline-block; width: 100%; max-width: 180px; margin-bottom: 12px; vertical-align: top;">
            @include('mail.partials.square', ['size' => 160, 'background' => '#ffffff', 'color' => $storeColors->text])
        </div>
        <div class="column" style="display: inline-block; width: 100%; max-width: 360px; vertical-align: top;">
            <table role="presentation" dir="{{ $page->direction }}" width="100%" cellpadding="0" cellspacing="0">
                <tr>
                    <td dir="{{ $page->direction }}" align="{{ $page->start }}" bgcolor="#ffffff" style="padding: 16px; background-color: #ffffff; color: #1b1a3a; border-radius: 14px;">
                        <span style="font-size: 14px; color: #5a5878;">{{ __('store_mail.rejected.store_name') }}</span><br>
                        <span dir="{{ \App\Mail\Support\MailPage::directionOf($storeName) }}" style="font-weight: bold;">{{ $storeName }}</span><br>
                        <span style="font-size: 14px; color: #5a5878;">{{ __('store_mail.rejected.web_address') }}</span><br>
                        <span dir="ltr" style="font-weight: bold;">{{ $webAddress }}</span><br>
                        <span style="font-size: 14px; color: #5a5878;">{{ __('store_mail.rejected.description') }}</span><br>
                        @if (filled($description))
                            <span dir="{{ \App\Mail\Support\MailPage::directionOf($description) }}" style="display: block; font-weight: bold;">{!! nl2br(e($description)) !!}</span>
                        @else
                            <span style="font-weight: bold;">{{ __('store_mail.rejected.not_filled') }}</span>
                        @endif
                    </td>
                </tr>
            </table>
        </div>
    @endcomponent

    @component('mail.partials.band', ['background' => '#dfe3ff'])
        @include('mail.partials.subtitle', ['title' => __('store_mail.rejected.steps_title')])
        @include('mail.partials.steps', ['steps' => [
            __('store_mail.rejected.steps.change'),
            __('store_mail.rejected.steps.send'),
            __('store_mail.rejected.steps.answer'),
        ]])
    @endcomponent

    @component('mail.partials.band', ['background' => '#1b1a3a', 'color' => '#ffffff'])
        @include('mail.partials.subtitle', ['title' => __('store_mail.rejected.shelves_title'), 'color' => '#ffffff'])
        <p style="margin: 0; color: #a9abc6;">{{ __('store_mail.rejected.shelves') }}</p>
    @endcomponent

    @include('mail.partials.footer', ['reason' => __('store_mail.rejected.reason'), 'notice' => __('store_mail.not_moved'), 'url' => $overviewUrl, 'link' => __('store_mail.my_dashboard')])
@endsection
