<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Utility\CleanupClock;
use PHPUnit\Framework\TestCase;

final class CleanupClockTest extends TestCase
{
    private const DAY = 86400;
    private const NOW = 1798459200;

    public function testItFollowsNightsAndSmallCorrections(): void
    {
        $clock = CleanupClock::start(self::NOW, 1000);
        $clock->tick(self::NOW + 3600, 4600);
        $clock->tick(self::NOW + self::DAY, 60);
        $clock->tick(self::NOW + self::DAY - 600, 90);
        self::assertSame([self::NOW + self::DAY - 600, 0], [$clock->getTime(), $clock->getShift()]);
        self::assertSame(self::NOW - 50 * self::DAY, $clock->getTaken(self::NOW - 50 * self::DAY));
    }

    public function testAJumpOnlyCountsTheTimeThatTheComputerRan(): void
    {
        $clock = CleanupClock::start(self::NOW, 1000);
        $clock->tick(self::NOW + 1000 * self::DAY, 1600);
        self::assertSame(self::NOW + 600, $clock->getTime());
        $clock->tick(self::NOW + 1001 * self::DAY, 1600 + self::DAY);
        self::assertSame(self::NOW + 600 + self::DAY, $clock->getTime());
        self::assertSame(self::NOW + 600, $clock->getTaken(self::NOW + 1000 * self::DAY), 'A photo of this time has its real age');
        self::assertNull($clock->getTaken(self::NOW + 500 * self::DAY));

        // Corrected
        $clock->tick(self::NOW + self::DAY + 1200, 2200 + self::DAY);
        self::assertSame([self::NOW + self::DAY + 1200, 0], [$clock->getTime(), $clock->getShift()]);
        self::assertSame(self::NOW + 600, $clock->getTaken(self::NOW + 1000 * self::DAY));
    }

    public function testTheOwnerConfirmsTheDate(): void
    {
        $clock = CleanupClock::start(self::NOW, 1000);
        $clock->tick(self::NOW + 21 * self::DAY, 60);
        self::assertSame(self::NOW + 60, $clock->getTime());
        self::assertSame(21 * self::DAY - 60, $clock->confirm(self::NOW + 21 * self::DAY, 60));
        self::assertSame([self::NOW + 21 * self::DAY, 0], [$clock->getTime(), $clock->getShift()]);
    }

    public function testItIsSavedAndDamagedDataIsRefused(): void
    {
        $clock = CleanupClock::start(self::NOW, 1000);
        $clock->tick(self::NOW + 1000 * self::DAY, 1600);
        $data = json_decode((string) json_encode($clock->toArray()), true);
        self::assertSame($clock->getTime(), CleanupClock::fromArray($data)?->getTime());
        self::assertNull(CleanupClock::fromArray([]));
        self::assertNull(CleanupClock::fromArray(['periods' => []] + $data));
        self::assertNull(CleanupClock::fromArray(['periods' => [['from' => 0, 'to' => '1', 'shift' => 0]]] + $data));
    }

    public function testManyJumpsDoNotFillTheFile(): void
    {
        $clock = CleanupClock::start(self::NOW, 1000);
        for ($day = 1; $day <= 1500; $day++) {
            $clock->tick($day % 2 === 0 ? 1546300800 + $day * 3 * self::DAY : self::NOW + $day * self::DAY, 60);
            $clock->tick($day % 2 === 0 ? 1546300800 + $day * 3 * self::DAY + 40000 : self::NOW + $day * self::DAY + 40000, 40060);
        }
        self::assertLessThan(900, count($clock->toArray()['periods']));
        self::assertLessThanOrEqual(self::NOW + 1502 * self::DAY, $clock->getTime());
    }
}
