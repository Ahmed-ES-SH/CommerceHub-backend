<?php

namespace App\Mail;

use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use App\Mail\Support\MailPage;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * An admin approved a store that was waiting for review (email E4).
 */
class StoreApproved extends TransactionalMail
{
    public function __construct(public Store $store)
    {
        parent::__construct();
    }

    protected function recipient(): User
    {
        return $this->store->owner;
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('store_mail.approved.subject', ['store' => $this->store->name]));
    }

    public function content(): Content
    {
        $page = MailPage::current();
        $hasProducts = $this->store->products()->whereNot('status', ProductStatus::Archived)->exists();
        $steps = $this->firstSteps($page, $hasProducts);
        $howMany = count($steps) === 3 ? 'first_three' : 'first_two';

        return new Content(view: 'mail.store.approved', text: 'mail.store.approved-text', with: [
            ...$this->storeData($this->store, $page),
            'page' => $page,
            'greetingName' => $page->greetingName($this->store->owner->name),
            'description' => $this->store->description,
            'webAddress' => "/s/{$this->store->slug}",
            'overviewUrl' => $page->url('/vendor'),
            'hasProducts' => $hasProducts,
            'preview' => __("store_mail.approved.preview_{$howMany}"),
            'stepsTitle' => __("store_mail.approved.{$howMany}"),
            'steps' => $steps,
            'fee' => config('commerce.platform_fee_bps') / 100 .'%',
            'holdDays' => trans_choice('store_mail.approved.days', config('commerce.vendor_funds_hold_days')),
        ]);
    }

    /**
     * What is left to do: a store with a logo isn't asked for one.
     *
     * @return list<array{title: string, text: string, url: string, link: string}>
     */
    private function firstSteps(MailPage $page, bool $hasProducts): array
    {
        $step = fn (string $key, string $path): array => [
            'title' => __("store_mail.approved.{$key}.title"),
            'text' => __("store_mail.approved.{$key}.text"),
            'url' => $page->url($path),
            'link' => __("store_mail.approved.{$key}.link"),
        ];

        return array_values(array_filter([
            $hasProducts ? $step('check_products', '/vendor/products') : $step('add_product', '/vendor/products/new'),
            $this->store->logo_object_key === null ? $step('add_logo', '/vendor/settings') : null,
            $step('build_page', '/vendor/landing-page'),
        ]));
    }
}
