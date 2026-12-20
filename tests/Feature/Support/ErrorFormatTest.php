<?php

use App\Domain\Identity\Models\User;
use App\Support\ApiException;
use App\Support\ErrorCode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/*
 * Every error leaves the API as {code, message, errors[, details]} (FR-043, research R13).
 * Test-only routes trigger each framework failure in isolation.
 */

beforeEach(function () {
    Route::middleware('api')->prefix('api/_test')->group(function () {
        Route::post('validation', fn (Request $request) => $request->validate(['name' => 'required']));
        Route::get('authenticated', fn () => 'ok')->middleware('auth:sanctum');
        Route::get('denied', fn () => Gate::authorize('never-allowed'));
        Route::get('users/{user}', fn (User $user) => $user->id);
        Route::get('throttled', fn () => 'ok')->middleware('throttle:1,1');
        Route::get('domain-error', fn () => throw new ApiException(
            ErrorCode::InsufficientStock,
            'Only 2 left of Hoodie / M.',
            ['variant_ids' => [7]],
        ));
    });

    Gate::define('never-allowed', fn () => false);
});

describe('FR-043 unified error format', function () {
    it('renders a validation failure as 422 VALIDATION_FAILED with field errors', function () {
        $this->postJson('/api/_test/validation')
            ->assertStatus(422)
            ->assertExactJson([
                'code' => 'VALIDATION_FAILED',
                'message' => 'The name field is required.',
                'errors' => ['name' => ['The name field is required.']],
            ]);
    });

    it('renders a missing token as 401 UNAUTHENTICATED', function () {
        $this->getJson('/api/_test/authenticated')
            ->assertStatus(401)
            ->assertExactJson(['code' => 'UNAUTHENTICATED', 'message' => 'Unauthenticated.', 'errors' => null]);
    });

    it('renders a missing token as 401 UNAUTHENTICATED without an Accept: application/json header', function () {
        $this->get('/api/_test/authenticated', ['Accept' => 'text/html'])
            ->assertStatus(401)
            ->assertExactJson(['code' => 'UNAUTHENTICATED', 'message' => 'Unauthenticated.', 'errors' => null]);
    });

    it('renders a policy denial as 403 FORBIDDEN', function () {
        $this->getJson('/api/_test/denied')
            ->assertStatus(403)
            ->assertJsonPath('code', 'FORBIDDEN')
            ->assertJsonPath('errors', null);
    });

    it('renders a missing model as 404 NOT_FOUND without naming the model', function () {
        $this->getJson('/api/_test/users/999999')
            ->assertStatus(404)
            ->assertExactJson(['code' => 'NOT_FOUND', 'message' => 'Not found.', 'errors' => null]);
    });

    it('renders a throttle hit as 429 TOO_MANY_REQUESTS and keeps Retry-After', function () {
        $this->getJson('/api/_test/throttled')->assertOk();

        $this->getJson('/api/_test/throttled')
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS')
            ->assertHeader('Retry-After');
    });

    it('renders an ApiException with its code, message, status and details', function () {
        $this->getJson('/api/_test/domain-error')
            ->assertStatus(422)
            ->assertExactJson([
                'code' => 'INSUFFICIENT_STOCK',
                'message' => 'Only 2 left of Hoodie / M.',
                'errors' => null,
                'details' => ['variant_ids' => [7]],
            ]);
    });
});
