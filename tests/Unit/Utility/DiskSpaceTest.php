<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Utility\DiskSpace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DiskSpaceTest extends TestCase
{
    private const GB = 1073741824;

    #[DataProvider('provideFreeSpace')]
    public function testWarnsBelowTheLimits(int $free, string $state, string $text): void
    {
        self::assertSame([$state, $text], [DiskSpace::getState($free), DiskSpace::format($free)]);
    }

    /**
     * @return array<string, array{int, string, string}>
     */
    public static function provideFreeSpace(): array
    {
        return [
            'enough' => [5 * self::GB, 'ok', '5.0 GB'],
            'just below 5 GB' => [5 * self::GB - 1, 'low', '4.9 GB'],
            'exactly 1 GB' => [self::GB, 'low', '1.0 GB'],
            'just below 1 GB' => [self::GB - 1, 'very_low', '1023 MB'],
            'full' => [0, 'very_low', '0 MB'],
        ];
    }

    public function testOnlyAFullDiskChangesTheAnswerForGuests(): void
    {
        self::assertSame(['error' => 'x', 'reason' => 'disk_full'], DiskSpace::describeError('x', ['state' => 'very_low', 'free' => DiskSpace::FULL - 1]));
        self::assertSame(['error' => 'x'], DiskSpace::describeError('x', ['state' => 'very_low', 'free' => DiskSpace::FULL]));
        self::assertSame(['error' => 'x'], DiskSpace::describeError('x', null));
    }

    public function testAsksTheDriveAndShowsNothingWithoutAnAnswer(): void
    {
        $status = DiskSpace::getStatus(sys_get_temp_dir());

        self::assertNotNull($status);
        self::assertSame(DiskSpace::getState($status['free']), $status['state']);
        self::assertNull(DiskSpace::getStatus(sys_get_temp_dir() . '/missing-' . bin2hex(random_bytes(6))));
    }
}
