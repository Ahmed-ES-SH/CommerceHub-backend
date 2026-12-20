<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\Enums\EmailCodeResult;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\EmailCodes;
use App\Support\ApiException;
use App\Support\ErrorCode;
use Illuminate\Support\Facades\DB;

/**
 * Confirms the user's address with the emailed code (US-AUTH-01 AC6). The row is locked, so a
 * change of address at the same moment cannot end up confirmed.
 */
class ConfirmEmail
{
    public function __construct(private readonly EmailCodes $emailCodes) {}

    /**
     * @throws ApiException CODE_INVALID or CODE_EXPIRED
     */
    public function handle(User $user, #[\SensitiveParameter] string $code): User
    {
        return DB::transaction(function () use ($user, $code): User {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);

            if ($locked->email_verified_at !== null) {
                return $locked;
            }

            match ($this->emailCodes->redeem($locked, $code)) {
                EmailCodeResult::Accepted => $locked->forceFill(['email_verified_at' => now()])->save(),
                EmailCodeResult::Wrong => throw new ApiException(ErrorCode::CodeInvalid, 'This code is wrong.'),
                EmailCodeResult::Expired => throw new ApiException(ErrorCode::CodeExpired, 'This code can no longer be used. Ask for a new one.'),
            };

            return $locked;
        });
    }
}
