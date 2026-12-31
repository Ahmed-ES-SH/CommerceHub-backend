<?php

namespace App\Mail;

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\StoreStatusChange;
use App\Mail\Support\MailPage;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * An admin rejected a store that was waiting for review (email E4). It is written from that review's own
 * history row, so a later review can't change its reason or date.
 */
class StoreRejected extends TransactionalMail
{
    public function __construct(public StoreStatusChange $review)
    {
        parent::__construct();
    }

    protected function recipient(): User
    {
        return $this->review->store->owner;
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('store_mail.rejected.subject', ['store' => $this->review->store->name]));
    }

    public function content(): Content
    {
        $page = MailPage::current();
        $store = $this->review->store;

        return new Content(view: 'mail.store.rejected', text: 'mail.store.rejected-text', with: [
            ...$this->storeData($store, $page),
            'page' => $page,
            'greetingName' => $page->greetingName($store->owner->name),
            'reason' => $this->review->reason,
            'reviewedOn' => $page->date($this->review->created_at),
            'webAddress' => "/s/{$store->slug}",
            'description' => $store->description,
            // The Create store page is also the form that sends a rejected store again.
            'resendUrl' => $page->url('/vendor/create-store'),
            'overviewUrl' => $page->url('/vendor'),
        ]);
    }
}
