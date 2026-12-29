<?php

namespace App\Http\Resources;

use App\Domain\Demo\Support\PersonalDataMask;
use App\Domain\Newsletter\Models\NewsletterSubscriber;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin NewsletterSubscriber */
class NewsletterSubscriberResource extends JsonResource
{
    /**
     * @return array{id: int, email: string, subscribed_at: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'email' => PersonalDataMask::subscriberEmail($request->user(), $this->email),
            'subscribed_at' => $this->subscribed_at->toIso8601String(),
        ];
    }
}
