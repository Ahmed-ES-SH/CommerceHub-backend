<?php

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Policies\StorePolicy;

/*
 * Store-scoped lookups already hide other tenants' stores (research R15); this policy is the
 * second line, so an ownership failure answers 404 exactly like a missing record (FR-041).
 * In-memory models only: no database, no factories, no app boot.
 */

describe('FR-041 StorePolicy', function () {
    beforeEach(function () {
        $this->policy = new StorePolicy;

        $this->owner = (new User)->forceFill(['id' => 1, 'is_platform_admin' => false]);
        $this->store = (new Store)->forceFill(['id' => 10, 'owner_id' => 1]);
        $this->stranger = (new User)->forceFill(['id' => 2, 'is_platform_admin' => false]);
        $this->admin = (new User)->forceFill(['id' => 3, 'is_platform_admin' => true]);
    });

    it('allows only the owner to update, resubmit, delete, update the logo and start Stripe onboarding', function (string $ability) {
        expect($this->policy->{$ability}($this->owner, $this->store)->allowed())->toBeTrue();

        $strangerResponse = $this->policy->{$ability}($this->stranger, $this->store);

        expect($strangerResponse->allowed())->toBeFalse()
            ->and($strangerResponse->status())->toBe(404);

        $adminResponse = $this->policy->{$ability}($this->admin, $this->store);

        expect($adminResponse->allowed())->toBeFalse()
            ->and($adminResponse->status())->toBe(404);
    })->with([
        'update' => ['update'],
        'resubmit' => ['resubmit'],
        'delete' => ['delete'],
        'updateLogo' => ['updateLogo'],
        'startStripeOnboarding' => ['startStripeOnboarding'],
    ]);

    it('reserves review for platform admins', function () {
        expect($this->policy->review($this->admin, $this->store)->allowed())->toBeTrue();

        $ownerResponse = $this->policy->review($this->owner, $this->store);

        expect($ownerResponse->allowed())->toBeFalse()
            ->and($ownerResponse->status())->not->toBe(404);

        expect($this->policy->review($this->stranger, $this->store)->allowed())->toBeFalse();
    });
});
