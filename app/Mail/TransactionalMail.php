<?php

namespace App\Mail;

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use App\Mail\Support\MailPage;
use App\Support\StoreColors;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\SentMessage;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\SerializesModels;

/**
 * An email about something that happened to an order or a store (FR-EM-1). It is queued after the
 * commit, so a rollback sends nothing, and written from the records as they are when it is sent. One
 * whose order or store is gone by then is dropped.
 */
#[Tries(3)]
#[Backoff(5, 15)]
#[DeleteWhenMissingModels]
abstract class TransactionalMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * The typefaces a store can choose, each followed by what mail apps without it show.
     */
    private const array StoreFonts = [
        'big-shoulders' => "'Big Shoulders Display', Impact, 'Arial Narrow', sans-serif",
        'zilla-slab' => "'Zilla Slab', Georgia, serif",
        'young-serif' => "'Young Serif', Georgia, serif",
        'courier-prime' => "'Courier Prime', 'Courier New', monospace",
        'silkscreen' => "Silkscreen, 'Courier New', monospace",
        'fredoka' => "Fredoka, 'Trebuchet MS', sans-serif",
    ];

    /**
     * The site's typeface for a store that chose none.
     */
    private const string DefaultStoreFont = 'courier-prime';

    private const string ArabicNameFont = "'Readex Pro', Tahoma, Arial, sans-serif";

    public function __construct()
    {
        $this->afterCommit();
    }

    abstract protected function recipient(): User;

    /**
     * Production sends nothing to demo accounts and seeded people, whose addresses may not be real
     * inboxes. Asked here, so it is the account as it is when the email leaves.
     */
    public function send($mailer): ?SentMessage
    {
        return app()->isProduction() && $this->recipient()->is_demo ? null : parent::send($mailer);
    }

    /**
     * The store in its own look, which every order and store email shows.
     *
     * @return array<string, mixed>
     */
    protected function storeData(Store $store, MailPage $page): array
    {
        $isArabicName = MailPage::directionOf($store->name) === 'rtl';
        $face = $store->theme['font'] ?? $store->theme['face'] ?? self::DefaultStoreFont;
        $font = $isArabicName ? self::ArabicNameFont : (self::StoreFonts[$face] ?? self::StoreFonts[self::DefaultStoreFont]);

        return [
            'storeName' => $store->name,
            'storeUrl' => $page->url("/s/{$store->slug}"),
            'storeColors' => StoreColors::fromTheme($store->theme),
            'storeInitials' => $store->initials(),
            'storeFont' => $font,
        ];
    }
}
