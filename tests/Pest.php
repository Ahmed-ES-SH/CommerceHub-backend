<?php

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', 'Database');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Runs a statement that may violate a database rule and returns the resulting QueryException, or
 * null when it succeeded. The statement runs inside a savepoint, so a rejected statement does not
 * abort the test's wrapping PostgreSQL transaction.
 */
function databaseErrorOf(Closure $statement): ?QueryException
{
    try {
        DB::transaction($statement);
    } catch (QueryException $exception) {
        return $exception;
    }

    return null;
}

/**
 * Every ordered pair of distinct enum cases, labelled "from -> to", with whether it is legal.
 *
 * @param  class-string<BackedEnum>  $enum
 * @param  list<array{string, string}>  $legalPairs
 * @return array<string, array{BackedEnum, BackedEnum, bool}>
 */
function transitionMatrix(string $enum, array $legalPairs): array
{
    $matrix = [];

    foreach ($enum::cases() as $from) {
        foreach ($enum::cases() as $to) {
            if ($from !== $to) {
                $matrix["{$from->value} -> {$to->value}"] = [$from, $to, in_array([$from->value, $to->value], $legalPairs, true)];
            }
        }
    }

    return $matrix;
}

/**
 * Builds a Stripe-Signature header for the payload, as Stripe would sign it.
 */
function stripeSignature(string $payload, string $secret, ?int $timestamp = null): string
{
    $timestamp ??= time();

    return "t={$timestamp},v1=".hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);
}
