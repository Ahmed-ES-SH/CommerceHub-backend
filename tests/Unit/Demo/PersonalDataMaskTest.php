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
