{{-- The dark band with the amount that is refunded or still owed. --}}
@component('mail.partials.band', ['background' => '#1b1a3a', 'color' => '#ffffff'])
    @include('mail.partials.subtitle', ['title' => $title, 'color' => '#ffffff'])
    {{-- One line on the narrowest phone too: a long amount gets smaller type, from the notes' 64px and 96px. --}}
    @php($length = mb_strlen($amount))
    @push('wide-styles')
        <style>@media only screen and (min-width: 640px) { .amount { font-size: {{ min(96, intdiv(960, $length)) }}px !important; } }</style>
    @endpush
    <span class="amount" dir="ltr" style="display: inline-block; white-space: nowrap; font-family: {!! $page->headingFont !!}; font-size: {{ min(64, intdiv(560, $length)) }}px; line-height: 1.25; font-weight: bold; color: #ffffff;">{{ $amount }}</span>
    @isset($note)
        <p style="margin: 8px 0 0; color: #a9abc6;">{{ $note }}</p>
    @endisset
@endcomponent
