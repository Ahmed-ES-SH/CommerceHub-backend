<?php

namespace Database\Seeders;

use App\Domain\Demo\Actions\RestoreDemo;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Puts the demo into its sample state (RestoreDemo): the three demo accounts shown with their
 * passwords on the frontend login page (US-DEMO-01 AC1) and the demo store with its products,
 * orders and money. Running it again gives the same state, so it undoes whatever was changed
 * there. It needs the categories (CategorySeeder).
 *
 * It refuses to run outside local and testing: the passwords are public.
 */
class DemoAccountsSeeder extends Seeder
{
    public function run(RestoreDemo $restoreDemo): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('DemoAccountsSeeder runs only in local and testing: its passwords are public.');
        }

        $restoreDemo->handle();
    }
}
