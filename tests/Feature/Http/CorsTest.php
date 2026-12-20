<?php

/*
 * Browsers never call the API: they talk to the Next.js BFF on its own origin. So no origin is
 * allowed, not even the frontend's (contracts/README.md §Calling convention).
 */

it('allows no browser origin, whatever the answer', function (string $method, ?string $bffSecret, int $status) {
    config(['services.bff.shared_secret' => $bffSecret]);

    $this->json($method, '/api/auth/login', [], [
        'Origin' => 'http://localhost:3000',
        'Access-Control-Request-Method' => 'POST',
    ])->assertStatus($status)->assertHeaderMissing('Access-Control-Allow-Origin');
})->with([
    'preflight' => ['OPTIONS', null, 204],
    'request that reaches the API' => ['POST', null, 422],
    '403 BFF_REQUIRED' => ['POST', 'test-bff-secret', 403],
]);
