<?php

use App\Domain\Catalog\Models\Category;
use App\Domain\Demo\Support\LastDemoReset;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

require_once __DIR__.'/DemoResetHelpers.php';

/*
 * When the scheduler runs demo:reset by itself (US-DEMO-03, research R17).
 */

function isResetDue(): bool
{
    $event = collect(app(Schedule::class)->events())->sole(fn (Event $event): bool => str_ends_with((string) $event->command, 'demo:reset'));

    return $event->isDue(app()) && $event->filtersPass(app());
}

it('is due at 03:07 UTC, and again at 04:07 and 05:07 while no run has succeeded', function (string $time, bool $isDue) {
    $this->travelTo("2027-03-10 {$time}:00 UTC");

    expect(isResetDue())->toBe($isDue);
})->with([
    ['02:07', false],
    ['03:07', true],
    ['03:08', false],
    ['04:07', true],
    ['05:07', true],
    ['06:07', false],
]);

it('skips the later tries once a run has succeeded since 03:00 that day', function (string $succeededAt, bool $isDue) {
    $this->travelTo("{$succeededAt} UTC");
    LastDemoReset::record();
    $this->travelTo('2027-03-10 04:07:00 UTC');

    expect(isResetDue())->toBe($isDue);
})->with([
    'the night before' => ['2027-03-09 04:07:00', true],
    'by hand just before 03:00' => ['2027-03-10 02:59:59', true],
    'at 03:00' => ['2027-03-10 03:00:00', false],
]);

it('tries again after a run that failed, and not after one that succeeded', function () {
    prepareDemo();
    fakeResetStripe();
    Category::query()->where('slug', 'teaware')->update(['slug' => 'teaware-renamed']);
    $this->travelTo('2027-03-10 03:07:00 UTC');
    $this->artisan('demo:reset')->assertFailed();
    $this->travelTo('2027-03-10 04:07:00 UTC');
    expect(isResetDue())->toBeTrue();

    Category::query()->where('slug', 'teaware-renamed')->update(['slug' => 'teaware']);
    $this->artisan('demo:reset')->assertSuccessful();
    $this->travelTo('2027-03-10 05:07:00 UTC');

    expect(isResetDue())->toBeFalse();
});

it('never runs by itself locally, nor while the demo is switched off', function (Closure $arrange) {
    $this->travelTo('2027-03-10 03:07:00 UTC');
    $arrange();

    expect(isResetDue())->toBeFalse();
})->with([
    'a local environment' => [fn () => app()['env'] = 'local'],
    'the demo switched off' => [fn () => config(['commerce.demo.enabled' => false])],
]);
