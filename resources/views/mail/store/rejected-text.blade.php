{!! __('store_mail.rejected.heading') !!}

{!! __('store_mail.rejected.intro', ['name' => $greetingName, 'store' => $storeName]) !!}

{!! __('store_mail.rejected.reason_title') !!}
"{!! $reason !!}"
{!! __('store_mail.rejected.reviewed_on', ['date' => $reviewedOn]) !!}

{!! __('store_mail.rejected.resend') !!}: {!! $resendUrl !!}

{!! __('store_mail.rejected.sent_title') !!}
{!! __('store_mail.rejected.store_name') !!}: {!! $storeName !!}
{!! __('store_mail.rejected.web_address') !!}: {!! $webAddress !!}
{!! __('store_mail.rejected.description') !!}: {!! filled($description) ? $description : __('store_mail.rejected.not_filled') !!}

{!! __('store_mail.rejected.steps_title') !!}
@foreach (['change', 'send', 'answer'] as $step)
{!! $loop->iteration !!}. {!! __("store_mail.rejected.steps.{$step}.title") !!}. {!! __("store_mail.rejected.steps.{$step}.text") !!}
@endforeach

{!! __('store_mail.rejected.shelves_title') !!}
{!! __('store_mail.rejected.shelves') !!}

{!! __('store_mail.rejected.reason') !!}
{!! __('store_mail.not_moved') !!}
