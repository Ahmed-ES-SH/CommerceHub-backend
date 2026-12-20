<?php

namespace App\Http\Controllers\Api\Customer;

use App\Domain\Identity\Actions\ResetPassword;
use App\Domain\Identity\Jobs\SendPasswordResetLink;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Support\EmailLocale;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * Forgotten passwords (contracts/customer.md §Auth, US-AUTH-04). No answer shows whether an address
 * has an account.
 */
#[Group('Customer', weight: 2)]
class PasswordResetController extends Controller
{
    public function forgot(ForgotPasswordRequest $request): JsonResponse
    {
        SendPasswordResetLink::dispatch($request->validated('email'), EmailLocale::of($request));

        return response()->json(['data' => ['status' => 'accepted']], Response::HTTP_ACCEPTED);
    }

    public function reset(ResetPasswordRequest $request, ResetPassword $resetPassword): Response
    {
        $resetPassword->handle($request->validated('email'), $request->validated('token'), $request->validated('password'));

        return response()->noContent();
    }
}
