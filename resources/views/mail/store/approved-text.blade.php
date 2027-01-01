{!! __('store_mail.approved.heading') !!}

{!! __('store_mail.approved.intro', ['name' => $greetingName, 'store' => $storeName]) !!}

{!! __('store_mail.approved.open_dashboard') !!}: {!! $overviewUrl !!}
{!! __('store_mail.view_store') !!}: {!! $storeUrl !!}

{!! $stepsTitle !!}
@foreach ($steps as $step)
{!! $loop->iteration !!}. {!! $step['title'] !!}. {!! $step['text'] !!} {!! $step['url'] !!}
@endforeach

{!! __('store_mail.approved.paid_title') !!}
{!! $fee !!}: {!! lcfirst(__('store_mail.approved.fee')) !!}
{!! $holdDays !!}: {!! lcfirst(__('store_mail.approved.hold')) !!}

{!! __('store_mail.approved.no_setup_title') !!}
{!! __('store_mail.approved.no_setup') !!}

{!! __('store_mail.approved.reason') !!}
{!! __('store_mail.not_moved') !!}
