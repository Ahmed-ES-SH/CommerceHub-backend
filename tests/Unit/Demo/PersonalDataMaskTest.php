<?php

use App\Domain\Demo\Support\PersonalDataMask;
use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;

function maskViewer(?DemoRole $role): User
{
    return (new User)->forceFill(['is_demo' => $role !== null, 'demo_role' => $role]);
}

function maskPerson(string $name, string $email, bool $isDemo = false): User
{
    return (new User)->forceFill(['name' => $name, 'email' => $email, 'is_demo' => $isDemo]);
}

describe('FR-049 names and emails for demo viewers', function () {
    it('shows a real person in full to a real viewer and to the demo customer', function (?DemoRole $role) {
        $viewer = maskViewer($role);
        $person = maskPerson('Omar Khaled', 'omar@example.com');

        expect(PersonalDataMask::hides($viewer, $person))->toBeFalse()
            ->and(PersonalDataMask::name($viewer, $person))->toBe('Omar Khaled')
            ->and(PersonalDataMask::email($viewer, $person))->toBe('omar@example.com');
    })->with([
        'real viewer' => [null],
        'demo customer' => [DemoRole::Customer],
    ]);

    it('hides a real person from the demo admin and the demo vendor', function (DemoRole $role) {
        $viewer = maskViewer($role);
        $person = maskPerson('Omar Khaled', 'omar@example.com');

        expect(PersonalDataMask::hides($viewer, $person))->toBeTrue()
            ->and(PersonalDataMask::name($viewer, $person))->toBe('O••• K•••')
            ->and(PersonalDataMask::email($viewer, $person))->toBe('o•••@•••');
    })->with([
        'demo admin' => [DemoRole::Admin],
        'demo vendor' => [DemoRole::Vendor],
    ]);

    it('shows a demo or seeded person in full to the demo admin', function () {
        $viewer = maskViewer(DemoRole::Admin);
        $person = maskPerson('Sara Ali', 'sara@example.com', isDemo: true);

        expect(PersonalDataMask::hides($viewer, $person))->toBeFalse()
            ->and(PersonalDataMask::name($viewer, $person))->toBe('Sara Ali')
            ->and(PersonalDataMask::email($viewer, $person))->toBe('sara@example.com');
    });

    it('keeps one whole letter of each Arabic word and of an Arabic address', function () {
        $viewer = maskViewer(DemoRole::Admin);
        $person = maskPerson(' عمر  خالد ', 'عمر@example.com');

        expect(PersonalDataMask::name($viewer, $person))->toBe('ع••• خ•••')
            ->and(PersonalDataMask::email($viewer, $person))->toBe('ع•••@•••');
    });
});

describe('FR-049 the address of an order', function () {
    $address = [
        'recipient_name' => 'Omar Khaled', 'line1' => '1 Nile St', 'line2' => 'Flat 4', 'city' => 'Cairo',
        'state' => 'Giza', 'postal_code' => '11511', 'country' => 'EG', 'phone' => '+20100',
    ];
    $hidden = ['recipient_name' => 'O••• K•••', 'city' => 'Cairo', 'country' => 'EG'];

    it('shows it in full to real accounts, also of an order placed with a demo login', function (?DemoRole $shopperRole) use ($address) {
        $shopper = maskViewer($shopperRole);

        expect(PersonalDataMask::shippingAddress(maskViewer(null), $shopper, $address))->toBe($address);
    })->with([
        'a real shopper' => [null],
        'the demo customer' => [DemoRole::Customer],
    ]);

    it('hides a real shopper\'s address from the demo admin and the demo vendor', function (DemoRole $role) use ($address, $hidden) {
        $shopper = maskPerson('Omar Khaled', 'omar@example.com');

        expect(PersonalDataMask::shippingAddress(maskViewer($role), $shopper, $address))->toBe($hidden);
    })->with([
        'demo admin' => [DemoRole::Admin],
        'demo vendor' => [DemoRole::Vendor],
    ]);

    it('hides the address of an order placed with a demo login from demo viewers', function (DemoRole $viewerRole, DemoRole $shopperRole) use ($address, $hidden) {
        $shopper = maskViewer($shopperRole);

        expect(PersonalDataMask::shippingAddress(maskViewer($viewerRole), $shopper, $address))->toBe($hidden);
    })->with([
        'demo admin reading the demo customer\'s' => [DemoRole::Admin, DemoRole::Customer],
        'demo vendor reading the demo customer\'s' => [DemoRole::Vendor, DemoRole::Customer],
        'demo customer reading its own' => [DemoRole::Customer, DemoRole::Customer],
    ]);

    it('shows a seeded shopper\'s address to the demo admin', function () use ($address) {
        $shopper = maskPerson('Sara Ali', 'sara@example.com', isDemo: true);

        expect(PersonalDataMask::shippingAddress(maskViewer(DemoRole::Admin), $shopper, $address))->toBe($address);
    });
});
