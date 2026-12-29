<?php

namespace App\Domain\Newsletter\Support;

use App\Domain\Demo\Support\PersonalDataMask;
use App\Domain\Identity\Models\User;
use App\Domain\Newsletter\Models\NewsletterSubscriber;
use App\Domain\Stores\Models\Store;
use App\Support\FrontendUrl;
use Illuminate\Support\Collection;

/**
 * The seller's export of subscribers (contracts/vendor.md §The export): UTF-8 with a byte order
 * mark, CRLF lines and RFC 4180 quoting, built whole in memory.
 */
final class SubscriberCsv
{
    private const string BYTE_ORDER_MARK = "\u{FEFF}";

    private const array COLUMNS = ['email', 'subscribed_at', 'unsubscribe_url'];

    /**
     * @param  Collection<int, NewsletterSubscriber>  $subscribers  of the store, in the order to write them
     */
    public static function write(Store $store, User $viewer, Collection $subscribers): string
    {
        $rows = $subscribers->map(fn (NewsletterSubscriber $subscriber) => self::row($store, $viewer, $subscriber));
        $file = fopen('php://temp', 'r+');

        foreach ([self::COLUMNS, ...$rows] as $fields) {
            // No escape character: PHP's own one would leave a quote after a backslash undoubled.
            fputcsv($file, $fields, escape: '', eol: "\r\n");
        }

        rewind($file);
        $lines = stream_get_contents($file);
        fclose($file);

        return self::BYTE_ORDER_MARK.$lines;
    }

    /**
     * @return array{string, string, string}
     */
    private static function row(Store $store, User $viewer, NewsletterSubscriber $subscriber): array
    {
        $isHidden = PersonalDataMask::hidesSubscriber($viewer, $subscriber->email);

        return [
            self::asText(PersonalDataMask::subscriberEmail($viewer, $subscriber->email)),
            $subscriber->subscribed_at->toIso8601ZuluString(),
            $isHidden ? '' : self::unsubscribeUrl($store, $subscriber->email),
        ];
    }

    /**
     * An apostrophe keeps a spreadsheet from reading the cell as a formula.
     */
    private static function asText(#[\SensitiveParameter] string $cell): string
    {
        return preg_match('/^[=+\-@\t\r]/', $cell) === 1 ? "'".$cell : $cell;
    }

    private static function unsubscribeUrl(Store $store, #[\SensitiveParameter] string $email): string
    {
        return FrontendUrl::to('/unsubscribe', [
            'store' => (string) $store->id,
            'email' => $email,
            'signature' => UnsubscribeSignature::sign($store->id, $email),
        ]);
    }
}
