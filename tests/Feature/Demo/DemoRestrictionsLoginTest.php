<?php

use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use Illuminate\Testing\TestResponse;

/*
 * The three demo logins as logins: their request limits, which every visitor would otherwise share,
 * and the switch that turns them off (DEMO_ENABLED).
 */

/**
 * @param  array<string, string>  $payload
 */
function requestFrom(string $ip, string $method, string $uri, array $payload): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->json($method, $uri, $payload);
}

describe('contracts/README.md §Rate limits: a demo login is counted per IP address', function () {
    dataset('limits per user', [
        'default' => ['GET', '/api/me', [], 120],
        'checkout quote' => ['GET', '/api/checkout/no-such-store/quote', [], 60],
        'checkout' => ['POST', '/api/orders/CH-0/abandon', [], 10],
        'store address check' => ['GET', '/api/store-slugs/ada-shop', [], 60],
        'email code' => ['POST', '/api/auth/email/code', [], 1],
        'account credentials' => ['PATCH', '/api/me', ['password' => 'x'], 5],
    ]);

    it('lets another visitor of the demo login go on', function (string $method, string $uri, array $payload, int $limit) {
        $this->actingAs(User::factory()->demo(DemoRole::Customer)->create());

        foreach (range(1, $limit) as $attempt) {
            expect(requestFrom('203.0.113.7', $method, $uri, $payload)->status())->not->toBe(429);
        }

        requestFrom('203.0.113.7', $method, $uri, $payload)->assertTooManyRequests();
        expect(requestFrom('203.0.113.8', $method, $uri, $payload)->status())->not->toBe(429);
    })->with('limits per user');

    it('still counts anyone else across IP addresses', function (string $method, string $uri, array $payload, int $limit) {
        $this->actingAs(User::factory()->create());

        foreach (range(1, $limit) as $attempt) {
            requestFrom('203.0.113.7', $method, $uri, $payload);
        }

        requestFrom('203.0.113.8', $method, $uri, $payload)->assertTooManyRequests();
    })->with('limits per user');
});

describe('US-DEMO-01 the demo switched off', function () {
    dataset('demo logins', [
        'customer' => DemoRole::Customer,
        'seller' => DemoRole::Vendor,
        'admin' => DemoRole::Admin,
    ]);

    it('answers a sign-in like a wrong password', function (DemoRole $role) {
        $user = User::factory()->demo($role)->create();
        $wrongPassword = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'wrong-password'])->assertStatus(422);
        config(['commerce.demo.enabled' => false]);

        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])
            ->assertStatus(422)
            ->assertExactJson($wrongPassword->json());

        expect($user->tokens()->count())->toBe(0);
    })->with('demo logins');

    it('refuses a token from before', function (DemoRole $role) {
        $token = User::factory()->demo($role)->create()->createToken('bff')->plainTextToken;
        withDeviceToken($token)->getJson('/api/me')->assertOk();
        config(['commerce.demo.enabled' => false]);

        withDeviceToken($token)->getJson('/api/me')->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
    })->with('demo logins');

    it('leaves real accounts and seeded people alone', function (Closure $account) {
        $user = $account();
        config(['commerce.demo.enabled' => false]);

        $token = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk()->json('data.token');

        withDeviceToken($token)->getJson('/api/me')->assertOk();
    })->with([
        'a real account' => fn () => User::factory()->create(),
        'a seeded person' => fn () => User::factory()->demo()->create(),
    ]);

    it('is on by default only when APP_ENV is local', function (string $value, string $environment, bool $isOn) {
        $server = $_SERVER;
        $_SERVER['DEMO_ENABLED'] = $value;
        $_SERVER['APP_ENV'] = $environment;

        try {
            expect((require config_path('commerce.php'))['demo']['enabled'])->toBe($isOn);
        } finally {
            $_SERVER = $server;
        }
    })->with([
        'blank, local' => ['', 'local', true],
        'blank, production' => ['', 'production', false],
        'blank, testing' => ['', 'testing', false],
        'switched off locally' => ['false', 'local', false],
        'switched on in production' => ['true', 'production', true],
        'anything else' => ['yes', 'local', false],
    ]);
});
