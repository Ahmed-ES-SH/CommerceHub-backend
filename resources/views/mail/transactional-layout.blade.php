{{-- The order and store emails. Inline styles are the narrow screen's; the media queries widen them. --}}
@extends('mail.layout')

@section('styles')
    @php($page = \App\Mail\Support\MailPage::current())
    <style>
        @media only screen and (min-width: 640px) {
            .pad { padding-left: 32px !important; padding-right: 32px !important; }
            .title { font-size: 48px !important; }
            .square { width: 200px !important; height: 200px !important; }
            .button { width: auto !important; }
        }
        @media only screen and (max-width: 639px) {
            .column, .fact { max-width: 100% !important; }
            .fact-label { float: {{ $page->start }}; }
            .fact-value { float: {{ $page->end }}; }
        }
    </style>
    <!--[if mso]>
    <style>
        body, table, td, div, p, a, span { font-family: Tahoma, Arial, sans-serif !important; }
        h1, h2 { font-family: {!! $page->locale === 'ar' ? 'Tahoma, Arial' : "'Arial Black', Arial" !!}, sans-serif !important; }
    </style>
    <![endif]-->
@endsection

@section('outlook_open')
    <!--[if mso]><table role="presentation" width="640" cellpadding="0" cellspacing="0"><tr><td><![endif]-->
@endsection

@section('outlook_close')
    <!--[if mso]></td></tr></table><![endif]-->
@endsection
