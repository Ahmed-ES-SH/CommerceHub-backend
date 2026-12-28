<?php

namespace App\Domain\Demo\Support;

use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;

/**
 * Hides people's data from the demo logins, which anyone can use (FR-049, research R22,
 * data-model.md §Hidden personal data for demo viewers).
 */
final class PersonalDataMask
{
    /**
     * The same for every word, so a hidden name does not tell how long it is.
     */
    private const string Dots = '•••';

    private const array VisibleAddressParts = ['city', 'country'];

    /**
     * Only sample people have such an address. A newsletter subscriber is judged by the address alone,
     * not by the account it was typed from: a visitor on a demo login may have typed a real one.
     */
    private const string SampleAddressEnding = '@example.com';

    /**
     * hidesSubscriber() as SQL: a `LIKE` pattern of the addresses that nobody is hidden behind.
     */
    public const string SampleAddressPattern = '%'.self::SampleAddressEnding;

    /**
     * An order's address as the viewer may see it: the whole of it, or only the city, the country and
     * a hidden name. A demo login sees that much of a real shopper's order, and of an order placed with
     * a demo login, even its own: a visitor may have typed a real address there.
     *
     * @param  array<string, string>  $address  data-model.md `Order.shipping_address`
     * @return array<string, string>
     */
    public static function shippingAddress(User $viewer, User $shopper, array $address): array
    {
        $isDemoViewer = $viewer->demo_role !== null;
        $isHidden = $isDemoViewer && ($shopper->demo_role !== null || self::hides($viewer, $shopper));

        if (! $isHidden) {
            return $address;
        }

        return [
            'recipient_name' => self::hiddenName($address['recipient_name']),
            ...array_intersect_key($address, array_flip(self::VisibleAddressParts)),
        ];
    }

    /**
     * The person's name as the viewer may see it.
     */
    public static function name(User $viewer, User $person): string
    {
        return self::hides($viewer, $person) ? self::hiddenName($person->name) : $person->name;
    }

    /**
     * The person's email as the viewer may see it; a hidden one looks like `o•••@•••`.
     */
    public static function email(User $viewer, User $person): string
    {
        return self::hides($viewer, $person) ? self::hiddenEmail($person->email) : $person->email;
    }

    /**
     * A newsletter subscriber's address as the viewer may see it.
     */
    public static function subscriberEmail(User $viewer, #[\SensitiveParameter] string $email): string
    {
        return self::hidesSubscriber($viewer, $email) ? self::hiddenEmail($email) : $email;
    }

    /**
     * @param  string  $email  as stored: lower-cased
     */
    public static function hidesSubscriber(User $viewer, #[\SensitiveParameter] string $email): bool
    {
        return self::hidesRealPeople($viewer) && ! str_ends_with($email, self::SampleAddressEnding);
    }

    public static function hides(User $viewer, User $person): bool
    {
        return self::hidesRealPeople($viewer) && ! $person->is_demo;
    }

    /**
     * Whether everyone who is not `is_demo` is hidden from the viewer. A search has to ask this too,
     * so that it never matches what the viewer may not see.
     */
    public static function hidesRealPeople(User $viewer): bool
    {
        return in_array($viewer->demo_role, [DemoRole::Admin, DemoRole::Vendor], true);
    }

    /**
     * The first letter and dots, for example `o•••@•••`.
     */
    private static function hiddenEmail(#[\SensitiveParameter] string $email): string
    {
        return mb_substr($email, 0, 1).self::Dots.'@'.self::Dots;
    }

    /**
     * The first letter of each word and dots, for example `O••• K•••`.
     */
    private static function hiddenName(string $name): string
    {
        $words = preg_split('/\s+/u', $name, flags: PREG_SPLIT_NO_EMPTY);

        return implode(' ', array_map(static fn (string $word): string => mb_substr($word, 0, 1).self::Dots, $words));
    }
}
