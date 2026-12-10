<?php

use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/*
 * Completeness and security-contract checks for the generated Scramble OpenAPI spec.
 */

describe('OpenAPI documentation', function (): void {
    it('documents every registered api route', function (): void {
        $document = app(Generator::class)(Scramble::getGeneratorConfig(Scramble::DEFAULT_API));

        $expected = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, 'api/')) {
                continue;
            }

            $path = '/'.ltrim(Str::replaceStart('api/', '', $uri), '/');

            foreach ($route->methods() as $method) {
                if (strtoupper($method) === 'HEAD') {
                    continue;
                }

                $expected[] = strtoupper($method).' '.$path;
            }
        }

        $actual = [];
        $httpMethods = ['get', 'post', 'put', 'patch', 'delete', 'options', 'trace'];

        foreach ($document['paths'] ?? [] as $path => $operations) {
            foreach (array_keys($operations) as $method) {
                if (in_array(strtolower((string) $method), $httpMethods, true)) {
                    $actual[] = strtoupper((string) $method).' '.$path;
                }
            }
        }

        expect($actual)->toEqualCanonicalizing($expected);
    });

    it('documents security requirements and transport headers per route kind', function (
        string $method,
        string $path,
        array $expectedSecurity,
        array $expectedHeaders,
    ): void {
        $document = app(Generator::class)(Scramble::getGeneratorConfig(Scramble::DEFAULT_API));
        $operation = $document['paths'][$path][strtolower($method)] ?? null;

        expect($operation)->toBeArray()
            ->and($operation['security'] ?? null)->toBe($expectedSecurity);

        $headers = collect($operation['parameters'] ?? [])
            ->where('in', 'header')
            ->pluck('name')
            ->values()
            ->all();

        expect($headers)->toBe($expectedHeaders);
    })->with([
        'public route' => [
            'GET',
            '/home',
            [['bffSecret' => []]],
            ['X-Client-IP'],
        ],
        'sanctum route' => [
            'GET',
            '/me',
            [['bffSecret' => [], 'bearer' => []]],
            ['X-Client-IP'],
        ],
        'webhook route' => [
            'POST',
            '/webhooks/stripe',
            [],
            ['Stripe-Signature'],
        ],
    ]);

    it('uses the five expected tag groups in order and registers both security schemes', function (): void {
        $document = app(Generator::class)(Scramble::getGeneratorConfig(Scramble::DEFAULT_API));

        $tagNames = array_column($document['tags'] ?? [], 'name');
        $schemeNames = array_keys($document['components']['securitySchemes'] ?? []);

        expect($tagNames)->toBe(['Public', 'Customer', 'Vendor', 'Admin', 'Webhooks'])
            ->and($schemeNames)->toEqualCanonicalizing(['bffSecret', 'bearer']);
    });
});
