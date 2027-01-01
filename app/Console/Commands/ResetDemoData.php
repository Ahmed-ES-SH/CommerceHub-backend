<?php

namespace App\Console\Commands;

use App\Domain\Demo\Actions\ResetDemo;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The nightly demo reset (US-DEMO-03, research R17). Locally it is run by hand.
 */
class ResetDemoData extends Command
{
    protected $signature = 'demo:reset';

    protected $description = 'Put the demo accounts, the demo store and its orders back to the sample state';

    public function handle(ResetDemo $resetDemo): int
    {
        try {
            $resetDemo->handle();
        } catch (Throwable $exception) {
            // Logged here and not reported, because the handler silently drops some types, such as a missing model.
            Log::error('The demo reset failed.', ['exception' => $exception]);
            $this->error("The demo was not reset: {$exception->getMessage()}");

            return self::FAILURE;
        }

        $this->info('The demo was reset.');

        return self::SUCCESS;
    }
}
