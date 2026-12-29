<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Service\StaffAccessService;
use PHPUnit\Framework\TestCase;

final class StaffAccessServiceTest extends TestCase
{
    private string $file;
    /** @var array<string, mixed> */
    private array $login;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/photobooth-staff-' . bin2hex(random_bytes(6)) . '.php';
        $this->login = [
            'enabled' => true,
            'keypad' => true,
            'pin' => password_hash('1111', PASSWORD_BCRYPT, ['cost' => 4]),
            'rental_pin' => '3333',
            'staff_panel' => true,
            'staff_pin' => password_hash('2468', PASSWORD_BCRYPT, ['cost' => 4]),
        ];
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        $_SESSION = [];
    }

    private function unlock(string $pin, string $client = 'booth', array $login = []): int
    {
        try {
            (new StaffAccessService($login + $this->login, $this->file))->unlock($pin, $client);

            return 200;
        } catch (\DomainException $e) {
            return $e->getCode();
        }
    }

    public function testStaffRentalAndAdminPinsEndThePrintLock(): void
    {
        ['pin' => $admin, 'rental_pin' => $rental, 'staff_pin' => $staff] = $this->login;

        self::assertSame([$rental, $staff, $admin], StaffAccessService::getPrintPins($this->login));
        self::assertSame([$staff, $admin], StaffAccessService::getPrintPins(['rental_pin' => null] + $this->login));
        self::assertSame([$staff], StaffAccessService::getPrintPins(['rental_pin' => '', 'pin' => ''] + $this->login));
        self::assertSame([$rental, $admin], StaffAccessService::getPrintPins(['staff_panel' => false] + $this->login));
        self::assertSame([], StaffAccessService::getPrintPins(['rental_pin' => '', 'staff_pin' => ''] + $this->login), 'As before, without a PIN');
        self::assertSame([], StaffAccessService::getPrintPins([]));
    }

    public function testOnlyStaffAndAdminPinsOpenThePanel(): void
    {
        self::assertSame(403, $this->unlock('3333'), 'Rental PIN');
        self::assertSame(403, $this->unlock('24680'));
        self::assertSame(403, $this->unlock(''));
        self::assertSame(403, $this->unlock($this->login['staff_pin']), 'The stored hash is not a PIN');
        self::assertSame([], $_SESSION);

        self::assertSame(200, $this->unlock('2468'));
        self::assertSame(200, $this->unlock('1111'));
        self::assertSame(403, $this->unlock('1111', 'booth', ['keypad' => false]));
        self::assertArrayNotHasKey('auth', $_SESSION, 'The staff PIN never opens the admin panel');
    }

    public function testPanelIsOffWithoutPin(): void
    {
        foreach ([['staff_panel' => false], ['staff_pin' => ''], ['staff_pin' => null]] as $login) {
            self::assertFalse(StaffAccessService::isEnabled($login + $this->login));
            self::assertSame(404, $this->unlock('2468', 'booth', $login));
            self::assertSame(404, $this->unlock('', 'booth', $login));
        }
    }

    public function testWrongPinsAreLimitedForEachDevice(): void
    {
        for ($i = 0; $i < 10; $i++) {
            self::assertSame(403, $this->unlock('0000', 'phone'));
        }
        self::assertSame(429, $this->unlock('2468', 'phone'));
        self::assertSame(200, $this->unlock('2468', 'booth'), 'A phone cannot lock the staff out');
    }

    public function testAccessEndsAfterTimeOrLocking(): void
    {
        $staff = new StaffAccessService($this->login, $this->file);
        self::assertFalse($staff->isUnlocked());

        $staff->unlock('2468', 'booth');
        self::assertTrue($staff->isUnlocked());
        $_SESSION['staff_until'] = time() - 1;
        self::assertFalse($staff->isUnlocked());

        $staff->unlock('2468', 'booth');
        self::assertFalse((new StaffAccessService(['staff_panel' => false] + $this->login, $this->file))->isUnlocked());

        $staff->unlock('2468', 'booth');
        $staff->lock();
        self::assertFalse($staff->isUnlocked());
    }
}
