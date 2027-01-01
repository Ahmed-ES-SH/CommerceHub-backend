<?php

use Dedoc\Scramble\Scramble;

/*
 * The API document is for development: served outside production and not at all in it (NFR-OPS-6,
 * research R14). That it covers every route is tested in Http/ApiDocsTest.
 */

it('serves the document and its page outside production, with a route of each group', function () {
    $this->get('/docs/api')->assertOk();

    expect(array_keys($this->getJson('/docs/api.json')->assertOk()->json('paths')))
        ->toContain('/home', '/me', '/vendor/products', '/admin/users', '/webhooks/stripe');
});

it('answers 404 to the document and its page in production', function () {
    // $_SERVER is read before the value that phpunit.xml sets.
    $previous = $_SERVER['APP_ENV'] ?? null;
    $_SERVER['APP_ENV'] = 'production';

    try {
        $this->refreshApplication();
        expect($this->app->isProduction())->toBeTrue();

        $this->get('/docs/api')->assertNotFound();
        $this->get('/docs/api.json')->assertNotFound();
    } finally {
        $_SERVER['APP_ENV'] = $previous;

        if ($previous === null) {
            unset($_SERVER['APP_ENV']);
        }

        // Production set this for the whole process.
        Scramble::$defaultRoutesIgnored = false;
    }
});
