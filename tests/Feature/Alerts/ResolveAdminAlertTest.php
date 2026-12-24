<?php

use App\Domain\Alerts\Actions\ResolveAdminAlert;
use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Identity\Models\User;
use App\Support\ApiException;
use App\Support\ErrorCode;

/*
 * An admin closes an alert (US-ALERT-01 AC4, AC5).
 */

it('records who resolved the alert, when, and the note', function (?string $note) {
    $this->freezeSecond();
    $alert = AdminAlert::factory()->create();
    $admin = User::factory()->create();

    $resolved = app(ResolveAdminAlert::class)->handle($alert, $admin->id, $note);

    expect($resolved)
        ->resolved_at->toEqual(now())
        ->resolved_by->toBe($admin->id)
        ->resolution_note->toBe($note);
})->with(['with a note' => ['Repaid by bank transfer.'], 'without one' => [null]]);

it('refuses a second time and keeps the first resolution, also for a copy loaded before it', function () {
    $alert = AdminAlert::factory()->create();
    $staleCopy = AdminAlert::query()->findOrFail($alert->id);
    app(ResolveAdminAlert::class)->handle($alert, User::factory()->create()->id, 'First.');
    $firstResolution = $alert->fresh()->getAttributes();
    $otherAdmin = User::factory()->create();
    $this->travel(1)->hours();

    expect(fn () => app(ResolveAdminAlert::class)->handle($staleCopy, $otherAdmin->id, 'Second.'))
        ->toThrow(fn (ApiException $exception) => expect($exception->errorCode)->toBe(ErrorCode::IllegalTransition));

    expect($alert->fresh()->getAttributes())->toBe($firstResolution);
});
