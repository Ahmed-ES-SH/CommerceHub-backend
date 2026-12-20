@extends('mail.account-layout')

@section('heading', __('mail.reset_password.heading'))
@section('preview', __('mail.reset_password.preview', ['minutes' => $minutes]))
@section('reason', __('mail.reset_password.reason'))

@section('intro')
    <p style="margin: 0 0 24px; color: #ffffff;">{{ __('mail.reset_password.text') }}</p>
    <p style="margin: 0 0 24px;">
        <a href="{{ $resetUrl }}" style="display: inline-block; padding: 14px 24px; background-color: #ffc531; color: #1b1a3a; font-weight: bold; text-decoration: none;">{{ __('mail.reset_password.button') }}</a>
    </p>
    <p style="margin: 0; font-size: 14px; color: #ffffff;">
        {{ __('mail.reset_password.copy_link') }}<br>
        <span dir="ltr" style="color: #ffffff; word-break: break-all;">{{ $resetUrl }}</span>
    </p>
@endsection

@section('facts')
    {{ __('mail.reset_password.facts', ['minutes' => $minutes]) }}
@endsection
