<?php

namespace App\Http\Controllers\Api\Customer;

use App\Domain\Identity\Actions\IssueApiToken;
use App\Domain\Identity\Actions\RegisterUser;
use App\Domain\Identity\Actions\RevokeCurrentToken;
use App\Domain\Identity\Actions\SendEmailCode;
use App\Domain\Identity\Models\User;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\MeResource;
use App\Support\EmailLocale;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Token endpoints called only by the Next.js route handlers (contracts/customer.md §Auth). The
 * plain-text token goes to the BFF, which never forwards it to the browser.
 */
#[Group('Customer', weight: 2)]
class AuthController extends Controller
{
    public function register(
        RegisterRequest $request,
        RegisterUser $registerUser,
        SendEmailCode $sendEmailCode,
        IssueApiToken $issueApiToken,
    ): JsonResponse {
        $locale = EmailLocale::of($request);
        $user = $registerUser->handle($request->validated('name'), $request->validated('email'), $request->validated('password'), $locale);

        // The account exists by now and confirming is optional, so a failure here is only logged.
        rescue(fn () => $sendEmailCode->handle($user, $locale));

        return $this->tokenResponse($user, $issueApiToken, Response::HTTP_CREATED);
    }

    public function login(LoginRequest $request, IssueApiToken $issueApiToken): JsonResponse
    {
        return $this->tokenResponse($request->authenticatedUser(), $issueApiToken, Response::HTTP_OK);
    }

    public function logout(Request $request, RevokeCurrentToken $revokeCurrentToken): Response
    {
        $revokeCurrentToken->handle($request->user());

        return response()->noContent();
    }

    private function tokenResponse(User $user, IssueApiToken $issueApiToken, int $status): JsonResponse
    {
        $token = $issueApiToken->handle($user);

        return response()->json(['data' => [
            'token' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at,
            'user' => new MeResource($user->loadMissing('store')),
        ]], $status);
    }
}
