<?php

declare(strict_types=1);

namespace Photobooth\Utility;

use Photobooth\Enum\FolderEnum;

/**
 * Free space of the drive with the photos. Staff see it in the staff panel and on the admin page. Guests only read that they should call staff.
 *
 * @phpstan-type Status array{state: 'ok'|'low'|'very_low', free: int}
 */
final class DiskSpace
{
    // As Windows counts a GB
    private const GB = 1024 ** 3;
    /** Below these bytes, staff see a warning. */
    public const LOW = 5 * self::GB;
    public const VERY_LOW = self::GB;
    /** Below these bytes, a strip with its sheet may not fit any more. */
    public const FULL = 20 * 1024 ** 2;

    /**
     * @return Status|null Null if the drive does not answer
     */
    public static function getStatus(?string $folder = null): ?array
    {
        // Some web servers turn the function off.
        $free = function_exists('disk_free_space') ? @disk_free_space($folder ?? FolderEnum::IMAGES->absolute()) : false;

        return $free === false ? null : ['state' => self::getState((int) $free), 'free' => (int) $free];
    }

    /**
     * @return 'ok'|'low'|'very_low'
     */
    public static function getState(int $free): string
    {
        return match (true) {
            $free < self::VERY_LOW => 'very_low',
            $free < self::LOW => 'low',
            default => 'ok',
        };
    }

    /**
     * The answer of a request of the guests that failed. With a full disk, trying again does not help.
     *
     * @param Status|null $status
     * @return array{error: string, reason?: 'disk_full'}
     */
    public static function describeError(string $error, ?array $status): array
    {
        return $status !== null && $status['free'] < self::FULL ? ['error' => $error, 'reason' => 'disk_full'] : ['error' => $error];
    }

    /** Rounded down, so it never says more than there is: "4.9 GB" or "870 MB" */
    public static function format(int $free): string
    {
        return $free < self::GB
            ? intdiv($free, 1024 ** 2) . ' MB'
            : number_format(floor($free / self::GB * 10) / 10, 1) . ' GB';
    }
}
