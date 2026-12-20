<?php

namespace App\Http\Controllers\Api\Customer;

use App\Domain\Identity\Actions\ConfirmEmail;
use App\Domain\Identity\Actions\SendEmailCode;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ConfirmEmailRequest;
use App\Http\Resources\MeResource;
use App\Support\EmailLocale;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * Confirming an email address with a code (contracts/customer.md §Auth, US-AUTH-01 AC6).
 */
#[Group('Customer', weight: 2)]
class EmailCodeController extends Controller
{
    public function send(Request $request, SendEmailCode $sendEmailCode): JsonResponse
    {
        $user = $request->user();
        $needsCode = $user->email_verified_at === null && ! $user->is_demo;

        if ($needsCode && ! $sendEmailCode->handle($user, EmailLocale::of($request))) {
            throw new TooManyRequestsHttpException($sendEmailCode->secondsUntilNextSend($user));
        }

        return response()->json(['data' => ['status' => 'accepted']], Response::HTTP_ACCEPTED);
    }

    public function confirm(ConfirmEmailRequest $request, ConfirmEmail $confirmEmail): MeResource
    {
        return new MeResource($confirmEmail->handle($request->user(), $request->validated('code'))->load('store'));
    }
}
