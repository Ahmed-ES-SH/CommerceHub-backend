@extends('mail.account-layout')

@section('heading', __('mail.email_code.heading'))
@section('preview', __('mail.email_code.preview', ['minutes' => $minutes]))
@section('reason', __('mail.email_code.reason'))

@section('intro')
    <p style="margin: 0 0 16px; color: #ffffff;">{{ __('mail.email_code.text') }}</p>
    <p style="margin: 0; font-size: 14px; color: #ffffff;">
        {{ __('mail.email_code.open_page') }}<br>
        <a href="{{ $verifyUrl }}" dir="ltr" style="color: #ffffff; word-break: break-all;">{{ $verifyUrl }}</a>
    </p>
@endsection

@section('facts')
    <p dir="ltr" style="margin: 0 0 16px; padding: 16px; background-color: #ffffff; color: #1b1a3a; font-size: 44px; line-height: 1.25; font-weight: bold; text-align: center; white-space: nowrap;">{{ $code }}</p>
    <p style="margin: 0 0 8px; color: #1b1a3a;">{{ __('mail.email_code.expires', ['minutes' => $minutes]) }}</p>
    <p style="margin: 0; font-size: 14px; color: #1b1a3a;">{{ __('mail.email_code.warning') }}</p>
@endsection
