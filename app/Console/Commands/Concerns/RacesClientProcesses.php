<?php

namespace App\Console\Commands\Concerns;

use App\Support\ApiException;
use Closure;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Races processes of one command against each other. The parent holds the row that all of them need,
 * starts them one after the other until each waits for a lock, and lets go, so they are certainly under
 * way at once and in a known order. Each client takes one action and prints `ok` or the error code.
 */
trait RacesClientProcesses
{
    private const int ClientTimeoutSeconds = 30;

    /**
     * Jobs and cache entries stay with this run: a shared worker would act on another database's ids.
     */
    private function keepJobsAndCacheInThisRun(): void
    {
        config([
            'queue.default' => 'database',
            'queue.connections.database.connection' => config('database.default'),
            'cache.default' => 'array',
        ]);
    }

    /**
     * Holds the row, lines the clients up for it in the given order, then lets go.
     *
     * @param  string  $rowLock  a locking SELECT of one row, whose only placeholder is its id
     * @param  list<list<string>>  $clientOptions  the command line options of each client
     * @return list<string> what each client answered
     */
    private function answersFromRace(string $rowLock, int $rowId, array $clientOptions): array
    {
        $processes = [];
        DB::beginTransaction();

        try {
            DB::select($rowLock, [$rowId]);

            foreach ($clientOptions as $options) {
                $processes[] = Process::timeout(self::ClientTimeoutSeconds)->start([
                    PHP_BINARY, base_path('artisan'), $this->getName(), ...$options,
                ]);
                $this->waitUntilAllWaitForALock($processes);
            }
        } finally {
            DB::commit();
        }

        return array_map(function (InvokedProcess $process): string {
            $finished = $process->wait();

            // The start of a crash report names the error; the rest would bury the table.
            return $finished->successful()
                ? trim($finished->output())
                : 'error: '.Str::limit(Str::squish($finished->errorOutput().$finished->output()), 120);
        }, $processes);
    }

    /**
     * @param  list<InvokedProcess>  $processes
     */
    private function waitUntilAllWaitForALock(array $processes): void
    {
        $deadline = now()->addSeconds(self::ClientTimeoutSeconds);

        while ($this->waitingClientCount() < count($processes)) {
            $stopped = collect($processes)->first(fn (InvokedProcess $process): bool => ! $process->running());

            if ($stopped !== null || now()->greaterThan($deadline)) {
                $finished = $stopped?->wait();

                throw new RuntimeException('A client never reached the row: '.$finished?->errorOutput().$finished?->output());
            }

            Sleep::for(20)->milliseconds();
        }
    }

    private function waitingClientCount(): int
    {
        // Inside a transaction, the activity view is otherwise read only once.
        DB::select('SELECT pg_stat_clear_snapshot()');

        return DB::table('pg_stat_activity')
            ->whereRaw('datname = current_database()')
            ->where('wait_event_type', 'Lock')
            ->count();
    }

    /**
     * One client: takes its action once and prints the answer.
     *
     * @param  Closure(): mixed  $action
     */
    private function answerAsClient(Closure $action): int
    {
        try {
            $action();
            $this->line('ok');
        } catch (ApiException $exception) {
            $this->line($exception->errorCode->value);
        }

        return self::SUCCESS;
    }

    /**
     * Prints one table row per race and says whether all of them ended as they must.
     *
     * @param  list<string>  $headers
     * @param  list<list<string>>  $rows  each ending in `yes` or `NO`
     */
    private function reportRaces(array $headers, array $rows): int
    {
        $this->table($headers, $rows);

        $unproven = count(array_filter($rows, fn (array $row): bool => end($row) === 'NO'));

        if ($unproven > 0) {
            $this->error("Not proven: {$unproven} race(s) ended differently than they must.");

            return self::FAILURE;
        }

        $this->info('Proven: '.count($rows).' races of two parallel processes, each with the one expected result and no deadlock.');

        return self::SUCCESS;
    }
}
