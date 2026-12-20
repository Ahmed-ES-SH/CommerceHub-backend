<?php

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
