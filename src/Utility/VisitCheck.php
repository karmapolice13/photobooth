<?php

declare(strict_types=1);

namespace Photobooth\Utility;

use Photobooth\Enum\FolderEnum;

/**
 * Whether guests use the booth. Every photo and every print leaves a trace, also if the start page belongs to
 * another device than the camera.
 */
final class VisitCheck
{
    /** A visit counts as over so long after the last photo or print. */
    public const SECONDS = 120;

    /**
     * @param list<string> $printLists The lists of printed photos
     * @phpstan-impure
     * @return int 0 without guests
     */
    public static function getSecondsLeft(int $now, array $printLists): int
    {
        $left = 0;
        foreach ([FolderEnum::VAR->absolute() . '/captures', ...$printLists] as $path) {
            clearstatcache(true, $path);
            $time = @filemtime($path);
            if ($time !== false && abs($now - $time) < self::SECONDS) {
                $left = max($left, self::SECONDS - abs($now - $time));
            }
        }

        return $left;
    }
}
