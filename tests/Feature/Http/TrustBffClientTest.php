<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
 * Laravel sees the BFF's address, so the BFF forwards the shopper's IP in X-Client-IP. The header
 * is trusted only with the shared secret, otherwise anyone could pick their own rate-limit key
 * (NFR-SEC-3, research R5).
 */

beforeEach(function () {
    config(['services.bff.shared_secret' => 'test-bff-secret']);

    Route::middleware(['api', 'bff'])->get('api/_test/client-ip', fn (Request $request) => ['ip' => $request->ip()]);
});

describe('NFR-SEC-3 TrustBffClient', function () {
    it('uses X-Client-IP as the request IP when the BFF secret is valid', function () {
        $this->getJson('/api/_test/client-ip', ['X-BFF-Secret' => 'test-bff-secret', 'X-Client-IP' => '203.0.113.7'])
            ->assertExactJson(['ip' => '203.0.113.7']);
    });

    it('ignores X-Client-IP when the request carries no BFF secret, a wrong one, or an invalid address', function (array $headers) {
        $this->getJson('/api/_test/client-ip', $headers)
            ->assertExactJson(['ip' => '127.0.0.1']);
    })->with([
        'no secret' => [['X-Client-IP' => '203.0.113.7']],
        'wrong secret' => [['X-BFF-Secret' => 'guessed', 'X-Client-IP' => '203.0.113.7']],
        'not an IP address' => [['X-BFF-Secret' => 'test-bff-secret', 'X-Client-IP' => 'not-an-ip']],
    ]);

    it('ignores X-Client-IP while no BFF secret is configured', function () {
        config(['services.bff.shared_secret' => null]);

        $this->getJson('/api/_test/client-ip', ['X-BFF-Secret' => '', 'X-Client-IP' => '203.0.113.7'])
            ->assertExactJson(['ip' => '127.0.0.1']);
    });
});
