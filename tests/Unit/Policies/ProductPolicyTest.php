<?php

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Policies\ProductPolicy;
use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;

/*
 * Product-scoped lookups already hide other tenants' products (research R15); this policy is the
 * second line, so an ownership failure answers 404 exactly like StorePolicy does. In-memory models
 * only: no database, no factories, no app boot.
 */

describe('US3 FR-041 spec §20.1 ProductPolicy', function () {
    beforeEach(function () {
        $this->policy = new ProductPolicy;

        $this->owner = (new User)->forceFill(['id' => 1, 'is_platform_admin' => false]);
        $this->store = (new Store)->forceFill(['id' => 10, 'owner_id' => 1]);
        $this->product = (new Product)->forceFill(['id' => 20, 'store_id' => 10]);
        $this->otherVendor = (new User)->forceFill(['id' => 2, 'is_platform_admin' => false]);
        $this->otherStore = (new Store)->forceFill(['id' => 11, 'owner_id' => 2]);
        $this->admin = (new User)->forceFill(['id' => 3, 'is_platform_admin' => true]);
    });

    it('allows only the owning vendor to view, update and delete the product', function (string $ability) {
        expect($this->policy->{$ability}($this->owner, $this->product, $this->store)->allowed())->toBeTrue();

        $otherVendorResponse = $this->policy->{$ability}($this->otherVendor, $this->product, $this->otherStore);

        expect($otherVendorResponse->allowed())->toBeFalse()
            ->and($otherVendorResponse->status())->toBe(404);

        $adminResponse = $this->policy->{$ability}($this->admin, $this->product, $this->store);

        expect($adminResponse->allowed())->toBeFalse()
            ->and($adminResponse->status())->toBe(404);
    })->with([
        'view' => ['view'],
        'update' => ['update'],
        'delete' => ['delete'],
    ]);

    it('denies the owner when the product belongs to another store', function (string $ability) {
        $foreignProduct = (new Product)->forceFill(['id' => 21, 'store_id' => 11]);

        $response = $this->policy->{$ability}($this->owner, $foreignProduct, $this->store);

        expect($response->allowed())->toBeFalse()
            ->and($response->status())->toBe(404);
    })->with([
        'view' => ['view'],
        'update' => ['update'],
        'delete' => ['delete'],
    ]);
});
