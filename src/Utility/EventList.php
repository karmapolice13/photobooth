<?php

declare(strict_types=1);

namespace Photobooth\Utility;

/**
 * Names of the photo lists of events. The list of a photo follows from the name of its file, never from the event
 * that runs at the moment, so a late request cannot put it in the wrong list.
 */
final class EventList
{
    /** For the names of files, also those of thumbnails, prints, and single photos of a strip */
    public const FILE_PATTERN = '/^event-([0-9a-f]{8})_/';
    private const LIST_PATTERN = '/^event-([0-9a-f]{8})$/D';

    public static function isId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[0-9a-f]{8}$/D', $id) === 1;
    }

    /**
     * The name of the list, which is also the setting database.file while the event runs.
     */
    public static function getName(string $id): string
    {
        return 'event-' . $id;
    }

    /**
     * What the names of all photos of the event start with
     */
    public static function getPrefix(string $id): string
    {
        return self::getName($id) . '_';
    }

    /**
     * The event of a photo, or null for a photo of the shop.
     */
    public static function getIdOfFile(string $file): ?string
    {
        return preg_match(self::FILE_PATTERN, $file, $match) === 1 ? $match[1] : null;
    }

    /**
     * The event of a list, or null for a list of the shop. Windows does not tell large from small letters.
     */
    public static function getIdOfList(string $list): ?string
    {
        return preg_match(self::LIST_PATTERN, strtolower($list), $match) === 1 ? $match[1] : null;
    }
}
