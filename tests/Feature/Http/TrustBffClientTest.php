<?php

use App\Domain\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/*
 * Only the Next.js BFF may call the API, and it proves itself with the shared secret. Laravel sees
 * the BFF's address, so the BFF forwards the shopper's IP in X-Client-IP. That header is trusted
 * only with the secret, otherwise anyone could pick their own rate-limit key (NFR-SEC-3, research R5).
 */

beforeEach(function () {
    config(['services.bff.shared_secret' => 'test-bff-secret']);

    Route::middleware(['api', 'bff'])->get('api/_test/client-ip', fn (Request $request) => ['ip' => $request->ip()]);
});

describe('NFR-SEC-3 BFF secret', function () {
    it('lets a request with the right secret through', function () {
        $token = User::factory()->create()->createToken('bff')->plainTextToken;

        $this->getJson('/api/me', ['X-BFF-Secret' => 'test-bff-secret', 'Authorization' => "Bearer {$token}"])->assertOk();
    });

    it('returns 403 BFF_REQUIRED when the secret is missing or wrong', function (array $headers) {
        $this->getJson('/api/_test/client-ip', $headers)
            ->assertStatus(403)
            ->assertExactJson([
                'code' => 'BFF_REQUIRED',
                'message' => 'Only the CommerceHub web app can call this API.',
                'errors' => null,
            ]);
    })->with([
        'missing' => [[]],
        'empty' => [['X-BFF-Secret' => '']],
        'wrong' => [['X-BFF-Secret' => 'guessed']],
    ]);

    it('returns 403 BFF_REQUIRED on every API route except webhooks, before authentication', function () {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'api/') && ! str_starts_with($route->uri(), 'api/webhooks/'));

        expect($routes)->not->toBeEmpty();

        foreach ($routes as $route) {
            $uri = preg_replace('/\{\w+\}/', '1', $route->uri());
            $response = $this->json($route->methods()[0], $uri);

            expect([$uri, $response->status(), $response->json('code')])->toBe([$uri, 403, 'BFF_REQUIRED']);
        }
    });

    it('does not guard routes outside the BFF group', function (string $method, string $uri, int $status) {
        $this->json($method, $uri)->assertStatus($status);
    })->with([
        'health check' => ['GET', '/up', 200],
        'API docs' => ['GET', '/docs/api.json', 200],
        'Stripe webhook, which checks its own signature' => ['POST', '/api/webhooks/stripe', 400],
    ]);

    it('has no Sanctum cookie route, which nothing uses and which would open a session per visit', function () {
        $this->get('/sanctum/csrf-cookie')->assertNotFound();
    });
});

describe('no BFF secret configured', function () {
    beforeEach(function () {
        config(['services.bff.shared_secret' => null]);
    });

    it('lets requests through in local and testing, without trusting X-Client-IP', function (string $environment) {
        app()->detectEnvironment(fn () => $environment);

        $this->getJson('/api/_test/client-ip', ['X-BFF-Secret' => '', 'X-Client-IP' => '203.0.113.7'])
            ->assertOk()
            ->assertExactJson(['ip' => '127.0.0.1']);
    })->with(['local', 'testing']);

    it('returns 403 BFF_REQUIRED in any other environment and logs a critical message without the sent secret', function (string $environment) {
        app()->detectEnvironment(fn () => $environment);
        Log::spy();

        $this->getJson('/api/_test/client-ip', ['X-BFF-Secret' => 'sent-secret'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'BFF_REQUIRED');

        Log::shouldHaveReceived('critical')
            ->once()
            ->withArgs(fn (string $message, array $context = []) => str_contains($message, 'BFF_SHARED_SECRET')
                && ! str_contains($message.json_encode($context), 'sent-secret'));
    })->with(['production', 'staging']);

    it('logs the missing secret at most once a minute', function () {
        app()->detectEnvironment(fn () => 'production');
        Log::spy();

        $this->getJson('/api/_test/client-ip')->assertStatus(403);
        $this->getJson('/api/_test/client-ip')->assertStatus(403);
        Log::shouldHaveReceived('critical')->once();

        $this->travel(61)->seconds();
        $this->getJson('/api/_test/client-ip')->assertStatus(403);
        Log::shouldHaveReceived('critical')->twice();
    });

    it('still returns 403 BFF_REQUIRED and logs when the cache is down', function () {
        app()->detectEnvironment(fn () => 'production');
        Log::spy();
        Cache::shouldReceive('add')->andThrow(new RuntimeException('cache down'));

        $this->getJson('/api/_test/client-ip')->assertStatus(403)->assertJsonPath('code', 'BFF_REQUIRED');

        Log::shouldHaveReceived('critical')->once();
    });
});

describe('NFR-SEC-3 X-Client-IP', function () {
    it('uses X-Client-IP as the request IP when the BFF secret is valid', function () {
        $this->getJson('/api/_test/client-ip', ['X-BFF-Secret' => 'test-bff-secret', 'X-Client-IP' => '203.0.113.7'])
            ->assertExactJson(['ip' => '203.0.113.7']);
    });

    it('ignores an X-Client-IP that is not an IP address', function () {
        $this->getJson('/api/_test/client-ip', ['X-BFF-Secret' => 'test-bff-secret', 'X-Client-IP' => 'not-an-ip'])
            ->assertExactJson(['ip' => '127.0.0.1']);
    });

    it('throttles login per forwarded client IP when the secret is valid', function () {
        $attemptFrom = fn (string $clientIp) => $this->postJson('/api/auth/login', [], [
            'X-BFF-Secret' => 'test-bff-secret',
            'X-Client-IP' => $clientIp,
        ]);

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $attemptFrom('203.0.113.7')->assertStatus(422);
        }

        $attemptFrom('203.0.113.7')->assertStatus(429)->assertHeader('Retry-After');
        $attemptFrom('203.0.113.8')->assertStatus(422);
    });

    it('does not let X-Client-IP escape the login throttle without a valid secret', function () {
        config(['services.bff.shared_secret' => null]);

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->postJson('/api/auth/login', [], ['X-Client-IP' => "203.0.113.{$attempt}"])->assertStatus(422);
        }

        $this->postJson('/api/auth/login', [], ['X-Client-IP' => '203.0.113.99'])->assertStatus(429);
    });

    it('rejects requests without the secret before they use up the login throttle', function () {
        for ($attempt = 1; $attempt <= 11; $attempt++) {
            $this->postJson('/api/auth/login')->assertStatus(403);
        }

        $this->postJson('/api/auth/login', [], ['X-BFF-Secret' => 'test-bff-secret'])->assertStatus(422);
    });
});
