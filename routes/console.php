<?php

use App\Domain\Cart\Models\CartMerge;
use App\Domain\Demo\Support\LastDemoReset;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Tokens expire after 7 days (research R3); drop them a day after expiry.
Schedule::command('sanctum:prune-expired --hours=24')->daily();

// Password reset links expire after 30 minutes (research R23).
Schedule::command('auth:clear-resets')->daily();

// The model is named because model:prune only searches app/Models, which this project does not have.
Schedule::command('model:prune', ['--model' => [CartMerge::class]])->daily();

// Ends unpaid orders whose Stripe webhook never arrived. The lock ends after 15 minutes, so a run that died
// cannot stop the next ones for a day.
Schedule::command('orders:expire-stale')->everyFiveMinutes()->withoutOverlapping(15);

// Retries payment events and refund requests whose queued job was lost or kept failing. The lock ends after 30
// minutes, for the same reason.
Schedule::command('payments:reconcile')->everyFifteenMinutes()->withoutOverlapping(30);

// Puts the demo back every night (US-DEMO-03). The 04:07 and 05:07 tries run only while no run has succeeded
// since 03:00, also after one that died without a word. Never by itself locally.
Schedule::command('demo:reset')
    ->cron('7 3-5 * * *')
    ->when(fn (): bool => config('commerce.demo.enabled') && ! app()->isLocal())
    ->skip(fn (): bool => LastDemoReset::succeededSince(now()->setTime(3, 0)));
