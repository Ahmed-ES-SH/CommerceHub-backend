{{-- The account emails: a band with the heading, one with the code or the facts, and a quiet footer. --}}
@extends('mail.layout')

@section('label', __('mail.account'))

@section('bands')
    @php($page = \App\Mail\Support\MailPage::current())
    <tr>
        <td colspan="2" dir="{{ $page->direction }}" align="{{ $page->start }}" style="padding: 32px 20px; background-color: #2234c9; color: #ffffff;">
            <h1 style="margin: 0 0 16px; font-family: {!! $page->headingFont !!}; font-size: 34px; line-height: 1.25; color: #ffffff;">@yield('heading')</h1>
            @yield('intro')
        </td>
    </tr>
    <tr>
        <td colspan="2" dir="{{ $page->direction }}" align="{{ $page->start }}" style="padding: 24px 20px; background-color: #dfe3ff; color: #1b1a3a;">
            @yield('facts')
        </td>
    </tr>
    <tr>
        <td colspan="2" dir="{{ $page->direction }}" align="{{ $page->start }}" style="padding: 24px 20px; background-color: #eef0f5; color: #1b1a3a; font-size: 14px;">
            @yield('reason')<br>{{ __('mail.portfolio_notice') }}
        </td>
    </tr>
@endsection
